<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Authorization;

use PeanutAdmin\Modules\Identity\Authorization\Persistence\TenantAuthorizationRows;
use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Modules\Identity\Persistence\Model\MemberRole;
use PeanutAdmin\Modules\Identity\Persistence\Model\Role;
use think\facade\Db;

/** Stable built-in identities shared by native provisioning and runtime authorization. */
final class TenantSystemRoles
{
    public const OWNER = 'core.tenant-owner';
    public const SUPER_ADMIN = 'core.tenant-super-admin';
    public const MEMBER = 'core.tenant-member';

    public const DEFINITIONS = [
        self::SUPER_ADMIN => ['name' => '租户超级管理员', 'description' => '管理本租户套餐可授权的菜单、接口和操作。'],
        self::MEMBER => ['name' => '普通成员', 'description' => '使用工作台和作者明确开放的基础业务。'],
    ];

    /** @return array<string,int> */
    public static function createForNewTenant(int $tenantId, string $now): array
    {
        $store = new TenantRoleNodeGrantStore();
        $roles = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            $record = Role::where('tenant_id', $tenantId)->where('key', $key)->lock(true)->find();
            if ($record === null) {
                $roleId = (int) Role::insertGetId($definition + [
                    'tenant_id' => $tenantId, 'key' => $key, 'status' => 'active',
                    'is_builtin' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
            } else {
                $roleId = self::id($tenantId, $key);
            }
            if (TenantAuthorizationRows::nodeState($tenantId)->where('role_id', $roleId)->value('role_id') === null) {
                $store->initialize($tenantId, $roleId);
            }
            $roles[$key] = $roleId;
        }
        return $roles;
    }

    public static function id(int $tenantId, string $key): int
    {
        $id = Role::where('tenant_id', $tenantId)->where('key', $key)
            ->where('is_builtin', 1)->where('status', 'active')->value('id');
        if ($id === null) {
            throw AdminAccessException::conflict('TENANT_SYSTEM_ROLE_UNAVAILABLE', 'The tenant system role is unavailable.');
        }
        return (int) $id;
    }

    /** The caller already locked and validated the tenant and member. */
    public static function assign(int $tenantId, int $memberId, int $roleId, string $now, ?int $actorId = null): void
    {
        MemberRole::insert([
            'tenant_id' => $tenantId, 'tenant_member_id' => $memberId, 'role_id' => $roleId,
            'assigned_by_member_id' => $actorId, 'assigned_at' => $now,
        ]);
    }
}
