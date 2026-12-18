<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Menu;

use think\db\Query;
use think\facade\Db;

/** Menu bindings belong to an exact tenant or the instance default (owner zero). */
final class MenuBindingRows
{
    public static function state(int $owner, bool $join = false): Query
    {
        return self::owners('menu_api_binding_state', [$owner], $join ? 'state' : null);
    }

    public static function edges(int $owner): Query
    {
        return self::owners('menu_api_binding', [$owner]);
    }

    /** An effective tenant read can see only its own rows and the default rows. */
    public static function visibleStates(?int $tenantId): Query
    {
        return self::owners('menu_api_binding_state', self::visibleOwners($tenantId));
    }

    public static function visibleEdges(?int $tenantId, bool $join = false): Query
    {
        return self::owners('menu_api_binding', self::visibleOwners($tenantId), $join ? 'binding' : null);
    }

    private static function visibleOwners(?int $tenantId): array
    {
        if ($tenantId !== null && $tenantId < 1) {
            throw new \InvalidArgumentException('A positive tenant ID is required.');
        }
        return $tenantId === null ? [0] : [0, $tenantId];
    }

    private static function owners(string $table, array $owners, ?string $alias = null): Query
    {
        if (min($owners) < 0) {
            throw new \InvalidArgumentException('Invalid menu binding owner.');
        }
        $query = Db::connect()->newQuery()->name($table);
        if (!$query instanceof Query) {
            throw new \LogicException('IDENTITY_MENU_QUERY_DRIVER_UNSUPPORTED');
        }
        if ($alias !== null) {
            $query->alias($alias);
        }
        $column = $alias === null ? 'tenant_id' : $alias . '.tenant_id';
        return count($owners) === 1 ? $query->where($column, $owners[0]) : $query->whereIn($column, $owners);
    }
}
