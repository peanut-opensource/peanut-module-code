<?php

declare(strict_types=1);

use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Modules\Identity\Menu\CoreMenuCatalog;
use PeanutAdmin\Modules\Identity\Menu\MenuCatalogSynchronizer;
use PeanutAdmin\Modules\Identity\Menu\ThinkPhpMenuCatalogRepository;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

require_once dirname(__DIR__) . '/Support/ThinkPhpTestConnection.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TenantOperationCatalogDefaultsTest extends TestCase
{
    private PDO $db;
    private CompiledModuleRegistry $registry;
    private ThinkPhpMenuCatalogRepository $repository;

    protected function setUp(): void
    {
        new think\App(sys_get_temp_dir());
        $this->db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        ThinkPhpTestConnection::fromPdo($this->db);
        $this->db->exec(<<<'SQL'
            CREATE TABLE pa_permission (id INTEGER PRIMARY KEY, "key" TEXT UNIQUE, status TEXT);
            CREATE TABLE pa_system_menu (
              id INTEGER PRIMARY KEY, "key" TEXT UNIQUE, module_key TEXT, source TEXT, scope TEXT, parent_key TEXT,
              type TEXT, name TEXT, route_name TEXT, route_path TEXT, component_key TEXT, icon TEXT, sort_order INTEGER,
              required_permission_id INTEGER, instance_permission_id INTEGER, client_keys_json TEXT, status TEXT,
              is_show INTEGER, is_cache INTEGER, is_disable INTEGER, manifest_digest TEXT, updated_at TEXT,
              created_at TEXT, upstream_defaults_json TEXT, menu_conflict_json TEXT, default_member INTEGER NOT NULL DEFAULT 0
            );
            SQL);
        $insertPermission = $this->db->prepare("INSERT OR IGNORE INTO pa_permission (\"key\",status) VALUES (?,'active')");
        foreach ([...CoreMenuCatalog::definitions(), ...CoreMenuCatalog::platformPrerequisiteOperations()] as $definition) {
            if ($definition->requiredPermission !== null) {
                $insertPermission->execute([$definition->requiredPermission]);
            }
        }
        $this->registry = new CompiledModuleRegistry([], [], [], [], 'tenant-operation-defaults-fixture');
        $this->repository = new ThinkPhpMenuCatalogRepository(new TenantEntitlementService($this->registry));
    }

    public function testNativeSyncSeedsAndRevisesOnlyAuthorDefaultsWithoutReplacingOverrides(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE pa_system_api (
              id TEXT PRIMARY KEY, audience TEXT, module_key TEXT, access_mode TEXT, status TEXT, method TEXT, path TEXT
            );
            CREATE TABLE pa_menu_api_binding_state (menu_id INTEGER, tenant_id INTEGER, revision INTEGER, platform_override INTEGER NOT NULL DEFAULT 0,
              PRIMARY KEY(menu_id,tenant_id));
            CREATE TABLE pa_menu_api_binding (menu_id INTEGER, tenant_id INTEGER, api_id TEXT,
              PRIMARY KEY(menu_id,tenant_id,api_id));
            CREATE TABLE pa_tenant_node_capability (menu_id INTEGER, capability_key TEXT, module_key TEXT, is_core INTEGER,
              PRIMARY KEY(menu_id,capability_key));
            CREATE TABLE pa_tenant_default_member_api (menu_id INTEGER, api_id TEXT, PRIMARY KEY(menu_id,api_id));
            SQL);
        $insertPermission = $this->db->prepare("INSERT OR IGNORE INTO pa_permission (\"key\",status) VALUES (?,'active')");
        $insertApi = $this->db->prepare("INSERT OR IGNORE INTO pa_system_api VALUES (?,'tenant','peanut.admin','tenant_permission','active',?,?)");
        $hostMenuKeys = array_map(static fn($menu): string => $menu->key, CoreMenuCatalog::definitions());
        $endpointsByMenu = array_intersect_key(CoreMenuCatalog::tenantPageDefaults(), array_fill_keys($hostMenuKeys, true));
        foreach (CoreMenuCatalog::tenantOperationDefaults() as $entry) {
            $insertPermission->execute([$entry['definition']->requiredPermission]);
            $endpointsByMenu[$entry['definition']->key] = $entry['endpoints'];
        }
        $uniqueApis = [];
        $bindingCount = 0;
        foreach ($endpointsByMenu as $endpoints) {
            foreach ($endpoints as [$method, $path]) {
                $apiId = hash('sha256', "$method $path");
                $insertApi->execute([$apiId, $method, $path]);
                $uniqueApis[$apiId] = true;
                ++$bindingCount;
            }
        }
        $wrongAudienceId = str_repeat('f', 64);
        $this->db->prepare("INSERT INTO pa_system_api VALUES (?,'platform','peanut.admin','platform_permission','active','GET','/adminapi/v1/auth/menu/all')")
            ->execute([$wrongAudienceId]);

        self::assertFalse($this->synchronize(MenuCatalogSynchronizer::MENU_STEP_CATALOG));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM pa_menu_api_binding'));
        self::assertTrue($this->synchronize(MenuCatalogSynchronizer::MENU_STEP_API_DEFAULTS));
        self::assertSame(count($endpointsByMenu), $this->scalar('SELECT COUNT(*) FROM pa_menu_api_binding_state WHERE tenant_id=0'));
        self::assertSame($bindingCount, $this->scalar('SELECT COUNT(*) FROM pa_menu_api_binding WHERE tenant_id=0'));
        self::assertSame(count($uniqueApis), $this->scalar('SELECT COUNT(DISTINCT api_id) FROM pa_menu_api_binding'));
        $sharedId = hash('sha256', 'GET /adminapi/v1/auth/menu/all');
        self::assertSame(3, $this->scalar("SELECT COUNT(*) FROM pa_menu_api_binding WHERE api_id='{$sharedId}'"));
        $rolePageId = hash('sha256', 'GET /adminapi/v1/auth/role/lists');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM pa_menu_api_binding b JOIN pa_system_menu m ON m.id=b.menu_id WHERE b.api_id='{$rolePageId}' AND m.\"key\"='core.role.list'"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM pa_menu_api_binding WHERE api_id='{$wrongAudienceId}'"));
        self::assertNotContains('core.menu.catalog', array_column($this->repository->activeDefinitions('tenant'), 'key'));
        self::assertFalse($this->synchronize());

        $menuId = $this->scalar("SELECT id FROM pa_system_menu WHERE \"key\"='core.menu.catalog'");
        $this->db->exec("INSERT INTO pa_menu_api_binding_state (menu_id,tenant_id,revision) VALUES ({$menuId},75,7)");
        $this->db->exec("DELETE FROM pa_menu_api_binding WHERE menu_id={$menuId} AND tenant_id=0");
        self::assertTrue($this->synchronize());
        self::assertSame(2, $this->scalar("SELECT revision FROM pa_menu_api_binding_state WHERE menu_id={$menuId} AND tenant_id=0"));
        self::assertSame(7, $this->scalar("SELECT revision FROM pa_menu_api_binding_state WHERE menu_id={$menuId} AND tenant_id=75"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM pa_menu_api_binding WHERE menu_id={$menuId} AND tenant_id=75"));
        $bundleStatus = "SELECT status FROM pa_system_menu WHERE key='platform.permission.bundle.list'";
        self::assertSame('active', $this->db->query($bundleStatus)->fetchColumn());
        $this->db->exec("CREATE TABLE pa_platform_role_authorization_source (id INTEGER PRIMARY KEY, mode TEXT)");
        $this->db->exec("INSERT INTO pa_platform_role_authorization_source VALUES (1,'direct')");
        $this->synchronize(MenuCatalogSynchronizer::MENU_STEP_CATALOG);
        self::assertSame('retired', $this->db->query($bundleStatus)->fetchColumn());
        $this->synchronize(MenuCatalogSynchronizer::MENU_STEP_CATALOG);
        self::assertSame('retired', $this->db->query($bundleStatus)->fetchColumn());
    }

    private function synchronize(?string $menuStep = null): bool
    {
        return Db::transaction(fn(): bool => (new MenuCatalogSynchronizer($this->repository))->synchronize($this->registry, $menuStep));
    }

    private function scalar(string $sql): int
    {
        return (int) $this->db->query($sql)->fetchColumn();
    }
}
