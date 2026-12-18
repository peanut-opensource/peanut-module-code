<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Platform\Authorization;

use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use think\facade\Db;

/**
 * Identity-owned role/node/API source. Staging and active reads use these same
 * normalized relations; legacy permission grants are never written alongside them.
 * The only switch is the global Platform source row, never a role-level fallback.
 */
final class PlatformRoleDirectGrantStore
{
    private static bool $sourceTablePreviouslyVerified = false;

    public function source(bool $lock = false): string
    {
        // Adopting source does not authorize a schema migration on the active
        // development DB. Legacy remains the single source until migration.
        // Once observed, loss of the source table never silently reactivates
        // legacy privileges; it fails at the next source query.
        if (!self::$sourceTablePreviouslyVerified) {
            $tables = $this->sourceTables();
            if (!isset($tables['pa_platform_role_authorization_source'])) {
                foreach ([
                    'pa_platform_role_direct_state',
                    'pa_platform_role_node',
                    'pa_platform_role_node_api',
                ] as $directTable) {
                    if (isset($tables[$directTable])) {
                        throw AdminAccessException::conflict(
                            'PLATFORM_AUTHORIZATION_SOURCE_INVALID',
                            'Direct relations without their source cannot fall back to legacy grants.',
                        );
                    }
                }
                return 'legacy';
            }
            self::$sourceTablePreviouslyVerified = true;
        }
        $query = Db::name('platform_role_authorization_source')->where('id', 1);
        if ($lock) {
            $query->lock(true);
        }
        $mode = $query->value('mode');
        if (!in_array($mode, ['legacy', 'direct'], true)) {
            throw AdminAccessException::conflict('PLATFORM_AUTHORIZATION_SOURCE_INVALID', 'Platform authorization source is not initialized.');
        }
        return $mode;
    }

    /** Fail closed before every direct write on an application without the isolated migration. */
    public function assertReady(): void
    {
        $tables = $this->sourceTables();
        foreach ([
            'pa_platform_role_authorization_source',
            'pa_platform_role_direct_state',
            'pa_platform_role_node',
            'pa_platform_role_node_api',
        ] as $required) {
            if (!isset($tables[$required])) {
                throw AdminAccessException::conflict(
                    'PLATFORM_DIRECT_SCHEMA_NOT_READY',
                    'Direct-role storage is not installed; existing roles remain under legacy authorization.',
                );
            }
        }
    }

    /** @return array<string,true> */
    private function sourceTables(): array
    {
        $connection = Db::connect();
        $driver = $connection->getConfig('type');
        if ($driver === 'mysql') {
            $tables = $connection->getTables();
        } elseif ($driver === 'sqlite') {
            // The isolated test driver must ignore temporary shadow tables.
            $tables = $connection->newQuery()->table('sqlite_master')->where('type', 'table')->column('name');
        } else {
            throw AdminAccessException::conflict('PLATFORM_AUTHORIZATION_SOURCE_INVALID', 'Unsupported authorization database.');
        }
        return array_fill_keys(array_values(array_intersect($tables, [
            'pa_platform_role_authorization_source',
            'pa_platform_role_direct_state',
            'pa_platform_role_node',
            'pa_platform_role_node_api',
        ])), true);
    }

    /**
     * The server's current registered nodes AND the live API/bundle and menu facts
     * contribute to the save precondition; role revision alone cannot freeze these.
     * Call inside the writer's database transaction.
     *
     * @param list<array<string,mixed>> $nodes
     */
    public function catalogDigest(array $nodes, bool $lock = false, bool $includeLegacy = true): string
    {
        $apis = Db::name('system_api')->where('audience', 'platform')->order('id');
        $menus = Db::name('system_menu')->where('scope', 'platform')->order('key');
        if ($lock) {
            $apis->lock(true);
            $menus->lock(true);
        }
        $canonical = ['nodes' => $nodes, 'apis' => $apis->select()->toArray(), 'menus' => $menus->select()->toArray()];
        if ($includeLegacy) {
            $bindings = Db::name('permission_api')->alias('binding')
                ->join('system_api api', 'api.id = binding.api_id')
                ->where('api.audience', 'platform')
                ->field('binding.permission_id,binding.api_id')
                ->order('binding.permission_id,binding.api_id');
            $permissions = Db::name('permission')->whereLike('key', 'platform.%')->order('id');
            if ($lock) {
                $bindings->lock(true);
                $permissions->lock(true);
            }
            $menuRows = $canonical['menus'];
            unset($canonical['menus']);
            $canonical += ['permission_api' => $bindings->select()->toArray(),
                'permissions' => $permissions->select()->toArray(), 'menus' => $menuRows];
        }

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Only a server-side resolver may supply the complete registered node graph.
     * This also validates the exact per-role selection after source resolution.
     *
     * @param array<string,mixed> $resolved
     * @param array<array-key,mixed> $selected
     * @return array<string,list<string>>
     */
    public function selectedNodes(array $resolved, int $roleId, int $revision, array $selected): array
    {
        $expected = [['role_id' => $roleId, 'expected_revision' => $revision, 'node_keys' => $selected]];
        if (($resolved['role_ids'] ?? null) !== [$roleId] ||
            ($resolved['role_assignments'] ?? null) !== $expected ||
            !is_array($resolved['nodes'] ?? null) || !array_is_list($resolved['nodes'])) {
            throw AdminAccessException::invalid('PLATFORM_ROLE_NODE_SOURCE_INVALID', 'The current registered source did not resolve the role selection.');
        }
        $known = [];
        foreach ($resolved['nodes'] as $node) {
            if (!is_array($node) || !is_string($node['key'] ?? null) ||
                !in_array($node['type'] ?? null, ['group', 'page', 'action', 'operation'], true) ||
                !is_array($node['api_ids'] ?? null) || isset($known[$node['key']])) {
                throw AdminAccessException::invalid('PLATFORM_ROLE_NODE_SOURCE_INVALID', 'Registered node graph is invalid.');
            }
            $known[$node['key']] = $node;
        }
        if (count($selected) !== count(array_unique($selected)) || count($selected) > 200) {
            throw AdminAccessException::invalid('PLATFORM_ROLE_NODES_INVALID', 'The role node selection is invalid.');
        }
        $result = [];
        foreach ($selected as $key) {
            if (!is_string($key)) {
                throw AdminAccessException::invalid('PLATFORM_ROLE_NODES_INVALID', 'The role node selection is invalid.');
            }
            $node = $known[$key] ?? null;
            if ($node === null ||
                ($node['type'] === 'group' && $node['api_ids'] === [])) {
                throw AdminAccessException::invalid('PLATFORM_ROLE_NODE_NOT_REGISTERED', 'Selected node is not an assignable registered Platform node.');
            }
            if (count($node['api_ids']) !== count(array_unique($node['api_ids']))) {
                throw AdminAccessException::invalid('PLATFORM_ROLE_NODE_SOURCE_INVALID', 'Duplicate node API association.');
            }
            foreach ($node['api_ids'] as $apiId) {
                if (!is_string($apiId) || preg_match('/^[a-f0-9]{64}$/D', $apiId) !== 1) {
                    throw AdminAccessException::invalid('PLATFORM_ROLE_NODE_SOURCE_INVALID', 'Invalid registered API identity.');
                }
            }
            $result[$key] = $node['api_ids'];
        }

        return $result;
    }

    /**
     * @param array<string,list<string>> $nodes
     * @param list<string> $approvedKeys
     * @param list<string> $auxiliaryKeys
     */
    public function save(int $roleId, int $revision, array $nodes, array $approvedKeys, array $auxiliaryKeys, string $digest, string $now): void
    {
        Db::name('platform_role_node_api')->where('platform_role_id', $roleId)->delete();
        Db::name('platform_role_node')->where('platform_role_id', $roleId)->delete();
        Db::name('platform_role_direct_state')->where('platform_role_id', $roleId)->delete();
        $auxiliaryKeys = array_values(array_unique($auxiliaryKeys));
        sort($auxiliaryKeys, SORT_STRING);
        $approvedKeys = array_values(array_unique($approvedKeys));
        sort($approvedKeys, SORT_STRING);
        Db::name('platform_role_direct_state')->insert([
            'platform_role_id' => $roleId,
            'role_revision' => $revision,
            'explicit_empty' => $nodes === [] ? 1 : 0,
            'approved_permission_keys_json' => json_encode($approvedKeys, JSON_THROW_ON_ERROR),
            'auxiliary_permission_keys_json' => json_encode($auxiliaryKeys, JSON_THROW_ON_ERROR),
            'catalog_sha256' => $digest,
            'updated_at' => $now,
        ]);
        $nodeRows = [];
        $apiRows = [];
        foreach ($nodes as $key => $apiIds) {
            $nodeRows[] = ['platform_role_id' => $roleId, 'node_key' => $key];
            foreach ($apiIds as $apiId) {
                $apiRows[] = ['platform_role_id' => $roleId, 'node_key' => $key, 'api_id' => $apiId];
            }
        }
        foreach (array_chunk($nodeRows, 200) as $chunk) {
            Db::name('platform_role_node')->insertAll($chunk);
        }
        foreach (array_chunk($apiRows, 200) as $chunk) {
            Db::name('platform_role_node_api')->insertAll($chunk);
        }
    }

    /**
     * The explicit selected API set is projected through current registered
     * bundles only at the time of a privileged source write. The resulting key
     * list is frozen in the same direct role state, not re-invented on reads.
     *
     * @param list<string> $apiIds
     * @return list<string>
     */
    public function approvedHttpKeys(array $apiIds): array
    {
        if ($apiIds === []) {
            return [];
        }
        $selected = array_fill_keys($apiIds, true);
        $rows = Db::name('permission_api')->alias('binding')
            ->join('permission permission', 'permission.id = binding.permission_id')
            ->where('permission.status', 'active')->whereLike('permission.key', 'platform.%')
            ->field('permission.key,binding.api_id')->select()->toArray();
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row['key']][$row['api_id']] = true;
        }
        $approved = [];
        foreach ($byKey as $key => $bindings) {
            if (array_diff_key($bindings, $selected) === []) {
                $approved[] = $key;
            }
        }
        sort($approved, SORT_STRING);
        return $approved;
    }

    /**
     * Resolve active role selections against the current menu/API relations.
     * Route-declared named capabilities are derived from those same exact grants.
     *
     * @return array{status:?string,account_id:?int,roles:array<int,array<string,mixed>>}
     */
    public function roleFacts(int $operatorId): array
    {
        $rows = Db::name('platform_operator')->alias('operator')
            ->leftJoin('platform_operator_role membership', 'membership.platform_operator_id = operator.id')
            ->leftJoin('platform_role role', 'role.id = membership.platform_role_id')
            ->leftJoin('platform_role_direct_state state', 'state.platform_role_id = role.id AND state.role_revision = role.revision')
            ->where('operator.id', $operatorId)
            ->field('operator.status AS operator_status,operator.account_id,role.id AS role_id,role.key AS role_key,role.status AS role_status,role.is_builtin,role.revision,state.platform_role_id AS direct_state_id')
            ->order('role.id')->select()->toArray();
        if ($rows === []) {
            return ['status' => null, 'account_id' => null, 'roles' => []];
        }
        $status = $rows[0]['operator_status'];
        $roles = [];
        $revisions = [];
        foreach ($rows as $row) {
            if ($row['role_id'] !== null && $status === 'active' && $row['role_status'] === 'active'
                && ($row['direct_state_id'] !== null || $row['role_key'] !== 'platform.bootstrap-owner' || (int) $row['is_builtin'] !== 1)) {
                $revisions[(int) $row['role_id']] = (int) $row['revision'];
            }
        }
        $grants = $this->liveRoleGrantsBatch($revisions);
        foreach ($rows as $row) {
            if ($row['role_id'] === null) {
                continue;
            }
            $roleId = (int) $row['role_id'];
            $active = $status === 'active' && $row['role_status'] === 'active';
            $roles[$roleId] = [
                'status' => $row['role_status'],
                'permission_keys' => $grants[$roleId]['permission_keys'] ?? [],
                'api_ids' => $grants[$roleId]['api_ids'] ?? [],
                'prerequisite_keys' => $grants[$roleId]['prerequisite_keys'] ?? [],
                'unresolved_grant' => false,
                'owner_dynamic' => $active && $row['role_key'] === 'platform.bootstrap-owner' && (int) $row['is_builtin'] === 1,
            ];
        }
        return ['status' => $status, 'account_id' => (int) $rows[0]['account_id'], 'roles' => $roles];
    }

    public function menuBindingReady(): bool
    {
        $tables = Db::connect()->getTables();
        return in_array('pa_menu_api_binding_state', $tables, true) && in_array('pa_menu_api_binding', $tables, true);
    }

    /**
     * An instance binding (including an explicit empty set) replaces the
     * registered node's staged defaults for every role selecting that node.
     *
     * @param list<string>|null $keys
     * @return array<string,list<string>>
     */
    public function menuApiOverrides(?array $keys = null): array
    {
        if ($keys === [] || !$this->menuBindingReady()) {
            return [];
        }
        $query = Db::name('system_menu')->alias('menu')
            ->leftJoin('menu_api_binding_state state', 'state.menu_id = menu.id AND state.tenant_id = 0')
            ->leftJoin('menu_api_binding binding', 'binding.menu_id = state.menu_id AND binding.tenant_id = state.tenant_id')
            ->where('menu.scope', 'platform')
            ->field('menu.key,menu.status,menu.is_disable,state.revision,binding.api_id')->order('menu.key,binding.api_id');
        if ($keys !== null) {
            $query->whereIn('menu.key', $keys);
        }
        $overrides = [];
        foreach ($query->select()->toArray() as $row) {
            if ($row['status'] !== 'active' || (int) $row['is_disable'] !== 0) {
                $overrides[$row['key']] = [];
            } elseif ($row['revision'] !== null) {
                $overrides[$row['key']] ??= [];
                if ($row['api_id'] !== null) {
                    $overrides[$row['key']][] = $row['api_id'];
                }
            }
        }
        return $overrides;
    }

    /**
     * @return array{api_ids:array<string,true>,permission_keys:list<string>,prerequisite_keys:list<string>,owner_keys:list<string>}
     */
    public function operatorGrantFacts(int $operatorId, int $accountId): array
    {
        return Db::transaction(function () use ($operatorId, $accountId): array {
            $facts = $this->roleFacts($operatorId);
            $ids = [];
            $keys = [];
            $prerequisites = [];
            $ownerKeys = [];
            if ($facts['status'] === 'active' && $facts['account_id'] === $accountId) {
                foreach ($facts['roles'] as $role) {
                    $ids += $role['api_ids'];
                    $keys += array_fill_keys($role['permission_keys'], true);
                    $prerequisites += array_fill_keys($role['prerequisite_keys'], true);
                    if ($role['owner_dynamic']) {
                        $ownerKeys = ThinkPhpPlatformAuthorizationRepository::bootstrapOwnerPermissionKeys();
                    }
                }
            }
            $owner = array_fill_keys($ownerKeys, true);
            return [
                'api_ids' => $ids,
                'permission_keys' => array_keys($keys + $owner),
                'prerequisite_keys' => array_keys($prerequisites + $owner),
                'owner_keys' => $ownerKeys,
            ];
        });
    }

    /**
     * @param array<int,int> $roleRevisions
     * @return array<int,array{api_ids:array<string,true>,permission_keys:list<string>,prerequisite_keys:list<string>}>
     */
    public function liveRoleGrantsBatch(array $roleRevisions): array
    {
        if ($roleRevisions === []) {
            return [];
        }
        $roleIds = array_keys($roleRevisions);
        $states = array_column(Db::name('platform_role_direct_state')->whereIn('platform_role_id', $roleIds)
            ->field('platform_role_id,role_revision,explicit_empty,auxiliary_permission_keys_json')->select()->toArray(), null, 'platform_role_id');
        $rows = Db::name('platform_role_node')->alias('node')
            ->leftJoin('platform_role_node_api snapshot', 'snapshot.platform_role_id = node.platform_role_id AND snapshot.node_key = node.node_key')
            ->whereIn('node.platform_role_id', $roleIds)->field('node.platform_role_id,node.node_key,snapshot.api_id')
            ->select()->toArray();
        $overrides = $this->menuApiOverrides(array_values(array_unique(array_column($rows, 'node_key'))));
        $idsByRole = [];
        foreach ($rows as $row) {
            $id = (int) $row['platform_role_id'];
            $node = $row['node_key'];
            $idsByRole[$id][$node] ??= array_key_exists($node, $overrides) ? array_fill_keys($overrides[$node], true) : [];
            // A missing or removed custom menu cannot keep its staged grant.
            if (!array_key_exists($node, $overrides) && !str_starts_with($node, 'platform.custom.')
                && $row['api_id'] !== null) {
                $idsByRole[$id][$node][$row['api_id']] = true;
            }
        }
        $liveIdsByRole = [];
        $allIds = [];
        foreach ($idsByRole as $roleId => $groups) {
            $ids = [];
            foreach ($groups as $group) {
                $ids += $group;
            }
            $liveIdsByRole[$roleId] = $ids;
            $allIds += $ids;
        }
        $endpoints = $allIds === [] ? [] : array_column(Db::name('system_api')->whereIn('id', array_keys($allIds))
            ->where('audience', 'platform')->where('status', 'active')->where('access_mode', 'platform_permission')
            ->field('id,default_permission_keys,prerequisite_permission_keys')->select()->toArray(), null, 'id');
        $auxiliaryByRole = [];
        $auxiliaryKeys = [];
        foreach ($states as $roleId => $state) {
            $keys = json_decode($state['auxiliary_permission_keys_json'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($keys) || !array_is_list($keys) || array_filter($keys, static fn(mixed $key): bool =>
                !is_string($key) || !str_starts_with($key, 'platform.')
            ) !== []) {
                throw AdminAccessException::conflict('PLATFORM_DIRECT_ROLE_INVALID', 'Independent Platform capabilities are invalid.');
            }
            $auxiliaryByRole[$roleId] = array_fill_keys($keys, true);
            $auxiliaryKeys += $auxiliaryByRole[$roleId];
        }
        $activeAuxiliary = $auxiliaryKeys === [] ? [] : array_fill_keys(Db::name('permission')
            ->where('status', 'active')->whereIn('key', array_keys($auxiliaryKeys))->column('key'), true);
        $result = [];
        foreach ($roleRevisions as $roleId => $revision) {
            $state = $states[$roleId] ?? null;
            if ($state === null || (int) $state['role_revision'] !== $revision) {
                throw AdminAccessException::conflict('PLATFORM_DIRECT_ROLE_NOT_MIGRATED', 'Role direct authorization does not match its revision.');
            }
            $ids = array_intersect_key($liveIdsByRole[$roleId] ?? [], $endpoints);
            if ((int) $state['explicit_empty'] === 1 && isset($idsByRole[$roleId])) {
                throw AdminAccessException::conflict('PLATFORM_DIRECT_ROLE_INVALID', 'Explicitly empty role authorization contains node selections.');
            }
            $independent = array_intersect_key($auxiliaryByRole[$roleId], $activeAuxiliary);
            $keys = $independent;
            foreach ($ids as $id => $_) {
                $row = $endpoints[$id];
                $primary = json_decode($row['default_permission_keys'], true, 32, JSON_THROW_ON_ERROR);
                $primary = array_filter($primary, static fn(mixed $key): bool =>
                    is_string($key) && str_starts_with($key, 'platform.')
                );
                $keys += array_fill_keys($primary, true);
                // An endpoint with prerequisites cannot confer another route's
                // independent prerequisites merely by being selected.
                if (json_decode($row['prerequisite_permission_keys'], true, 32, JSON_THROW_ON_ERROR) === []) {
                    $independent += array_fill_keys($primary, true);
                }
            }
            $keyList = array_keys($keys);
            $requiredList = array_keys($independent);
            sort($keyList, SORT_STRING);
            sort($requiredList, SORT_STRING);
            $result[$roleId] = ['api_ids' => $ids, 'permission_keys' => $keyList, 'prerequisite_keys' => $requiredList];
        }
        return $result;
    }

    /**
     * @param list<array<string,mixed>> $roles Current platform_role rows.
     * @return array<int,list<string>>
     */
    public function liveRoleKeys(array $roles): array
    {
        $revisions = [];
        $keys = [];
        foreach ($roles as $role) {
            $id = (int) $role['id'];
            if ($role['status'] !== 'active') {
                $keys[$id] = [];
            } elseif ($role['key'] === 'platform.bootstrap-owner' && (int) $role['is_builtin'] === 1) {
                $keys[$id] = ThinkPhpPlatformAuthorizationRepository::bootstrapOwnerPermissionKeys();
                sort($keys[$id], SORT_STRING);
            } else {
                $revisions[$id] = (int) $role['revision'];
            }
        }
        foreach ($this->liveRoleGrantsBatch($revisions) as $id => $grants) {
            $keys[$id] = $grants['permission_keys'];
        }
        return $keys;
    }

    /** @return list<string> */
    public function rolePermissionKeys(int $roleId, int $roleRevision): array
    {
        return $this->rolePermissionKeysBatch([$roleId => $roleRevision])[$roleId];
    }

    /**
     * Batch the directory, API bindings and role selections once per read; do
     * not query the catalog inside a role/operator loop.
     *
     * @param array<int,int> $roleRevisions
     * @return array<int,list<string>>
     */
    public function rolePermissionKeysBatch(array $roleRevisions, bool $strict = true): array
    {
        if ($roleRevisions === []) {
            return [];
        }
        $roleIds = array_keys($roleRevisions);
        $states = [];
        foreach (Db::name('platform_role_direct_state')->whereIn('platform_role_id', $roleIds)->select()->toArray() as $state) {
            $states[(int) $state['platform_role_id']] = $state;
        }
        $selected = [];
        $allSelected = [];
        foreach (Db::name('platform_role_node_api')->whereIn('platform_role_id', $roleIds)
            ->field('platform_role_id,api_id')->select()->toArray() as $row) {
            $roleId = (int) $row['platform_role_id'];
            $selected[$roleId][$row['api_id']] = true;
            $allSelected[$row['api_id']] = true;
        }
        $live = $allSelected === [] ? [] : array_fill_keys(
            Db::name('system_api')->whereIn('id', array_keys($allSelected))
                ->where('audience', 'platform')->where('status', 'active')
                ->where('access_mode', 'platform_permission')->column('id'),
            true,
        );
        $bindings = Db::name('permission_api')->alias('binding')
            ->join('permission permission', 'permission.id = binding.permission_id')
            ->whereLike('permission.key', 'platform.%')
            ->where('permission.status', 'active')
            ->field('permission.key,binding.api_id')->select()->toArray();
        $byKey = [];
        foreach ($bindings as $binding) {
            $byKey[$binding['key']][$binding['api_id']] = true;
        }
        $rawKeysByRole = [];
        $allKeys = [];
        foreach ($roleRevisions as $roleId => $revision) {
            $state = $states[$roleId] ?? null;
            if ($state === null || (int) $state['role_revision'] !== $revision) {
                throw AdminAccessException::conflict('PLATFORM_DIRECT_ROLE_NOT_MIGRATED', 'Role direct authorization does not match its revision.');
            }
            $roleSelected = $selected[$roleId] ?? [];
            if (($strict && array_diff_key($roleSelected, $live) !== []) ||
                ((int) $state['explicit_empty'] === 1 && $roleSelected !== [])) {
                throw AdminAccessException::conflict('PLATFORM_DIRECT_API_CATALOG_DRIFT', 'Selected role API is no longer valid.');
            }
            $roleSelected = array_intersect_key($roleSelected, $live);
            $keys = [];
            $approved = json_decode((string) $state['approved_permission_keys_json'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($approved) || !array_is_list($approved)) {
                throw AdminAccessException::conflict('PLATFORM_DIRECT_ROLE_INVALID', 'Approved direct permission keys are invalid.');
            }
            foreach ($approved as $key) {
                if (!is_string($key) || !str_starts_with($key, 'platform.') ||
                    !isset($byKey[$key]) || array_diff_key($byKey[$key], $roleSelected) !== []) {
                    if ($strict) {
                        throw AdminAccessException::conflict('PLATFORM_DIRECT_API_CATALOG_DRIFT', 'Approved role API mapping has changed.');
                    }
                    continue;
                }
                $keys[$key] = true;
            }
            $auxiliary = json_decode((string) $state['auxiliary_permission_keys_json'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($auxiliary) || !array_is_list($auxiliary)) {
                throw AdminAccessException::conflict('PLATFORM_DIRECT_ROLE_INVALID', 'Direct role auxiliary grants cannot authorize HTTP endpoints.');
            }
            foreach ($auxiliary as $key) {
                if (!is_string($key) || !str_starts_with($key, 'platform.') || ($strict && isset($byKey[$key]))) {
                    throw AdminAccessException::conflict('PLATFORM_DIRECT_ROLE_INVALID', 'Direct role auxiliary grants cannot authorize HTTP endpoints.');
                }
                if (!isset($byKey[$key])) {
                    $keys[$key] = true;
                }
            }
            $rawKeysByRole[$roleId] = $keys;
            $allKeys += $keys;
        }
        $active = $allKeys === [] ? [] : array_fill_keys(
            Db::name('permission')->whereIn('key', array_keys($allKeys))->where('status', 'active')->column('key'),
            true,
        );
        $result = [];
        foreach ($rawKeysByRole as $roleId => $keys) {
            $result[$roleId] = array_keys(array_intersect_key($keys, $active));
            sort($result[$roleId], SORT_STRING);
        }
        return $result;
    }
}
