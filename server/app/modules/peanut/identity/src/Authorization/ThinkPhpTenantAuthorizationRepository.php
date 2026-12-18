<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Authorization;

use PeanutAdmin\Modules\Identity\Menu\MenuBindingRows;
use PeanutAdmin\Modules\Identity\Authorization\Persistence\TenantAuthorizationRows;
use JsonException;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PeanutAdmin\Modules\Identity\Contract\TenantAuthorizationQuery;
use PeanutAdmin\Modules\Identity\Persistence\Model\Account;
use PeanutAdmin\Modules\Identity\Persistence\Model\MemberRole;
use PeanutAdmin\Modules\Identity\Persistence\Model\Permission;
use PeanutAdmin\Modules\Identity\Persistence\Model\Role;
use PeanutAdmin\Modules\Identity\Persistence\Model\RolePermission;
use PeanutAdmin\Modules\Identity\Persistence\Model\Tenant;
use PeanutAdmin\Modules\Identity\Persistence\Model\TenantMember;
use PeanutAdmin\Modules\Identity\Persistence\Model\TenantSession;
use think\db\Raw;
use think\facade\Db;

final class ThinkPhpTenantAuthorizationRepository implements \PeanutAdmin\Kernel\Authorization\TenantAuthorizationRepository
{
    public function __construct(private readonly TenantEntitlementService $entitlements, private readonly TenantAuthorizationQuery $queries) {}

    public function permissionsForKeys(TenantContext $context, array $permissionKeys): \PeanutAdmin\Kernel\Authorization\EffectivePermissionSet
    {
        if ((new TenantRoleNodeGrantStore())->source($context->tenantId) === 'direct') {
            return new \PeanutAdmin\Kernel\Authorization\EffectivePermissionSet(
                app(TenantRoleNodeAuthorization::class)->grantedOperations($context, $permissionKeys),
            );
        }
        $keys = array_keys($this->queries->permissionGrants($context, $permissionKeys));
        $missingCore = array_values(array_intersect(CorePermissionCatalog::TENANT, array_diff($permissionKeys, $keys)));
        if ($missingCore !== []) {
            $owner = TenantMember::alias('member')
                ->join('tenant tenant', "tenant.id = member.tenant_id AND tenant.status = 'active'")
                ->join('member_role membership', 'membership.tenant_id = member.tenant_id AND membership.tenant_member_id = member.id')
                ->join('role role', "role.tenant_id = member.tenant_id AND role.id = membership.role_id AND role.status = 'active' AND role.is_builtin = 1")
                ->where('member.tenant_id', $context->tenantId)->where('member.id', $context->memberId)
                ->where('member.account_id', $context->accountId)->where('member.status', 'active')
                ->whereRaw('BINARY role.`key` = ?', ['core.tenant-owner'])->value('member.id') !== null;
            if ($owner) {
                $keys = [...$keys, ...$this->unregisteredOwnerKeys($context->tenantId, $missingCore)];
            }
        }
        return new \PeanutAdmin\Kernel\Authorization\EffectivePermissionSet($keys);
    }

    /** Native authority inputs only; the caller retains the existing permission decision. */
    public function readFence(TenantContext $context, array $permissionKeys, array $moduleKeys, bool $lock): string
    {
        return self::fenceDigest($this->fenceFacts($context, $permissionKeys, $moduleKeys, $lock));
    }

    public static function fenceDigest(array $facts): string
    {
        return hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** Keep the existing grant digest wire format when projecting full installation rows. */
    public static function installationFacts(array $rows): array
    {
        return [
            'packages' => array_map(static fn(array $r): array => [
                'module_key' => $r['module_key'], 'status' => $r['status'], 'revision' => $r['revision'],
            ], $rows),
            'installations' => array_map(static fn(array $r): array => [
                'module_key' => $r['module_key'], 'status' => $r['status'], 'revision' => $r['revision'],
                'installed_version' => $r['installed_version'], 'manifest_digest' => $r['manifest_digest'],
            ], $rows),
            'mapping' => array_map(static fn(array $r): array => [
                'module_key' => $r['module_key'], 'manifest_digest' => $r['manifest_digest'],
            ], $rows),
        ];
    }

    public function fenceFacts(TenantContext $context, array $permissionKeys, array $moduleKeys, bool $lock): array
    {
        if (count($permissionKeys) < 1 || count($permissionKeys) > 32 || count($moduleKeys) < 1 || count($moduleKeys) > 16) {
            throw new \InvalidArgumentException('IDENTITY_AUTHORIZATION_FENCE_INPUT_INVALID');
        }
        foreach ([...$permissionKeys, ...$moduleKeys] as $key) {
            if (!is_string($key) || preg_match('/^[a-z][a-z0-9_.-]{1,95}$/D', $key) !== 1) {
                throw new \InvalidArgumentException('IDENTITY_AUTHORIZATION_FENCE_INPUT_INVALID');
            }
        }
        $permissionKeys = array_values(array_unique($permissionKeys));
        $moduleKeys = array_values(array_unique($moduleKeys));
        sort($permissionKeys, SORT_STRING);
        sort($moduleKeys, SORT_STRING);
        $read = static fn($query): array => $query->lock($lock)->select()->toArray();
        // Package and installation now share the same unique module_key and lifecycle row.
        $installations = $read(Db::name('module_installation')->whereIn('module_key', $moduleKeys)
            ->field('module_key,status,revision,installed_version,manifest_digest')->order('module_key'));
        $facts = self::installationFacts($installations);
        $source = new TenantRoleNodeGrantStore();
        $direct = $source->source($context->tenantId) === 'direct';
        if ($lock) {
            try {
                app(TenantRoleNodeAuthorization::class)->lockTenantAuthorizationSources($context->tenantId);
            } catch (\PeanutAdmin\Kernel\Authorization\Application\AdminAccessException $exception) {
                throw new \DomainException('IDENTITY_AUTHORIZATION_PROOF_STALE', 0, $exception);
            }
        }
        $facts['tenant'] = $read(Tenant::where('id', $context->tenantId)->field('id,status,security_revision,authorization_revision'));
        if ($lock && ($source->source($context->tenantId, true) === 'direct') !== $direct) {
            throw new \DomainException('IDENTITY_AUTHORIZATION_PROOF_STALE');
        }
        $facts['account'] = $read(Account::where('id', $context->accountId)->field('id,status,security_revision'));
        $facts['member'] = $read(TenantMember::where('tenant_id', $context->tenantId)->where('id', $context->memberId)
            ->field('id,tenant_id,account_id,status,security_revision,authorization_revision'));
        $facts['memberships'] = $read(MemberRole::where('tenant_id', $context->tenantId)->where('tenant_member_id', $context->memberId)
            ->field('role_id')->order('role_id'));
        $roleIds = array_column($facts['memberships'], 'role_id');
        if (count($roleIds) > 64) {
            throw new \DomainException('IDENTITY_AUTHORIZATION_FENCE_ROLE_LIMIT');
        }
        $facts['roles'] = $read(Role::where('tenant_id', $context->tenantId)->whereIn('id', $roleIds)
            ->field('id,key,status,is_builtin,authorization_revision')->order('id'));
        if ($direct) {
            $facts += $this->directFenceFacts($context->tenantId, $roleIds, $permissionKeys, $read);
        } else {
            $facts['permissions'] = $read(Permission::whereIn('key', $permissionKeys)
                ->field('id,key,module_key,status')->order('id'));
            $facts['grants'] = $read(RolePermission::where('tenant_id', $context->tenantId)->whereIn('role_id', $roleIds)
                ->whereIn('permission_id', array_column($facts['permissions'], 'id'))
                ->field('role_id,permission_id')->order('role_id,permission_id'));
        }
        $facts['license'] = $this->entitlements->revisionFacts($context->tenantId, $lock, $direct);
        $sessionQuery = static fn() => TenantSession::where('tenant_id', $context->tenantId)
            ->where('account_id', $context->accountId)->where('tenant_member_id', $context->memberId)
            ->where('session_key', $context->sessionKey)->where('client_key', $context->clientKey);
        $facts['session'] = $read($sessionQuery()
            ->field('id,status,client_key,account_security_revision,tenant_security_revision,member_security_revision,idle_expires_at,absolute_expires_at'));
        $facts['session_current'] = $read($sessionQuery()->where('status', 'active')
            ->where('idle_expires_at', '>', new Raw('UTC_TIMESTAMP(3)'))
            ->where('absolute_expires_at', '>', new Raw('UTC_TIMESTAMP(3)'))->field('id'));

        return $facts;
    }

    /** Match the document fence's keyed grant projection with direct role and node relationships. */
    private function directFenceFacts(int $tenantId, array $roleIds, array $keys, callable $read): array
    {
        $nodes = $read(TenantAuthorizationRows::nodes($tenantId, true)
            ->join('system_menu menu', "menu.id = selection.menu_id AND menu.scope = 'tenant'")
            ->whereIn('selection.role_id', $roleIds)
            ->field('selection.role_id,menu.id,menu.key,menu.type,menu.module_key,menu.status,menu.is_disable,menu.route_path')
            ->order('selection.role_id,menu.id'));
        $menuIds = array_values(array_unique(array_column($nodes, 'id')));
        $bindingRows = $read(MenuBindingRows::visibleStates($tenantId)->whereIn('menu_id', $menuIds)
            ->field('menu_id,tenant_id,revision')->order('menu_id,tenant_id'));
        $bindings = [];
        foreach ($bindingRows as $row) {
            // Tenant overrides sort after corresponding defaults, even when explicitly empty.
            $bindings[$row['menu_id']] = $row;
        }
        $direct = $read(TenantAuthorizationRows::operations($tenantId, true)
            ->join('tenant_direct_operation operation', 'operation.capability_key = selection.capability_key')
            ->whereIn('selection.role_id', $roleIds)
            ->whereIn('operation.capability_key', $keys)
            ->field('selection.role_id,operation.capability_key,operation.module_key,operation.is_core')
            ->order('selection.role_id,operation.capability_key'));
        $nodeCapabilities = $read(Db::name('tenant_node_capability')->whereIn('menu_id', $menuIds)
            ->whereIn('capability_key', $keys)->field('menu_id,capability_key,module_key,is_core')
            ->order('menu_id,capability_key'));
        $permissions = [];
        $grants = [];
        foreach ($direct as $row) {
            $id = 'operation:' . $row['capability_key'];
            $permissions[$id] = ['id' => $id, 'key' => $row['capability_key'], 'module_key' => $row['module_key'], 'is_core' => $row['is_core']];
            $grants[] = ['role_id' => $row['role_id'], 'permission_id' => $id];
        }
        $byMenu = [];
        foreach ($nodeCapabilities as $row) {
            $id = 'node:' . $row['menu_id'] . ':' . $row['capability_key'];
            $permissions[$id] = ['id' => $id, 'key' => $row['capability_key'], 'module_key' => $row['module_key'], 'is_core' => $row['is_core']];
            $byMenu[$row['menu_id']][] = $id;
        }
        foreach ($nodes as $node) {
            foreach ($byMenu[$node['id']] ?? [] as $id) {
                $grants[] = ['role_id' => $node['role_id'], 'permission_id' => $id];
            }
        }

        return ['source' => 'direct', 'permissions' => array_values($permissions), 'grants' => $grants,
            'nodes' => $nodes, 'node_binding_revisions' => array_values($bindings)];
    }

    public function member(int $tenantId, int $memberId): ?array
    {
        $record = TenantMember::where('tenant_id', $tenantId)
            ->where('id', $memberId)
            ->field('id,display_name,status,primary_department_id')
            ->find();
        $row = $record?->toArray();

        return $row === null ? null : [
            'id' => (int) $row['id'],
            'display_name' => is_string($row['display_name']) ? $row['display_name'] : null,
            'status' => (string) $row['status'],
            'primary_department_id' => $row['primary_department_id'] === null
                ? null
                : (int) $row['primary_department_id'],
        ];
    }

    public function activeRoles(int $tenantId, int $memberId): array
    {
        $rows = TenantMember::alias('member')
            ->join(
                'member_role member_role',
                'member_role.tenant_id = member.tenant_id AND member_role.tenant_member_id = member.id',
            )
            ->join(
                'role role',
                "role.tenant_id = member_role.tenant_id AND role.id = member_role.role_id AND role.status = 'active'",
            )
            ->where('member.tenant_id', $tenantId)
            ->where('member.id', $memberId)
            ->where('member.status', 'active')
            ->field(['role.id', 'role.key', 'role.name', 'role.is_builtin'])
            ->order('role.key')
            ->order('role.id')
            ->select()
            ->toArray();

        return array_values(array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'key' => (string) $row['key'],
            'name' => (string) $row['name'],
            'is_builtin' => (int) $row['is_builtin'] === 1,
        ], $rows));
    }

    public function revision(int $tenantId, int $memberId): string
    {
        $tenantRecord = Tenant::where('id', $tenantId)
            ->field('status,authorization_revision')
            ->find();
        $tenant = $tenantRecord?->toArray();
        if ($tenant === null) {
            return hash('sha256', "missing:{$tenantId}:{$memberId}");
        }
        $memberRecord = TenantMember::where('tenant_id', $tenantId)
            ->where('id', $memberId)
            ->field('status,authorization_revision')
            ->find();
        $member = $memberRecord?->toArray();
        $roles = MemberRole::alias('member_role')
            ->join('role role', 'role.tenant_id = member_role.tenant_id AND role.id = member_role.role_id')
            ->where('member_role.tenant_id', $tenantId)
            ->where('member_role.tenant_member_id', $memberId)
            ->field('role.id,role.status,role.authorization_revision')
            ->order('role.id')
            ->select()
            ->toArray();
        $modules = $this->entitlements->revisionFacts($tenantId);

        try {
            return hash('sha256', json_encode([
                'tenant' => $tenant,
                'member' => $member,
                'roles' => $roles,
                'modules' => $modules,
            ], JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return hash('sha256', "invalid:{$tenantId}:{$memberId}");
        }
    }

    public function permissions(int $tenantId, int $memberId): \PeanutAdmin\Kernel\Authorization\EffectivePermissionSet
    {
        $tenantActive = Tenant::where('id', $tenantId)->where('status', 'active')->value('id');
        if ($tenantActive === null) {
            return new \PeanutAdmin\Kernel\Authorization\EffectivePermissionSet([]);
        }

        $roles = $this->activeRoles($tenantId, $memberId);
        $roleIds = array_column($roles, 'id');
        $isTenantOwner = false;
        foreach ($roles as $role) {
            $isTenantOwner = $isTenantOwner
                || ($role['key'] === 'core.tenant-owner' && $role['is_builtin'] === true);
        }
        if ((new TenantRoleNodeGrantStore())->source($tenantId) === 'legacy') {
            $keys = array_keys($this->queries->legacyMemberGrants($tenantId, $memberId));
            if ($isTenantOwner) {
                $keys = [...$keys, ...$this->unregisteredOwnerKeys($tenantId, array_diff(CorePermissionCatalog::TENANT, $keys))];
            }
            return new \PeanutAdmin\Kernel\Authorization\EffectivePermissionSet($keys);
        }

        $ceiling = $this->entitlements->permissionKeys($tenantId);
        $permissions = [];
        if ($roleIds !== []) {
            $permissions = RolePermission::alias('role_permission')
                ->join('permission permission', "permission.id = role_permission.permission_id AND permission.status = 'active'")
                ->where('role_permission.tenant_id', $tenantId)
                ->whereIn('role_permission.role_id', $roleIds)
                ->whereNotLike('permission.key', 'platform.%')
                ->whereIn('permission.key', $ceiling)
                ->distinct(true)
                ->order('permission.key')
                ->column('permission.key');
        }

        if ($isTenantOwner) {
            $permissions = [...$permissions, ...array_intersect(CorePermissionCatalog::TENANT, $ceiling)];
        }

        return new \PeanutAdmin\Kernel\Authorization\EffectivePermissionSet(array_map('strval', $permissions));
    }

    /** Historical owner keys missing from the catalog remain bounded by the commercial ceiling. */
    private function unregisteredOwnerKeys(int $tenantId, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $missing = array_diff($keys, Permission::whereIn('key', $keys)->column('key'));
        return $missing === [] ? [] : array_values(array_intersect($missing, $this->entitlements->permissionKeys($tenantId)));
    }
}
