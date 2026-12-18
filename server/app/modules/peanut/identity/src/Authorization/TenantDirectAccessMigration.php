<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Authorization;

use PeanutAdmin\Modules\Identity\Menu\MenuBindingRows;
use PeanutAdmin\Modules\Identity\Authorization\Persistence\TenantAuthorizationRows;
use app\common\execution\InstanceExecutionContext;
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Kernel\Module\ModuleAvailability;
use PeanutAdmin\Modules\Identity\Audit\AuditService;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PeanutAdmin\Modules\Identity\Platform\InstanceControlPlanePolicy;
use think\db\Raw;
use think\facade\Db;

/** Bounded conversion of one tenant or one shared plan with an untouched legacy source. */
final readonly class TenantDirectAccessMigration
{
    public function __construct(
        private CompiledModuleRegistry $registry,
        private TenantEntitlementService $entitlements,
        private TenantRoleNodeGrantStore $store,
        private AuditService $audit,
        private ApiPermissionCatalog $apiCatalog,
        private ModuleAvailability $modules,
    ) {}

    /**
     * The same plan is recalculated inside the apply/rollback transaction using current reads.
     * @param array{standalone_api_ids?:list<string>, retired_api_ids?:list<string>} $decisions
     */
    public function run(
        InstanceExecutionContext $context,
        string $action,
        ?int $tenantId,
        ?int $planId,
        array $decisions,
        string $reason,
    ): array {
        if ($context->operation() !== 'console.identity:tenant-access-source' || !app()->runningInConsole()
            || ($tenantId === null) === ($planId === null)
            || !in_array($action, ['preview', 'apply', 'rollback'], true)
            || ($action !== 'preview' && (trim($reason) === '' || mb_strlen($reason) > 500))
            || ($action === 'rollback' && $tenantId === null)) {
            throw new \DomainException('TENANT_DIRECT_MIGRATION_INVALID');
        }
        $write = $action !== 'preview';
        $targetPlan = $tenantId === null ? $planId : $this->planForTenant($tenantId);

        return Db::transaction(function () use ($context, $action, $tenantId, $targetPlan, $decisions, $reason, $write): array {
            $plan = $targetPlan === null ? null : Db::name('plan')->where('id', $targetPlan)->lock($write)->find();
            if ($targetPlan !== null && $plan === null) {
                throw new \DomainException('TENANT_DIRECT_PLAN_NOT_FOUND');
            }
            $tenant = $tenantId === null ? null : Db::name('tenant')->where('id', $tenantId)->lock($write)->find();
            if ($tenantId !== null && $tenant === null) {
                throw new \DomainException('TENANT_DIRECT_TENANT_NOT_FOUND');
            }
            if (($tenant !== null && !array_key_exists('role_authorization_source', $tenant))
                || ($plan !== null && (!array_key_exists('direct_entitlements_ready', $plan)
                    || !array_key_exists('menu_selection_configured', $plan)))) {
                throw new \DomainException('TENANT_DIRECT_SCHEMA_NOT_READY');
            }
            if ($tenantId !== null && $this->planForTenant($tenantId, $write) !== $targetPlan) {
                throw new \DomainException('TENANT_DIRECT_LICENSE_CHANGED');
            }

            $facts = $this->catalog($tenantId, $write);
            $standalone = $this->ids($decisions['standalone_api_ids'] ?? []);
            $retired = $this->ids($decisions['retired_api_ids'] ?? []);
            if (array_diff([...$standalone, ...$retired], array_keys(array_filter($facts['primary']))) !== []
                || array_intersect($standalone, $retired) !== []) {
                throw new \DomainException('TENANT_DIRECT_DECISIONS_UNKNOWN_API');
            }
            $standaloneModules = $this->standaloneModules($facts, $standalone);
            $alreadyRegistered = Db::name('tenant_standalone_api')->field('api_id,required_module_key')
                ->order('api_id')->lock($write)->select()->toArray();
            $existing = array_column($alreadyRegistered, 'required_module_key', 'api_id');
            $conflicts = [];
            foreach ($standaloneModules as $id => $module) {
                if (array_key_exists($id, $existing) && $existing[$id] !== $module) {
                    $conflicts[] = $id;
                }
            }
            $facts['standalone_modules'] = $standaloneModules;

            $fixed = array_filter($facts['operations'], static fn(array $operation): bool => $operation['is_core'] === 1);
            $planResult = $plan === null ? null : $this->planResult($plan, $facts, $fixed, $standalone, $retired, $write);
            $roles = $tenant === null ? [] : $this->roleResults(
                $tenant, $facts, $fixed, $standalone, $retired, $planResult, $write,
            );
            $blocked = array_filter($facts['primary'], static fn(array $keys): bool => count($keys) !== 1);
            $ambiguousApis = array_keys(array_filter($blocked,
                static fn(array $keys): bool => count($keys) > 1));
            $available = $ambiguousApis === [] && $conflicts === []
                && ($planResult['differences'] ?? []) === [] && ($planResult['stored_unresolved_keys'] ?? []) === []
                && ($planResult['effective_api_ceiling_delta']['equivalent'] ?? true);
            foreach ($roles as $role) {
                $available = $available && $role['missing_api_ids'] === [] && $role['missing_menu_keys'] === []
                    && $role['stored_unresolved_permission_ids'] === [];
            }
            $comparison = $tenant === null ? null : $this->compareEffective($tenant, $facts, $roles, $planResult, $fixed, $retired, $write);

            $report = [
                'tenant_id' => $tenantId, 'source' => $tenant['role_authorization_source'] ?? null,
                'plan' => $planResult, 'roles' => $roles, 'equivalent_potential' => $available,
                'effective_comparison' => $comparison,
                'can_activate' => $available && ($comparison['equivalent'] ?? true),
                'unbound_denied_api_ids' => array_keys(array_filter($blocked, static fn(array $keys): bool => $keys === [])),
                'ambiguous_api_ids' => $ambiguousApis, 'standalone_required_modules' => array_filter($standaloneModules),
                'standalone_module_conflicts' => $conflicts,
                'reviewed_retired_api_ids' => $retired, 'reviewed_standalone_api_ids' => $standalone,
            ];
            if (!$write) {
                return $report;
            }
            if (!$report['can_activate']) {
                throw new \DomainException('TENANT_DIRECT_MIGRATION_NOT_EQUIVALENT');
            }
            if ($action === 'rollback') {
                $this->rollback($context, $tenant, $roles, $planResult, $reason);
                return $report + ['written_source' => 'legacy'];
            }
            if (($tenant['role_authorization_source'] ?? 'legacy') !== 'legacy') {
                throw new \DomainException('TENANT_DIRECT_SOURCE_CONFLICT');
            }

            $this->insert('tenant_standalone_api', array_map(
                static fn(string $id): array => ['api_id' => $id, 'required_module_key' => $standaloneModules[$id]],
                array_values(array_diff($standalone, array_keys($existing))),
            ));
            $this->insertMissing('tenant_direct_operation', 'capability_key', array_values($facts['operations']));
            foreach ($facts['menu_operations'] as $menuId => $operations) {
                $existing = Db::name('tenant_node_capability')->where('menu_id', $menuId)->lock(true)->column('capability_key');
                foreach (array_diff(array_keys($operations), $existing) as $key) {
                    Db::name('tenant_node_capability')->insert($operations[$key] + ['menu_id' => $menuId]);
                }
            }
            if ($planResult !== null) {
                $this->preparePlan($context, $planResult, $reason);
            }
            if ($tenant !== null) {
                $this->activate($context, $tenant, $roles, $reason);
            }
            return $report + ['written_source' => $tenant === null ? null : 'direct'];
        });
    }

    private function planForTenant(int $tenantId, bool $lock = false): ?int
    {
        $ids = array_values(array_unique(TenantAuthorizationRows::licenses($tenantId)
            ->order('plan_id,id')->lock($lock)->column('plan_id')));
        if (count($ids) > 1) {
            throw new \DomainException('TENANT_DIRECT_MULTI_PLAN_MIGRATION_UNSUPPORTED');
        }
        return $ids === [] ? null : (int) $ids[0];
    }

    private function catalog(?int $tenantId, bool $lock): array
    {
        $permission = Db::name('permission')->where('status', 'active')->whereNotLike('key', 'platform.%')
            ->where('module_key', '<>', 'platform')->whereNotIn('key', InstanceControlPlanePolicy::tenantAdminPermissions())
            ->field('id,key,module_key')->order('id')->lock($lock)->select()->toArray();
        $operations = [];
        $permissionById = array_column($permission, null, 'id');
        foreach ($permission as $row) {
            $operations[$row['key']] = [
                'capability_key' => $row['key'], 'module_key' => $row['module_key'],
                'is_core' => (int) ($row['module_key'] === 'core' && in_array($row['key'], CorePermissionCatalog::TENANT, true)),
            ];
        }

        $apis = array_column(Db::name('system_api')->where('audience', 'tenant')->where('access_mode', 'tenant_permission')
            ->where('status', 'active')->order('id')->lock($lock)->select()->toArray(), null, 'id');
        $primary = array_fill_keys(array_keys($apis), []);
        if ($apis !== []) {
            $links = Db::name('permission_api')->whereIn('api_id', array_keys($apis))->order('api_id,permission_id')
                ->lock($lock)->select()->toArray();
            foreach ($links as $link) {
                $main = $permissionById[$link['permission_id']]['key'] ?? null;
                if ($main !== null) {
                    $primary[$link['api_id']][] = $main;
                }
            }
        }
        $menus = [];
        $rows = Db::name('system_menu')->where('scope', 'tenant')->where('status', 'active')->where('is_disable', 0)
            ->where(function ($query): void {
                $query->whereNull('route_path')->whereNotIn('route_path', InstanceControlPlanePolicy::tenantAdminPaths(), 'OR');
            })->order('id')->lock($lock)->select()->toArray();
        foreach ($rows as $row) {
            $permissionId = $row['instance_permission_id'] ?? $row['required_permission_id'];
            $row['permission_key'] = $permissionById[$permissionId]['key'] ?? null;
            $row['legacy_unresolved_key'] = $permissionId !== null && $row['permission_key'] === null;
            $menus[(int) $row['id']] = $row;
        }
        $menuOperations = [];
        if ($menus !== []) {
            $existing = Db::name('tenant_node_capability')->whereIn('menu_id', array_keys($menus))
                ->order('menu_id,capability_key')->lock($lock)->select()->toArray();
            foreach ($existing as $operation) {
                $menuId = (int) $operation['menu_id'];
                unset($operation['menu_id']);
                $key = $operation['capability_key'];
                $menuOperations[$menuId][$key] = $operation;
            }
            foreach ($menus as $id => $menu) {
                if (isset($operations[$menu['permission_key']])) {
                    $menuOperations[$id][$menu['permission_key']] ??= $operations[$menu['permission_key']];
                }
            }
        }
        $bindings = $this->bindings(array_keys($menus), $tenantId, $lock);
        return ['operations' => $operations, 'permissions_by_id' => $permissionById, 'apis' => $apis,
            'primary' => $primary, 'menus' => $menus, 'bindings' => $bindings, 'menu_operations' => $menuOperations,
            'default_bindings' => $tenantId === null ? $bindings : $this->bindings(array_keys($menus), null, $lock),
            'existing_core_api_ids' => Db::name('tenant_core_api')->order('api_id')->lock($lock)->column('api_id')];
    }

    /** Explicit empty tenant state suppresses every author/default edge for that node. */
    private function bindings(array $menuIds, ?int $tenantId, bool $lock): array
    {
        if ($menuIds === []) {
            return [];
        }
        $map = [];
        $state = MenuBindingRows::visibleStates($tenantId)->whereIn('menu_id', $menuIds)
            ->order('tenant_id,menu_id')->lock($lock)->select()->toArray();
        foreach ($state as $row) {
            $map[$row['menu_id']] = (int) $row['tenant_id'];
        }
        $result = [];
        $edges = MenuBindingRows::visibleEdges($tenantId)->whereIn('menu_id', $menuIds)
            ->order('menu_id,api_id')->lock($lock)->select()->toArray();
        foreach ($edges as $row) {
            if (($map[$row['menu_id']] ?? null) === (int) $row['tenant_id']) {
                $result[$row['menu_id']][] = $row['api_id'];
            }
        }
        return $result;
    }

    private function planResult(array $plan, array $facts, array $fixed, array $standalone, array $retired, bool $lock): array
    {
        $planId = (int) $plan['id'];
        $saved = Db::name('plan_permission')->where('plan_id', $planId)->order('permission_key')
            ->lock($lock)->column('permission_key');
        $modules = $this->entitlements->deployedModuleKeys();
        $operations = array_intersect_key($facts['operations'], array_fill_keys($saved, true)) + $fixed;
        $keys = array_keys($operations);
        $apis = $this->strings(array_intersect($this->primaryApis($facts['primary'], $keys, $retired), [...$standalone, ...$facts['existing_core_api_ids']]));
        $legacyMenus = (new LegacyPlanMenuEntitlements($this->registry))->unconfiguredPlanMenus($planId, $modules);
        $menus = array_values(array_intersect(array_keys($facts['menus']), array_column($legacyMenus, 'id')));
        $result = ['plan_id' => $planId, 'ready' => (int) $plan['direct_entitlements_ready'] === 1,
            'menus_configured' => (int) $plan['menu_selection_configured'] === 1,
            'old_permission_keys' => $saved, 'api_ids' => $apis,
            'operation_keys' => $this->strings(array_keys($operations)), 'menu_ids' => $menus,
            'stored_unresolved_keys' => $this->strings(array_diff($saved, array_keys($facts['operations'])))];
        $result['differences'] = [];
        foreach ($this->planColumns() as $table => [$column, $key, $marker]) {
            $actual = $this->strings($this->catalogRows($table)->where('plan_id', $planId)->order($column)->lock($lock)->column($column));
            $result['selected_' . $key] = $result[$marker] ? $actual : $result[$key];
            if (!$result[$marker] && $actual === []) {
                continue;
            }
            $expected = $this->strings($result[$key]);
            if (!$result[$marker] || $actual !== $expected) {
                $result['differences'][$key] = $this->difference($expected, $actual);
            }
        }
        $legacyCeiling = $this->availableOperations($keys, $facts['operations'], $modules);
        $legacy = $this->primaryApis($facts['primary'], $legacyCeiling, $retired);
        $planNodes = array_keys(array_filter(array_intersect_key($facts['menus'], array_fill_keys($result['selected_menu_ids'], true)),
            fn(array $menu): bool => $this->ownerAvailable($menu['module_key'], $modules)));
        $direct = $this->mergeNodeFacts($planNodes, $facts['default_bindings']);
        $nonMenu = $result['selected_api_ids'];
        $direct = [...$direct, ...$this->availableStandalone($nonMenu, $facts['standalone_modules'], $modules)];
        $result['effective_api_ceiling_delta'] = $this->difference(
            $this->effectiveApis($legacy, $legacyCeiling, $modules, $facts['apis']),
            $this->effectiveApis($direct, $legacyCeiling, $modules, $facts['apis'], direct: true),
        );
        return $result;
    }

    private function roleResults(
        array $tenant, array $facts, array $fixed, array $standalone, array $retired, ?array $plan, bool $lock,
    ): array {
        $tenantId = (int) $tenant['id'];
        $roles = TenantAuthorizationRows::roles($tenantId)->order('id')->lock($lock)->select()->toArray();
        $stored = [];
        $grants = TenantAuthorizationRows::rolePermissions($tenantId)
            ->order('role_id,permission_id')->lock($lock)->select()->toArray();
        foreach ($grants as $grant) {
            $stored[$grant['role_id']][] = (int) $grant['permission_id'];
        }
        $results = [];
        foreach ($roles as $role) {
            $roleId = (int) $role['id'];
            $owner = (int) $role['is_builtin'] === 1 && $role['key'] === 'core.tenant-owner';
            $selected = array_intersect_key($facts['permissions_by_id'], array_fill_keys($stored[$roleId] ?? [], true));
            $keys = $this->strings([...array_column($selected, 'key'), ...($owner ? array_keys($fixed) : [])]);
            $expected = $this->primaryApis($facts['primary'], $keys, $retired);
            $nodeIds = $nodeKeys = $missingMenus = $covered = $coveredOperations = [];
            foreach ($facts['menus'] as $menuId => $menu) {
                if ($menu['legacy_unresolved_key'] || !in_array($menu['permission_key'], $keys, true)
                    && ($menu['permission_key'] !== null || !in_array($menu['type'], ['page', 'link'], true))) {
                    continue;
                }
                $edges = $facts['bindings'][$menuId] ?? [];
                $operations = array_keys($facts['menu_operations'][$menuId] ?? []);
                if (array_diff($edges, $expected) !== [] || array_diff($operations, $keys) !== []) {
                    $missingMenus[] = $menu['key'];
                    continue;
                }
                $nodeIds[] = $menuId;
                $nodeKeys[] = $menu['key'];
                foreach ($edges as $apiId) {
                    // A linked module's outage must not revoke an independent endpoint.
                    if ($this->isHost($menu['module_key']) || $menu['module_key'] === $facts['apis'][$apiId]['module_key']
                        || $menu['module_key'] === ($facts['operations'][$facts['primary'][$apiId][0]]['module_key'] ?? null)) {
                        $covered[] = $apiId;
                    }
                }
                foreach ($operations as $operation) {
                    $operationOwner = $facts['operations'][$operation]['module_key'] ?? null;
                    if ($this->isHost($menu['module_key']) || $menu['module_key'] === $operationOwner) {
                        $coveredOperations[] = $operation;
                    }
                }
            }
            $residual = array_diff($expected, $covered);
            $directApis = $this->strings(array_intersect($residual, $standalone));
            $missingApis = $this->strings(array_diff($residual, $directApis));
            $results[] = [
                'role_id' => $roleId, 'key' => $role['key'], 'status' => $role['status'], 'owner' => $owner,
                'legacy_operation_keys' => $keys, 'node_ids' => $nodeIds, 'node_keys' => $nodeKeys,
                'operation_keys' => $this->strings(array_diff($keys, $coveredOperations)), 'api_ids' => $directApis,
                'legacy_primary_api_ids' => $expected, 'missing_api_ids' => $missingApis,
                'missing_menu_keys' => $this->strings($missingMenus),
                'stored_unresolved_permission_ids' => array_values(array_diff($stored[$roleId] ?? [], array_keys($selected))),
            ];
        }
        return $results;
    }

    /** A host route may still independently require a particular installed module. */
    private function standaloneModules(array $facts, array $standalone): array
    {
        $requirements = [];
        foreach (array_intersect_key($facts['primary'], array_fill_keys($standalone, true)) as $apiId => $keys) {
            $endpointOwner = $facts['apis'][$apiId]['module_key'];
            $owner = $facts['operations'][$keys[0]]['module_key'];
            $requirements[$apiId] = $this->isHost($owner) || $owner === $endpointOwner ? null : $owner;
        }
        return $requirements;
    }

    /** Compare the same active scope and every active member role combination, then a renewed license. */
    private function compareEffective(array $tenant, array $facts, array $roles, ?array $plan, array $fixed, array $retired, bool $lock): array
    {
        $tenantId = (int) $tenant['id'];
        $projection = $this->entitlements->revisionFacts($tenantId);
        $licenses = $projection['licenses'];
        $effectivePlans = $projection['plan_ids'];
        $deployed = $projection['modules'];
        $active = $tenant['status'] === 'active';
        $usePlan = $effectivePlans !== [] && $plan !== null;
        $activeRoles = $active ? array_filter($roles, static fn(array $role): bool => $role['status'] === 'active') : [];
        $activeById = array_column($activeRoles, null, 'role_id');
        $memberRoles = [];
        if ($activeById !== []) {
            $rows = TenantAuthorizationRows::memberRoles($tenantId)
                ->join('tenant_member member', "member.tenant_id = assignment.tenant_id AND member.id = assignment.tenant_member_id AND member.status = 'active'")
                ->whereIn('assignment.role_id', array_keys($activeById))
                ->field('assignment.tenant_member_id,assignment.role_id')
                ->order('assignment.tenant_member_id,assignment.role_id')->lock($lock)->select()->toArray();
            foreach ($rows as $row) {
                $memberRoles[$row['tenant_member_id']][] = (int) $row['role_id'];
            }
        }

        $report = ['license_state' => $effectivePlans !== [] ? 'active' : ($licenses[0]['state'] ?? 'missing'), 'tenant_status' => $tenant['status'],
            'roles' => [], 'member_role_sets' => [], 'equivalent' => true];
        foreach ($roles as $role) {
            $current = $this->compareRoleSet(isset($activeById[$role['role_id']]) ? [$role] : [], $facts,
                $projection['permissions'], $deployed, $usePlan ? $plan : null, $retired);
            $renewed = $plan !== null && $role['status'] === 'active' ? $this->compareRoleSet([$role], $facts,
                [...array_keys($fixed), ...$plan['old_permission_keys']], $deployed, $plan, $retired) : null;
            $report['roles'][] = ['role_id' => $role['role_id'], 'current' => $current, 'if_license_effective' => $renewed];
            $report['equivalent'] = $report['equivalent'] && $current['equivalent'] && ($renewed['equivalent'] ?? true);
        }
        $groups = [];
        $hasOwner = false;
        foreach ($memberRoles as $roleIds) {
            sort($roleIds, SORT_NUMERIC);
            $key = implode(',', $roleIds);
            $groups[$key] ??= ['role_ids' => $roleIds, 'members' => 0];
            $groups[$key]['members']++;
            foreach ($roleIds as $roleId) {
                $hasOwner = $hasOwner || $activeById[$roleId]['owner'];
            }
        }
        foreach ($groups as $group) {
            $selected = array_intersect_key($activeById, array_fill_keys($group['role_ids'], true));
            $delta = $this->compareRoleSet($selected, $facts, $projection['permissions'],
                $deployed, $usePlan ? $plan : null, $retired);
            $report['member_role_sets'][] = $group + ['current' => $delta];
            $report['equivalent'] = $report['equivalent'] && $delta['equivalent'];
        }
        $report['owner_recovery_preserved'] = !$active || $hasOwner;
        $report['equivalent'] = $report['equivalent'] && $report['owner_recovery_preserved'];
        return $report;
    }

    private function compareRoleSet(
        array $roles, array $facts, array $legacyCeiling, array $modules, ?array $plan, array $retired,
    ): array {
        $legacyKeys = $nodes = $operations = $standalone = [];
        $owner = false;
        foreach ($roles as $role) {
            $legacyKeys = [...$legacyKeys, ...$role['legacy_operation_keys']];
            $operations = [...$operations, ...$role['operation_keys']];
            $nodes = [...$nodes, ...$role['node_ids']];
            $standalone = [...$standalone, ...$role['api_ids']];
            $owner = $owner || $role['owner'];
        }
        $legacyKeys = $this->availableOperations(array_intersect($legacyKeys, $legacyCeiling), $facts['operations'], $modules);
        $legacyPrimary = $this->primaryApis($facts['primary'], $legacyKeys, $retired);
        $legacyApis = $this->effectiveApis($legacyPrimary, $legacyKeys, $modules, $facts['apis']);

        $directNodes = array_intersect($nodes, $plan['selected_menu_ids'] ?? []);
        $directNodes = array_keys(array_filter(array_intersect_key($facts['menus'], array_fill_keys($directNodes, true)),
            fn(array $menu): bool => $this->ownerAvailable($menu['module_key'], $modules)));
        $directOperations = array_intersect($operations, $plan['selected_operation_keys'] ?? []);
        foreach ($directNodes as $id) {
            $directOperations = [...$directOperations, ...array_keys($facts['menu_operations'][$id] ?? [])];
        }
        $directKeys = $this->availableOperations($directOperations, $facts['operations'], $modules);
        $standalone = array_intersect($standalone, $plan['selected_api_ids'] ?? []);
        $directPrimary = [...$this->mergeNodeFacts($directNodes, $facts['bindings']),
            ...$this->availableStandalone($standalone, $facts['standalone_modules'], $modules)];
        $directApis = $this->effectiveApis($directPrimary, $directKeys, $modules, $facts['apis'], direct: true);
        if ($owner) {
            foreach ($facts['apis'] as $api) {
                if (TenantRoleNodeAuthorization::isOwnerRecoveryEndpoint($api)) {
                    $directApis[] = $api['id'];
                }
            }
        }

        $legacyMenus = $directMenus = [];
        if ($roles !== []) {
            foreach ($facts['menus'] as $id => $menu) {
                if (!in_array($menu['type'], ['page', 'link'], true) || $menu['legacy_unresolved_key']
                    || !$this->ownerAvailable($menu['module_key'], $modules)
                    || !in_array('admin-web', json_decode((string) $menu['client_keys_json'], true, 32, JSON_THROW_ON_ERROR), true)) {
                    continue;
                }
                if ($menu['permission_key'] === null || in_array($menu['permission_key'], $legacyKeys, true)) {
                    $legacyMenus[] = $menu['key'];
                }
                if (in_array($id, $directNodes, true) || $owner && TenantRoleNodeAuthorization::isOwnerRecoveryMenu($menu['key'])) {
                    $directMenus[] = $menu['key'];
                }
            }
        }
        $apiDelta = $this->difference($legacyApis, $directApis);
        $operationDelta = $this->difference($legacyKeys, $directKeys);
        $menuDelta = $this->difference($legacyMenus, $directMenus);
        return ['apis' => $apiDelta, 'operations' => $operationDelta, 'menus' => $menuDelta,
            'equivalent' => $apiDelta['equivalent'] && $operationDelta['equivalent'] && $menuDelta['equivalent']];
    }

    private function availableOperations(array $keys, array $operations, array $modules): array
    {
        $available = [];
        foreach (array_intersect_key($operations, array_fill_keys($keys, true)) as $key => $operation) {
            if ($this->ownerAvailable($operation['module_key'], $modules)) {
                $available[] = $key;
            }
        }
        return $available;
    }

    private function effectiveApis(array $primary, array $operations, array $modules, array $apis, bool $direct = false): array
    {
        $result = [];
        foreach (array_intersect_key($apis, array_fill_keys($primary, true)) as $id => $api) {
            if (!$this->ownerAvailable($api['module_key'], $modules)) {
                continue;
            }
            $required = json_decode((string) $api['prerequisite_permission_keys'], true, 32, JSON_THROW_ON_ERROR);
            if ($direct && array_intersect(
                json_decode((string) $api['default_permission_keys'], true, 32, JSON_THROW_ON_ERROR),
                InstanceControlPlanePolicy::tenantAdminPermissions(),
            ) !== []) {
                continue;
            }
            if (is_array($required) && array_diff($required, $operations) === []) {
                $result[] = $id;
            }
        }
        return $result;
    }

    private function ownerAvailable(string $module, array $deployedModules): bool
    {
        return $this->isHost($module)
            || (in_array($module, $deployedModules, true)
                && $this->apiCatalog->moduleAvailable(['module_key' => $module], $this->modules));
    }

    private function availableStandalone(array $ids, array $requiredModules, array $modules): array
    {
        return array_values(array_filter($ids, fn(string $id): bool =>
            !isset($requiredModules[$id]) || $this->ownerAvailable($requiredModules[$id], $modules)));
    }

    private function mergeNodeFacts(array $nodeIds, array $bindings): array
    {
        $result = [];
        foreach ($nodeIds as $id) {
            $result = [...$result, ...($bindings[$id] ?? [])];
        }
        return $result;
    }

    private function difference(array $before, array $after): array
    {
        $before = $this->strings($before);
        $after = $this->strings($after);
        return ['before_count' => count($before), 'after_count' => count($after),
            'removed' => array_values(array_diff($before, $after)), 'added' => array_values(array_diff($after, $before)),
            'equivalent' => $before === $after];
    }

    private function isHost(string $module): bool
    {
        return in_array($module, ['core', 'application', 'peanut.admin', 'instance.tenant'], true);
    }

    private function primaryApis(array $primary, array $keys, array $retired): array
    {
        $result = [];
        foreach ($primary as $id => $owners) {
            if (!in_array($id, $retired, true) && array_intersect($owners, $keys) !== []) {
                $result[] = $id;
            }
        }
        return $result;
    }

    private function preparePlan(InstanceExecutionContext $context, array $plan, string $reason): void
    {
        $planId = $plan['plan_id'];
        if ($plan['ready'] && $plan['menus_configured']) {
            return;
        }
        foreach ($this->planColumns() as $table => [$column, $key, $marker]) {
            if (!$plan[$marker]) {
                $this->insert($table, array_map(static fn(int|string $id): array => ['plan_id' => $planId, $column => $id], $plan[$key]));
            }
        }
        Db::name('plan')->where('id', $planId)->update([
            'direct_entitlements_ready' => 1, 'menu_selection_configured' => 1, 'revision' => new Raw('revision + 1'),
        ]);
        $this->audit->appendPlatformEvent('platform.plan.direct-prepared', 'platform.plan.update', 'success',
            null, null, null, 'plan', (string) $planId, $context->requestId(), null, null, null, null, null,
            json_encode(['change_reason' => $reason], JSON_THROW_ON_ERROR));
    }

    private function assertPlanUnchanged(array $plan): void
    {
        $scope = ['plan_id' => $plan['plan_id']];
        foreach ($this->planColumns() as $table => [$column, $key, $marker]) {
            $actual = $this->catalogRows($table)->where($scope)->order($column)->lock(true)->column($column);
            if (!$plan[$marker] || $this->strings($actual) !== $this->strings($plan[$key])) {
                throw new \DomainException('TENANT_DIRECT_PLAN_CHANGED');
            }
        }
    }

    private function planColumns(): array
    {
        return [
            'plan_menu' => ['menu_id', 'menu_ids', 'menus_configured'],
            'plan_api_entitlement' => ['api_id', 'api_ids', 'ready'],
            'plan_node_capability' => ['capability_key', 'operation_keys', 'ready'],
        ];
    }

    private function activate(InstanceExecutionContext $context, array $tenant, array $roles, string $reason): void
    {
        $tenantId = (int) $tenant['id'];
        if (TenantAuthorizationRows::nodeState($tenantId)->lock(true)->find() !== null) {
            throw new \DomainException('TENANT_DIRECT_ROLE_DATA_ALREADY_EXISTS');
        }
        foreach ($roles as $role) {
            $roleId = $role['role_id'];
            $this->store->initialize($tenantId, $roleId);
            $this->store->replace($tenantId, $roleId, $role['node_ids']);
            $this->store->replaceApis($tenantId, $roleId, $role['api_ids']);
            foreach (array_chunk($role['operation_keys'], 200) as $keys) {
                TenantAuthorizationRows::operations($tenantId)->insertAll(array_map(
                    static fn(string $key): array => ['tenant_id' => $tenantId, 'role_id' => $roleId, 'capability_key' => $key],
                    $keys,
                ));
            }
        }
        $this->switchSource($context, $tenantId, 'direct', $reason);
    }

    private function rollback(InstanceExecutionContext $context, array $tenant, array $roles, ?array $plan, string $reason): void
    {
        $tenantId = (int) $tenant['id'];
        if ($tenant['role_authorization_source'] !== 'direct') {
            throw new \DomainException('TENANT_DIRECT_SOURCE_CONFLICT');
        }
        if ($plan !== null) {
            $this->assertPlanUnchanged($plan);
        }
        foreach ($roles as $role) {
            $roleId = $role['role_id'];
            $current = TenantAuthorizationRows::operations($tenantId)->where('role_id', $roleId)
                ->order('capability_key')->lock(true)->column('capability_key');
            if ($this->strings($this->store->nodeKeys($tenantId, $roleId)) !== $this->strings($role['node_keys'])
                || $this->store->apiIds($tenantId, $roleId) !== $role['api_ids'] || $current !== $role['operation_keys']) {
                throw new \DomainException('TENANT_DIRECT_ROLLBACK_ROLE_CHANGED');
            }
        }
        $this->switchSource($context, $tenantId, 'legacy', $reason);
        // This state is precisely the unchanged candidate just verified above.
        // Removing it allows a fresh import after legacy edits without touching the old authorization rows.
        TenantAuthorizationRows::nodeState($tenantId)->delete();
    }

    private function switchSource(InstanceExecutionContext $context, int $tenantId, string $source, string $reason): void
    {
        Db::name('tenant')->where('id', $tenantId)->update([
            'role_authorization_source' => $source, 'authorization_revision' => new Raw('authorization_revision + 1'),
        ]);
        $this->audit->tenantSystem($tenantId, 'tenant.role.source-' . ($source === 'direct' ? 'activated' : 'rolled-back'),
            'core.role.permission.assign', $context->requestId(), ['change_reason' => $reason]);
    }

    private function insertMissing(string $table, string $key, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $existing = array_fill_keys($this->catalogRows($table)->whereIn($key, array_column($rows, $key))
            ->order($key)->lock(true)->column($key), true);
        $this->insert($table, array_values(array_filter($rows, static fn(array $row): bool => !isset($existing[$row[$key]]))));
    }

    private function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 200) as $chunk) {
            $this->catalogRows($table)->insertAll($chunk);
        }
    }

    /** Fixed instance catalog relations; no tenant-owned table can be selected here. */
    private function catalogRows(string $table): \think\db\Query
    {
        return match ($table) {
            'plan_menu' => Db::name('plan_menu'),
            'plan_api_entitlement' => Db::name('plan_api_entitlement'),
            'plan_node_capability' => Db::name('plan_node_capability'),
            'tenant_standalone_api' => Db::name('tenant_standalone_api'),
            'tenant_direct_operation' => Db::name('tenant_direct_operation'),
            default => throw new \LogicException('IDENTITY_DIRECT_CATALOG_TABLE_INVALID'),
        };
    }

    private function ids(array $list): array
    {
        if (!array_is_list($list) || array_filter($list, static fn($id): bool => !is_string($id) || preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) !== []) {
            throw new \DomainException('TENANT_DIRECT_DECISIONS_INVALID');
        }
        return $this->strings($list);
    }

    private function strings(array $values): array
    {
        $values = array_values(array_unique(array_map('strval', $values)));
        sort($values, SORT_STRING);
        return $values;
    }
}
