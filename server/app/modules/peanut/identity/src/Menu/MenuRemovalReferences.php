<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Menu;

use think\facade\Db;

/** Reads the configured dependencies of canonical menus for the two removal paths. */
final class MenuRemovalReferences
{
    /**
     * @param list<int|string> $menuIds
     * @param list<string> $platformKeys
     * @return array<string,list<array<string,mixed>>>
     */
    public static function read(array $menuIds, array $platformKeys = [], bool $lock = false): array
    {
        if ($menuIds === []) {
            return [];
        }
        $tables = array_fill_keys(Db::connect()->getTables(), true);
        $references = [];
        foreach ([
            'menu_api_binding_state' => ['menu_id', 'tenant_id'],
            'menu_api_binding' => ['menu_id', 'tenant_id', 'api_id'],
            'tenant_role_node' => ['menu_id', 'tenant_id', 'role_id'],
            'tenant_node_capability' => ['menu_id', 'capability_key'],
            'platform_role_node' => ['node_key', 'platform_role_id'],
        ] as $table => $fields) {
            $platform = $table === 'platform_role_node';
            $ids = $platform ? $platformKeys : $menuIds;
            if ($ids === []) {
                continue;
            }
            // Instance lifecycle dependency check, bounded to the exact catalog
            // objects and fixed relation projection above, across all owners.
            $query = Db::connect()->newQuery()->name($table)->whereIn($fields[0], $ids);
            if (isset($tables[$query->getTable()])) {
                $references[$table] = $query->field($fields)->lock($lock)->select()->toArray();
            }
        }
        return $references;
    }
}
