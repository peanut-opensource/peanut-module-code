<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Authorization;

use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Kernel\Context\PlatformContext;
use PeanutAdmin\Modules\Identity\Audit\AuditService;
use PeanutAdmin\Modules\Identity\Platform\InstanceControlPlanePolicy;
use think\db\Query;
use think\facade\Db;

final readonly class TenantPublicRoleAuthorization
{
    public function __construct(private AuditService $audit) {}

    /** @return list<int>|null Null retains module-authored defaults. */
    public static function memberMenuIds(): ?array
    {
        return self::configuredIds(self::memberConfig()->value('menu_ids'));
    }

    public function memberNodes(): array
    {
        $configuration = self::memberConfig()->find();
        $configured = self::configuredIds($configuration['menu_ids']);
        $selected = $configured === null ? null : array_fill_keys($configured, true);
        $rows = self::catalog()->field('id,key,parent_key,type,name,default_member')->order('id')->select()->toArray();
        $byId = array_column($rows, 'key', 'id');
        $selectedKeys = [];
        $nodes = [];
        foreach ($rows as $row) {
            $nodes[] = [
                'key' => $row['key'], 'parent_key' => $row['parent_key'], 'type' => $row['type'],
                'label' => $row['name'],
            ];
            if ($selected === null ? (bool) $row['default_member'] : isset($selected[$row['id']])) {
                $selectedKeys[] = $row['key'];
            }
        }
        $unavailable = array_diff($configured ?? [], array_keys($byId));
        if ($unavailable !== []) {
            $selectedKeys = [...$selectedKeys, ...Db::name('system_menu')->where('scope', 'tenant')
                ->whereIn('id', $unavailable)->order('id')->column('key')];
        }
        return [
            'revision' => (string) $configuration['revision'],
            'configured' => $configured !== null,
            'node_keys' => $selectedKeys,
            'nodes' => $nodes,
        ];
    }

    /** @param list<string>|null $keys */
    public function replaceMemberNodes(PlatformContext $actor, ?array $keys, int $expectedRevision, string $reason): array
    {
        return Db::transaction(function () use ($actor, $keys, $expectedRevision, $reason): array {
            if (Db::name('platform_operator')->where('id', $actor->operatorId)->where('account_id', $actor->accountId)
                ->where('status', 'active')->lock(true)->value('id') === null) {
                throw new AdminAccessException('PLATFORM_OPERATOR_INACTIVE', 403, 'An active Platform operator is required.');
            }
            $configuration = self::memberConfig()->lock(true)->find();
            if ((int) $configuration['revision'] !== $expectedRevision) {
                throw AdminAccessException::revisionMismatch();
            }
            $before = $this->memberNodes();
            $ids = $keys === null || $keys === [] ? [] : self::catalog()->whereIn('key', $keys)->column('id', 'key');
            $unavailable = array_diff($keys ?? [], array_keys($ids));
            if (array_diff($unavailable, $before['node_keys']) !== []) {
                throw AdminAccessException::invalid('TENANT_PUBLIC_ROLE_NODE_NOT_ASSIGNABLE', 'A selected node is outside the tenant public role catalogue.');
            }
            if ($unavailable !== []) {
                $ids += Db::name('system_menu')->where('scope', 'tenant')->whereIn('key', $unavailable)->column('id', 'key');
            }
            $ids = array_map('intval', array_values($ids));
            sort($ids, SORT_NUMERIC);
            self::memberConfig()->update([
                'revision' => $expectedRevision + 1, 'menu_ids' => $keys === null ? null : json_encode($ids, JSON_THROW_ON_ERROR),
            ]);
            $after = $this->memberNodes();
            $this->audit->platform(
                $actor->operatorId, $actor->accountId, $actor->requestId,
                'tenant-public-role.nodes-replaced', 'platform.tenant.public-role.nodes.save',
                ['change_reason' => $reason], 'tenant-public-role', TenantSystemRoles::MEMBER,
                ['configured' => $before['configured'], 'node_keys' => $before['node_keys']],
                ['configured' => $after['configured'], 'node_keys' => $after['node_keys']],
            );
            return $after;
        });
    }

    public static function catalog(): Query
    {
        return Db::name('system_menu')->where('scope', 'tenant')->where('status', 'active')->where('is_disable', 0)
            ->whereIn('type', ['group', 'page', 'action', 'operation', 'link'])
            ->where(static fn(Query $owners) => $owners->whereNotIn('module_key', [
                'core', 'peanut.admin', 'peanut.identity', 'peanut.settings', 'instance.tenant',
            ])->whereOr(static fn(Query $groups) => $groups->where('module_key', 'core')->where('type', 'group')
                ->whereIn('key', ['core.business', 'core.content', 'core.applications'])))
            ->where(static fn(Query $parents) => $parents->whereNull('parent_key')
                ->whereOr('parent_key', 'not in', ['core.organization', 'core.system', 'core.operations']))
            ->where(static fn(Query $paths) => $paths->whereNull('route_path')
                ->whereOr('route_path', 'not in', InstanceControlPlanePolicy::tenantAdminPaths()));
    }

    public static function isAdministrativeCapability(string $key): bool
    {
        return (in_array($key, CorePermissionCatalog::TENANT, true) && $key !== TenantBaseLicense::WORKBENCH_CAPABILITY)
            || str_starts_with($key, 'peanut.settings.')
            || str_starts_with($key, 'peanut.identity.')
            || str_starts_with($key, 'core.tenant.')
            || InstanceControlPlanePolicy::isTenantAdminRoute($key);
    }

    private static function memberConfig(): Query
    {
        return Db::name('tenant_public_role_node_config')->where('role_key', TenantSystemRoles::MEMBER);
    }

    private static function configuredIds(?string $ids): ?array
    {
        return $ids === null ? null : json_decode($ids, true, 32, JSON_THROW_ON_ERROR);
    }
}
