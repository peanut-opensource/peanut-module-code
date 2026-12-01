<?php

declare(strict_types=1);

use app\adminapi\services\auth\MenuApplicationService;
use app\common\infrastructure\authorization\CoreTenantModuleAdminBridge;
use app\common\services\authorization\AdminAuthorizationService;
use app\common\services\authorization\MenuPermissionUsageQuery;
use app\platform\composition\module\ModuleModuleRegistryFactory;
use PeanutAdmin\Kernel\Menu\MenuRegistry;
use PeanutAdmin\Modules\Identity\Authorization\CorePermissionCatalogSynchronizer;
use PeanutAdmin\Modules\Identity\Authorization\Persistence\ThinkPhpAuthorizationCatalogRepository;
use PeanutAdmin\Modules\Identity\Menu\MenuAdministrationService;
use PeanutAdmin\Modules\Identity\Menu\ThinkPhpMenuCatalogRepository;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;

$server = dirname(__DIR__, 2);
require_once $server . '/vendor/autoload.php';
require_once $server . '/vendor/topthink/framework/src/helper.php';
require_once $server . '/tests/Support/RegisteredMysqlTestResource.php';
require_once $server . '/tests/Support/IsolatedBackendEnvironment.php';
require_once $server . '/tests/Support/ThinkPhpTestConnection.php';
require_once $server . '/tests/Support/IdentityMysqlFixture.php';

$assertions = 0;
function optionalMenuExpect(bool $condition, string $message): void
{
    ++$GLOBALS['assertions'];
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function optionalMenuVisible(ThinkPhpMenuCatalogRepository $repository, array $permissions, array $deployment, array $tenantModules, string $scope = 'tenant'): array
{
    return (new MenuRegistry($repository->activeDefinitions($scope)))->visible(
        $scope === 'tenant' ? 'admin-web' : 'platform-web',
        static fn(string $key): bool => in_array($key, $deployment, true),
        static fn(string $key): bool => in_array($key, $tenantModules, true),
        static fn(string $key): bool => in_array($key, $permissions, true),
    );
}

$environment = getenv('PEANUT_SERVER_ENV_FILE');
if (!is_string($environment) || !str_starts_with($environment, '/') || !is_file($environment)
    || is_link($environment) || !is_readable($environment)) {
    throw new RuntimeException('Explicit isolated backend environment file is required');
}
$app = new \think\App($server);
$app->env->load($environment);
$app->config->set(['mode' => 'multi-tenant'], 'deployment');
$registry = (new ModuleModuleRegistryFactory($server))->fromDeploymentConfig([
    'roots' => array_map('dirname', glob($server . '/app/modules/peanut/*/module.json')),
    'kernel_version' => '1.0.0',
    'registered_client_keys' => ['admin-web', 'platform-web', 'pc-web', 'uniapp'],
])->compiled();
optionalMenuExpect(count($registry->modules) === 22, 'Optional menu fixture must compile all 22 actual modules');
$database = RegisteredMysqlTestResource::configuredDatabaseName();
[$pdo, $created] = RegisteredMysqlTestResource::openEmptyDatabase($database);
try {
    IsolatedBackendEnvironment::activateDatabase(
        IsolatedBackendEnvironment::required('DB_HOST'),
        IsolatedBackendEnvironment::required('DB_PORT'),
        $database,
        IsolatedBackendEnvironment::required('DB_USER'),
        IsolatedBackendEnvironment::required('DB_PASS'),
        'multi-tenant',
    );
    $app->setRuntimePath(sys_get_temp_dir() . '/peanut-optional-menu-' . bin2hex(random_bytes(8)) . '/');
    $app->initialize();
    ThinkPhpTestConnection::fromPdo($pdo);
    $migrationDirectories = glob($server . '/app/modules/peanut/*/database/migrations', GLOB_ONLYDIR);
    $migrationDirectories = array_values(array_filter($migrationDirectories, static fn($path) => !str_contains($path, '/identity/')));
    IdentityMysqlFixture::install($pdo, [...$migrationDirectories, $server . '/database/installation', $server . '/database/migrations']);
    (new CorePermissionCatalogSynchronizer(new ThinkPhpAuthorizationCatalogRepository()))->synchronize();
    $bootstrap = new \PeanutAdmin\Modules\Identity\Platform\Bootstrap\BootstrapService(
        new \PeanutAdmin\Modules\Identity\Audit\AuditService(),
        new \PeanutAdmin\Kernel\Identity\PasswordHasher(),
        new \PeanutAdmin\Kernel\Identity\PasswordPolicy(),
    );
    $platform = $bootstrap->bootstrapPlatformOwner('optional-menu@example.invalid', 'SyntheticOptionalMenus2026!', 'Menu owner', 'optional-menu-bootstrap');
    $owner = $bootstrap->provisionTenantOwnerCandidate($platform->operatorId, 'default', 'Optional menus', 'optional-menu@example.invalid', null, 'Menu owner', 'optional-menu-owner');
    $bootstrap->activateTenantOwner($platform->operatorId, $owner->tenantId, $owner->memberId, 'optional-menu-member-active');
    $bootstrap->activateTenant($platform->operatorId, $owner->tenantId, 'optional-menu-tenant-active');
    $applier = ThinkPhpTestConnection::moduleCatalogs($pdo);
    $applier->apply($registry);
    $manifests = [];
    foreach ($registry->modules as $manifest) {
        $manifests[$manifest->data['key']] = $manifest;
    }
    $applier->beginPackageDeployment($manifests, false, gmdate('Y-m-d H:i:s'));
    $applier->activatePackageDeployment($manifests, false, gmdate('Y-m-d H:i:s'));
    $pdo->exec("INSERT INTO pa_plan(code,name,status,revision,created_at,updated_at) VALUES('optional-menu','Optional menu fixture','active',1,UTC_TIMESTAMP(3),UTC_TIMESTAMP(3))");
    $plan = (int) $pdo->lastInsertId();
    // Keep the fixture effective despite small clock differences between PHP and MySQL hosts.
    $pdo->prepare("INSERT INTO pa_tenant_license(tenant_id,plan_id,status,effective_at,revision,created_at,updated_at) VALUES(?,?,'active',DATE_SUB(UTC_TIMESTAMP(3), INTERVAL 1 MINUTE),1,UTC_TIMESTAMP(3),UTC_TIMESTAMP(3))")->execute([$owner->tenantId, $plan]);
    $pdo->exec("INSERT INTO pa_plan_permission(plan_id,permission_key) SELECT {$plan},`key` FROM pa_permission WHERE status='active' AND `key` NOT LIKE 'platform.%'");
    $repository = new ThinkPhpMenuCatalogRepository(new TenantEntitlementService($registry));
    $permissions = $pdo->query("SELECT `key` FROM pa_permission WHERE status='active'")->fetchAll(PDO::FETCH_COLUMN);
    $deployment = $repository->activeDeploymentModules();
    $tenantModules = $repository->activeTenantModules($owner->tenantId);
    $pages = array_values(array_filter($repository->activeDefinitions('tenant'), static fn($menu) => str_starts_with($menu->moduleKey, 'peanut.') && $menu->type === 'page'));
    // Current declarations contain 32 pages; RichText now contributes an editor, not a standalone document page.
    optionalMenuExpect(count($pages) === 32, 'A current declared module page was lost');
    optionalMenuExpect(count(array_filter($pages, static fn($page) => $page->moduleKey === 'peanut.rich-text')) === 0, 'Retired RichText document menu reappeared');
    $declared = array_column($registry->menus, null, 'key');
    foreach ($pages as $page) {
        $original = $declared[$page->key];
        optionalMenuExpect($page->parentKey === $original['parent_key'] && $page->routeName === $original['route_name']
            && $page->routePath === $original['route_path'] && $page->requiredPermission === $original['required_permission'], 'Menu contribution identity changed: ' . $page->key);
    }
    $visible = optionalMenuVisible($repository, $permissions, $deployment, $tenantModules);
    optionalMenuExpect(count(array_filter($visible, static fn($menu) => $menu->parentKey === null && $menu->type === 'group' && $menu->moduleKey === 'core')) === 6, 'One of the six native menu categories was lost');
    optionalMenuExpect(optionalMenuVisible($repository, [], $deployment, $tenantModules) === [], 'No permissions exposed optional pages or empty categories');
    $articleOnly = optionalMenuVisible($repository, ['peanut.article.list'], $deployment, $tenantModules);
    optionalMenuExpect(count(array_filter($articleOnly, static fn($menu) => $menu->type === 'page')) === 1, 'Article permission gained unrelated leaf pages');
    optionalMenuExpect(optionalMenuVisible($repository, $permissions, [], $tenantModules, 'platform') === [], 'Optional menus escaped client/scope/deployment filtering');

    $oldIds = $pdo->query('SELECT `key`,id FROM pa_system_menu')->fetchAll(PDO::FETCH_KEY_PAIR);
    $pdo->exec("UPDATE pa_system_menu SET name='我的文章',parent_key='core.organization',sort_order=997,icon='my-icon' WHERE `key`='peanut.article.articles'");
    $pdo->exec("UPDATE pa_system_menu SET route_path='/my-oauth' WHERE `key`='peanut.oauth.channels'");
    $before = $pdo->query("SELECT id,name,parent_key,sort_order,icon,route_path,required_permission_id FROM pa_system_menu WHERE `key`='peanut.article.articles'")->fetch(PDO::FETCH_ASSOC);
    $applier->apply($registry);
    optionalMenuExpect($pdo->query("SELECT id,name,parent_key,sort_order,icon,route_path,required_permission_id FROM pa_system_menu WHERE `key`='peanut.article.articles'")->fetch(PDO::FETCH_ASSOC) === $before, 'Reconcile overwrote customized Article identity or presentation');
    optionalMenuExpect($pdo->query("SELECT route_path FROM pa_system_menu WHERE `key`='peanut.oauth.channels'")->fetchColumn() === '/my-oauth', 'Reconcile overwrote customized OAuth path');
    optionalMenuExpect($pdo->query("SELECT menu_conflict_json FROM pa_system_menu WHERE `key`='peanut.article.articles'")->fetchColumn() !== null, 'Customized Article conflict was hidden');
    optionalMenuExpect($pdo->query('SELECT `key`,id FROM pa_system_menu')->fetchAll(PDO::FETCH_KEY_PAIR) === $oldIds, 'Reconcile changed menu IDs');

    $bridge = (new ReflectionClass(CoreTenantModuleAdminBridge::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($bridge, 'menuAdministration'))->setValue($bridge, new MenuAdministrationService());
    $projection = new ReflectionMethod($bridge, 'serverMenuRecords');
    // Each projection represents a new request after any fixture mutation.
    $project = static function () use ($registry, $projection, $bridge, $permissions, $owner): array {
        $entitlements = new TenantEntitlementService($registry);
        $repository = new ThinkPhpMenuCatalogRepository($entitlements);
        $permissions = array_intersect($permissions, $entitlements->permissionKeys($owner->tenantId));
        return $projection->invoke($bridge, optionalMenuVisible($repository, $permissions, $repository->activeDeploymentModules(), $repository->activeTenantModules($owner->tenantId)), $permissions);
    };
    // Exercise the underlying presentation service, not MT access to its ST-only HTTP entry.
    $management = new MenuApplicationService(
        (new ReflectionClass(AdminAuthorizationService::class))->newInstanceWithoutConstructor(),
        (new ReflectionClass(MenuPermissionUsageQuery::class))->newInstanceWithoutConstructor(),
        new MenuAdministrationService(),
    );
    foreach (['peanut.article.articles', 'peanut.oauth.channels'] as $key) {
        $record = $management->detail($key);
        $snapshot = $pdo->prepare('SELECT * FROM pa_system_menu WHERE `key` = ?');
        $snapshot->execute([$key]);
        $unchanged = $snapshot->fetch(PDO::FETCH_ASSOC);
        try {
            $management->edit([...$record, 'perms' => 'malicious.grant']);
            throw new RuntimeException('Unknown permission accepted');
        } catch (\app\common\exception\BusinessException $exception) {
            optionalMenuExpect($exception->errorCode === 'MENU_PERMISSION_INVALID', 'Unknown permission returned an unexpected error');
        }
        $snapshot->execute([$key]);
        optionalMenuExpect($snapshot->fetch(PDO::FETCH_ASSOC) === $unchanged, 'Rejected permission changed the menu record');
        $management->edit([...$record, 'name' => '自定义展示名', 'sort' => 888, 'is_show' => 0, 'is_cache' => 1,
            'paths' => '/malicious', 'component' => 'malicious/component']);
        $applier->apply($registry);
        $edited = $management->detail($key);
        optionalMenuExpect($edited['name'] === '自定义展示名' && $edited['sort'] === 888 && $edited['is_show'] === 0 && $edited['is_cache'] === 1, 'Optional presentation edit was overwritten');
        optionalMenuExpect($edited['perms'] === $record['perms'] && $edited['paths'] === $record['paths'] && $edited['component'] === $record['component'], 'Optional menu management changed immutable contribution fields');
        $management->updateStatus($key, 1);
        $applier->apply($registry);
        optionalMenuExpect(count(array_filter($project(), static fn($row) => $row['menu_key'] === $key)) === 0, 'Disabled optional menu remained projected');
        $management->updateStatus($key, 0);
        try {
            $management->delete($key);
            throw new RuntimeException('Managed optional menu deletion accepted');
        } catch (\app\common\exception\BusinessException) {
            optionalMenuExpect(true, 'Managed optional delete rejected');
        }
    }

    // Model an existing presentation override using a compiled native category.
    $groupRows = $pdo->query("SELECT id, `key` FROM pa_system_menu WHERE `key`='core.organization' AND type='group'")->fetchAll(PDO::FETCH_ASSOC);
    optionalMenuExpect(count($groupRows) === 1, 'Native Member category was not unique');
    $groupId = (int) $groupRows[0]['id'];
    $groupKey = $groupRows[0]['key'];
    $pdo->prepare("UPDATE pa_system_menu SET parent_key=? WHERE `key`='peanut.member.account-log'")->execute([$groupKey]);
    $applier->apply($registry);
    $memberRows = array_values(array_filter($project(), static fn($row) => $row['menu_key'] === 'peanut.member.account-log'));
    optionalMenuExpect(count($memberRows) === 1 && $memberRows[0]['pid'] === $groupId, 'Member projection overrode a customized parent');
    $pdo->prepare('UPDATE pa_system_menu SET is_disable=1 WHERE `key`=?')->execute([$groupKey]);
    optionalMenuExpect(count(array_filter($project(), static fn($row) => $row['menu_key'] === 'peanut.member.account-log')) === 0, 'Disabled customized category leaked Member page');
    $pdo->prepare('UPDATE pa_system_menu SET is_disable=0 WHERE `key`=?')->execute([$groupKey]);

    $applier->disableActivePackageModules(['peanut.notification']);
    optionalMenuExpect(!in_array('peanut.notification', $repository->activeDeploymentModules(), true), 'Deployment-disabled optional module remained available');
    optionalMenuExpect(count(array_filter($project(), static fn($row) => $row['module_key'] === 'peanut.notification')) === 0, 'Deployment-disabled Notification menus remained visible');
    $applier->activatePackageDeployment(['peanut.notification' => $manifests['peanut.notification']], false, gmdate('Y-m-d H:i:s'));
    optionalMenuExpect(in_array('peanut.notification', $repository->activeTenantModules($owner->tenantId), true), 'Active deployment was unavailable to the admin menu');
    optionalMenuExpect(count(array_filter($project(), static fn($row) => $row['module_key'] === 'peanut.notification')) > 0, 'Granted Notification menus did not return after reactivation');
    $pdo->exec("UPDATE pa_tenant_license SET status='suspended' WHERE tenant_id={$owner->tenantId}");
    $optionalKeys = array_values(array_filter(array_keys($manifests), static fn($key) => !$registry->isRequiredTenantFoundation($key)));
    $suspendedEntitlements = new TenantEntitlementService($registry);
    optionalMenuExpect(array_column($suspendedEntitlements->licenses($owner->tenantId), 'state') === ['suspended'], 'Fresh request did not observe suspended license');
    optionalMenuExpect(in_array('peanut.notification', $suspendedEntitlements->deployedModuleKeys(), true), 'Suspending a plan removed an active deployment');
    optionalMenuExpect(count(array_filter($project(), static fn($row) => in_array($row['module_key'], $optionalKeys, true))) === 0, 'Suspended license leaked optional module menus');
    $pdo->exec("UPDATE pa_tenant_license SET status='active' WHERE tenant_id={$owner->tenantId}");
    $applier->retire(['peanut.notification']);
    optionalMenuExpect(count(array_filter($repository->activeDefinitions('tenant'), static fn($menu) => $menu->moduleKey === 'peanut.notification')) === 0, 'Retirement left active optional menus');
    $applier->apply($registry, ['peanut.notification']);
    optionalMenuExpect(count(array_filter($repository->activeDefinitions('tenant'), static fn($menu) => $menu->moduleKey === 'peanut.notification')) === 4, 'Reinstall did not restore current Notification contributions');
    $customized = $pdo->query("SELECT id,name,parent_key FROM pa_system_menu WHERE `key`='peanut.article.articles'")->fetch(PDO::FETCH_ASSOC);
    $applier->retire(['peanut.article']);
    optionalMenuExpect(count(array_filter($project(), static fn($row) => $row['module_key'] === 'peanut.article')) === 0, 'Retired Article menu re-entered through customized presentation');
    $applier->apply($registry, ['peanut.article']);
    optionalMenuExpect($pdo->query("SELECT id,name,parent_key FROM pa_system_menu WHERE `key`='peanut.article.articles' AND status='active'")->fetch(PDO::FETCH_ASSOC) === $customized, 'Reinstall lost customized Article presentation or ID');
    $applier->apply($registry);
    $customMenus = new MenuAdministrationService();
    $customMenus->createCustom(['key' => 'custom.fixture-group', 'type' => 'group', 'name' => 'Fixture group']);
    $customMenus->createCustom(['key' => 'custom.fixture-page', 'type' => 'page', 'name' => 'Fixture page',
        'parent_key' => 'custom.fixture-group', 'paths' => '/fixture-page', 'component' => 'fixture/page']);
    $customRows = static fn(): array => $pdo->query("SELECT id,`key`,parent_key,status FROM pa_system_menu
        WHERE module_key='application' AND source='custom' AND `key` IN ('custom.fixture-group','custom.fixture-page')
        ORDER BY `key`")->fetchAll(PDO::FETCH_ASSOC);
    $beforeSync = $customRows();
    optionalMenuExpect(array_column($beforeSync, 'status') === ['active', 'active']
        && $beforeSync[1]['parent_key'] === 'custom.fixture-group', 'Custom parent and child were not created');
    $snapshot = $management->records();
    $applier->apply($registry);
    optionalMenuExpect($customRows() === $beforeSync, 'Full registry reconciliation retired the application custom menu tree');
    optionalMenuExpect($management->records() === $snapshot, 'Repeated reconcile changed optional menu presentation or identities');
    echo 'OPTIONAL_MENU_GROUPING_OK assertions=' . $assertions . ' real_mysql=true modules=22 declared_pages=32' . PHP_EOL;
} finally {
    RegisteredMysqlTestResource::cleanup($pdo, $database, $created);
}
