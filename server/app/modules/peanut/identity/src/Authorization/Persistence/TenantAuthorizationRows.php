<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Authorization\Persistence;

use PeanutAdmin\Kernel\Tenancy\TenantScope;
use think\db\Query;
use think\facade\Db;

/**
 * Identity-owned array-row queries. Callers have already resolved the trusted
 * tenant (session, platform operation or native lifecycle). No public table
 * selector or unscoped tenant query is exposed.
 */
final class TenantAuthorizationRows
{
    public static function roles(int $tenantId): Query { return self::owned('role', $tenantId); }
    public static function rolePermissions(int $tenantId): Query { return self::owned('role_permission', $tenantId); }
    public static function memberRoles(int $tenantId): Query { return self::owned('member_role', $tenantId, 'assignment'); }
    public static function members(int $tenantId): Query { return self::owned('tenant_member', $tenantId, 'member'); }
    public static function nodeState(int $tenantId): Query { return self::owned('tenant_role_node_state', $tenantId); }
    public static function nodes(int $tenantId, bool $join = false): Query { return self::owned('tenant_role_node', $tenantId, $join ? 'selection' : null); }
    public static function apis(int $tenantId): Query { return self::owned('tenant_role_api', $tenantId); }
    public static function operations(int $tenantId, bool $join = false): Query { return self::owned('tenant_role_operation', $tenantId, $join ? 'selection' : null); }
    public static function licenses(int $tenantId, bool $join = false): Query { return self::owned('tenant_license', $tenantId, $join ? 'license' : null); }
    public static function menuPresentation(int $tenantId): Query { return self::owned('tenant_menu_presentation', $tenantId); }

    /** Native catalog lifecycle: rename one existing capability in every grant, not arbitrary tenant data. */
    public static function transferCapability(string $source, string $target): int
    {
        $pdo = Db::connect()->getPdo();
        if ($source === '' || $target === '' || $source === $target || !$pdo instanceof \PDO || !$pdo->inTransaction()) {
            throw new \LogicException('IDENTITY_CAPABILITY_TRANSFER_INVALID');
        }
        return Db::connect()->newQuery()->name('tenant_role_operation')
            ->where('capability_key', $source)->update(['capability_key' => $target]);
    }

    /** Instance authorization check for a plan reserved exclusively for a test tenant. */
    public static function tenantIdsForPlan(int $planId, bool $lock): array
    {
        if ($planId < 1) {
            throw new \InvalidArgumentException('A positive plan ID is required.');
        }
        return Db::connect()->newQuery()->name('tenant_license')->where('plan_id', $planId)
            ->lock($lock)->column('tenant_id');
    }

    /** Instance platform listing, bounded by the already paged tenant IDs. */
    public static function licensesForPage(array $tenantIds): Query
    {
        if ($tenantIds === [] || count($tenantIds) > 100
            || array_filter($tenantIds, static fn($id): bool => (int) $id < 1) !== []) {
            throw new \InvalidArgumentException('A bounded page of tenant IDs is required.');
        }
        $query = Db::connect()->newQuery()->name('tenant_license');
        if (!$query instanceof Query) {
            throw new \LogicException('IDENTITY_AUTHORIZATION_QUERY_DRIVER_UNSUPPORTED');
        }
        return $query->alias('license')->whereIn('license.tenant_id', $tenantIds);
    }

    private static function owned(string $table, int $tenantId, ?string $alias = null): Query
    {
        $scope = TenantScope::fromTrustedContext($tenantId, 'identity-authorization-storage');
        $query = Db::connect()->newQuery()->name($table);
        if (!$query instanceof Query) {
            throw new \LogicException('IDENTITY_AUTHORIZATION_QUERY_DRIVER_UNSUPPORTED');
        }
        if ($alias !== null) {
            $query->alias($alias);
        }
        return $query->where($alias === null ? 'tenant_id' : $alias . '.tenant_id', $scope->tenantId());
    }
}
