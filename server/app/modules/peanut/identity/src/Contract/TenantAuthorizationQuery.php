<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Contract;

use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Modules\Identity\Authorization\CorePermissionCatalog;
use PeanutAdmin\Modules\Identity\Authorization\LegacyPlanMenuEntitlements;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PeanutAdmin\Modules\Identity\Contract\Dto\TenantMemberSummary;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeAuthorization;
use PeanutAdmin\Modules\Identity\Authorization\TenantBaseLicense;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeGrantStore;
use PeanutAdmin\Modules\Identity\Persistence\Model\MemberRole;
use PeanutAdmin\Modules\Identity\Persistence\Model\Permission;
use PeanutAdmin\Modules\Identity\Persistence\Model\RolePermission;
use PeanutAdmin\Modules\Identity\Persistence\Model\Tenant;
use think\facade\Db;

/** 公开授权投影；每次独立调用读取当前原生授权。 */
final readonly class TenantAuthorizationQuery
{
    public function __construct(private TenantMemberDirectory $members, private CompiledModuleRegistry $registry) {}

    /**
     * Requested-key grants read current authority; deployment qualification remains with the caller.
     * @param list<mixed> $permissionKeys
     * @return array<string,array{key:string,module_key:string|null,status:string}>
     */
    public function permissionGrants(TenantContext $context, array $permissionKeys): array
    {
        $keys = $this->requestedKeys($permissionKeys);
        return $keys === [] ? [] : $this->readPermissionGrants($context, $keys);
    }

    /**
     * Read a recipient's own grants in the authenticated actor's tenant, without a recipient session.
     * Null denotes an invalid actor or unavailable recipient. Missing keys have no grant.
     * @param list<mixed> $permissionKeys
     * @return array<string,array{key:string,module_key:string|null,status:string}>|null
     */
    public function memberPermissionGrants(TenantContext $actor, int $memberId, array $permissionKeys): ?array
    {
        $keys = $this->requestedKeys($permissionKeys);
        $member = $this->members->activeMember($actor, $memberId);
        if ($member === null) {
            return null;
        }
        return $keys === [] ? [] : $this->readPermissionGrants($member, $keys);
    }

    /** @param list<mixed> $permissionKeys @return list<string> */
    private function requestedKeys(array $permissionKeys): array
    {
        foreach ($permissionKeys as $key) {
            if (!is_string($key) || $key === '') {
                throw new \InvalidArgumentException('PERMISSION_KEY_INVALID');
            }
        }
        return array_values(array_unique($permissionKeys));
    }

    /** Current effective member grants for a versioned snapshot; never grants deployment admission.
     * @return array<string,array{key:string,module_key:string|null,status:string}>
     */
    public function permissionSnapshot(TenantContext $context): array
    {
        return $this->readPermissionGrants($context, null);
    }

    /** @param null|list<string> $permissionKeys */
    private function readPermissionGrants(TenantContext|TenantMemberSummary $context, ?array $permissionKeys): array
    {
        if ((new TenantRoleNodeGrantStore())->source($context->tenantId) === 'direct') {
            return app(TenantRoleNodeAuthorization::class)->operationGrants($context, $permissionKeys);
        }
        return $this->legacyMemberGrants($context->tenantId, $context->memberId, $permissionKeys, $context->accountId);
    }

    /** Menu presentation retains the role gate on every ancestor, even a structural parent outside the plan. */
    public function legacyMenuRoleKeys(TenantContext $actor): array
    {
        return array_keys($this->legacyRoleGrants($actor->tenantId, $actor->memberId, $actor->accountId));
    }

    /** Named operations require both the member's own grant and its effective plan ceiling. */
    public function legacyMemberGrants(int $tenantId, int $memberId, ?array $keys = null, ?int $accountId = null): array
    {
        $raw = $this->legacyRoleGrants($tenantId, $memberId, $accountId);
        if ($raw === [] || $keys === []) {
            return [];
        }
        $entitlements = app(TenantEntitlementService::class);
        $licenses = $entitlements->licenses($tenantId);
        $modules = $entitlements->deployedModuleKeys();
        $allowed = (new LegacyPlanMenuEntitlements($this->registry))->permissions($licenses, $modules, memberKeys: array_keys($raw));
        if ($keys !== null) {
            $allowed = array_intersect($allowed, $keys);
        }
        return array_intersect_key($raw, array_flip($allowed));
    }

    /** Native role grants before any commercial ceiling. Only use them as inputs to that ceiling. */
    private function legacyRoleGrants(int $tenantId, int $memberId, ?int $accountId, ?array $keys = null): array
    {
        $rows = Permission::alias('permission')
            ->join('tenant_member member', "member.status = 'active'")
            ->join('tenant tenant', "tenant.id = member.tenant_id AND tenant.status = 'active'")
            ->join('member_role membership', 'membership.tenant_id = tenant.id AND membership.tenant_member_id = member.id')
            ->join('role role', "role.tenant_id = tenant.id AND role.id = membership.role_id AND role.status = 'active'")
            ->leftJoin('role_permission binding', 'binding.tenant_id = tenant.id AND binding.role_id = role.id AND binding.permission_id = permission.id')
            ->where('member.tenant_id', $tenantId)->where('member.id', $memberId)
            ->when($accountId !== null, static fn($query) => $query->where('member.account_id', $accountId))
            ->when($keys !== null, static fn($query) => $query->whereIn('permission.key', $keys))
            ->where('permission.status', 'active')->whereNotLike('permission.key', 'platform.%')
            ->where(static function ($query): void {
                $query->pk('id')->whereNotNull('binding.permission_id')->whereOr(static function ($owner): void {
                    $owner->pk('id')->whereRaw('BINARY role.`key` = ?', ['core.tenant-owner'])->where('role.is_builtin', 1)
                        ->whereRaw('BINARY permission.`key` IN (' . implode(',', array_fill(0, count(CorePermissionCatalog::TENANT), '?')) . ')', CorePermissionCatalog::TENANT);
                });
            })->field('permission.key,permission.module_key,permission.status')->distinct(true)->order('permission.key')->select()->toArray();
        return array_column($rows, null, 'key');
    }

    /** Legacy bundle bindings remain necessary; configured plans additionally require an owned bound node. */
    public function legacyApiKeys(TenantContext $actor, array $endpoint, array $primary): array
    {
        if ($primary === []) {
            return [];
        }
        if (TenantBaseLicense::coversApi($endpoint)) {
            $raw = $this->legacyRoleGrants($actor->tenantId, $actor->memberId, $actor->accountId, $primary);
            return array_values(array_intersect($primary, array_keys($raw), [TenantBaseLicense::WORKBENCH_CAPABILITY]));
        }
        $entitlements = app(TenantEntitlementService::class);
        $licenses = $entitlements->licenses($actor->tenantId);
        $modules = $entitlements->deployedModuleKeys();
        $ceiling = new LegacyPlanMenuEntitlements($this->registry);
        $gates = $ceiling->configuredApiNodePermissions($actor->tenantId, $licenses, $modules, $endpoint);
        $raw = $this->legacyRoleGrants($actor->tenantId, $actor->memberId, $actor->accountId,
            array_values(array_unique([...$primary, ...array_filter($gates)])));
        $owned = array_values(array_intersect($primary, array_keys($raw)));
        $owned = array_values(array_filter($owned, static function (string $key) use ($raw, $modules): bool {
            $owner = $raw[$key]['module_key'];
            return ($owner === 'core' && in_array($key, CorePermissionCatalog::TENANT, true))
                || in_array($owner, ['peanut.admin', 'instance.tenant', ...$modules], true);
        }));
        if ($owned === []) {
            return [];
        }
        foreach ($gates as $gate) {
            if ($gate === null || isset($raw[$gate])) {
                return $owned;
            }
        }
        return $ceiling->oldApiKeys($licenses, $modules, $endpoint, $owned);
    }

    public function legacyMenuKeys(int $tenantId): array
    {
        $entitlements = app(TenantEntitlementService::class);
        $licenses = $entitlements->licenses($tenantId);
        $modules = $entitlements->deployedModuleKeys();
        return (new LegacyPlanMenuEntitlements($this->registry))->menuKeys($licenses, $modules);
    }

    /** @param list<string> $moduleKeys @return list<string> */
    public function registeredPermissionKeys(array $moduleKeys): array
    {
        return array_values(array_map('strval', Permission::where('status', 'active')
            ->whereIn('module_key', array_values(array_unique($moduleKeys)))
            ->distinct(true)->order('key')->column('key')));
    }

    /**
     * 只读取调用方已选菜单引用的定义元数据；不存在与停用必须区分，不授予人员权限。
     * 以有界批次查询；数据库负责引用相等性，避免大小写/排序规则差异把停用定义误判成未登记。
     * 输入键映射到规范键；缺失项为空缺，存储失败原样传播，不返回SQL或查询对象。
     * @param list<mixed> $permissionKeys
     * @return array<string,array{key:string,module_key:string|null,status:string}>
     */
    public function permissionStates(array $permissionKeys): array
    {
        foreach ($permissionKeys as $key) {
            if (!is_string($key) || $key === '') {
                throw new \InvalidArgumentException('PERMISSION_KEY_INVALID');
            }
        }
        $states = [];
        if ($permissionKeys === []) {
            return $states;
        }
        $table = (new Permission())->getTable();
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) !== 1) {
            throw new \LogicException('PERMISSION_TABLE_INVALID');
        }
        foreach (array_chunk(array_values(array_unique($permissionKeys)), 500) as $keys) {
            $references = implode(' UNION ALL ', array_fill(0, count($keys), 'SELECT ? AS input_key'));
            // Fixed owner-side join; every caller value is bound, never interpolated into SQL.
            $rows = Db::query('SELECT selected.input_key, permission.`key`, permission.module_key, permission.status ' // @phpstan-ignore peanut.rawDbQuery (Only the global permission catalog is queried; every requested permission key is bound.)
                . 'FROM (' . $references . ') selected JOIN `' . $table . '` permission '
                . 'ON permission.`key` = selected.input_key ORDER BY permission.`key`', $keys);
            foreach ($rows as $row) {
                $states[(string) $row['input_key']] = [
                    'key' => (string) $row['key'],
                    'module_key' => $row['module_key'] === null ? null : (string) $row['module_key'],
                    'status' => (string) $row['status'],
                ];
            }
        }
        ksort($states, SORT_STRING);
        return $states;
    }

    /** @return list<string> */
    public function applicationPermissionKeys(TenantContext $context): array
    {
        if ((new TenantRoleNodeGrantStore())->source($context->tenantId) === 'direct') {
            return array_keys(array_filter(app(TenantRoleNodeAuthorization::class)->operationGrants($context, null),
                static fn(array $grant): bool => in_array($grant['module_key'], ['peanut.admin', 'instance.tenant'], true)));
        }
        if ($this->members->current($context) === null) {
            return [];
        }
        return array_values(array_map('strval', Tenant::alias('tenant')
            ->join('tenant_member member', "member.tenant_id=tenant.id AND member.status='active'")
            ->join('member_role membership', 'membership.tenant_id=tenant.id AND membership.tenant_member_id=member.id')
            ->join('role role', "role.tenant_id=tenant.id AND role.id=membership.role_id AND role.status='active'")
            ->join('role_permission binding', 'binding.tenant_id=tenant.id AND binding.role_id=role.id')
            ->join('permission permission', "permission.id=binding.permission_id AND permission.module_key IN ('peanut.admin','instance.tenant') AND permission.status='active'")
            ->where('tenant.id', $context->tenantId)->where('tenant.status', 'active')->where('member.id', $context->memberId)
            ->distinct(true)->order('permission.key')->column('permission.key')));
    }

    public function isTenantOwner(TenantContext $context): bool
    {
        if ($this->members->current($context) === null) {
            return false;
        }
        return MemberRole::alias('membership')
            ->join('role role', "role.tenant_id=membership.tenant_id AND role.id=membership.role_id AND role.`key`='core.tenant-owner' AND role.is_builtin=1 AND role.status='active'")
            ->where('membership.tenant_id', $context->tenantId)
            ->where('membership.tenant_member_id', $context->memberId)
            ->value('membership.tenant_member_id') !== null;
    }

    /** @return list<array{id:int,key:string,name:string,is_builtin:bool}> */
    public function roles(int $tenantId, int $memberId): array
    {
        $rows = MemberRole::alias('membership')
            ->join('role role', "role.tenant_id=membership.tenant_id AND role.id=membership.role_id AND role.status='active'")
            ->where('membership.tenant_id', $tenantId)
            ->where('membership.tenant_member_id', $memberId)
            ->field('role.id,role.key,role.name,role.is_builtin')
            ->order('role.key')->order('role.id')->select()->toArray();

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'key' => (string) $row['key'],
            'name' => (string) $row['name'],
            'is_builtin' => (int) $row['is_builtin'] === 1,
        ], $rows);
    }

    public function roleMemberCount(int $tenantId, int $roleId): int
    {
        return MemberRole::where('tenant_id', $tenantId)->where('role_id', $roleId)->count();
    }

    /**
     * Counts include roles without memberships, using the same membership semantics as roleMemberCount().
     * @param array<array-key,mixed> $roleIds
     * @return array<int,int>
     */
    public function batchRoleMemberCounts(int $tenantId, array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }
        foreach ($roleIds as $roleId) {
            if (!is_int($roleId) || $roleId < 1) {
                throw new \InvalidArgumentException('ROLE_ID_INVALID');
            }
        }
        $counts = array_fill_keys(array_values(array_unique($roleIds)), 0);
        $rows = MemberRole::where('tenant_id', $tenantId)->whereIn('role_id', array_keys($counts))
            ->field('role_id')->fieldRaw('COUNT(*) AS member_count')->group('role_id')->select()->toArray();
        foreach ($rows as $row) {
            $counts[(int) $row['role_id']] = (int) $row['member_count'];
        }
        return $counts;
    }

    public function permissionAssigned(string $permission): bool
    {
        return RolePermission::alias('role_permission')
            ->join('permission permission', 'permission.id = role_permission.permission_id')
            ->where('permission.key', $permission)->count() > 0;
    }
}
