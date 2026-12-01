<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Platform\Application;

use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Modules\Identity\Authorization\TenantBaseLicense;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeAuthorization;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PeanutAdmin\Modules\Identity\Authorization\CorePermissionCatalog;
use PeanutAdmin\Modules\Identity\Platform\InstanceControlPlanePolicy;
use think\facade\Db;

final readonly class PlanDirectEntitlements
{
    public function __construct(private TenantEntitlementService $entitlements) {}

    public static function ready(?array $plan): bool
    {
        return (int) ($plan['direct_entitlements_ready'] ?? 0) === 1;
    }

    /** @return array<int,array{api_ids:list<string>,capability_keys:list<string>}> */
    public function selections(array $planIds): array
    {
        $selections = array_fill_keys($planIds, ['api_ids' => [], 'capability_keys' => []]);
        if ($planIds === []) {
            return $selections;
        }
        foreach ([
            [Db::name('plan_api_entitlement'), 'api_id', 'api_ids'],
            [Db::name('plan_node_capability'), 'capability_key', 'capability_keys'],
        ] as [$query, $column, $field]) {
            foreach ($query->whereIn('plan_id', $planIds)->field('plan_id,' . $column)->order('plan_id,' . $column)->select() as $row) {
                $selections[(int) $row['plan_id']][$field][] = $row[$column];
            }
        }
        return $selections;
    }

    public function assertSelection(array $plan, array $apiIds, array $keys, bool $lock = false): void
    {
        if ($apiIds === [] && $keys === []) {
            return;
        }
        $modules = $this->entitlements->deployedModuleKeys($lock);
        $owners = ['core', 'application', 'peanut.admin', 'instance.tenant', 'member', 'installation', ...$modules];
        $requirements = [];
        if ($apiIds !== []) {
            $apis = Db::name('tenant_standalone_api')->alias('standalone')
                ->join('system_api endpoint', 'endpoint.id = standalone.api_id')
                ->whereIn('standalone.api_id', $apiIds)->whereIn('endpoint.module_key', $owners)
                ->where(static fn($query) => $query->whereNull('standalone.required_module_key')
                    ->whereIn('standalone.required_module_key', $owners, 'OR'))
                ->where('endpoint.audience', 'tenant')->where('endpoint.access_mode', 'tenant_permission')
                ->where('endpoint.status', 'active')->field('endpoint.*')->select()->toArray();
            if (array_diff($apiIds, array_column($apis, 'id')) !== []) {
                throw AdminAccessException::invalid('PLAN_API_MODULE_REQUIRED', 'Select active standalone tenant APIs from deployed modules.');
            }
            foreach ($apis as $endpoint) {
                $primary = json_decode($endpoint['default_permission_keys'], true, 32, JSON_THROW_ON_ERROR);
                $prerequisites = json_decode($endpoint['prerequisite_permission_keys'], true, 32, JSON_THROW_ON_ERROR);
                if (TenantRoleNodeAuthorization::isSuperAdminRecoveryApi($endpoint)
                    || array_intersect([...$primary, ...$prerequisites], InstanceControlPlanePolicy::tenantAdminPermissions()) !== []) {
                    throw AdminAccessException::invalid('PLAN_API_INVALID', 'The API cannot be assigned through a tenant plan.');
                }
                array_push($requirements, ...$prerequisites);
            }
        }
        $declared = array_unique([...$keys, ...$requirements]);
        $operations = $declared === [] ? [] : Db::name('tenant_direct_operation')
            ->whereIn('capability_key', $declared)->whereIn('module_key', $owners)
            ->whereNotLike('capability_key', 'platform.%')->whereNotIn('capability_key', [
                TenantRoleNodeAuthorization::SUPER_ADMIN_RECOVERY_NODE, ...InstanceControlPlanePolicy::tenantAdminPermissions(),
            ])->field('capability_key,module_key,is_core')->select()->toArray();
        if (array_diff($keys, array_column($operations, 'capability_key')) !== []) {
            throw AdminAccessException::invalid('PLAN_CAPABILITY_INVALID', 'Select registered independent operations from deployed tenant modules.');
        }
        $available = [...$keys, TenantBaseLicense::WORKBENCH_CAPABILITY];
        if (!(bool) $plan['menu_selection_configured']) {
            foreach ($operations as $operation) {
                if ($operation['module_key'] === 'core' && (int) $operation['is_core'] === 1
                    && in_array($operation['capability_key'], CorePermissionCatalog::TENANT, true)) {
                    $available[] = $operation['capability_key'];
                }
            }
        }
        $missing = array_diff($requirements, $available);
        if ($missing !== []) {
            $menuKeys = $this->entitlements->selectedMenuOperationKeys([(int) $plan['id']], $modules);
            if (in_array(TenantRoleNodeAuthorization::SUPER_ADMIN_RECOVERY_NODE, $missing, true)
                || array_filter($missing, static fn(string $key): bool => str_starts_with($key, 'platform.')) !== []
                || array_diff($missing, $menuKeys) !== []) {
                throw AdminAccessException::invalid('PLAN_PREREQUISITE_REQUIRED', 'The plan must grant the operations required by its selected APIs.');
            }
        }
    }

    public function replace(int $planId, array $apiIds, array $keys): void
    {
        foreach ([
            [Db::name('plan_api_entitlement'), 'api_id', $apiIds],
            [Db::name('plan_node_capability'), 'capability_key', $keys],
        ] as [$query, $column, $values]) {
            (clone $query)->where('plan_id', $planId)->delete();
            foreach (array_chunk($values, 200) as $chunk) {
                (clone $query)->insertAll(array_map(static fn(string $value): array => ['plan_id' => $planId, $column => $value], $chunk));
            }
        }
    }
}
