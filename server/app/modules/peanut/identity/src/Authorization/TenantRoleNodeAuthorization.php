<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Authorization;

use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Kernel\Module\ModuleAvailability;
use PeanutAdmin\Modules\Identity\Contract\Dto\TenantMemberSummary;
use PeanutAdmin\Modules\Identity\Menu\MenuAdministrationService;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PeanutAdmin\Modules\Identity\Platform\InstanceControlPlanePolicy;
use think\db\Query;
use think\facade\Db;

/** Live tenant node relation. Selected APIs and named operation guards share the same role facts. */
final readonly class TenantRoleNodeAuthorization
{
    private const OWNER_RECOVERY_ROUTES = [
        'GET' => ['/adminapi/v1/auth/role/lists', '/adminapi/v1/auth/role-permission/detail', '/adminapi/v1/auth/menu/lists', '/adminapi/v1/auth/menu/all',
            self::SUPER_ADMIN_RECOVERY_CANDIDATES],
        'PUT' => ['/adminapi/v1/auth/role-permission/replace'],
        'POST' => [self::SUPER_ADMIN_RECOVERY_PATH],
    ];
    private const OWNER_RECOVERY_MENU_KEYS = ['core.role.list', 'core.tenant-menu.list'];
    private const OWNER_RECOVERY_ACTION_KEYS = [
        'core.role.authorization.read', 'core.role.authorization.save',
        self::SUPER_ADMIN_RECOVERY_NODE,
    ];

    public const SUPER_ADMIN_RECOVERY_NODE = 'core.member.super-admin.recover';
    private const SUPER_ADMIN_RECOVERY_PATH = '/adminapi/v1/auth/admin/recover-super-admin';
    private const SUPER_ADMIN_RECOVERY_CANDIDATES = '/adminapi/v1/auth/admin/super-admin-recovery-candidates';

    public function __construct(
        private ApiPermissionCatalog $catalog,
        private ModuleAvailability $modules,
        private TenantEntitlementService $entitlements,
        private TenantRoleNodeGrantStore $store,
        private MenuAdministrationService $menus = new MenuAdministrationService(),
    ) {}

    public function source(TenantContext $actor, bool $lock = false): string
    {
        return $this->store->source($actor->tenantId, $lock);
    }

    /** For the direct source selected by the caller for this request. */
    public function allows(TenantContext $actor, array $endpoint): bool
    {
        $registered = $this->endpointQuery()->where('id', $endpoint['id'])->find();
        return $this->allowsRegistered($actor, $registered);
    }

    public function allowsEndpoint(TenantContext $actor, string $method, string $path): bool
    {
        return $this->allowsRegistered($actor, $this->endpointQuery()->where('method', $method)->where('path', $path)->find());
    }

    private function allowsRegistered(TenantContext $actor, ?array $registered): bool
    {
        if ($registered === null) {
            return false;
        }
        if (TenantBaseLicense::coversApi($registered)) {
            return $this->activeMembership($actor);
        }
        if (self::isSuperAdminRecoveryApi($registered)) {
            return $this->canRecoverAuthorization($actor);
        }
        return (self::isOwnerRecoveryEndpoint($registered) && $this->canRecoverAuthorization($actor))
            || isset($this->delegableApiIds($actor, [$registered])[$registered['id']]);
    }

    /** @return list<array{method:string,path:string}> */
    public function grantedApiAccess(TenantContext $actor): array
    {
        if (!$this->activeMembership($actor)) {
            return [];
        }
        $endpoints = $this->endpointQuery()
            ->where('audience', 'tenant')
            ->where('access_mode', 'tenant_permission')
            ->order('path,method')
            ->select()->toArray();
        if ($endpoints === []) {
            return [];
        }
        $delegable = $this->delegableApiIds($actor, $endpoints);
        $canRecover = $this->canRecoverAuthorization($actor);
        $access = [];
        foreach ($endpoints as $endpoint) {
            $id = $endpoint['id'];
            if (isset($delegable[$id])
                || TenantBaseLicense::coversApi($endpoint)
                || ($canRecover && (self::isSuperAdminRecoveryApi($endpoint) || self::isOwnerRecoveryEndpoint($endpoint)))) {
                $access[$endpoint['method'] . ' ' . $endpoint['path']] = [
                    'method' => (string) $endpoint['method'],
                    'path' => (string) $endpoint['path'],
                ];
            }
        }
        return array_values($access);
    }

    /** @param list<string>|null $keys @return list<string> */
    public function grantedOperations(TenantContext $actor, ?array $keys = null): array
    {
        return array_keys($this->operationGrants($actor, $keys));
    }

    /** UI affordances for the fixed owner recovery routes. */
    public function ownerRecoveryActionKeys(TenantContext $actor): array
    {
        return $this->canRecoverAuthorization($actor) ? self::OWNER_RECOVERY_ACTION_KEYS : [];
    }

    public static function isOwnerRecoveryMenu(string $key): bool
    {
        return in_array($key, self::OWNER_RECOVERY_MENU_KEYS, true);
    }

    /**
     * @param list<string>|null $keys
     * @return array<string,array{key:string,module_key:string,status:string}>
     */
    public function operationGrants(TenantContext|TenantMemberSummary|int $actor, ?array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $tenantId = is_int($actor) ? $actor : $actor->tenantId;
        $licenses = $this->entitlements->licenses($tenantId, fresh: true);
        $planIds = TenantEntitlementService::effectivePlanIds($licenses);
        $legacyCore = TenantEntitlementService::hasEffectiveUnconfiguredPlan($licenses);
        return $this->operationGrantsWithPlans($actor, $keys, $planIds, $legacyCore);
    }

    private function operationGrantsWithPlans(TenantContext|TenantMemberSummary|int $actor, ?array $keys, array $planIds, bool $legacyCore): array
    {
        $context = is_int($actor) ? null : $actor;
        if ($context !== null && !$this->activeMembership($context)) {
            return [];
        }
        $tenantId = is_int($actor) ? $actor : $actor->tenantId;
        $base = $context === null ? [] : $this->baseOperations($context, $keys);
        if ($planIds === []) {
            return $base;
        }
        if ($context !== null && $this->hasSystemRole($context, TenantSystemRoles::SUPER_ADMIN)) {
            $actor = $tenantId;
        }
        $memberNodes = [];
        $candidates = $this->capabilityNodeIds($keys);
        if (!is_int($actor)) {
            $owned = $this->ownedNodeIds($actor, includeDefaults: false, candidates: $candidates, planIds: $planIds);
            $member = $this->publicMemberNodes($actor, $candidates, $planIds);
            $memberNodes = array_column($member['nodes'], 'id');
            $direct = $this->grantingMemberships($actor)
                ->join('tenant_role_operation selection', 'selection.tenant_id = role.tenant_id AND selection.role_id = role.id')
                ->join('tenant_direct_operation operation', 'operation.capability_key = selection.capability_key')
                ->field('operation.capability_key,operation.module_key,operation.is_core')->distinct(true);
        } else {
            // For Platform administration evaluate the target tenant's ceiling.
            // The authenticated Platform operator has no tenant membership.
            $owned = $this->commercialNodeIds($actor, $candidates, $planIds);
            $direct = Db::name('tenant_direct_operation')->alias('operation')
                ->field('operation.capability_key,operation.module_key,operation.is_core');
        }
        if ($keys !== null) {
            $direct->whereIn('operation.capability_key', $keys);
        }
        $rows = $direct->select()->toArray();
        $planKeys = [];
        if ($rows !== []) {
            $edges = Db::name('plan_node_capability')->alias('edge')->whereIn('edge.plan_id', $planIds)
                ->join('tenant_direct_operation op', 'op.capability_key = edge.capability_key');
            $planKeys = array_fill_keys($edges
                ->whereIn('op.capability_key', array_column($rows, 'capability_key'))->column('op.capability_key'), true);
        }
        $allNodes = array_values(array_unique([...$owned, ...$memberNodes]));
        if ($allNodes !== []) {
            $nodes = $this->entitlements->selectedPlanMenus($planIds)->join('tenant_node_capability cap', 'cap.menu_id = menu.id');
            $query = $nodes->whereIn('cap.menu_id', $allNodes)
                ->field('cap.menu_id,cap.capability_key,cap.module_key,cap.is_core')->distinct(true)->order('cap.capability_key,cap.module_key');
            if ($keys !== null) {
                $query->whereIn('cap.capability_key', $keys);
            }
            foreach ($query->select()->toArray() as $row) {
                if (in_array((int) $row['menu_id'], $owned, true)
                    || !TenantPublicRoleAuthorization::isAdministrativeCapability($row['capability_key'])) {
                    $rows[] = $row + ['from_entitled_node' => true];
                }
            }
        }
        $moduleAvailability = [];
        $grants = [];
        foreach ($rows as $row) {
            $key = $row['capability_key'];
            $owner = $row['module_key'];
            if (($keys !== null && !in_array($key, $keys, true))
                || $key === self::SUPER_ADMIN_RECOVERY_NODE
                || str_starts_with($key, 'platform.') || InstanceControlPlanePolicy::isTenantAdminRoute($key)) {
                continue;
            }
            $isCore = $legacyCore && $owner === 'core' && (int) $row['is_core'] === 1 && in_array($key, CorePermissionCatalog::TENANT, true);
            if (!$isCore && !isset($row['from_entitled_node']) && !isset($planKeys[$key])) {
                continue;
            }
            $moduleAvailability[$owner] ??= $this->ownerAvailable($owner);
            if ($moduleAvailability[$owner]) {
                $grants[$key] = ['key' => $key, 'module_key' => $owner, 'status' => 'active'];
            }
        }
        return $base + $grants;
    }

    /** @param list<string>|null $keys */
    private function baseOperations(TenantContext|TenantMemberSummary $context, ?array $keys): array
    {
        $grants = [];
        $base = [TenantBaseLicense::WORKBENCH_CAPABILITY => true,
            self::SUPER_ADMIN_RECOVERY_NODE => $this->canRecoverAuthorization(...)];
        foreach ($base as $key => $allowed) {
            if (($keys === null || in_array($key, $keys, true)) && ($allowed === true || $allowed($context))) {
                $grants[$key] = ['key' => $key, 'module_key' => 'core', 'status' => 'active'];
            }
        }
        return $grants;
    }

    /**
     * A protected API uses either an owned binding or an independent grant,
     * the commercial ceiling, and all independently declared prerequisites.
     * @param list<array<string,mixed>> $endpoints Native system_api rows.
     * @return array<string,true>
     */
    public function delegableApiIds(TenantContext|int $actor, array $endpoints, bool $standaloneOnly = false): array
    {
        if ($endpoints === []) {
            return [];
        }
        $context = $actor instanceof TenantContext ? $actor : null;
        $tenantId = $actor instanceof TenantContext ? $actor->tenantId : $actor;
        $licenses = $this->entitlements->licenses($tenantId, fresh: true);
        $planIds = TenantEntitlementService::effectivePlanIds($licenses);
        $legacyCore = TenantEntitlementService::hasEffectiveUnconfiguredPlan($licenses);
        if ($planIds === []) {
            return [];
        }
        if ($context !== null && $this->hasSystemRole($context, TenantSystemRoles::SUPER_ADMIN)) {
            $actor = $tenantId;
        }
        $apiIds = array_column($endpoints, 'id');
        $bound = [];
        $publicBound = [];
        $moduleAvailability = [];
        $standalone = $actor instanceof TenantContext
            ? $this->grantingMemberships($actor)
                ->join('tenant_role_api selection', 'selection.tenant_id = role.tenant_id AND selection.role_id = role.id')
                ->join('tenant_standalone_api standalone', 'standalone.api_id = selection.api_id')
            : Db::name('tenant_standalone_api')->alias('standalone');
        $standalone->join('system_api endpoint', 'endpoint.id = standalone.api_id')->join('plan plan', 'TRUE')
            ->whereIn('endpoint.id', $apiIds)->whereIn('plan.id', $planIds)
            ->where(static function (Query $grant) use ($legacyCore): void {
                $grant->whereExists(static fn(Query $edge) => $edge->name('plan_api_entitlement')->alias('selected_api')
                    ->field('selected_api.api_id')->whereColumn('selected_api.api_id', 'endpoint.id')->whereColumn('selected_api.plan_id', 'plan.id'));
                if ($legacyCore) {
                    $grant->whereOr(static fn(Query $fixed) => $fixed->where('plan.menu_selection_configured', 0)
                        ->whereIn('endpoint.id', static fn(Query $apis) => $apis->name('tenant_core_api')->field('api_id')));
                }
            });
        $rows = $standalone->field('standalone.api_id,standalone.required_module_key')->distinct(true)->select()->toArray();
        foreach ($rows as $row) {
            $owner = $row['required_module_key'];
            if ($owner !== null && !($moduleAvailability[$owner] ??= $this->ownerAvailable($owner))) {
                continue;
            }
            $bound[$row['api_id']] = true;
        }
        if (!$standaloneOnly) {
            $boundByNode = $this->bindings($tenantId, null, $apiIds, $planIds);
            $candidates = array_keys($boundByNode);
            if ($candidates !== []) {
                $owned = $actor instanceof TenantContext
                    ? $this->ownedNodeIds($actor, includeDefaults: false, candidates: $candidates, planIds: $planIds)
                    : $this->commercialNodeIds($actor, $candidates, $planIds);
                foreach ($owned as $menuId) {
                    $bound += array_fill_keys($boundByNode[$menuId], true);
                }
                if ($actor instanceof TenantContext) {
                    $member = $this->publicMemberNodes($actor, $candidates, $planIds);
                    $memberNodeIds = array_column($member['nodes'], 'id');
                    if ($member['configured']) {
                        foreach ($memberNodeIds as $menuId) {
                            $publicBound += array_fill_keys($boundByNode[$menuId], true);
                        }
                    } elseif ($memberNodeIds !== []) {
                        foreach (Db::name('tenant_default_member_api')->whereIn('menu_id', $memberNodeIds)->whereIn('api_id', $apiIds)
                            ->field('menu_id,api_id')->select()->toArray() as $row) {
                            if (in_array($row['api_id'], $boundByNode[$row['menu_id']], true)) {
                                $publicBound[$row['api_id']] = true;
                            }
                        }
                    }
                }
            }
        }
        $requirements = [];
        $declared = [];
        foreach ($endpoints as $endpoint) {
            $id = $endpoint['id'];
            if ((!isset($bound[$id]) && !isset($publicBound[$id]))
                || (self::isOwnerRecoveryEndpoint($endpoint) && !isset($bound[$id]))
                || self::isSuperAdminRecoveryApi($endpoint)
                || $endpoint['audience'] !== 'tenant' || $endpoint['access_mode'] !== 'tenant_permission'
                || $endpoint['status'] !== 'active') {
                continue;
            }
            $primary = json_decode($endpoint['default_permission_keys'], true, 32, JSON_THROW_ON_ERROR);
            $prerequisites = json_decode($endpoint['prerequisite_permission_keys'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($primary) || !array_is_list($primary) || !is_array($prerequisites) || !array_is_list($prerequisites)
                || array_filter([...$primary, ...$prerequisites], static fn($key): bool => !is_string($key) || $key === '') !== []
                || array_intersect([...$primary, ...$prerequisites], InstanceControlPlanePolicy::tenantAdminPermissions()) !== []
                || (!isset($bound[$id]) && array_filter([...$primary, ...$prerequisites],
                    TenantPublicRoleAuthorization::isAdministrativeCapability(...)) !== [])) {
                continue;
            }
            $owner = $endpoint['module_key'];
            $moduleAvailability[$owner] ??= $this->ownerAvailable($owner);
            if ($moduleAvailability[$owner]) {
                $requirements[$id] = $prerequisites;
                $declared += array_fill_keys($prerequisites, true);
            }
        }
        $grants = $declared === [] ? [] : $this->operationGrantsWithPlans($context ?? $actor, array_keys($declared), $planIds, $legacyCore);
        $result = [];
        foreach ($requirements as $id => $required) {
            if (array_diff_key(array_fill_keys($required, true), $grants) === []) {
                $result[$id] = true;
            }
        }
        return $result;
    }

    /** @param list<string>|null $apiIds @return array<string,array{id:string,method:string,path:string,module_key:string,assignable:bool}> */
    public function standaloneApiOptions(TenantContext|int $actor, ?array $apiIds = null): array
    {
        if ($apiIds === []) {
            return [];
        }
        $query = $this->endpointQuery()->whereIn('id',
            static fn(Query $standalone) => $standalone->name('tenant_standalone_api')->field('api_id'))
            ->order('path,method');
        if ($apiIds !== null) {
            $query->whereIn('id', $apiIds);
        }
        $endpoints = $query->select()->toArray();
        $granted = $this->delegableApiIds($actor, $endpoints, standaloneOnly: true);
        $result = [];
        foreach ($endpoints as $endpoint) {
            $id = $endpoint['id'];
            if (!isset($granted[$id])) {
                continue;
            }
            $result[$id] = [
                'id' => $id, 'method' => $endpoint['method'], 'path' => $endpoint['path'], 'module_key' => $endpoint['module_key'],
                'assignable' => true,
            ];
        }
        return $result;
    }

    /**
     * @param null|list<string> $keys
     * @return array<string,array{id:int,key:string,parent_key:?string,type:string,label:string,api_ids:list<string>,assignable:bool}>
     */
    public function assignableNodes(TenantContext|int $actor, ?array $keys = null, bool $lock = false): array
    {
        if ($keys === []) {
            return [];
        }
        $query = $this->nodeQuery()->field('id,key,parent_key,type,name,module_key,route_path')
            ->order('id')->lock($lock);
        if ($keys !== null) {
            $query->whereIn('key', $keys);
        }
        $rows = $query->select()->toArray();
        $nodes = $this->allowedNodeRows($actor, $rows);
        if ($nodes === []) {
            return [];
        }
        $ids = array_column($nodes, 'id');
        $bindings = $this->bindings($actor instanceof TenantContext ? $actor->tenantId : $actor, $ids);
        $apiIds = [];
        foreach ($bindings as $group) {
            $apiIds += array_fill_keys($group, true);
        }
        $apis = $apiIds === [] ? [] : $this->delegableApiIds($actor,
            $this->endpointQuery()->whereIn('id', array_keys($apiIds))->select()->toArray());
        $capsByNode = [];
        $caps = [];
        foreach (Db::name('tenant_node_capability')->whereIn('menu_id', $ids)->select()->toArray() as $row) {
            $capsByNode[$row['menu_id']][$row['capability_key']] = true;
            $caps[$row['capability_key']] = true;
        }
        $granted = $caps === [] ? [] : $this->operationGrants($actor, array_keys($caps));
        $owned = array_fill_keys($actor instanceof TenantContext ? $this->ownedNodeIds($actor) : $ids, true);
        $result = [];
        foreach ($nodes as $row) {
            $key = $row['key'];
            $id = (int) $row['id'];
            $nodeApis = $bindings[$id] ?? [];
            $result[$key] = [
                'id' => $id, 'key' => $key, 'parent_key' => $row['parent_key'], 'type' => $row['type'],
                'label' => $row['name'], 'api_ids' => $nodeApis,
                'assignable' => isset($owned[$id])
                    && array_diff_key(array_fill_keys($nodeApis, true), $apis) === []
                    && array_diff_key($capsByNode[$id] ?? [], $granted) === [],
            ];
        }
        return $result;
    }

    /** @param list<string>|null $keys */
    public function roleAssignableNodes(TenantContext|int $actor, ?array $keys = null, bool $lock = false): array
    {
        $options = array_filter($this->assignableNodes($actor, $keys, $lock),
            static fn(array $node): bool => $node['assignable']);
        $navigation = ['group', 'page', 'link'];
        if (array_intersect($navigation, array_column($options, 'type')) === []) {
            return $options;
        }

        $rows = $this->nodeQuery()->whereIn('type', $navigation)
            ->field('id,key,parent_key,type,module_key,route_path,source,client_keys_json,is_show')->select()->toArray();
        $tenantId = $actor instanceof TenantContext ? $actor->tenantId : $actor;
        $presentation = $this->menus->tenantPresentation($tenantId);
        $owners = [];
        $visibleCatalog = [];
        foreach ($rows as $row) {
            if ((int) ($presentation[$row['id']]['is_show'] ?? $row['is_show']) !== 1
                || ($row['type'] !== 'group' && trim((string) $row['route_path']) === '')
                || in_array($row['route_path'], InstanceControlPlanePolicy::tenantAdminPaths(), true)) {
                continue;
            }
            $owner = $row['module_key'];
            $clientKeys = json_decode((string) $row['client_keys_json'], true);
            $client = $row['source'] === 'custom' && $owner === 'application'
                ? config('deployment.mode') === 'standalone'
                : !in_array($owner, ['application', 'peanut.admin', 'instance.tenant'], true)
                    && is_array($clientKeys) && in_array('admin-web', $clientKeys, true);
            if ($client && ($owners[$owner] ??= $this->ownerAvailable($owner))) {
                $visibleCatalog[$row['key']] = $row;
            }
        }

        $selectedKeys = $actor instanceof TenantContext
            ? $this->selectedNodeKeys($actor)
            : array_column($this->allowedNodeRows($actor, $rows), 'key');
        $visible = [];
        foreach ($selectedKeys as $key) {
            if (!isset($visibleCatalog[$key]) || $visibleCatalog[$key]['type'] === 'group') {
                continue;
            }
            $chain = [];
            while ($key !== null && isset($visibleCatalog[$key]) && !isset($chain[$key])) {
                $chain[$key] = true;
                $key = $visibleCatalog[$key]['parent_key'];
            }
            if ($key === null) {
                $visible += $chain;
            }
        }
        $options = array_filter($options, static fn(array $node): bool =>
            !in_array($node['type'], $navigation, true) || isset($visible[$node['key']]));
        foreach ($options as &$node) {
            $node['label'] = $presentation[$node['id']]['name'] ?? $node['label'];
        }
        unset($node);
        return $options;
    }

    public function assertDefaultRecoveryApisRetained(array $removedApiIds): void
    {
        if ($removedApiIds !== [] && $this->recoveryApiIds($removedApiIds) !== []) {
            throw AdminAccessException::conflict('TENANT_AUTHORIZATION_RECOVERY_REQUIRED', '租户默认绑定必须保留已关联的授权管理接口。');
        }
    }

    private function recoveryApiIds(array $ids): array
    {
        return $this->endpointQuery()->whereIn('id', $ids)->where('module_key', 'peanut.admin')
            ->where(static function (Query $query): void {
                foreach (self::OWNER_RECOVERY_ROUTES as $method => $paths) {
                    $query->whereOr(static fn(Query $route) => $route->where('method', $method)->whereIn('path', $paths));
                }
            })->column('id');
    }

    /** Lock every attached plan before the tenant and recheck the license assignments under lock. */
    public function lockTenantAuthorizationSources(int $tenantId): void
    {
        $plans = static fn(bool $lock): array => array_values(array_unique(array_map('intval',
            Db::name('tenant_license')->where('tenant_id', $tenantId)->order('plan_id,id')->lock($lock)->column('plan_id'))));
        $candidate = $plans(false);
        if ($candidate !== []) {
            $locked = Db::name('plan')->whereIn('id', $candidate)->order('id')->lock(true)->column('id');
            if (array_map('intval', $locked) !== $candidate) {
                throw AdminAccessException::revisionMismatch();
            }
        }
        if (Db::name('tenant')->where('id', $tenantId)->where('status', 'active')->lock(true)->value('id') === null) {
            throw AdminAccessException::notFound();
        }
        if ($plans(true) !== $candidate) {
            throw AdminAccessException::revisionMismatch();
        }
    }

    public function canRecoverAuthorization(TenantContext|TenantMemberSummary $actor): bool
    {
        return $this->hasSystemRole($actor, TenantSystemRoles::OWNER);
    }

    public static function isSuperAdminRecoveryApi(array $endpoint): bool
    {
        return TenantBaseLicense::isAdminApi($endpoint, 'POST', self::SUPER_ADMIN_RECOVERY_PATH)
            || TenantBaseLicense::isAdminApi($endpoint, 'GET', self::SUPER_ADMIN_RECOVERY_CANDIDATES);
    }

    public static function isOwnerRecoveryEndpoint(array $endpoint): bool
    {
        return ($endpoint['module_key'] ?? null) === 'peanut.admin'
            && ($endpoint['audience'] ?? null) === 'tenant'
            && ($endpoint['access_mode'] ?? null) === 'tenant_permission'
            && ($endpoint['status'] ?? null) === 'active'
            && in_array($endpoint['path'] ?? null, self::OWNER_RECOVERY_ROUTES[$endpoint['method'] ?? ''] ?? [], true);
    }

    /** @return list<string> */
    public function selectedNodeKeys(TenantContext $actor): array
    {
        if (!$this->activeMembership($actor)) {
            return [];
        }
        $selected = [...array_column($this->ownedNodes($actor), 'key'), TenantBaseLicense::WORKBENCH_NODE];
        if ($this->canRecoverAuthorization($actor)) {
            $selected = [...$selected, ...self::OWNER_RECOVERY_MENU_KEYS];
        }
        return array_values(array_unique($selected));
    }

    /** @return list<int> */
    private function ownedNodeIds(
        TenantContext|TenantMemberSummary $actor,
        bool $includeDefaults = true,
        ?array $candidates = null,
        ?array $planIds = null,
    ): array {
        return array_map('intval', array_column($this->ownedNodes($actor, $includeDefaults, $candidates, $planIds), 'id'));
    }

    private function ownedNodes(
        TenantContext|TenantMemberSummary $actor,
        bool $includeDefaults = true,
        ?array $candidates = null,
        ?array $planIds = null,
    ): array {
        if ($candidates === []) {
            return [];
        }
        $planIds ??= TenantEntitlementService::effectivePlanIds($this->entitlements->licenses($actor->tenantId, fresh: true));
        if ($planIds === []) {
            return [];
        }
        if ($this->hasSystemRole($actor, TenantSystemRoles::SUPER_ADMIN)) {
            return $this->commercialNodes($actor->tenantId, $candidates, $planIds);
        }
        $query = $this->grantingMemberships($actor)
            ->join('tenant_role_node selection', 'selection.tenant_id = role.tenant_id AND selection.role_id = role.id')
            ->join('system_menu menu', "menu.id = selection.menu_id AND menu.scope = 'tenant' AND menu.status = 'active' AND menu.is_disable = 0")
            ->field('menu.id,menu.key,menu.type,menu.module_key,menu.route_path')->distinct(true);
        if ($candidates !== null) {
            $query->whereIn('menu.id', $candidates);
        }
        $owned = array_column($this->allowedNodeRows($actor->tenantId, $query->select()->toArray(), $planIds), null, 'id');
        $member = $includeDefaults ? $this->publicMemberNodes($actor, $candidates, $planIds)['nodes'] : [];
        return array_values($owned + array_column($member, null, 'id'));
    }

    /** @return array{configured:bool,nodes:array} */
    private function publicMemberNodes(TenantContext|TenantMemberSummary $actor, ?array $candidates, array $planIds): array
    {
        if ($candidates === [] || !$this->hasSystemRole($actor, TenantSystemRoles::MEMBER)) {
            return ['configured' => false, 'nodes' => []];
        }
        $configured = TenantPublicRoleAuthorization::memberMenuIds();
        if ($configured === []) {
            return ['configured' => true, 'nodes' => []];
        }
        $query = TenantPublicRoleAuthorization::catalog()->field('id,key,type,module_key,route_path');
        if ($configured === null) {
            $query->where('default_member', 1);
        } else {
            $query->whereIn('id', $configured);
        }
        if ($candidates !== null) {
            $query->whereIn('id', $candidates);
        }
        return [
            'configured' => $configured !== null,
            'nodes' => $this->allowedNodeRows($actor->tenantId, $query->select()->toArray(), $planIds),
        ];
    }

    private function commercialNodeIds(int $tenantId, ?array $candidates, array $planIds): array
    {
        return array_map('intval', array_column($this->commercialNodes($tenantId, $candidates, $planIds), 'id'));
    }

    private function commercialNodes(TenantContext|int $actor, ?array $candidates, array $planIds): array
    {
        if ($candidates === [] || $planIds === []) {
            return [];
        }
        $query = $this->nodeQuery()->field('id,key,type,module_key,route_path');
        if ($candidates !== null) {
            $query->whereIn('id', $candidates);
        }
        return $this->allowedNodeRows($actor, $query->select()->toArray(), $planIds);
    }

    private function capabilityNodeIds(?array $keys): ?array
    {
        return $keys === null ? null : Db::name('tenant_node_capability')->whereIn('capability_key', $keys)
            ->distinct(true)->column('menu_id');
    }

    private function hasSystemRole(TenantContext|TenantMemberSummary $actor, string $key): bool
    {
        return $this->roleMemberships($actor)->where('role.key', $key)->where('role.is_builtin', 1)->value('role.key') === $key;
    }

    private function activeMembership(TenantContext|TenantMemberSummary $actor): bool
    {
        return Db::name('tenant_member')->alias('member')
            ->join('tenant tenant', "tenant.id = member.tenant_id AND tenant.status = 'active'")
            ->where('member.tenant_id', $actor->tenantId)->where('member.id', $actor->memberId)
            ->where('member.account_id', $actor->accountId)->where('member.status', 'active')
            ->value('member.id') !== null;
    }

    private function grantingMemberships(TenantContext|TenantMemberSummary $actor): Query
    {
        return $this->roleMemberships($actor)
            ->where(static fn(Query $roles) => $roles->where('role.is_builtin', 0)->whereOr('role.key', '<>', TenantSystemRoles::MEMBER));
    }

    private function roleMemberships(TenantContext|TenantMemberSummary $actor): Query
    {
        return Db::name('tenant_member')->alias('member')
            ->join('tenant tenant', "tenant.id = member.tenant_id AND tenant.status = 'active'")
            ->join('member_role membership', 'membership.tenant_id = member.tenant_id AND membership.tenant_member_id = member.id')
            ->join('role role', "role.tenant_id = membership.tenant_id AND role.id = membership.role_id AND role.status = 'active'")
            ->where('member.tenant_id', $actor->tenantId)->where('member.id', $actor->memberId)
            ->where('member.account_id', $actor->accountId)->where('member.status', 'active');
    }

    private function allowedNodeRows(TenantContext|int $actor, array $rows, ?array $planIds = null): array
    {
        if ($rows === []) {
            return [];
        }
        $tenantId = $actor instanceof TenantContext ? $actor->tenantId : $actor;
        $planIds ??= TenantEntitlementService::effectivePlanIds($this->entitlements->licenses($tenantId, fresh: true));
        if ($planIds === []) {
            return [];
        }
        $planNodes = array_fill_keys($this->entitlements->selectedPlanMenus($planIds)
            ->whereIn('edge.menu_id', array_column($rows, 'id'))->column('edge.menu_id'), true);
        $owners = [];
        return array_values(array_filter($rows, function (array $menu) use ($planNodes, &$owners): bool {
            if (!isset($planNodes[$menu['id']])
                || ($menu['key'] ?? null) === self::SUPER_ADMIN_RECOVERY_NODE
                || !in_array($menu['type'], ['group', 'page', 'action', 'operation', 'link'], true)
                || in_array($menu['route_path'], InstanceControlPlanePolicy::tenantAdminPaths(), true)) {
                return false;
            }
            $owner = $menu['module_key'];
            return $owners[$owner] ??= $this->ownerAvailable($owner);
        }));
    }

    private function ownerAvailable(string $owner): bool
    {
        if (in_array($owner, ['core', 'application', 'peanut.admin', 'instance.tenant'], true)) {
            return true;
        }
        return $this->catalog->moduleAvailable(['module_key' => $owner], $this->modules);
    }

    private function nodeQuery(): Query
    {
        return Db::name('system_menu')->where('scope', 'tenant')->where('status', 'active')->where('is_disable', 0);
    }

    private function endpointQuery(): Query
    {
        return Db::name('system_api')->where('audience', 'tenant')->where('access_mode', 'tenant_permission')->where('status', 'active');
    }

    /** @param null|list<int> $nodeIds @param null|list<string> $apiIds @return array<int,list<string>> */
    private function bindings(int $tenantId, ?array $nodeIds, ?array $apiIds = null, ?array $planIds = null): array
    {
        if ($nodeIds === [] || $apiIds === []) {
            return [];
        }
        $query = Db::name('menu_api_binding')->alias('binding')
            ->whereIn('binding.tenant_id', [0, $tenantId])
            ->where(static function ($query) use ($tenantId): void {
                $query->where('binding.tenant_id', $tenantId)->whereOr(static function ($query) use ($tenantId): void {
                    $query->where('binding.tenant_id', 0)->whereNotExists(static function ($override) use ($tenantId): void {
                        $override->name('menu_api_binding_state')->alias('tenant_override')->field('tenant_override.menu_id')
                            ->where('tenant_override.tenant_id', $tenantId)->whereColumn('tenant_override.menu_id', 'binding.menu_id');
                    });
                });
            })
            ->field('binding.menu_id,binding.api_id')->order('binding.menu_id,binding.api_id');
        if ($planIds !== null) {
            $query->join('plan_menu edge', 'edge.menu_id = binding.menu_id')->whereIn('edge.plan_id', $planIds)->distinct(true);
        }
        if ($nodeIds !== null) {
            $query->whereIn('binding.menu_id', $nodeIds);
        }
        if ($apiIds !== null) {
            $query->whereIn('binding.api_id', $apiIds);
        }
        $result = [];
        foreach ($query->select()->toArray() as $row) {
            $result[(int) $row['menu_id']][] = $row['api_id'];
        }
        return $result;
    }
}
