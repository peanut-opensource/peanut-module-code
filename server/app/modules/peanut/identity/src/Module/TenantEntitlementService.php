<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Module;

use DateTimeImmutable;
use DateTimeZone;
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Modules\Identity\Authorization\CorePermissionCatalog;
use PeanutAdmin\Modules\Identity\Authorization\LegacyPlanMenuEntitlements;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeAuthorization;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeGrantStore;
use PeanutAdmin\Modules\Identity\Authorization\TenantBaseLicense;
use think\db\Query;
use think\facade\Db;
use think\facade\Cache;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Modules\Identity\Contract\TenantModuleStateQueries;
use PeanutAdmin\Modules\Identity\Contract\TenantAuthorizationReadFence;
use PeanutAdmin\Modules\Identity\Platform\InstanceControlPlanePolicy;

/** Shared commercial ceiling; it never grants a member a role or permission. */
final class TenantEntitlementService
{
    public function __construct(
        private readonly CompiledModuleRegistry $registry,
        private readonly TenantModuleStateQueries $installations = new TenantModuleStateQueries(),
    ) {}

    /** @return list<array<string,mixed>> */
    public function licenses(int $tenantId, bool $lock = false, ?TenantContext $context = null, bool $fresh = false): array
    {
        if (!$lock && !$fresh && ($read = TenantAuthorizationReadFence::activeRead($tenantId)) !== null) {
            return $read['license']['licenses'];
        }
        $read = fn(): array => $this->licenseRows($tenantId, $lock);
        $pdo = Db::connect()->getPdo();
        $cacheable = !$lock && !$fresh && $context?->tenantId === $tenantId
            && $context->tenantAuthorizationRevision > 0 && !($pdo && $pdo->inTransaction());
        $rows = $cacheable
            ? Cache::remember('rebuildable:tenant:' . $tenantId . ':identity:licenses:v2:' . $context->tenantAuthorizationRevision, $read, 300)
            : $read();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        return array_map(static fn(array $row): array => self::projectLicense($row, $now)
            + ['plan_revision' => (int) $row['plan_revision'], 'menu_selection_configured' => (bool) $row['menu_selection_configured']], $rows);
    }

    /** @return list<int> */
    public static function effectivePlanIds(array $licenses): array
    {
        return array_values(array_unique(array_column(array_filter($licenses, static fn(array $license): bool => $license['effective']), 'plan_id')));
    }

    public static function hasEffectiveUnconfiguredPlan(array $licenses): bool
    {
        foreach ($licenses as $license) {
            if ($license['effective'] && !$license['menu_selection_configured']) {
                return true;
            }
        }
        return false;
    }

    private function licenseRows(int $tenantId, bool $lock): array
    {
        return Db::name('tenant_license')->pk('id')->schema([ // @phpstan-ignore peanut.rawDbQuery (License and global plan revision are fetched by the trusted tenant ID, with caller-selected locking.)
            'id' => 'bigint', 'tenant_id' => 'bigint', 'plan_id' => 'bigint', 'status' => 'string',
            'effective_at' => 'datetime', 'expires_at' => 'datetime', 'revision' => 'bigint',
            'created_at' => 'datetime', 'updated_at' => 'datetime',
        ])->alias('license')
            ->join('plan plan', 'plan.id = license.plan_id')->where('license.tenant_id', $tenantId)
            ->field('license.*,plan.code AS plan_code,plan.name AS plan_name,plan.revision AS plan_revision,plan.menu_selection_configured')
            ->order('license.id')->lock($lock)->select()->toArray();
    }

    /** @param array<string, mixed> $row */
    public static function projectLicense(array $row, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $effectiveAt = new DateTimeImmutable((string) $row['effective_at'], new DateTimeZone('UTC'));
        $expiresAt = $row['expires_at'] === null ? null : new DateTimeImmutable((string) $row['expires_at'], new DateTimeZone('UTC'));
        $state = $row['status'] === 'suspended' ? 'suspended'
            : ($effectiveAt > $now ? 'upcoming' : ($expiresAt !== null && $expiresAt <= $now ? 'expired' : 'active'));
        return [
            'id' => (int) $row['id'], 'tenant_id' => (int) $row['tenant_id'], 'plan_id' => (int) $row['plan_id'],
            'plan_code' => (string) $row['plan_code'], 'plan_name' => (string) $row['plan_name'],
            'status' => (string) $row['status'], 'effective_at' => $effectiveAt->format('Y-m-d\TH:i:s.v\Z'),
            'expires_at' => $expiresAt?->format('Y-m-d\TH:i:s.v\Z'), 'revision' => (int) $row['revision'],
            'effective' => $state === 'active', 'state' => $state,
        ];
    }

    /** Physical module owners available to tenant administration. @return list<string> */
    public function deployedModuleKeys(bool $lock = false): array
    {
        $compiled = $this->registry->moduleKeys();
        return $compiled === [] ? [] : array_values(array_intersect($this->installations->activeInstallationKeys($lock), $compiled));
    }

    public function moduleDeployed(string $moduleKey, bool $lock = false): bool
    {
        return in_array($moduleKey, $this->registry->moduleKeys(), true)
            && ($this->installations->installationRecord($moduleKey, $lock)['status'] ?? null) === 'active';
    }

    /** @return list<string> */
    public function permissionKeys(int $tenantId, bool $lock = false): array
    {
        $facts = !$lock ? TenantAuthorizationReadFence::activeRead($tenantId)['license'] ?? null : null;
        $facts ??= $this->revisionFacts($tenantId, $lock);
        return $facts['permissions'];
    }

    /** A shared plan revision and the live time state invalidate existing authorization caches. */
    public function revisionFacts(int $tenantId, bool $lock = false, ?bool $direct = null): array
    {
        $licenses = $this->licenses($tenantId, $lock, fresh: true);
        $planIds = self::effectivePlanIds($licenses);
        $modules = $this->deployedModuleKeys();
        $facts = ['licenses' => $licenses, 'plan_ids' => $planIds, 'modules' => $modules];
        if ($direct ?? (new TenantRoleNodeGrantStore())->source($tenantId) === 'direct') {
            [$permissions, $selection] = $this->directPlanFacts($planIds, $modules, $lock, self::hasEffectiveUnconfiguredPlan($licenses));
            return $facts + ['permissions' => $permissions, 'selection' => $selection];
        }
        return $facts + ['permissions' => (new LegacyPlanMenuEntitlements($this->registry))->permissions($licenses, $modules, $lock)];
    }

    public function selectedPlanMenus(array $planIds): Query
    {
        return Db::name('plan_menu')->alias('edge')
            ->join('system_menu menu', "menu.id = edge.menu_id AND menu.scope = 'tenant' AND menu.status = 'active' AND menu.is_disable = 0")
            ->whereIn('edge.plan_id', $planIds);
    }

    /** @return list<string> */
    public function selectedMenuOperationKeys(array $planIds, array $modules, bool $lock = false): array
    {
        $owners = ['core', 'application', 'peanut.admin', 'instance.tenant', ...$modules];
        return $this->selectedPlanMenus($planIds)->join('tenant_node_capability cap', 'cap.menu_id = menu.id')
            ->whereIn('menu.module_key', $owners)->whereIn('cap.module_key', $owners)
            ->where('menu.key', '<>', TenantRoleNodeAuthorization::SUPER_ADMIN_RECOVERY_NODE)
            ->where(static fn($query) => $query->whereNull('menu.route_path')
                ->whereNotIn('menu.route_path', InstanceControlPlanePolicy::tenantAdminPaths(), 'OR'))
            ->whereIn('menu.type', ['group', 'page', 'action', 'operation', 'link'])
            ->order('cap.capability_key,cap.menu_id')->lock($lock)->column('cap.capability_key');
    }

    private function directPlanFacts(array $planIds, array $modules, bool $lock, bool $legacyCore): array
    {
        $permissions = $legacyCore ? CorePermissionCatalog::TENANT : [TenantBaseLicense::WORKBENCH_CAPABILITY];
        if ($planIds === []) {
            return [$permissions, ['menu_ids' => [], 'operation_keys' => [], 'api_ids' => []]];
        }
        $selection = [
            'menu_ids' => Db::name('plan_menu')->whereIn('plan_id', $planIds)->lock($lock)->order('menu_id')->column('menu_id'),
            'operation_keys' => Db::name('plan_node_capability')->whereIn('plan_id', $planIds)->lock($lock)
                ->order('capability_key')->column('capability_key'),
            'api_ids' => Db::name('plan_api_entitlement')->whereIn('plan_id', $planIds)->lock($lock)->order('api_id')->column('api_id'),
        ];
        $selection = array_map(static fn(array $items): array => array_values(array_unique($items)), $selection);
        $owners = ['core', 'application', 'peanut.admin', 'instance.tenant', ...$modules];
        $operationKeys = Db::name('plan_node_capability')->alias('edge')
            ->join('tenant_direct_operation op', 'op.capability_key = edge.capability_key')->whereIn('edge.plan_id', $planIds)
            ->whereIn('op.module_key', $owners)->order('op.capability_key')->lock($lock)->column('op.capability_key');
        $nodeKeys = $this->selectedMenuOperationKeys($planIds, $modules, $lock);
        foreach ([...$operationKeys, ...$nodeKeys] as $key) {
            if (!str_starts_with($key, 'platform.') && !InstanceControlPlanePolicy::isTenantAdminRoute($key)) {
                $permissions[] = $key;
            }
        }
        return [array_values(array_unique($permissions)), $selection];
    }
}
