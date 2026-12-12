<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Tests\Auth;

use PDO;
use PeanutAdmin\Kernel\Menu\MenuCatalogRepository;
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Kernel\Module\ManifestDocument;
use PeanutAdmin\Modules\Identity\Menu\CoreMenuCatalog;
use PeanutAdmin\Modules\Identity\Menu\MenuCatalogSynchronizer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use think\facade\Db;
use ThinkPhpTestConnection;

require_once dirname(__DIR__, 4) . '/Support/ThinkPhpTestConnection.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ModuleNodeCapabilityTest extends TestCase
{
    public function testWebsiteAgreementHasSeparateReadAndWriteBindings(): void
    {
        $page = CoreMenuCatalog::tenantPageDefaults()['peanut.settings.website'];
        self::assertContains(['GET', '/adminapi/v1/config/config/get-website'], $page);
        self::assertContains(['GET', '/adminapi/v1/config/config/get-agreement'], $page);
        self::assertNotContains(['POST', '/adminapi/v1/config/config/save-agreement'], $page);
        $operations = [];
        foreach (CoreMenuCatalog::tenantSettingsOperations() as $entry) {
            self::assertArrayNotHasKey($entry['definition']->key, $operations);
            $operations[$entry['definition']->key] = $entry;
        }
        $save = $operations['peanut.settings.website.save'];
        $agreement = $operations['peanut.settings.website.save-agreement'];
        self::assertSame([['POST', '/adminapi/v1/config/config/save-website']], $save['endpoints']);
        self::assertSame([['POST', '/adminapi/v1/config/config/save-agreement']], $agreement['endpoints']);
        self::assertSame('peanut.settings.website', $agreement['definition']->parentKey);
        self::assertSame('peanut.settings', $agreement['definition']->moduleKey);
        self::assertSame('peanut.settings.manage', $agreement['definition']->requiredPermission);
        self::assertSame('tenant', $agreement['definition']->scope);
    }

    public function testSyncRevokesOnlyAuthorEdgesEvenIfTheNodeSurvivesRemoval(): void
    {
        new \think\App(sys_get_temp_dir());
        $pdo = new PDO('sqlite::memory:');
        ThinkPhpTestConnection::fromPdo($pdo);
        $pdo->exec(<<<'SQL'
            CREATE TABLE pa_system_menu (id INTEGER PRIMARY KEY, key TEXT UNIQUE, module_key TEXT, scope TEXT DEFAULT 'tenant',
                source TEXT DEFAULT 'module', status TEXT DEFAULT 'active', default_member INTEGER DEFAULT 0);
            CREATE TABLE pa_system_api (id TEXT PRIMARY KEY, audience TEXT, module_key TEXT, access_mode TEXT, status TEXT, method TEXT, path TEXT);
            CREATE TABLE pa_menu_api_binding_state (menu_id INTEGER, tenant_id INTEGER, revision INTEGER, platform_override INTEGER DEFAULT 0);
            CREATE TABLE pa_menu_api_binding (menu_id INTEGER, tenant_id INTEGER, api_id TEXT);
            CREATE TABLE pa_tenant_node_capability (menu_id INTEGER, capability_key TEXT, module_key TEXT, is_core INTEGER, is_authored INTEGER DEFAULT 0,
                PRIMARY KEY (menu_id,capability_key));
            CREATE TABLE pa_tenant_default_member_api (menu_id INTEGER, api_id TEXT);
            INSERT INTO pa_system_menu (id,key,module_key) VALUES (1,'example.orders.submit','example.orders'),(2,'example.other.node','example.other');
            INSERT INTO pa_menu_api_binding_state VALUES (1,0,8,1),(1,45,3,0);
            INSERT INTO pa_tenant_node_capability VALUES (1,'example.orders.retained','example.orders',0,0),(2,'example.other.read','example.other',0,1);
            SQL);
        $endpoints = CoreMenuCatalog::tenantPageDefaults();
        $definitions = array_column(CoreMenuCatalog::definitions(), null, 'key');
        $endpoints = array_intersect_key($endpoints, $definitions);
        foreach (CoreMenuCatalog::tenantOperationDefaults() as $entry) {
            $endpoints[$entry['definition']->key] = $entry['endpoints'];
            $definitions[$entry['definition']->key] = $entry['definition'];
        }
        $insertMenu = $pdo->prepare('INSERT INTO pa_system_menu (key,module_key) VALUES (?,?)');
        $insertApi = $pdo->prepare("INSERT OR IGNORE INTO pa_system_api VALUES (?,'tenant','peanut.admin','tenant_permission','active',?,?)");
        foreach ($endpoints as $key => $bindings) {
            $insertMenu->execute([$key, $definitions[$key]->moduleKey]);
            foreach ($bindings as [$method, $path]) {
                $insertApi->execute([hash('sha256', "$method $path"), $method, $path]);
            }
        }

        $manifest = ManifestDocument::fromObject('/fixture', (object) ['key' => 'example.orders']);
        $synchronizer = new MenuCatalogSynchronizer($this->createStub(MenuCatalogRepository::class));
        $sync = static function (array $menus) use ($synchronizer, $manifest): bool {
            $registry = new CompiledModuleRegistry([$manifest], [], [], $menus, 'fixture');
            return Db::transaction(fn() => $synchronizer->synchronize($registry, MenuCatalogSynchronizer::MENU_STEP_API_DEFAULTS));
        };
        $node = ['key' => 'example.orders.submit', 'scope' => 'tenant', 'module_key' => 'example.orders', 'type' => 'operation',
            'name' => 'Submit', 'client_keys' => ['admin-web'], 'required_permission' => 'example.orders.legacy', 'api_bindings' => [],
            'capabilities' => ['example.orders.submit','example.orders.retained']];
        $keys = static fn() => $pdo->query('SELECT capability_key FROM pa_tenant_node_capability WHERE menu_id=1 ORDER BY capability_key')->fetchAll(PDO::FETCH_COLUMN);

        self::assertTrue($sync([$node]));
        self::assertSame(['example.orders.retained', 'example.orders.submit'], $keys());
        self::assertFalse($sync([$node]));
        unset($node['capabilities']);
        self::assertTrue($sync([$node]));
        self::assertSame(['example.orders.retained'], $keys());
        $node['capabilities'] = ['example.orders.revised'];
        self::assertTrue($sync([$node]));
        self::assertTrue($sync([]));
        self::assertFalse($sync([]));
        self::assertSame(['example.orders.retained'], $keys());
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM pa_tenant_node_capability WHERE menu_id=2')->fetchColumn());
        self::assertSame([8, 3], $pdo->query('SELECT revision FROM pa_menu_api_binding_state WHERE menu_id=1 ORDER BY tenant_id')->fetchAll(PDO::FETCH_COLUMN));
    }
}
