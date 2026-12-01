<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Authorization;

use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Modules\Identity\Platform\InstanceControlPlanePolicy;
use think\db\Query;
use think\facade\Db;

/** Project each legacy plan on its own before combining it with another license. */
final readonly class LegacyPlanMenuEntitlements
{
    public function __construct(private CompiledModuleRegistry $registry) {}

    private function plans(array $licenses, bool $configured): array
    {
        $ids = [];
        foreach ($licenses as $license) {
            if ($license['effective'] && $license['menu_selection_configured'] === $configured) {
                $ids[$license['plan_id']] = true;
            }
        }
        return array_keys($ids);
    }

    private function qualifyOwner(Query $query, string $owner, array $modules, bool $menuOwner = false): Query
    {
        $hosts = ['core', 'peanut.admin', 'instance.tenant'];
        if ($menuOwner) {
            $hosts[] = 'application';
        }
        return $query->whereIn($owner, [...$hosts, ...$modules]);
    }

    /** @return list<string> */
    public function permissions(array $licenses, array $modules, bool $lock = false, ?array $memberKeys = null): array
    {
        $keys = [TenantBaseLicense::WORKBENCH_CAPABILITY];
        $old = $this->plans($licenses, false);
        if ($old !== []) {
            $query = Db::name('plan')->alias('plan')->join('plan_permission edge', 'edge.plan_id = plan.id')
                ->join('permission perm', 'perm.key = edge.permission_key')->whereIn('plan.id', $old)
                ->where('perm.status', 'active')->whereNotLike('perm.key', 'platform.%');
            $keys = [...CorePermissionCatalog::TENANT, ...$this->qualifyOwner($query, 'perm.module_key', $modules)
                ->lock($lock)->column('perm.key')];
        }
        $configured = $this->plans($licenses, true);
        if ($configured !== []) {
            $nodes = $this->nodeQuery($configured, $modules, true);
            if ($memberKeys !== null) {
                $nodes->where(static fn(Query $gate) => $gate->whereNull('menu_gate.id')->whereIn('menu_gate.key', $memberKeys, 'OR'));
            }
            $refs = (clone $nodes)->whereNotNull('menu_gate.id')->whereNotLike('menu_gate.key', 'platform.%');
            $caps = $nodes->join('tenant_node_capability cap', 'cap.menu_id = menu.id')
                ->join('permission perm', "perm.key = cap.capability_key AND perm.module_key = cap.module_key")
                ->where('perm.status', 'active')->whereNotLike('perm.key', 'platform.%');
            $keys = [...$keys, ...$refs->lock($lock)->column('menu_gate.key'),
                ...$this->qualifyOwner($caps, 'perm.module_key', $modules)->lock($lock)->column('perm.key')];
        }
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);
        return $keys;
    }

    /** Only historical permission bundles from effective, unconfigured plans apply here. */
    public function oldApiKeys(array $licenses, array $modules, array $endpoint, array $keys): array
    {
        $old = array_filter($licenses, static fn(array $row): bool => $row['effective'] && !$row['menu_selection_configured']);
        if ($old === [] || $keys === [] || !in_array($endpoint['module_key'],
            ['core', 'peanut.admin', 'instance.tenant', 'member', 'installation', ...$modules], true)) {
            return [];
        }
        return array_values(array_intersect($keys, $this->permissions($old, $modules)));
    }

    /** @return list<string> Native node identities; callers retain member and presentation checks. */
    public function menuKeys(array $licenses, array $modules): array
    {
        $keys = [TenantBaseLicense::WORKBENCH_NODE];
        foreach ([false, true] as $configured) {
            $ids = $this->plans($licenses, $configured);
            if ($ids !== []) {
                $keys = [...$keys, ...$this->nodeQuery($ids, $modules, $configured)->column('menu.key')];
            }
        }
        return array_values(array_unique($keys));
    }

    /** Read a historical plan's menu coverage regardless of a particular license's dates. */
    public function unconfiguredPlanMenus(int $planId, array $modules): array
    {
        return $this->nodeQuery([$planId], $modules, false)
            ->field('menu.id,menu.key')->select()->toArray();
    }

    public function configuredApiNodePermissions(int $tenantId, array $licenses, array $modules, array $endpoint): array
    {
        $ids = $this->plans($licenses, true);
        if ($ids === []) {
            return [];
        }
        $query = $this->nodeQuery($ids, $modules, true)
            ->join('menu_api_binding binding', 'binding.menu_id = menu.id')
            ->join('system_api endpoint', 'endpoint.id = binding.api_id')->where('endpoint.id', $endpoint['id'])
            ->where(static function (Query $binding) use ($tenantId): void {
                $binding->where('binding.tenant_id', $tenantId)->whereOr(static function (Query $defaults) use ($tenantId): void {
                    $defaults->where('binding.tenant_id', 0)->whereNotExists(static function (Query $override) use ($tenantId): void {
                        $override->name('menu_api_binding_state')->alias('override_state')->field('override_state.menu_id')
                            ->where('override_state.tenant_id', $tenantId)->whereColumn('override_state.menu_id', 'menu.id');
                    });
                });
            });
        if (!in_array($endpoint['module_key'], ['member', 'installation'], true)) {
            $this->qualifyOwner($query, 'endpoint.module_key', $modules);
        }
        return $query->field('menu_gate.key AS permission_key')->select()->column('permission_key');
    }

    private function nodeQuery(array $ids, array $modules, bool $configured): Query
    {
        $query = Db::name('plan')->alias('plan')->whereIn('plan.id', $ids);
        if ($configured) {
            $query->join('plan_menu selection', 'selection.plan_id = plan.id')
                ->join('system_menu menu', 'menu.id = selection.menu_id');
        } else {
            $query->join('system_menu menu', 'TRUE');
        }
        $query->leftJoin('permission menu_gate', 'menu_gate.id = COALESCE(menu.instance_permission_id, menu.required_permission_id)')
            ->where(function (Query $gate) use ($modules): void {
                $gate->whereRaw('COALESCE(menu.instance_permission_id, menu.required_permission_id) IS NULL')
                    ->whereOr(function (Query $active) use ($modules): void {
                        $active->where('menu_gate.status', 'active')->whereNotLike('menu_gate.key', 'platform.%');
                        $this->qualifyOwner($active, 'menu_gate.module_key', $modules);
                    });
            });
        if (!$configured) {
            $fixedOwners = ['core', 'application', 'peanut.admin', 'instance.tenant', ...array_filter($modules, $this->registry->isRequiredTenantFoundation(...))];
            $query->leftJoin('plan_permission edge', 'edge.plan_id = plan.id AND edge.permission_key = menu_gate.key')
                ->where(static fn(Query $eligible) => $eligible->whereNotNull('edge.permission_key')
                    ->whereOr(static fn(Query $fixed) => $fixed->whereIn('menu.module_key', $fixedOwners)
                        ->where(static fn(Query $gate) => $gate->whereNull('menu_gate.id')->whereIn('menu_gate.key', CorePermissionCatalog::TENANT, 'OR'))));
        }
        $query->where('menu.scope', 'tenant')->where('menu.status', 'active')->where('menu.is_disable', 0)
            ->where(static fn(Query $routes) => $routes->whereNull('menu.route_path')
                ->whereNotIn('menu.route_path', InstanceControlPlanePolicy::tenantAdminPaths(), 'OR'));
        return $this->qualifyOwner($query, 'menu.module_key', $modules, menuOwner: true);
    }
}
