<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Menu;

use PeanutAdmin\Modules\Identity\Authorization\Persistence\TenantAuthorizationRows;
use DateTimeImmutable;
use DateTimeZone;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Kernel\Context\PlatformContext;
use PeanutAdmin\Modules\Identity\Audit\AuditService;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PeanutAdmin\Modules\Identity\Authorization\CorePermissionCatalog;
use PeanutAdmin\Modules\Identity\Platform\InstanceControlPlanePolicy;
use PeanutAdmin\Modules\Identity\Persistence\Model\MenuDefinition;
use think\db\exception\PDOException;
use think\facade\Db;

/** Single-table menu administration backed by pa_system_menu. */
final class MenuAdministrationService
{
    /** @return array<int,array{name: ?string, icon: ?string, sort_order: ?int, is_show: ?int}> */
    public function tenantPresentation(int $tenantId): array
    {
        try {
            return array_column(TenantAuthorizationRows::menuPresentation($tenantId)
                ->field('menu_id,name,icon,sort_order,is_show')->select()->toArray(), null, 'menu_id');
        } catch (PDOException $exception) {
            if (!$this->presentationTableMissing($exception, $tenantId)) {
                throw $exception;
            }
            return [];
        }
    }

    /** @param list<array<string,mixed>> $menus @return list<array<string,mixed>> */
    public function applyTenantPresentation(int $tenantId, array $menus): array
    {
        if ($menus === []) {
            return [];
        }
        $presentation = $this->tenantPresentation($tenantId);
        foreach ($menus as &$menu) {
            $fields = $presentation[$menu['id']] ?? [];
            $menu['name'] = $fields['name'] ?? $menu['name'];
            $menu['icon'] = $fields['icon'] ?? $menu['icon'];
            $menu['sort'] = isset($fields['sort_order']) ? -(int) $fields['sort_order'] : $menu['sort'];
            $menu['is_show'] = (int) ($fields['is_show'] ?? $menu['is_show']);
        }
        unset($menu);
        return $menus;
    }

    public function saveTenantPresentation(TenantContext $actor, int $id, array $presentation): void
    {
        try {
            Db::transaction(function () use ($actor, $id, $presentation): void {
                $menu = MenuDefinition::where('id', $id)->where('scope', 'tenant')
                    ->where('status', 'active')->where('is_disable', 0)->lock(true)->find();
                if ($menu === null || $menu->getAttr('source') === 'custom') {
                    throw AdminAccessException::notFound();
                }
                $key = ['tenant_id' => $actor->tenantId, 'menu_id' => $id];
                $changes = [
                    'name' => $presentation['name'] === $menu->getAttr('name') ? null : $presentation['name'],
                ];
                foreach (['icon' => 'icon', 'sort' => 'sort_order', 'is_show' => 'is_show'] as $input => $field) {
                    if (!array_key_exists($input, $presentation)) {
                        continue;
                    }
                    $value = match ($input) {
                        'sort' => -(int) $presentation[$input],
                        'is_show' => (int) $presentation[$input],
                        default => (string) $presentation[$input],
                    };
                    $default = $menu->getAttr($field);
                    $changes[$field] = $value === ($input === 'icon' ? (string) $default : (int) $default) ? null : $value;
                }
                $query = TenantAuthorizationRows::menuPresentation($actor->tenantId)->where('menu_id', $id);
                $existing = $query->lock(true)->find();
                $effective = $changes + ($existing === null ? [] : array_diff_key($existing, $key));
                if (array_filter($effective, static fn(mixed $value): bool => $value !== null) === []) {
                    if ($existing !== null) {
                        TenantAuthorizationRows::menuPresentation($actor->tenantId)->where('menu_id', $id)->delete();
                    }
                } elseif ($existing === null) {
                    TenantAuthorizationRows::menuPresentation($actor->tenantId)->insert($key + $changes);
                } else {
                    TenantAuthorizationRows::menuPresentation($actor->tenantId)->where('menu_id', $id)->update($changes);
                }
            });
        } catch (PDOException $exception) {
            if (!$this->presentationTableMissing($exception, $actor->tenantId)) {
                throw $exception;
            }
            throw AdminAccessException::conflict('TENANT_MENU_PRESENTATION_NOT_READY', '菜单展示配置尚未完成迁移。');
        }
    }

    private function presentationTableMissing(PDOException $exception, int $tenantId): bool
    {
        $error = $exception->getData()['PDO Error Info'] ?? [];
        $table = TenantAuthorizationRows::menuPresentation($tenantId)->getTable();
        return str_contains((string) ($error['Driver Error Message'] ?? ''), $table)
            && (($error['SQLSTATE'] ?? null) === '42S02'
                || str_contains((string) ($error['Driver Error Message'] ?? ''), 'no such table: ' . $table));
    }

    /** @return list<array<string,mixed>> */
    public function records(string $scope = 'tenant', bool $lock = false, bool $raw = false): array
    {
        $query = ($raw ? Db::name('system_menu')->alias('menu') : MenuDefinition::alias('menu'))
            ->leftJoin('permission p', 'p.id=menu.required_permission_id')
            ->leftJoin('permission custom', 'custom.id=menu.instance_permission_id')
            ->where('menu.scope', $scope)
            ->field('menu.*,p.key AS required_permission,custom.key AS instance_permission')
            ->order('menu.sort_order')
            ->order('menu.key');
        if ($lock) {
            $query->lock(true);
        }
        return $query->select()->toArray();
    }

    /** @return list<array<string,mixed>> */
    public function platformRecords(): array
    {
        return Db::name('system_menu')->where('scope', 'platform')->where('status', 'active')
            ->order('sort_order')->order('key')->select()->toArray();
    }

    /** @return list<array<string,mixed>> */
    public function tenantRecords(?int $tenantId = null): array
    {
        $rows = $this->records('tenant', raw: true);
        $rows = array_values(array_filter($rows, static fn(array $row): bool =>
            $row['status'] === 'active'
            && !in_array($row['route_path'], InstanceControlPlanePolicy::tenantAdminPaths(), true)
            && !in_array($row['instance_permission'] ?? $row['required_permission'], InstanceControlPlanePolicy::tenantAdminPermissions(), true)));
        if ($tenantId === null) {
            return $rows;
        }

        $modules = app(TenantEntitlementService::class)->deployedModuleKeys();
        $owners = array_fill_keys(['core', 'peanut.admin', 'application', 'instance.tenant', ...$modules], true);
        $overrides = $this->tenantPresentation($tenantId);
        $result = [];
        foreach ($rows as $row) {
            if (!isset($owners[$row['module_key']]) || $row['source'] === 'custom' || (bool) $row['is_disable']) {
                continue;
            }
            $fields = array_filter($overrides[$row['id']] ?? [], static fn(mixed $value): bool => $value !== null);
            $result[$row['key']] = $fields + $row;
        }
        do {
            $before = count($result);
            $result = array_filter($result, static fn(array $row): bool =>
                $row['parent_key'] === null || isset($result[$row['parent_key']]));
        } while (count($result) !== $before);
        uasort($result, static fn(array $left, array $right): int =>
            [$left['sort_order'], $left['key']] <=> [$right['sort_order'], $right['key']]);
        return array_values($result);
    }

    /** @param array<string,mixed> $row */
    public function navigationConfiguration(array $row): array
    {
        $configuration = [
            'menu_key' => $row['key'], 'parent_key' => $row['parent_key'], 'type' => $row['type'],
            'name' => $row['name'], 'icon' => (string) ($row['icon'] ?? ''), 'source' => $row['source'], 'module_key' => $row['module_key'],
            'navigation_mode' => $row['navigation_mode'] ?? 'route',
            'route_path' => (string) $row['route_path'],
            'sort_order' => (int) $row['sort_order'], 'is_show' => (bool) $row['is_show'],
            'is_disable' => (bool) $row['is_disable'],
        ];
        return $configuration + [
            'revision' => hash('sha256', json_encode([$configuration, $row['updated_at']], JSON_THROW_ON_ERROR)),
        ];
    }

    /** @param array<string,mixed> $input */
    public function saveNavigation(PlatformContext $actor, array $input, AuditService $audit, string $scope): array
    {
        $fields = ['menu_key', 'expected_revision', 'name', 'parent_key', 'type', 'navigation_mode',
            'route_path', 'sort_order', 'is_show', 'is_disable', 'change_reason'];
        if (array_diff($fields, array_keys($input)) !== [] || array_diff(array_keys($input), [...$fields, 'icon']) !== []) {
            throw AdminAccessException::invalid('PLATFORM_MENU_INVALID', '请提交完整菜单配置。');
        }

        $key = $input['menu_key'];
        $revision = $input['expected_revision'];
        $name = $input['name'];
        $parent = $input['parent_key'];
        $type = $input['type'];
        $mode = $input['navigation_mode'];
        $path = $input['route_path'];
        $sortOrder = $input['sort_order'];
        $shown = $input['is_show'];
        $disabled = $input['is_disable'];
        $reason = $input['change_reason'];
        $icon = $input['icon'] ?? null;
        $platform = $scope === 'platform';
        $validKey = static fn(mixed $value): bool => is_string($value) && strlen($value) <= 160
            && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:*-]*$/D', $value) === 1;
        if (($key === null && ($revision !== null || !$platform))
            || ($key !== null && (!$validKey($key) || !is_string($revision) || preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1))
            || ($parent !== null && !$validKey($parent))
            || !in_array($type, ['group', 'page', 'action', 'operation', 'link'], true)
            || !is_string($name) || trim($name) === '' || mb_strlen($name) > 160
            || !is_string($mode) || !is_string($path) || mb_strlen($path) > 255
            || !is_int($sortOrder) || $sortOrder < -2147483648 || $sortOrder > 2147483647
            || !is_bool($shown) || !is_bool($disabled)
            || ($icon !== null && (!is_string($icon) || strlen($icon) > 64 || preg_match('/^[a-zA-Z0-9_-]*$/D', $icon) !== 1))
            || !is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 500) {
            throw AdminAccessException::invalid('PLATFORM_MENU_INVALID', '菜单配置或版本无效。');
        }
        $hasNavigationMode = in_array('navigation_mode', Db::name('system_menu')->getTableFields(), true);
        if ($platform && !$hasNavigationMode && $mode !== 'route') {
            throw new AdminAccessException('PLATFORM_MENU_LINKS_NOT_READY', 503, '完成菜单导航迁移后才可保存链接。');
        }

        return Db::transaction(function () use ($actor, $audit, $key, $revision, $parent, $type, $mode, $path,
            $name, $sortOrder, $shown, $disabled, $reason, $icon, $scope, $platform, $hasNavigationMode): array {
            $query = Db::name('system_menu')->where('scope', $scope)->where('status', 'active');
            if ($platform) {
                // Same-scope hierarchy edits share a consistent primary key lock order.
                $ids = (clone $query)->column('id');
                $rows = $ids === [] ? [] : array_column($query->whereIn('id', $ids)
                    ->order('id')->lock(true)->select()->toArray(), null, 'key');
                $record = $key === null ? null : ($rows[$key] ?? null);
            } else {
                $rows = [];
                $record = $query->where('key', $key)->lock(true)->find();
                if ($record !== null && (in_array($record['route_path'], InstanceControlPlanePolicy::tenantAdminPaths(), true)
                    || Db::name('permission')->where('id', $record['instance_permission_id'] ?? $record['required_permission_id'])
                        ->whereIn('key', InstanceControlPlanePolicy::tenantAdminPermissions())->value('id') !== null)) {
                    throw AdminAccessException::notFound();
                }
            }
            if ($key !== null && ($record === null || $record['key'] !== $key)) {
                throw AdminAccessException::notFound();
            }
            $before = $record === null ? null : $this->navigationConfiguration($record);
            if ($before !== null && !hash_equals($before['revision'], $revision)) {
                throw AdminAccessException::revisionMismatch();
            }

            $custom = $platform && ($record === null || ($record['source'] === 'custom' && $record['module_key'] === 'platform'));
            if ($record !== null && $type !== $record['type']) {
                throw AdminAccessException::invalid('PLATFORM_MENU_TYPE_IMMUTABLE', '已有菜单的节点类型不能变更。');
            }
            if (!$custom && ($parent !== $before['parent_key'] || $disabled !== $before['is_disable']
                || $mode !== $before['navigation_mode'] || $path !== $before['route_path'])) {
                throw AdminAccessException::invalid('PLATFORM_MENU_MANAGED_FIELDS', '受管节点的父级、启停和路由由所属模块维护。');
            }

            $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
            $changes = [
                'name' => trim($name), 'sort_order' => $sortOrder, 'is_show' => (int) $shown, 'updated_at' => $now,
                ...($icon === null ? [] : ['icon' => $icon]),
            ];
            if ($custom) {
                if ($record === null || $parent !== $before['parent_key']) {
                    $this->assertPlatformMenuParent($rows, $key, $type, $parent);
                }
                if (($type === 'link' && !MenuNavigation::validLinkTarget($mode, $path))
                    || ($type !== 'link' && $mode !== 'route')
                    || (!in_array($type, ['page', 'link'], true) && $path !== '')) {
                    throw AdminAccessException::invalid('PLATFORM_MENU_TARGET_INVALID', '目标地址与菜单类型或打开方式不匹配。');
                }
                $changes += ['parent_key' => $parent, 'is_disable' => (int) $disabled, 'route_path' => $path ?: null];
                if ($hasNavigationMode) {
                    $changes['navigation_mode'] = $mode;
                }
                if ($type === 'page' && ($record === null || $path !== $before['route_path'])) {
                    $target = null;
                    foreach ($rows as $row) {
                        if ($row['type'] === 'page' && $row['source'] !== 'custom' && $row['route_path'] === $path
                            && !(bool) $row['is_disable'] && $row['component_key'] !== null
                            && $row['required_permission_id'] !== null
                            && in_array('platform-web', json_decode($row['client_keys_json'], true, 16, JSON_THROW_ON_ERROR), true)) {
                            $target = $row;
                            break;
                        }
                    }
                    if ($target === null) {
                        throw AdminAccessException::invalid('PLATFORM_MENU_TARGET_INVALID', '请选择已登记的平台页面。');
                    }
                    $changes += [
                        'component_key' => $target['component_key'], 'required_permission_id' => $target['required_permission_id'],
                    ];
                }
            }

            if ($record === null) {
                $key = 'platform.custom.' . $type . '.' . bin2hex(random_bytes(16));
                $record = [
                    'scope' => 'platform', 'module_key' => 'platform', 'source' => 'custom', 'type' => $type,
                    'key' => $key, 'status' => 'active', 'client_keys_json' => '["platform-web"]',
                    'route_name' => $type === 'page' ? $key : null,
                    'manifest_digest' => str_repeat('0', 64), 'created_at' => $now,
                ];
                Db::name('system_menu')->insert($changes + $record);
            } else {
                Db::name('system_menu')->where('id', $record['id'])->update($changes);
            }
            $after = $this->navigationConfiguration($changes + $record);
            $audit->platform($actor->operatorId, $actor->accountId, $actor->requestId,
                'menu.navigation.saved', $platform ? 'platform.permission.menu.manage' : 'platform.tenant.menu.manage',
                ['change_reason' => trim($reason), 'scope' => $scope],
                targetType: 'menu', targetId: $key, before: $before, after: $after);
            return $after;
        });
    }

    /** @param array<string,array<string,mixed>> $rows */
    private function assertPlatformMenuParent(array $rows, ?string $key, string $type, ?string $parent): void
    {
        $allowed = match ($type) {
            'action' => ['page'],
            'operation' => ['group', 'page', 'action'],
            default => ['group'],
        };
        if (($parent === null && $type === 'action')
            || ($parent !== null && (!isset($rows[$parent]) || !in_array($rows[$parent]['type'], $allowed, true)
                || (bool) $rows[$parent]['is_disable']))) {
            throw AdminAccessException::invalid('PLATFORM_MENU_PARENT_INVALID', '请选择此节点类型支持的启用父级。');
        }
        $visited = $key === null ? [] : [$key => true];
        while ($parent !== null) {
            if (isset($visited[$parent])) {
                throw AdminAccessException::invalid('PLATFORM_MENU_PARENT_INVALID', '父级关系不能形成循环。');
            }
            $visited[$parent] = true;
            $parent = $rows[$parent]['parent_key'] ?? null;
        }
    }

    /** @param array<string,mixed> $attributes */
    public function createCustom(array $attributes): void
    {
        Db::transaction(function () use ($attributes): void {
            $key = (string) ($attributes['key'] ?? ('custom.' . bin2hex(random_bytes(16))));
            $this->assertParent($key, $attributes['parent_key'] ?? null);
            $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.000');
            $navigationMode = $attributes['navigation_mode'] ?? 'route';
            $type = $this->normalizeType((string) ($attributes['type'] ?? 'C'), $navigationMode);
            if ($navigationMode !== 'route'
                && !in_array('navigation_mode', Db::name('system_menu')->getTableFields(), true)) {
                throw $this->navigationSchemaUnavailable();
            }
            MenuDefinition::create([
                'key' => $key,
                'module_key' => 'application',
                'source' => 'custom',
                'scope' => 'tenant',
                'parent_key' => $attributes['parent_key'] ?? null,
                'type' => $type,
                'name' => (string) ($attributes['name'] ?? ''),
                'route_name' => $type === 'page' ? $key : null,
                'route_path' => (string) ($attributes['paths'] ?? ''),
                ...($navigationMode === 'route' ? [] : ['navigation_mode' => $navigationMode]),
                'component_key' => $type === 'page' ? (string) ($attributes['component'] ?? '') : null,
                'icon' => (string) ($attributes['icon'] ?? ''),
                'sort_order' => -(int) ($attributes['sort'] ?? 0),
                'required_permission_id' => $attributes['required_permission_id'] ?? null,
                'instance_permission_id' => $attributes['instance_permission_id'] ?? null,
                'client_keys_json' => '[]',
                'status' => 'active',
                'manifest_digest' => str_repeat('0', 64),
                'is_show' => (int) ($attributes['is_show'] ?? 1),
                'is_cache' => (int) ($attributes['is_cache'] ?? 0),
                'is_disable' => (int) ($attributes['is_disable'] ?? 0),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    /** @param array<string,mixed> $presentation */
    public function updatePresentation(string $key, array $presentation): void
    {
        Db::transaction(function () use ($key, $presentation): void {
            $menu = MenuDefinition::where('key', $key)->where('scope', 'tenant')->lock(true)->find();
            if ($menu === null) {
                throw new \DomainException('ADMIN_MENU_NOT_FOUND');
            }
            if (($presentation['parent_key'] ?? null) !== $menu->getAttr('parent_key')) {
                $this->assertParent($key, $presentation['parent_key'] ?? null);
            }
            $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.000');
            $changes = [
                'name' => $presentation['name'],
                'icon' => $presentation['icon'] ?? '',
                'sort_order' => -(int) ($presentation['sort'] ?? 0),
                'parent_key' => $presentation['parent_key'] ?? null,
                'is_show' => (int) ($presentation['is_show'] ?? 1),
                'is_cache' => (int) ($presentation['is_cache'] ?? 0),
                'is_disable' => (int) ($presentation['is_disable'] ?? 0),
                ...(array_key_exists('instance_permission_id', $presentation) ? ['instance_permission_id' => $presentation['instance_permission_id']] : []),
                'updated_at' => $now,
            ];
            if ($menu->getAttr('source') === 'custom') {
                if (isset($presentation['type'])) {
                    $changes['type'] = $this->normalizeType((string) $presentation['type'], $presentation['navigation_mode'] ?? 'route');
                    $changes['route_name'] = $changes['type'] === 'page' ? $key : null;
                }
                if (array_key_exists('paths', $presentation)) {
                    $changes['route_path'] = (string) ($presentation['paths'] ?? '');
                }
                if (array_key_exists('navigation_mode', $presentation)) {
                    if (array_key_exists('navigation_mode', $menu->getData())) {
                        $changes['navigation_mode'] = $presentation['navigation_mode'];
                    } elseif ($presentation['navigation_mode'] !== 'route') {
                        throw $this->navigationSchemaUnavailable();
                    }
                }
                if (array_key_exists('component', $presentation)) {
                    $changes['component_key'] = ($changes['type'] ?? $menu->getAttr('type')) === 'page'
                        ? $presentation['component'] : null;
                }
            }
            $menu->save($changes);
        });
    }

    private function navigationSchemaUnavailable(): AdminAccessException
    {
        return AdminAccessException::conflict('ADMIN_MENU_NAVIGATION_SCHEMA_NOT_READY', '完成菜单导航迁移后才可保存此打开方式。');
    }

    public function deleteCustom(string $key, ?TenantContext $actor = null): void
    {
        Db::transaction(function () use ($key, $actor): void {
            $menu = MenuDefinition::where('key', $key)->where('scope', 'tenant')->lock(true)->find();
            if ($menu === null) {
                throw new \DomainException('ADMIN_MENU_NOT_FOUND');
            }
            if ($menu->getAttr('source') !== 'custom') {
                throw new \DomainException('MANAGED_MENU_DELETE_FORBIDDEN');
            }
            $this->clearEmptyTenantBinding((int) $menu->getAttr('id'), $actor?->tenantId);
            $menu->delete();
        });
    }

    /** Called with the canonical menu row locked, just as in binding and role writes. */
    private function clearEmptyTenantBinding(int $menuId, ?int $tenantId): void
    {
        $references = MenuRemovalReferences::read([$menuId], lock: true);
        $states = $references['menu_api_binding_state'] ?? [];
        $canClear = $tenantId !== null && $tenantId > 0
            && isset($references['menu_api_binding']) && count($states) === 1
            && (int) $states[0]['tenant_id'] === $tenantId;
        if ($canClear) {
            unset($references['menu_api_binding_state']);
        }
        if (array_filter($references) !== []) {
            throw AdminAccessException::conflict(
                'ADMIN_MENU_IN_USE',
                '菜单仍有关联的 API、角色授予或其他作用域的配置。可先停用菜单。',
            );
        }
        if ($canClear) {
            MenuBindingRows::state($tenantId)->where('menu_id', $menuId)->delete();
        }
    }

    public function updateInstancePermission(string $key, ?int $permissionId): void
    {
        MenuDefinition::where('key', $key)->where('scope', 'tenant')->update(['instance_permission_id' => $permissionId]);
    }

    public function updateStatus(string $key, int $disabled): void
    {
        MenuDefinition::where('key', $key)->where('scope', 'tenant')->update(['is_disable' => $disabled]);
    }

    /** Existing instance menu records; this does not grant a permission to a role. */
    public function permissionBindings(bool $lock = false): array
    {
        $records = $this->records('tenant', $lock);
        $rows = [];
        foreach ($records as $row) {
            $rows[$row['key']] = [
                'menu_key' => $row['key'],
                'parent_key' => $row['parent_key'],
                'type' => match ($row['type']) {
                    'group' => 'M',
                    'action' => 'A',
                    default => 'C',
                },
                'name' => $row['name'],
                'path' => $row['route_path'] ?? '',
                'permission_key' => $row['instance_permission'] ?? $row['required_permission'] ?? '',
                'default_permission_key' => $row['required_permission'] ?? '',
            ];
        }
        $items = [];
        foreach ($rows as $row) {
            if (!in_array($row['type'], ['C', 'A'], true)
                || in_array($row['permission_key'], InstanceControlPlanePolicy::tenantAdminPermissions(), true)
                || in_array($row['path'], InstanceControlPlanePolicy::tenantAdminPaths(), true)) {
                continue;
            }
            $parent = $rows[$row['parent_key'] ?? ''] ?? null;
            $pagePath = $row['type'] === 'C' ? $row['path'] : (($parent['type'] ?? '') === 'C' ? $parent['path'] : '');
            $item = [
                'menu_key' => $row['menu_key'],
                'parent_key' => $row['parent_key'],
                'type' => $row['type'],
                'name' => $row['name'],
                'page_path' => $pagePath,
                'action_key' => $row['type'] === 'A' ? $row['path'] : '',
                'permission_key' => $row['permission_key'],
                'default_permission_key' => $row['default_permission_key'],
            ];
            $item['revision'] = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR));
            $items[] = $item;
        }
        return $items;
    }

    public function replacePermissionBinding(string $key, ?string $permission, ?string $action, string $revision, \app\common\contract\module\ModuleQualificationQuery $modules): array
    {
        return Db::transaction(function () use ($key, $permission, $action, $revision, $modules): array {
            $items = $this->permissionBindings(true);
            $before = array_column($items, null, 'menu_key')[$key] ?? null;
            if ($before === null) {
                throw AdminAccessException::notFound();
            }
            if (!hash_equals($before['revision'], $revision)) {
                throw AdminAccessException::revisionMismatch();
            }
            $native = MenuDefinition::where('key', $key)->where('scope', 'tenant')->lock(true)->find();
            if ($native === null) {
                throw AdminAccessException::notFound();
            }
            if (($before['type'] === 'A' && ($action === null || trim($action) === '' || $before['page_path'] === ''))
                || ($before['type'] === 'C' && $action !== null)) {
                throw AdminAccessException::invalid('MENU_BINDING_INVALID', 'An action needs a page and an action key.');
            }
            if ($before['type'] === 'A' && $before['action_key'] !== '' && $before['action_key'] !== $action) {
                throw AdminAccessException::invalid('MENU_BINDING_INVALID', 'An existing action identity cannot be changed.');
            }
            $definition = null;
            if ($permission !== null) {
                $definition = Db::name('permission')->where('key', $permission)->where('status', 'active')->lock(true)->find();
                $owner = $definition['module_key'] ?? null;
                if ($definition === null || $definition['key'] !== $permission || str_starts_with($permission, 'platform.')
                    || in_array($owner, ['platform', 'instance.platform'], true)
                    || in_array($permission, InstanceControlPlanePolicy::tenantAdminPermissions(), true)
                    || ($owner === 'core' && !in_array($permission, CorePermissionCatalog::TENANT, true))) {
                    throw AdminAccessException::invalid('MENU_BINDING_INVALID', 'An active tenant permission is required.');
                }
                if (!in_array($owner, ['core', 'peanut.admin', 'instance.tenant'], true)
                    && !in_array($owner, array_map(static fn($module): string => $module->moduleKey, $modules->installedModules()), true)) {
                    throw AdminAccessException::invalid('MENU_BINDING_INVALID', 'The permission module is not installed.');
                }
            }
            $effective = $permission ?? $before['default_permission_key'];
            if (!is_string($effective)) {
                throw AdminAccessException::conflict('MENU_DEFAULT_PERMISSION_UNKNOWN', 'The source default permission is unknown.');
            }
            if ($before['type'] === 'A' && $effective !== '') {
                foreach ($items as $item) {
                    if ($item['menu_key'] !== $key && $item['type'] === 'A' && $item['page_path'] === $before['page_path']
                        && $item['action_key'] === $action && $item['permission_key'] !== '' && $item['permission_key'] !== $effective) {
                        throw AdminAccessException::conflict('ACTION_PERMISSION_BINDING_CONFLICT', 'A page action can reference only one permission.');
                    }
                }
            }
            $changes = [
                'instance_permission_id' => $permission === null || $permission === $before['default_permission_key']
                    ? null
                    : (int) $definition['id'],
            ];
            if ($before['type'] === 'A') {
                $changes['route_path'] = $action;
            }
            $native->save($changes);
            return ['before' => $before, 'after' => array_column($this->permissionBindings(true), null, 'menu_key')[$key]];
        });
    }

    private function assertParent(string $key, ?string $parentKey): void
    {
        $seen = [$key => true];
        while ($parentKey !== null) {
            if (isset($seen[$parentKey])) {
                throw new \DomainException('ADMIN_MENU_PARENT_CYCLE');
            }
            $seen[$parentKey] = true;
            $parent = MenuDefinition::where('key', $parentKey)->where('scope', 'tenant')->lock(true)->find();
            if ($parent === null || in_array($parent->getAttr('type'), ['action', 'operation', 'link'], true)) {
                throw new \DomainException('ADMIN_MODULE_MENU_PARENT_INVALID');
            }
            $parentKey = $parent->getAttr('parent_key');
        }
    }

    private function normalizeType(string $type, string $navigationMode): string
    {
        return match ($type) {
            'M', 'group' => 'group',
            'A', 'action' => 'action',
            'link' => 'link',
            default => $navigationMode === 'route' ? 'page' : 'link',
        };
    }
}
