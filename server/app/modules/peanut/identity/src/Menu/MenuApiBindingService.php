<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Menu;

use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Kernel\Authorization\Application\PageRequest;
use PeanutAdmin\Kernel\Context\PlatformContext;
use PeanutAdmin\Kernel\Module\ModuleAvailability;
use PeanutAdmin\Kernel\Platform\Authorization\PlatformAuthorizationRepository;
use PeanutAdmin\Modules\Identity\Audit\AuditService;
use PeanutAdmin\Modules\Identity\Authorization\ApiPermissionCatalog;
use PeanutAdmin\Modules\Identity\Authorization\ModuleAuthorizationCatalogSynchronizer;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeAuthorization;
use PeanutAdmin\Modules\Identity\Platform\Authorization\PlatformRoleDirectGrantStore;
use PeanutAdmin\Modules\Identity\Platform\InstanceControlPlanePolicy;
use think\db\exception\PDOException;
use think\facade\Db;

/** Authoritative node binding edits, independent of role assignments and menu ancestry. */
final readonly class MenuApiBindingService
{
    public function __construct(
        private ApiPermissionCatalog $apis,
        private ModuleAvailability $modules,
        private TenantRoleNodeAuthorization $tenantAuthorization,
        private PlatformAuthorizationRepository $platformAuthorization,
        private AuditService $audit,
        private ModuleAuthorizationCatalogSynchronizer $catalogAuthorization,
        private PlatformRoleDirectGrantStore $platformGrants = new PlatformRoleDirectGrantStore(),
    ) {}

    public function platform(string $menuKey): array
    {
        return $this->snapshot($this->menu('platform', $menuKey));
    }

    /**
     * @param list<string> $ids
     * @return list<array{id:string, method:string, path:string, module_key:string}>
     */
    public function describe(string $scope, array $ids): array
    {
        return $ids === [] ? [] : Db::name('system_api')
            ->where('audience', $scope)->whereIn('id', $ids)
            ->field('id,method,path,module_key')->order('path,method,id')->select()->toArray();
    }

    public function tenantDefaults(string $menuKey): array
    {
        return $this->snapshot($this->menu('tenant', $menuKey)) + ['writable' => $this->tenantDefaultsWritable()];
    }

    public function tenantDefaultsWritable(): bool
    {
        return in_array('platform_override', Db::name('menu_api_binding_state')->getTableFields(), true);
    }

    public function tenantDefaultsCatalog(string $menuKey, string $search, PageRequest $page): array
    {
        $this->menu('tenant', $menuKey);
        return $this->catalog('tenant', $search, $page);
    }

    public function platformCatalog(string $menuKey, string $search, PageRequest $page): array
    {
        $this->menu('platform', $menuKey);
        return $this->catalog('platform', $search, $page);
    }

    /** @return array{items:list<array{id:string, method:string, path:string, module_key:string}>,total:int} */
    private function catalog(string $scope, string $search, PageRequest $page): array
    {
        $query = $this->endpointQuery($scope)->order('path,method,id');
        if ($search !== '') {
            $query->whereLike('path|method', '%' . $search . '%');
        }
        $rows = $this->availableEndpoints($query->select()->toArray());
        if ($scope === 'tenant') {
            $rows = $this->tenantDefaultEndpoints($rows);
        }
        $items = array_map(
            static fn(array $row): array => [
                'id' => $row['id'], 'method' => $row['method'], 'path' => $row['path'], 'module_key' => $row['module_key'],
            ],
            array_slice($rows, $page->offset(), $page->pageSize),
        );
        return ['items' => $items, 'total' => count($rows)];
    }

    /** @param list<string> $apiIds */
    public function replacePlatform(PlatformContext $actor, string $menuKey, string $expectedRevision, array $apiIds, string $changeReason): array
    {
        $changeReason = $this->changeReason($changeReason);
        return Db::transaction(function () use ($actor, $menuKey, $expectedRevision, $apiIds, $changeReason): array {
            $staged = !$this->assertPlatformWrite($actor, 'platform.permission.menu.manage', '/platformapi/v1/platform-menu-api-binding/replace');
            $menu = $this->menu('platform', $menuKey, true);
            [$before, $after] = $this->replace($menu, $expectedRevision, $apiIds);
            $this->audit->platform($actor->operatorId, $actor->accountId, $actor->requestId,
                'menu.apis.replaced', 'platform.permission.menu.manage', ['change_reason' => $changeReason],
                targetType: 'menu', targetId: $menuKey, before: $before, after: $after);
            return $after + ['staged' => $staged];
        });
    }

    /** @param list<string> $apiIds */
    public function replaceTenantDefaults(PlatformContext $actor, string $menuKey, string $expectedRevision, array $apiIds, string $changeReason): array
    {
        if (!$this->tenantDefaultsWritable()) {
            throw AdminAccessException::conflict('TENANT_MENU_DEFAULT_BINDING_NOT_READY', '请先完成租户默认 API 绑定迁移。');
        }
        $changeReason = $this->changeReason($changeReason);
        try {
            return Db::transaction(function () use ($actor, $menuKey, $expectedRevision, $apiIds, $changeReason): array {
                $this->assertPlatformWrite($actor, 'platform.tenant.menu.manage', '/platformapi/v1/platform-menu-api-binding/replace-tenant-defaults');
                // Match tenant writers: lock tenant authorization revisions before locking the menu.
                $this->catalogAuthorization->invalidateTenantAuthorization(['core']);
                // Catalog synchronization already holds these rows when it starts from APIs.
                // Do not wait on that writer while holding tenant revision locks.
                $lock = Db::connect()->getConfig('type') === 'mysql' ? 'FOR UPDATE NOWAIT' : true;
                $menu = $this->menu('tenant', $menuKey, $lock);
                [$before, $after] = $this->replace($menu, $expectedRevision, $apiIds, defaultLock: $lock);
                $this->audit->platform($actor->operatorId, $actor->accountId, $actor->requestId,
                    'menu.default_apis.replaced', 'platform.tenant.menu.manage', ['change_reason' => $changeReason],
                    targetType: 'menu', targetId: $menuKey, before: $before, after: $after);
                return $after;
            });
        } catch (PDOException $exception) {
            $error = $exception->getData()['PDO Error Info'] ?? [];
            if (in_array((int) ($error['Driver Error Code'] ?? 0), [1205, 1213, 3572], true)
                || ($error['SQLSTATE'] ?? null) === '40001') {
                throw AdminAccessException::conflict('MENU_API_WRITE_BUSY', '菜单目录正在更新，请重新读取绑定后再保存。');
            }
            throw $exception;
        }
    }

    private function assertPlatformWrite(PlatformContext $actor, string $menuPermission, string $path): bool
    {
        if (Db::name('platform_operator')->where('id', $actor->operatorId)->where('account_id', $actor->accountId)
            ->where('status', 'active')->lock(true)->value('id') === null) {
            throw new AdminAccessException('PLATFORM_OPERATOR_INACTIVE', 403, 'An active platform operator is required.');
        }
        if ($this->platformGrants->source(true) !== 'direct') {
            $permissions = $this->platformAuthorization->permissions($actor->operatorId)->keys();
            if (array_diff([$menuPermission, 'platform.permission.api.manage'], $permissions) !== []) {
                throw new AdminAccessException('MENU_API_WRITE_FORBIDDEN', 403, 'Menu and API management capabilities are required.');
            }
            return false;
        }

        $endpoint = $this->endpointQuery('platform')->where('method', 'PUT')->where('path', $path)->find();
        if ($endpoint === null || !$this->apis->moduleAvailable($endpoint, $this->modules)) {
            throw new AdminAccessException('MENU_API_WRITE_FORBIDDEN', 403, 'The registered menu API writer is unavailable.');
        }
        $primary = json_decode($endpoint['default_permission_keys'], true, 32, JSON_THROW_ON_ERROR);
        $prerequisites = json_decode($endpoint['prerequisite_permission_keys'], true, 32, JSON_THROW_ON_ERROR);
        $grants = $this->platformGrants->operatorGrantFacts($actor->operatorId, $actor->accountId);
        if (!in_array('platform.permission.api.manage', $primary, true)
            || !in_array($menuPermission, $prerequisites, true)
            || array_diff($prerequisites, $grants['prerequisite_keys']) !== []
            || (!isset($grants['api_ids'][$endpoint['id']]) && array_intersect($primary, $grants['owner_keys']) === [])) {
            throw new AdminAccessException('MENU_API_WRITE_FORBIDDEN', 403, 'The exact API grant and its menu capability are required.');
        }
        return true;
    }

    private function menu(string $scope, string $menuKey, bool|string $lock = false): array
    {
        $row = Db::name('system_menu')->where('key', $menuKey)->where('scope', $scope)->where('status', 'active')
            ->where('is_disable', 0)->field('id,key,scope,type,module_key,route_path')->lock($lock)->find();
        if ($row === null || $row['key'] !== $menuKey
            || !in_array($row['type'], ['group', 'page', 'action', 'link', 'operation'], true)
            || ($scope === 'tenant' && in_array($row['route_path'], InstanceControlPlanePolicy::tenantAdminPaths(), true))) {
            throw AdminAccessException::notFound();
        }
        return $row;
    }

    /**
     * A state row without edges is an explicit clear.
     *
     * @return array{menu_key:string, api_ids:list<string>, revision:string, origin:'unset'|'default'|'platform'}
     */
    private function snapshot(array $menu, bool|string $lock = false): array
    {
        $rows = Db::name('menu_api_binding_state')->alias('state')
            ->leftJoin('menu_api_binding binding', 'binding.menu_id = state.menu_id AND binding.tenant_id = state.tenant_id')
            ->where('state.menu_id', $menu['id'])->where('state.tenant_id', 0)
            ->field('state.revision,binding.api_id')->order('binding.api_id')->lock($lock)->select()->toArray();
        $state = $rows[0] ?? null;
        if ($state === null) {
            return ['menu_key' => $menu['key'], 'api_ids' => [], 'revision' => 'unset:0', 'origin' => 'unset'];
        }
        $origin = $menu['scope'] === 'platform' ? 'platform' : 'default';
        $apiIds = [];
        foreach ($rows as $row) {
            if ($row['api_id'] !== null) {
                $apiIds[] = $row['api_id'];
            }
        }
        return ['menu_key' => $menu['key'], 'api_ids' => $apiIds, 'revision' => $origin . ':' . $state['revision'], 'origin' => $origin];
    }

    /** @param list<string> $apiIds */
    private function replace(array $menu, string $expectedRevision, array $apiIds, bool|string $defaultLock = false): array
    {
        if (!array_is_list($apiIds) || count($apiIds) > 2000
            || array_filter($apiIds, static fn(mixed $id): bool => !is_string($id) || preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) !== []
            || count($apiIds) !== count(array_unique($apiIds))) {
            throw AdminAccessException::invalid('MENU_API_IDS_INVALID', 'Provide a bounded list of distinct registered API IDs.');
        }
        $before = $this->snapshot($menu, $defaultLock ?: true);
        $overrideDefault = $defaultLock !== false;
        if ($expectedRevision !== $before['revision']) {
            throw AdminAccessException::revisionMismatch();
        }
        sort($apiIds, SORT_STRING);
        if ($overrideDefault) {
            $removed = array_values(array_diff($before['api_ids'], $apiIds));
            $this->tenantAuthorization->assertDefaultRecoveryApisRetained($removed);
        }
        if ($apiIds !== []) {
            $this->assertBindable($menu['scope'], $apiIds, $defaultLock ?: true);
        }
        $state = ['menu_id' => $menu['id'], 'tenant_id' => 0];
        $origin = $overrideDefault ? 'default' : 'platform';
        $override = $overrideDefault ? ['platform_override' => 1] : [];
        $revision = 1;
        if ($before['origin'] === $origin) {
            $previous = (int) substr($before['revision'], strlen($origin) + 1);
            if (Db::name('menu_api_binding_state')->where($state)->where('revision', $previous)
                ->update(['revision' => $previous + 1] + $override) !== 1) {
                throw AdminAccessException::revisionMismatch();
            }
            $revision = $previous + 1;
            Db::name('menu_api_binding')->where($state)->delete();
        } else {
            Db::name('menu_api_binding_state')->insert($state + ['revision' => $revision] + $override);
        }
        foreach (array_chunk($apiIds, 200) as $chunk) {
            Db::name('menu_api_binding')->insertAll(array_map(
                static fn(string $id): array => $state + ['api_id' => $id],
                $chunk,
            ));
        }
        return [$before, ['menu_key' => $menu['key'], 'api_ids' => $apiIds, 'revision' => $origin . ':' . $revision, 'origin' => $origin]];
    }

    private function changeReason(string $value): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 500) {
            throw AdminAccessException::invalid('MENU_API_REASON_INVALID', 'A reason of at most 500 characters is required.');
        }
        return $value;
    }

    private function endpointQuery(string $scope): \think\db\Query
    {
        return Db::name('system_api')->where('audience', $scope)
            ->where('access_mode', $scope . '_permission')->where('status', 'active');
    }

    /** @param non-empty-list<string> $apiIds */
    private function assertBindable(string $scope, array $apiIds, bool|string $lock): void
    {
        $rows = $this->availableEndpoints($this->endpointQuery($scope)->whereIn('id', $apiIds)
            ->order('id')->lock($lock)->select()->toArray());
        if ($scope === 'tenant') {
            $rows = $this->tenantDefaultEndpoints($rows);
        }
        if (count($rows) !== count($apiIds)) {
            throw AdminAccessException::invalid('MENU_API_NOT_BINDABLE', 'All APIs must be active, protected, available and in the same security domain.');
        }
    }

    private function tenantDefaultEndpoints(array $rows): array
    {
        $reserved = InstanceControlPlanePolicy::tenantAdminPermissions();
        return array_values(array_filter($rows, static function (array $row) use ($reserved): bool {
            $primary = json_decode($row['default_permission_keys'], true, 32, JSON_THROW_ON_ERROR);
            $prerequisites = json_decode($row['prerequisite_permission_keys'], true, 32, JSON_THROW_ON_ERROR);
            return array_intersect([...$primary, ...$prerequisites], $reserved) === [];
        }));
    }

    private function availableEndpoints(array $rows): array
    {
        $modules = [];
        return array_values(array_filter($rows, function (array $row) use (&$modules): bool {
            $module = $row['module_key'];
            return $modules[$module] ??= $this->apis->moduleAvailable($row, $this->modules);
        }));
    }
}
