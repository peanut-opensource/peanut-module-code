<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Authorization\Application;

use DateTimeImmutable;
use DateTimeZone;
use PeanutAdmin\Modules\Identity\Audit\AuditService;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeAuthorization;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeGrantStore;
use PeanutAdmin\Modules\Identity\Authorization\TenantSystemRoles;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PeanutAdmin\Modules\Identity\Persistence\Model\Permission;
use PeanutAdmin\Modules\Identity\Persistence\Model\Role;
use PeanutAdmin\Modules\Identity\Persistence\Model\RolePermission;
use PeanutAdmin\Modules\Identity\Persistence\Model\Tenant;
use Throwable;
use think\db\Raw;
use think\facade\Db;

final readonly class RoleAdminService
{
    public function __construct(
        private AuditService $audit,
        private TenantEntitlementService $entitlements,
        private TenantRoleNodeGrantStore $nodeStore = new TenantRoleNodeGrantStore(),
        private ?TenantRoleNodeAuthorization $nodeAuthorization = null,
    ) {}

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function list(int $tenantId, \PeanutAdmin\Kernel\Authorization\Application\PageRequest $page): array
    {
        $query = Role::where('tenant_id', $tenantId);
        $total = (int) (clone $query)->count();
        $rows = $query->field('id,key,name,description,is_builtin,status,authorization_revision,created_at')
            ->order('id')->limit($page->offset(), $page->pageSize)->select()->toArray();

        return ['items' => $this->hydratePermissions($tenantId, array_values($rows)), 'total' => $total];
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $roleId): array
    {
        $row = Role::where('tenant_id', $tenantId)->where('id', $roleId)
            ->field('id,key,name,description,is_builtin,status,authorization_revision,created_at')->find()?->toArray();
        if ($row === null) {
            throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::notFound();
        }

        return $this->hydratePermissions($tenantId, [$row])[0];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function permissionCatalog(int $tenantId, \PeanutAdmin\Kernel\Authorization\Application\PageRequest $page, string $search = ''): array
    {
        if ($this->nodeStore->source($tenantId) === 'direct') {
            throw AdminAccessException::conflict('TENANT_LEGACY_AUTHORIZATION_CLOSED', 'This tenant uses direct role node assignments.');
        }
        $query = $this->assignablePermissionQuery($tenantId);
        if ($search !== '') {
            $query->whereLike('key|name', '%' . $search . '%');
        }
        $total = (int) (clone $query)->count();
        $items = $query->field('key,name,module_key')->order('module_key,key')
            ->limit($page->offset(), $page->pageSize)->select()->toArray();
        return ['items' => array_values($items), 'total' => $total];
    }

    /** Bounded candidate lookup; the existing native writer still revalidates every key. */
    public function assignableDevelopmentPermissionKeys(int $tenantId, array $keys): array
    {
        return array_column($this->assignablePermissions($tenantId, $keys), 'key');
    }

    /** @return array<string, mixed> */
    public function create(TenantContext $actor, string $key, string $name, ?string $description): array
    {
        if (str_starts_with($key, 'core.') || str_starts_with($key, 'platform.')) {
            throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::invalid('ROLE_KEY_RESERVED', 'The role key uses a reserved namespace.');
        }

        return $this->transaction(function () use ($actor, $key, $name, $description): array {
            $this->lockTenant($actor->tenantId);
            $now = $this->now();
            $roleId = (int) Role::insertGetId([
                'tenant_id' => $actor->tenantId,
                'key' => $key,
                'name' => $name,
                'description' => $description,
                'is_builtin' => 0,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($this->nodeStore->source($actor->tenantId, true) === 'direct') {
                $this->nodeStore->initialize($actor->tenantId, $roleId);
            }
            $this->bumpTenant($actor->tenantId, $now);
            $this->recordAudit($actor, 'tenant.role.created', 'core.role.create', $roleId);

            return $this->get($actor->tenantId, $roleId);
        });
    }

    /** @return array<string, mixed> */
    public function update(
        TenantContext $actor,
        int $roleId,
        string $name,
        ?string $description,
        int $expectedRevision,
    ): array {
        return $this->transaction(function () use ($actor, $roleId, $name, $description, $expectedRevision): array {
            $this->lockTenant($actor->tenantId, false);
            $role = $this->requireRole($actor->tenantId, $roleId, true);
            $this->assertRevision($role, $expectedRevision);
            $this->assertSystemRoleEditable($role);
            $now = $this->now();
            if (Role::where('tenant_id', $actor->tenantId)->where('id', $roleId)
                ->where('authorization_revision', $expectedRevision)->update([
                    'name' => $name,
                    'description' => $description,
                    'authorization_revision' => new Raw('authorization_revision + 1'),
                    'updated_at' => $now,
                ]) !== 1) {
                throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::revisionMismatch();
            }
            $this->bumpTenant($actor->tenantId, $now);
            $this->recordAudit($actor, 'tenant.role.updated', 'core.role.update', $roleId);

            return $this->get($actor->tenantId, $roleId);
        });
    }

    /** @return array<string, mixed> */
    public function archive(TenantContext $actor, int $roleId, int $expectedRevision): array
    {
        return $this->transaction(function () use ($actor, $roleId, $expectedRevision): array {
            $this->lockTenant($actor->tenantId, false);
            $role = $this->requireRole($actor->tenantId, $roleId, true);
            $this->assertRevision($role, $expectedRevision);
            if ((int) $role['is_builtin'] === 1) {
                throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::conflict('BUILTIN_ROLE_IMMUTABLE', 'Built-in roles cannot be archived.');
            }
            if ($role['status'] === 'archived') {
                throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::conflict('ROLE_ALREADY_ARCHIVED', 'The role is already archived.');
            }
            $now = $this->now();
            if (Role::where('tenant_id', $actor->tenantId)->where('id', $roleId)
                ->where('authorization_revision', $expectedRevision)->update([
                    'status' => 'archived',
                    'archived_at' => $now,
                    'authorization_revision' => new Raw('authorization_revision + 1'),
                    'updated_at' => $now,
                ]) !== 1) {
                throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::revisionMismatch();
            }
            $this->bumpTenant($actor->tenantId, $now);
            $this->recordAudit($actor, 'tenant.role.archived', 'core.role.archive', $roleId);
            $this->recordRoleRevocations(
                $actor,
                $roleId,
                'role_archived',
                ['authorization_revision' => $expectedRevision, 'status' => $role['status']],
                ['authorization_revision' => $expectedRevision + 1, 'status' => 'archived'],
            );

            return $this->get($actor->tenantId, $roleId);
        });
    }

    /** @param list<string> $permissionKeys
     * @return array<string, mixed>
     */
    public function replacePermissions(
        TenantContext $actor,
        int $roleId,
        array $permissionKeys,
        int $expectedRevision,
    ): array {
        $permissionKeys = array_values(array_unique($permissionKeys));

        return $this->transaction(function () use ($actor, $roleId, $permissionKeys, $expectedRevision): array {
            $this->lockTenant($actor->tenantId, false);
            if ($this->nodeStore->source($actor->tenantId, true) !== 'legacy') {
                throw AdminAccessException::conflict('TENANT_LEGACY_AUTHORIZATION_CLOSED', 'This tenant uses direct role node assignments.');
            }
            $role = $this->requireRole($actor->tenantId, $roleId, true);
            $this->assertRevision($role, $expectedRevision);
            if ((int) $role['is_builtin'] === 1 && $role['key'] === 'core.tenant-owner') {
                throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::conflict(
                    'TENANT_OWNER_PERMISSIONS_FIXED',
                    'Tenant owner core permissions are fixed by the release catalog.',
                );
            }
            $this->assertSystemRoleEditable($role);
            $permissions = $this->assignablePermissions($actor->tenantId, $permissionKeys);
            if (count($permissions) !== count($permissionKeys)) {
                throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::invalid(
                    'PERMISSION_NOT_ASSIGNABLE',
                    'A permission is retired, belongs to the platform, or its module is unavailable.',
                );
            }
            $oldPermissionIds = array_map('intval', RolePermission::where('tenant_id', $actor->tenantId)->where('role_id', $roleId)->order('permission_id')->column('permission_id'));
            $newPermissionIds = array_map(static fn(array $p): int => (int) $p['id'], $permissions);
            RolePermission::where('tenant_id', $actor->tenantId)->where('role_id', $roleId)->delete();
            $now = $this->now();
            if ($permissions !== []) {
                RolePermission::insertAll(array_map(
                    static fn(array $permission): array => [
                        'tenant_id' => $actor->tenantId,
                        'role_id' => $roleId,
                        'permission_id' => (int) $permission['id'],
                        'granted_by_member_id' => $actor->memberId,
                        'granted_at' => $now,
                    ],
                    $permissions,
                ));
            }
            if (Role::where('tenant_id', $actor->tenantId)->where('id', $roleId)
                ->where('authorization_revision', $expectedRevision)->update([
                    'authorization_revision' => new Raw('authorization_revision + 1'),
                    'updated_at' => $now,
                ]) !== 1) {
                throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::revisionMismatch();
            }
            $this->bumpTenant($actor->tenantId, $now);
            $this->recordAudit(
                $actor,
                'tenant.role.permissions-replaced',
                'core.role.permission.assign',
                $roleId,
            );
            if (array_diff($oldPermissionIds, $newPermissionIds) !== []) {
                $this->recordRoleRevocations(
                    $actor,
                    $roleId,
                    'role_permissions_removed',
                    ['authorization_revision' => $expectedRevision, 'permission_ids' => $oldPermissionIds],
                    ['authorization_revision' => $expectedRevision + 1, 'permission_ids' => $newPermissionIds],
                );
            }

            return $this->get($actor->tenantId, $roleId);
        });
    }

    public function nodes(TenantContext $actor, int $roleId): array
    {
        $role = $this->requireRole($actor->tenantId, $roleId, false);
        return $this->nodeView($actor, $role);
    }

    public function platformNodes(int $tenantId, int $roleId): array
    {
        $role = $this->requireRole($tenantId, $roleId, false);
        return $this->nodeView($tenantId, $role);
    }

    /** @param array<array-key,mixed> $nodeKeys @param array<array-key,mixed>|null $apiIds */
    public function replaceNodes(
        TenantContext $actor,
        int $roleId,
        array $nodeKeys,
        int $expectedRevision,
        string $changeReason,
        ?array $apiIds = null,
    ): array {
        $tenantId = $actor->tenantId;
        $changeReason = trim($changeReason);
        if (!array_is_list($nodeKeys) || count($nodeKeys) > 1000
            || array_filter($nodeKeys, static fn($key): bool => !is_string($key) || $key === '' || strlen($key) > 160) !== []
            || count(array_unique($nodeKeys)) !== count($nodeKeys) || $changeReason === '' || mb_strlen($changeReason) > 500) {
            throw AdminAccessException::invalid('TENANT_ROLE_NODES_INVALID', 'Distinct node keys and a reason are required.');
        }
        if ($apiIds !== null && (!array_is_list($apiIds) || count($apiIds) > 1000
            || array_filter($apiIds, static fn($id): bool => !is_string($id) || preg_match('/^[a-f0-9]{64}$/D', $id) !== 1) !== []
            || count(array_unique($apiIds)) !== count($apiIds))) {
            throw AdminAccessException::invalid('TENANT_ROLE_APIS_INVALID', 'Distinct registered API identifiers are required.');
        }

        $authority = $this->nodeAuthority();

        return $this->transaction(function () use ($actor, $tenantId, $roleId, $nodeKeys, $expectedRevision, $changeReason, $apiIds, $authority): array {
            $authority->lockTenantAuthorizationSources($tenantId);
            if ($this->nodeStore->source($tenantId, true) !== 'direct') {
                throw AdminAccessException::conflict('TENANT_DIRECT_AUTHORIZATION_INACTIVE', 'The direct role source has not been selected.');
            }
            if (!$authority->canRecoverAuthorization($actor)
                && $authority->grantedOperations($actor, ['core.role.permission.assign']) === []) {
                throw new AdminAccessException('TENANT_ROLE_NODE_WRITE_FORBIDDEN', 403, 'Role assignment capability is required.');
            }
            $role = $this->requireRole($tenantId, $roleId, true);
            $this->assertRevision($role, $expectedRevision);
            if ($role['status'] !== 'active') {
                throw AdminAccessException::conflict('TENANT_ROLE_NOT_ACTIVE', 'Only an active role can be assigned nodes.');
            }
            if ((int) $role['is_builtin'] === 1 && $role['key'] === TenantSystemRoles::OWNER) {
                throw AdminAccessException::conflict('TENANT_OWNER_PERMISSIONS_FIXED', 'Tenant owner nodes are fixed by the release catalog.');
            }
            $this->assertSystemRoleEditable($role);

            $before = $this->nodeStore->nodeKeys($tenantId, $roleId);
            $previousApis = $this->nodeStore->apiIds($tenantId, $roleId);
            $nextApis = $apiIds ?? $previousApis;
            $addedApis = array_values(array_diff($nextApis, $previousApis));
            $apiOptions = $authority->standaloneApiOptions($actor, $addedApis);
            foreach ($addedApis as $id) {
                if (!($apiOptions[$id]['assignable'] ?? false)) {
                    throw AdminAccessException::invalid('TENANT_ROLE_API_NOT_ASSIGNABLE', 'A selected independent API is outside the administrator’s assignable scope.');
                }
            }
            $added = array_values(array_diff($nodeKeys, $before));
            $removed = array_values(array_diff($before, $nodeKeys));
            $oldNodeIds = $removed === [] ? [] : $this->nodeStore->nodeIds($tenantId, $roleId, $before);
            $assignable = $authority->roleAssignableNodes($actor, $added, true);
            foreach ($added as $key) {
                if (!($assignable[$key]['assignable'] ?? false)) {
                    throw AdminAccessException::invalid('TENANT_ROLE_NODE_NOT_ASSIGNABLE', 'A selected node is outside the tenant administrator’s assignable scope.');
                }
            }
            $nodeIds = $this->nodeStore->nodeIds($tenantId, $roleId, array_values(array_intersect($before, $nodeKeys)));
            $nodeIds = [...$nodeIds, ...array_column($assignable, 'id')];
            $this->nodeStore->replace($tenantId, $roleId, $nodeIds);
            if ($apiIds !== null) {
                $this->nodeStore->replaceApis($tenantId, $roleId, $nextApis);
            }
            $now = $this->now();
            if (Role::where('tenant_id', $tenantId)->where('id', $roleId)
                ->where('authorization_revision', $expectedRevision)->update([
                    'authorization_revision' => new Raw('authorization_revision + 1'), 'updated_at' => $now,
                ]) !== 1) {
                throw AdminAccessException::revisionMismatch();
            }
            $this->bumpTenant($tenantId, $now);
            $after = $this->nodeStore->nodeKeys($tenantId, $roleId);
            $this->audit->tenantMember($actor, 'tenant.role.nodes-replaced', 'core.role.permission.assign',
                'role', (string) $roleId, ['before' => $before, 'after' => $after, 'api_ids_before' => $previousApis,
                    'api_ids_after' => $nextApis, 'change_reason' => $changeReason]);
            if ($removed !== []) {
                sort($oldNodeIds, SORT_NUMERIC);
                sort($nodeIds, SORT_NUMERIC);
                $this->recordRoleRevocations(
                    $actor, $roleId, 'role_nodes_removed',
                    ['authorization_revision' => $expectedRevision, 'node_ids' => $oldNodeIds],
                    ['authorization_revision' => $expectedRevision + 1, 'node_ids' => $nodeIds],
                );
            }
            if (array_diff($previousApis, $nextApis) !== []) {
                sort($nextApis, SORT_STRING);
                $this->recordRoleRevocations(
                    $actor, $roleId, 'role_apis_removed',
                    ['authorization_revision' => $expectedRevision, 'api_ids' => $previousApis],
                    ['authorization_revision' => $expectedRevision + 1, 'api_ids' => $nextApis],
                );
            }
            $role['authorization_revision'] = $expectedRevision + 1;

            return $this->nodeView($actor, $role);
        });
    }

    private function nodeView(TenantContext|int $actor, array $role): array
    {
        $tenantId = $actor instanceof TenantContext ? $actor->tenantId : $actor;
        $mode = $this->nodeStore->source($tenantId);
        $nodeKeys = $mode === 'direct' ? $this->nodeStore->nodeKeys($tenantId, (int) $role['id']) : [];
        $options = $mode === 'direct' ? $this->nodeAuthority()->roleAssignableNodes($actor) : [];
        foreach ($options as &$node) {
            unset($node['id']);
        }
        unset($node);
        return [
            'role_id' => (string) $role['id'], 'key' => $role['key'], 'mode' => $mode,
            'revision' => (string) $role['authorization_revision'], 'node_keys' => $nodeKeys, 'nodes' => array_values($options),
            'api_ids' => $mode === 'direct' ? $this->nodeStore->apiIds($tenantId, (int) $role['id']) : [],
            'api_options' => $mode === 'direct' ? array_values($this->nodeAuthority()->standaloneApiOptions($actor)) : [],
        ];
    }

    private function nodeAuthority(): TenantRoleNodeAuthorization
    {
        return $this->nodeAuthorization ?? app(TenantRoleNodeAuthorization::class);
    }

    private function assertSystemRoleEditable(array $role): void
    {
        if ((int) $role['is_builtin'] === 1
            && ($role['key'] === TenantSystemRoles::OWNER || isset(TenantSystemRoles::DEFINITIONS[$role['key']]))) {
            throw AdminAccessException::conflict('BUILTIN_ROLE_IMMUTABLE', 'The system role authorization is maintained by the tenant catalog.');
        }
    }

    /** @return array<string, mixed> */
    private function requireRole(int $tenantId, int $roleId, bool $forUpdate): array
    {
        $query = Role::where('tenant_id', $tenantId)->where('id', $roleId);
        if ($forUpdate) {
            $query->lock(true);
        }

        return $query->find()?->toArray() ?? throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::notFound();
    }

    /** @param array<string, mixed> $role */
    private function assertRevision(array $role, int $expectedRevision): void
    {
        if ((int) $role['authorization_revision'] !== $expectedRevision) {
            throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::revisionMismatch();
        }
    }

    /** @param list<string> $permissionKeys
     * @return list<array{id: int, key: string}>
     */
    private function assignablePermissions(int $tenantId, array $permissionKeys): array
    {
        if ($permissionKeys === []) {
            return [];
        }
        /** @var list<array{id: int, key: string}> $permissions */
        $permissions = $this->assignablePermissionQuery($tenantId)->whereIn('key', $permissionKeys)
            ->field('id,key')->order('key')->select()->toArray();

        return $permissions;
    }

    private function assignablePermissionQuery(int $tenantId): \think\db\BaseQuery
    {
        return Permission::where('status', 'active')->whereNotLike('key', 'platform.%')
            ->whereIn('key', $this->entitlements->permissionKeys($tenantId));
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function hydratePermissions(int $tenantId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $roleIds = array_map('intval', array_column($rows, 'id'));
        $permissionKeys = [];
        if ($this->nodeStore->source($tenantId) === 'legacy') {
            foreach (RolePermission::alias('role_permission')
                ->join('permission permission', 'permission.id = role_permission.permission_id')
                ->where('role_permission.tenant_id', $tenantId)->whereIn('role_permission.role_id', $roleIds)
                ->field(['role_permission.role_id', 'permission.key'])->order('permission.key')->select()->toArray() as $permission) {
                $permissionKeys[(int) $permission['role_id']][] = (string) $permission['key'];
            }
        }
        foreach ($rows as &$row) {
            $row = [
                'id' => (string) $row['id'],
                'key' => $row['key'],
                'name' => $row['name'],
                'description' => $row['description'],
                'is_builtin' => (int) $row['is_builtin'] === 1,
                'status' => $row['status'],
                'revision' => (string) $row['authorization_revision'],
                'created_at' => $row['created_at'],
                'permission_keys' => array_values(array_unique($permissionKeys[(int) $row['id']] ?? [])),
            ];
        }
        unset($row);

        return $rows;
    }

    private function lockTenant(int $tenantId, bool $requireActive = true): void
    {
        $query = Tenant::where('id', $tenantId);
        if ($requireActive) {
            $query->where('status', 'active');
        }
        if ($query->lock(true)->value('id') === null) {
            throw new \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException('TENANT_STATUS_INVALID', 403, 'The tenant is not active.');
        }
    }

    private function bumpTenant(int $tenantId, string $now): void
    {
        Tenant::where('id', $tenantId)->update([
            'authorization_revision' => new Raw('authorization_revision + 1'),
            'updated_at' => $now,
        ]);
    }

    private function recordRoleRevocations(TenantContext $actor, int $roleId, string $reason, array $before, array $after): void
    {
        $tenantId = $actor->tenantId;
        $cursor = 0;
        do {
            $members = \PeanutAdmin\Modules\Identity\Persistence\Model\MemberRole::where('tenant_id', $tenantId)
                ->where('role_id', $roleId)->where('tenant_member_id', '>', $cursor)->order('tenant_member_id')->limit(100)->column('tenant_member_id');
            foreach ($members as $memberId) {
                $cursor = (int) $memberId;
                $this->audit->recordRevocation($actor, $tenantId, $cursor, 'role', (string) $roleId, $reason, $before, $after);
            }
        } while (count($members) === 100);
    }

    private function recordAudit(TenantContext $actor, string $eventType, string $action, int $roleId): void
    {
        $this->audit->tenantMember(
            context: $actor,
            eventType: $eventType,
            action: $action,
            targetResourceType: 'role',
            targetResourceId: (string) $roleId,
        );
    }

    /** @template T
     * @param callable(): T $operation
     * @return T
     */
    private function transaction(callable $operation): mixed
    {
        try {
            return Db::transaction($operation);
        } catch (Throwable $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw \PeanutAdmin\Kernel\Authorization\Application\AdminAccessException::conflict('ROLE_CONFLICT', 'Role key or relation conflicts.');
            }

            throw $exception;
        }
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
    }
}
