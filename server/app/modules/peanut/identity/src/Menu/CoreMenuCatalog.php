<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Menu;

use PeanutAdmin\Kernel\Menu\MenuDefinition;

final class CoreMenuCatalog
{
    /** @return list<\PeanutAdmin\Kernel\Menu\MenuDefinition> */
    public static function definitions(bool $legacyPlatform = true): array
    {
        return [
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.workbench.index', 'core', 'tenant', null, 'page', '工作台', 'Workplace', '/dashboard/workplace', 'Workplace', 'workbench/index', ['admin-web'], -20, 'icon-dashboard'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.organization', 'core', 'tenant', null, 'group', '组织与权限', null, null, null, null, ['admin-web'], 10, 'icon-user-group'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.member.list', 'core', 'tenant', 'core.organization', 'page', '成员管理', 'tenant.members.list', '/app/members', 'core.member.list', 'core.member.read', ['admin-web'], 11, 'UserRound'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.department.list', 'core', 'tenant', 'core.organization', 'page', '部门管理', 'tenant.departments.list', '/app/departments', 'core.department.list', 'core.department.read', ['admin-web'], 12, 'Network'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.role.list', 'core', 'tenant', 'core.organization', 'page', '角色管理', 'tenant.roles.list', '/app/roles', 'core.role.list', 'core.role.read', ['admin-web'], 13, 'Shield'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.job.list', 'core', 'tenant', 'core.organization', 'page', '岗位管理', 'SystemJobs', '/system/jobs', 'SystemJobs', 'core.job.read', ['admin-web'], 15, 'icon-user-group'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.business', 'core', 'tenant', null, 'group', '会员与财务', null, null, null, null, ['admin-web'], 20, 'icon-user'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.content', 'core', 'tenant', null, 'group', '内容与资源', null, null, null, null, ['admin-web'], 30, 'icon-folder'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.applications', 'core', 'tenant', null, 'group', '应用与集成', null, null, null, null, ['admin-web'], 40, 'icon-apps'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.system', 'core', 'tenant', null, 'group', '系统设置', null, null, null, null, ['admin-web'], 50, 'icon-settings'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.operations', 'core', 'tenant', null, 'group', '运维与审计', null, null, null, null, ['admin-web'], 60, 'icon-history'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('core.audit.list', 'core', 'tenant', 'core.operations', 'page', '审计日志', 'SystemLog', '/system/log', 'SystemLog', 'core.audit.read', ['admin-web'], 22, 'icon-history'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.governance', 'platform', 'platform', null, 'group', '组织与权限', null, null, null, null, ['platform-web'], 10, 'Landmark'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.tenancy', 'platform', 'platform', null, 'group', '租户运营', null, null, null, null, ['platform-web'], 5, 'Building2'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.operations', 'platform', 'platform', null, 'group', '运维与审计', null, null, null, null, ['platform-web'], 20, 'Activity'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.developer.tools', 'platform', 'platform', null, 'group', '模块与研发', null, null, null, null, ['platform-web'], 25, 'CodeXml'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.tenant.list', 'platform', 'platform', 'platform.tenancy', 'page', '租户管理', 'platform.tenants.list', '/platform/#/tenants', 'platform.tenant.list', 'platform.tenant.read', ['platform-web'], 11, 'Building2'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.tenant.owner-invitation.list', 'platform', 'platform', 'platform.tenancy', 'page', '租户所有者邀请管理', 'platform.tenants.owners', '/platform/#/owners', 'platform.tenant.owner-invitation.list', 'platform.tenant.provision-owner', ['platform-web'], 12, 'Mail'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.tenant.entry-binding.list', 'platform', 'platform', 'platform.tenancy', 'page', '域名绑定', 'platform.tenants.endpoints', '/platform/#/endpoints', 'platform.tenant.entry-binding.list', 'platform.tenant.read', ['platform-web'], 13, 'Globe'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.plan.list', 'platform', 'platform', 'platform.tenancy', 'page', '套餐管理', 'platform.plans.list', '/platform/#/plans', 'platform.plan.list', 'platform.plan.read', ['platform-web'], 14, 'ClipboardList'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.tenant.entitlements', 'platform', 'platform', 'platform.tenancy', 'page', '租户套餐授权', 'platform.tenants.modules', '/platform/#/modules', 'platform.tenant.entitlements', 'platform.tenant.read', ['platform-web'], 15, 'Puzzle'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.operator.list', 'platform', 'platform', 'platform.governance', 'page', '平台账号管理', 'platform.operators.list', '/platform/#/operators', 'platform.operator.list', 'platform.operator.read', ['platform-web'], 12, 'UserCog'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.role.list', 'platform', 'platform', 'platform.governance', 'page', '平台角色管理', 'platform.roles.list', '/platform/#/roles', 'platform.role.list', 'platform.role.read', ['platform-web'], 13, 'ShieldCheck'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.governance.workbench', 'platform', 'platform', 'platform.governance', 'page', '全站角色管理', 'platform.governance.workbench', '/platform/#/role-permissions', 'platform.governance.workbench', 'platform.role.read', ['platform-web'], 14, 'SlidersHorizontal'),
            ...($legacyPlatform ? [
                new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.permission.bundle.list', 'platform', 'platform', 'platform.governance', 'page', '权限包', 'platform.permission.bundles', '/platform/#/permission-bundles', 'platform.permission.bundle.list', 'platform.permission.read', ['platform-web'], 15, 'KeyRound'),
            ] : []),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.permission.api.list', 'platform', 'platform', 'platform.governance', 'page', 'API 接口管理', 'platform.permission.apis', '/platform/#/permission-apis', 'platform.permission.api.list', 'platform.permission.api.read', ['platform-web'], 16, 'Network'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.permission.menu.list', 'platform', 'platform', 'platform.governance', 'page', '平台后台菜单', 'platform.permission.menus', '/platform/#/permission-menus', 'platform.permission.menu.list', 'platform.permission.menu.read', ['platform-web'], 17, 'ListTree'),
            new MenuDefinition('platform.tenant.menu.list', 'platform', 'platform', 'platform.governance', 'page', '租户后台菜单', 'platform.tenant.menus', '/platform/#/tenant-menus', 'platform.tenant.menu.list', 'platform.tenant.menu.read', ['platform-web'], 18, 'ListTree'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.storage', 'platform', 'platform', null, 'group', '基础设施', null, null, null, null, ['platform-web'], 15, 'Database'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.storage.account.list', 'platform', 'platform', 'platform.storage', 'page', '存储账号', 'platform.storage.accounts', '/platform/#/storage-accounts', 'platform.storage.account.list', 'platform.storage.account.read', ['platform-web'], 1, 'KeyRound'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.storage.space.list', 'platform', 'platform', 'platform.storage', 'page', '存储空间', 'platform.storage.spaces', '/platform/#/storage-spaces', 'platform.storage.space.list', 'platform.storage.space.read', ['platform-web'], 2, 'Folder'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.storage.route.list', 'platform', 'platform', 'platform.storage', 'page', '上传路由', 'platform.storage.routes', '/platform/#/storage-routes', 'platform.storage.route.list', 'platform.storage.route.read', ['platform-web'], 3, 'Route'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.ops.providers', 'platform', 'platform', 'platform.storage', 'page', '外部服务资格', 'platform.ops.providers', '/platform/#/providers', 'platform.ops.providers', 'platform.ops.read', ['platform-web'], 4, 'BadgeCheck'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.ops.console', 'platform', 'platform', 'platform.operations', 'page', '运行状态与维护', 'platform.ops.console', '/platform/#/ops', 'platform.ops.console', 'platform.ops.read', ['platform-web'], 15, 'Activity'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.ops.maintenance', 'platform', 'platform', 'platform.operations', 'page', '维护窗口', 'platform.ops.maintenance', '/platform/#/maintenance', 'platform.ops.maintenance', 'platform.ops.read', ['platform-web'], 16, 'Calendar'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.ops.diagnostics', 'platform', 'platform', 'platform.operations', 'page', '运行日志与诊断', 'platform.ops.diagnostics', '/platform/#/diagnostics', 'platform.ops.diagnostics', 'platform.ops.logs.read', ['platform-web'], 17, 'FileSearch'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.ops.backups', 'platform', 'platform', 'platform.operations', 'page', '备份与恢复', 'platform.ops.backups', '/platform/#/backups', 'platform.ops.backups', 'platform.ops.read', ['platform-web'], 18, 'Archive'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.upgrade.status', 'platform', 'platform', 'platform.operations', 'page', '应用版本升级', 'platform.upgrade.status', '/platform/#/upgrades', 'platform.upgrade.status', 'platform.ops.read', ['platform-web'], 19, 'ArrowUpCircle'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.audit.list', 'platform', 'platform', 'platform.operations', 'page', '平台操作审计', 'platform.audit.list', '/platform/#/audit', 'platform.audit.list', 'platform.audit.read', ['platform-web'], 20, 'ScrollText'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.developer.installations', 'platform', 'platform', 'platform.developer.tools', 'page', '已装模块与依赖', 'platform.developer.installations', '/platform/#/developer/installations', 'platform.developer.installations', 'platform.module.read', ['platform-web'], 21, 'Layers'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.developer.official', 'platform', 'platform', 'platform.developer.tools', 'page', '模块安装与更新', 'platform.developer.official', '/platform/#/developer/official', 'platform.developer.official', 'platform.module.read', ['platform-web'], 22, 'Library'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.developer.operations', 'platform', 'platform', 'platform.developer.tools', 'page', '离线包与模块任务', 'platform.developer.operations', '/platform/#/developer/operations', 'platform.developer.operations', 'platform.module.read', ['platform-web'], 23, 'PackageCheck'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.developer.catalog', 'platform', 'platform', 'platform.developer.tools', 'page', '模块源码与注册检查', 'platform.developer.catalog', '/platform/#/developer/modules', 'platform.developer.catalog', 'platform.module.read', ['platform-web'], 24, 'CodeXml'),
            new \PeanutAdmin\Kernel\Menu\MenuDefinition('platform.developer.diagnostics', 'platform', 'platform', 'platform.developer.tools', 'page', '编译与注册诊断', 'platform.developer.diagnostics', '/platform/#/developer/diagnostics', 'platform.developer.diagnostics', 'platform.module.read', ['platform-web'], 25, 'Activity'),
        ];
    }

    /** @return list<MenuDefinition> */
    public static function platformPrerequisiteOperations(): array
    {
        return [
            self::platformOperation('platform.operator.read', 'platform.governance', '读取平台操作员'),
            self::platformOperation('platform.ops.read', 'platform.operations', '读取平台运维信息'),
            self::platformOperation('platform.permission.api.read', 'platform.governance', '读取平台 API'),
            self::platformOperation('platform.permission.menu.manage', 'platform.governance', '管理平台菜单'),
            self::platformOperation('platform.permission.menu.read', 'platform.governance', '读取平台菜单'),
            self::platformOperation('platform.role.read', 'platform.governance', '读取平台角色'),
        ];
    }

    private static function platformOperation(string $key, string $parent, string $name): MenuDefinition
    {
        return new MenuDefinition($key, 'platform', 'platform', $parent, 'operation', $name, null, null, null, null, []);
    }

    /** @return list<array{definition:MenuDefinition,endpoints:list<array{string,string}>,capabilities?:list<string>}> */
    public static function tenantOperationDefaults(): array
    {
        return [
            [
                'definition' => new MenuDefinition('core.tenant-menu.list', 'core', 'tenant', 'core.organization',
                    'page', '菜单管理', 'TenantMenuCatalog', '/app/menus', 'core.tenant-menu.list',
                    'core.menu.read', ['admin-web'], 14, 'ListTree'),
                'endpoints' => [['GET', '/adminapi/v1/auth/menu/all']],
            ],
            self::operation('core.member.create', 'core.member.list', 'action', '新增成员', 'core.member.create', [['POST', '/adminapi/v1/auth/admin/add']]),
            self::operation('core.member.super-admin.recover', 'core.role.list', 'action', '恢复租户超级管理员', null,
                [['GET', '/adminapi/v1/auth/admin/super-admin-recovery-candidates'], ['POST', '/adminapi/v1/auth/admin/recover-super-admin']]),
            self::operation('core.member.update', 'core.member.list', 'action', '编辑成员', 'core.member.update', [['POST', '/adminapi/v1/auth/admin/edit']]),
            self::operation('core.member.role.assign', 'core.member.list', 'operation', '分配成员角色', 'core.member.role.assign',
                [['POST', '/adminapi/v1/auth/admin/add'], ['POST', '/adminapi/v1/auth/admin/edit']], capabilities: ['core.member.role.assign']),
            self::operation('core.member.leave', 'core.member.list', 'action', '移出成员', 'core.member.leave', [['POST', '/adminapi/v1/auth/admin/delete']]),
            self::operation('core.member.status', 'core.member.list', 'action', '启用或暂停成员', 'core.member.update',
                [['POST', '/adminapi/v1/auth/admin/update-status']], capabilities: ['core.member.activate', 'core.member.suspend']),
            self::operation('core.member.job-options', 'core.member.list', 'operation', '读取成员岗位选项', 'core.job.read', [['GET', '/adminapi/v1/dept/jobs/all']]),
            self::operation('core.member.role-options', 'core.member.list', 'operation', '读取成员角色选项', 'core.role.read', [['GET', '/adminapi/v1/auth/role/all']]),

            self::operation('core.role.create', 'core.role.list', 'action', '新增角色', 'core.role.create', [['POST', '/adminapi/v1/auth/role/add']]),
            self::operation('core.role.update', 'core.role.list', 'action', '编辑角色', 'core.role.update', [['POST', '/adminapi/v1/auth/role/edit']]),
            self::operation('core.role.archive', 'core.role.list', 'action', '归档角色', 'core.role.archive', [['POST', '/adminapi/v1/auth/role/delete']]),
            self::operation('core.role.authorization.read', 'core.role.list', 'operation', '读取当前角色授权', 'core.role.read', [['GET', '/adminapi/v1/auth/role-permission/detail']]),
            self::operation('core.role.authorization.save', 'core.role.list', 'action', '保存角色授权', 'core.role.permission.assign', [['PUT', '/adminapi/v1/auth/role-permission/replace']]),
            self::operation('core.role.authorization.menu-catalog', 'core.role.list', 'operation', '读取角色授权菜单树', 'core.menu.read', [['GET', '/adminapi/v1/auth/menu/all']]),
            self::operation('core.role.data-policy.view', 'core.role.list', 'action', '查看角色数据权限', 'core.role.data-policy.read', [
                ['GET', '/adminapi/v1/auth/data-policy/detail'], ['GET', '/adminapi/v1/auth/data-policy/catalog'],
            ]),
            self::operation('core.role.data-policy.save', 'core.role.list', 'action', '保存角色数据权限', 'core.role.data-policy.manage',
                [['PUT', '/adminapi/v1/auth/data-policy/replace']], capabilities: ['core.role.data-policy.manage']),

            self::operation('core.department.create', 'core.department.list', 'action', '新增部门', 'core.department.create', [['POST', '/adminapi/v1/dept/dept/add']]),
            self::operation('core.department.update', 'core.department.list', 'action', '编辑部门', 'core.department.update', [
                ['POST', '/adminapi/v1/dept/dept/edit'], ['GET', '/adminapi/v1/dept/dept/leader-candidates'],
            ]),
            self::operation('core.department.archive', 'core.department.list', 'action', '归档部门', 'core.department.archive', [['POST', '/adminapi/v1/dept/dept/delete']]),
            self::operation('core.department.status', 'core.department.list', 'action', '启用或停用部门', 'core.department.update', [['POST', '/adminapi/v1/dept/dept/update-status']]),

            self::operation('core.job.create', 'core.job.list', 'action', '新增岗位', 'core.job.create', [['POST', '/adminapi/v1/dept/jobs/add']]),
            self::operation('core.job.update', 'core.job.list', 'action', '编辑岗位', 'core.job.update', [['POST', '/adminapi/v1/dept/jobs/edit']]),
            self::operation('core.job.archive', 'core.job.list', 'action', '归档岗位', 'core.job.archive', [['POST', '/adminapi/v1/dept/jobs/delete']]),
            self::operation('core.job.status', 'core.job.list', 'action', '启用或停用岗位', 'core.job.update', [['POST', '/adminapi/v1/dept/jobs/update-status']]),

            self::operation('core.menu.catalog', 'core.system', 'operation', '读取只读菜单目录', 'core.menu.read', [['GET', '/adminapi/v1/auth/menu/all']]),
            self::operation('core.menu.management.list', 'core.system', 'operation', '读取菜单管理列表', 'core.menu.read', [['GET', '/adminapi/v1/auth/menu/lists']]),
            self::operation('core.menu.management.create', 'core.system', 'action', '新增菜单', 'core.menu.manage', [['POST', '/adminapi/v1/auth/menu/add']]),
            self::operation('core.menu.management.update', 'core.system', 'action', '编辑菜单', 'core.menu.manage', [['POST', '/adminapi/v1/auth/menu/edit']]),
            self::operation('core.menu.management.delete', 'core.system', 'action', '删除菜单', 'core.menu.manage', [['POST', '/adminapi/v1/auth/menu/delete']]),
            self::operation('core.menu.management.status', 'core.system', 'action', '启用或停用菜单', 'core.menu.manage', [['POST', '/adminapi/v1/auth/menu/update-status']]),

            self::operation('core.system.info', 'core.operations', 'operation', '读取系统信息', 'core.system.read', [['GET', '/adminapi/v1/system/system/info']]),
            self::operation('core.system.cache.clear', 'core.operations', 'action', '清理系统缓存', 'core.system.cache.clear', [['POST', '/adminapi/v1/system/system/clear-cache']]),
        ];
    }

    /** Host API defaults for pages already registered by the Host or an installed module.
     * @return array<string,list<array{string,string}>>
     */
    public static function tenantPageDefaults(): array
    {
        return [
            'core.workbench.index' => [['GET', '/adminapi/v1/workbench/index']],
            'core.member.list' => [['GET', '/adminapi/v1/auth/admin/lists'], ['GET', '/adminapi/v1/auth/admin/detail']],
            'core.department.list' => [['GET', '/adminapi/v1/dept/dept/lists'], ['GET', '/adminapi/v1/dept/dept/all'], ['GET', '/adminapi/v1/dept/dept/detail']],
            'core.role.list' => [['GET', '/adminapi/v1/auth/role/lists']],
            'core.job.list' => [['GET', '/adminapi/v1/dept/jobs/lists']],
            'core.audit.list' => [['GET', '/adminapi/v1/log/operation-log/lists']],
            'peanut.article.articles.detail' => [['GET', '/adminapi/v1/decoration/decoration-page/article-options']],
            'peanut.settings.website' => [
                ['GET', '/adminapi/v1/config/config/get-website'],
                ['GET', '/adminapi/v1/config/config/get-agreement'],
            ],
            'peanut.settings.user' => [['GET', '/adminapi/v1/config/config/get-user'], ['GET', '/adminapi/v1/config/config/get-login']],
            'peanut.settings.hot-search' => [['GET', '/adminapi/v1/setting/hot-search/get-config']],
            'peanut.settings.readiness' => [['GET', '/adminapi/v1/config/readiness/checklist']],
            'peanut.settings.decoration-mobile' => [['GET', '/adminapi/v1/decoration/decoration-page/mobile-lists'], ['GET', '/adminapi/v1/decoration/decoration-page/mobile-detail']],
            'peanut.settings.decoration-tabbar' => [['GET', '/adminapi/v1/decoration/decoration-tabbar/detail']],
            'peanut.settings.decoration-pc' => [['GET', '/adminapi/v1/decoration/decoration-page/pc-lists'], ['GET', '/adminapi/v1/decoration/decoration-page/pc-detail']],
        ];
    }

    /** Host-owned write endpoints used by the optional Settings pages.
     * @return list<array{definition:MenuDefinition,endpoints:list<array{string,string}>}>
     */
    public static function tenantSettingsOperations(): array
    {
        $operations = [
            ['website', 'save', '保存网站设置', '/adminapi/v1/config/config/save-website'],
            ['website', 'save-agreement', '保存协议设置', '/adminapi/v1/config/config/save-agreement'],
            ['user', 'save-user', '保存用户设置', '/adminapi/v1/config/config/save-user'],
            ['user', 'save-login', '保存登录设置', '/adminapi/v1/config/config/save-login'],
            ['hot-search', 'save', '保存热门搜索', '/adminapi/v1/setting/hot-search/set-config'],
            ['decoration-mobile', 'save', '保存移动端装修', '/adminapi/v1/decoration/decoration-page/mobile-save'],
            ['decoration-tabbar', 'save', '保存底部导航', '/adminapi/v1/decoration/decoration-tabbar/save'],
            ['decoration-pc', 'save', '保存 PC 装修', '/adminapi/v1/decoration/decoration-page/pc-save'],
        ];
        return array_map(static function (array $operation): array {
            [$page, $key, $name, $endpoint] = $operation;
            $parent = 'peanut.settings.' . $page;
            return self::operation($parent . '.' . $key, $parent, 'action', $name, 'peanut.settings.manage',
                [['POST', $endpoint]], 'peanut.settings');
        }, $operations);
    }

    /**
     * @param list<array{string,string}> $endpoints
     * @param list<string> $capabilities
     * @return array{definition:MenuDefinition,endpoints:list<array{string,string}>,capabilities:list<string>}
     */
    private static function operation(
        string $key, string $parent, string $type, string $name, ?string $legacyPermission, array $endpoints,
        string $moduleKey = 'core', array $capabilities = [],
    ): array
    {
        return [
            'definition' => new MenuDefinition($key, $moduleKey, 'tenant', $parent, $type, $name, null, null, null, $legacyPermission, ['admin-web']),
            'endpoints' => $endpoints,
            'capabilities' => $capabilities,
        ];
    }

    private function __construct() {}
}
