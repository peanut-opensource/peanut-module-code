<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Authorization;

use PeanutAdmin\Modules\Identity\Authorization\Persistence\TenantAuthorizationRows;
use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use think\facade\Db;

final class TenantRoleNodeGrantStore
{
    public function source(int $tenantId, bool $lock = false): string
    {
        // Old installed schemas have no selector. After the native migration,
        // each tenant stays legacy until its validated cutover selects direct.
        $row = Db::name('tenant')->where('id', $tenantId)->lock($lock)->find();
        $source = $row !== null && array_key_exists('role_authorization_source', $row) ? $row['role_authorization_source'] : 'legacy';
        if (!in_array($source, ['legacy', 'direct'], true)) {
            throw AdminAccessException::conflict('TENANT_AUTHORIZATION_SOURCE_INVALID', 'Invalid tenant authorization source.');
        }
        return $source;
    }

    /** @return list<string> */
    public function nodeKeys(int $tenantId, int $roleId): array
    {
        if (!TenantAuthorizationRows::nodeState($tenantId)->where('role_id', $roleId)->find()) {
            throw AdminAccessException::conflict('TENANT_ROLE_NODES_NOT_MIGRATED', 'This role has no direct node assignment.');
        }

        return $this->selectedNodes($tenantId, $roleId)->order('menu.key')->column('menu.key');
    }

    /** @param list<string> $keys @return list<int> */
    public function nodeIds(int $tenantId, int $roleId, array $keys): array
    {
        return $keys === [] ? [] : array_map('intval', $this->selectedNodes($tenantId, $roleId)
            ->whereIn('menu.key', $keys)->column('menu.id'));
    }

    private function selectedNodes(int $tenantId, int $roleId): \think\db\Query
    {
        return TenantAuthorizationRows::nodes($tenantId, true)
            ->join('system_menu menu', "menu.id = selection.menu_id AND menu.scope = 'tenant'")
            ->where('selection.role_id', $roleId);
    }

    /** @param list<int> $nodeIds */
    public function replace(int $tenantId, int $roleId, array $nodeIds): void
    {
        $scope = ['tenant_id' => $tenantId, 'role_id' => $roleId];
        TenantAuthorizationRows::nodes($tenantId)->where('role_id', $roleId)->delete();
        foreach (array_chunk($nodeIds, 200) as $chunk) {
            TenantAuthorizationRows::nodes($tenantId)->insertAll(array_map(
                static fn(int $id): array => $scope + ['menu_id' => $id],
                $chunk,
            ));
        }
    }

    public function initialize(int $tenantId, int $roleId): void
    {
        TenantAuthorizationRows::nodeState($tenantId)->insert(['tenant_id' => $tenantId, 'role_id' => $roleId]);
    }

    /** @return list<string> */
    public function apiIds(int $tenantId, int $roleId): array
    {
        return TenantAuthorizationRows::apis($tenantId)->where('role_id', $roleId)
            ->order('api_id')->column('api_id');
    }

    /** @param list<string> $apiIds */
    public function replaceApis(int $tenantId, int $roleId, array $apiIds): void
    {
        $scope = ['tenant_id' => $tenantId, 'role_id' => $roleId];
        TenantAuthorizationRows::apis($tenantId)->where('role_id', $roleId)->delete();
        foreach (array_chunk($apiIds, 200) as $chunk) {
            TenantAuthorizationRows::apis($tenantId)->insertAll(array_map(
                static fn(string $id): array => $scope + ['api_id' => $id],
                $chunk,
            ));
        }
    }
}
