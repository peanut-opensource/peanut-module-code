<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Tests\Auth;

use app\adminapi\controller\auth\DataPolicyController;
use app\common\execution\{AdminExecutionContext, CurrentExecutionContext, ExecutionContextStore};
use PDO;
use PeanutAdmin\DataPermission\Target\TargetResolverRegistry;
use PeanutAdmin\Kernel\Auth\{TenantContext, ValidatedTenantSession};
use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Kernel\Authorization\TenantAuthorizationEvaluator;
use PeanutAdmin\Kernel\Menu\MenuCatalogRepository;
use PeanutAdmin\Kernel\Module\{CompiledModuleRegistry, ManifestDocument};
use PeanutAdmin\Modules\Identity\Audit\AuditService;
use PeanutAdmin\Modules\Identity\Authorization\{ApiPermissionCatalog, TenantRoleNodeAuthorization, TenantRoleNodeGrantStore, ThinkPhpTenantAuthorizationRepository};
use PeanutAdmin\Modules\Identity\Contract\TenantAuthorizationQuery;
use PeanutAdmin\Modules\Identity\DataPermission\Application\DataPolicyAdminService;
use PeanutAdmin\Modules\Identity\DataPermission\Catalog\ThinkPhpResourceOperationCatalog;
use PeanutAdmin\Modules\Identity\Membership\Query\ThinkPhpTenantMemberDirectory;
use PeanutAdmin\Modules\Identity\Menu\{CoreMenuCatalog, MenuCatalogSynchronizer};
use PeanutAdmin\Modules\Identity\Module\{ModuleAvailabilityService, TenantEntitlementService};
use PeanutAdmin\Testing\Authorization\FixtureTargetResolver;
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;
use think\App;
use think\facade\Db;

require_once dirname(__DIR__, 4) . '/Support/ThinkPhpTestConnection.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PreciseDataPolicySaveTest extends TestCase
{
    private const SAVE = 'core.role.data-policy.save';
    private const PATH = '/adminapi/v1/auth/data-policy/replace';

    private PDO $db;
    private App $app;
    private ExecutionContextStore $contexts;
    private TenantContext $actor;
    private TenantRoleNodeAuthorization $nodes;
    private DataPolicyController $controller;
    private int $saveId;
    private CompiledModuleRegistry $registry;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 5) . '/vendor/topthink/framework/src/helper.php';
        $this->app = new App(sys_get_temp_dir());
        $this->db = new PDO('sqlite::memory:');
        $this->db->sqliteCreateFunction('UTC_TIMESTAMP', static fn(int $precision): string => gmdate('Y-m-d H:i:s'));
        \ThinkPhpTestConnection::fromPdo($this->db);
        $this->db->exec(<<<'SQL'
            CREATE TABLE pa_system_menu (id INTEGER PRIMARY KEY, key TEXT UNIQUE, module_key TEXT, type TEXT, route_path TEXT, scope TEXT DEFAULT 'tenant',
                source TEXT DEFAULT 'module', status TEXT DEFAULT 'active', is_disable INTEGER DEFAULT 0, default_member INTEGER DEFAULT 0);
            CREATE TABLE pa_system_api (id TEXT PRIMARY KEY, method TEXT, path TEXT, module_key TEXT DEFAULT 'peanut.admin', audience TEXT DEFAULT 'tenant',
                access_mode TEXT DEFAULT 'tenant_permission', status TEXT DEFAULT 'active', default_permission_keys TEXT DEFAULT '[]', prerequisite_permission_keys TEXT DEFAULT '[]');
            CREATE TABLE pa_menu_api_binding_state (menu_id INTEGER, tenant_id INTEGER, revision INTEGER, platform_override INTEGER DEFAULT 0);
            CREATE TABLE pa_menu_api_binding (menu_id INTEGER, tenant_id INTEGER, api_id TEXT);
            CREATE TABLE pa_tenant_node_capability (menu_id INTEGER, capability_key TEXT, module_key TEXT, is_core INTEGER, is_authored INTEGER DEFAULT 0, PRIMARY KEY(menu_id,capability_key));
            CREATE TABLE pa_tenant_default_member_api (menu_id INTEGER, api_id TEXT);
            CREATE TABLE pa_tenant_role_api (tenant_id INTEGER, role_id INTEGER, api_id TEXT);
            CREATE TABLE pa_tenant_standalone_api (api_id TEXT, required_module_key TEXT);
            CREATE TABLE pa_plan_api_entitlement (plan_id INTEGER, api_id TEXT);
            CREATE TABLE pa_tenant_direct_operation (capability_key TEXT, module_key TEXT, is_core INTEGER);
            CREATE TABLE pa_tenant_role_operation (tenant_id INTEGER, role_id INTEGER, capability_key TEXT);
            CREATE TABLE pa_tenant_role_node (tenant_id INTEGER, role_id INTEGER, menu_id INTEGER);
            CREATE TABLE pa_plan_menu (plan_id INTEGER, menu_id INTEGER);
            CREATE TABLE pa_plan (id INTEGER PRIMARY KEY, code TEXT, name TEXT, revision INTEGER, menu_selection_configured INTEGER);
            CREATE TABLE pa_tenant_license (id INTEGER PRIMARY KEY, tenant_id INTEGER, plan_id INTEGER, status TEXT, effective_at TEXT, expires_at TEXT, revision INTEGER);
            CREATE TABLE pa_tenant (id INTEGER PRIMARY KEY, status TEXT, role_authorization_source TEXT, authorization_revision INTEGER DEFAULT 1, updated_at TEXT);
            CREATE TABLE pa_tenant_member (id INTEGER PRIMARY KEY, tenant_id INTEGER, account_id INTEGER, status TEXT);
            CREATE TABLE pa_member_role (tenant_id INTEGER, tenant_member_id INTEGER, role_id INTEGER);
            CREATE TABLE pa_role (id INTEGER PRIMARY KEY, tenant_id INTEGER, key TEXT, is_builtin INTEGER DEFAULT 0, status TEXT DEFAULT 'active', authorization_revision INTEGER DEFAULT 1, updated_at TEXT);
            CREATE TABLE pa_module_installation (module_key TEXT, status TEXT, installed_version TEXT, manifest_schema_version INTEGER, manifest_digest TEXT, revision INTEGER);
            CREATE TABLE pa_data_permission (id INTEGER PRIMARY KEY, tenant_id INTEGER, role_id INTEGER, resource_key TEXT, scope_type TEXT, custom_targets_json TEXT,
                condition_groups_json TEXT, status TEXT, reason TEXT, valid_from TEXT, valid_until TEXT, created_by_member_id INTEGER, updated_by_member_id INTEGER,
                created_at TEXT, updated_at TEXT, revision INTEGER);
            CREATE TABLE pa_tenant_audit_event (id INTEGER PRIMARY KEY, tenant_id INTEGER, event_type TEXT, action TEXT, outcome TEXT, actor_tenant_id INTEGER,
                actor_tenant_member_id INTEGER, actor_account_id INTEGER, actor_type TEXT, target_resource_type TEXT, target_resource_id TEXT, boundary_target_type TEXT,
                boundary_target_id TEXT, target_count INTEGER, target_set_digest TEXT, request_id TEXT, metadata_json TEXT, occurred_at TEXT);
            CREATE TABLE fixture_project (id TEXT PRIMARY KEY, tenant_id INTEGER);
            INSERT INTO fixture_project VALUES ('local',1),('foreign',2);
            INSERT INTO pa_tenant (id,status,role_authorization_source) VALUES (1,'active','direct'),(2,'active','direct');
            INSERT INTO pa_tenant_member VALUES (11,1,101,'active');
            INSERT INTO pa_role (id,tenant_id,key) VALUES (21,1,'custom.editor'),(22,1,'custom.reader'),(23,2,'custom.reader');
            INSERT INTO pa_member_role VALUES (1,11,21);
            INSERT INTO pa_plan VALUES (31,'selected','Selected plan',1,1);
            INSERT INTO pa_tenant_license VALUES (41,1,31,'active','2020-01-01',NULL,1);
            SQL);

        $target = ['key' => 'fixture.project', 'resolver' => 'fixture.project', 'catalog_provider' => 'fixture.project'];
        $operation = ['key' => 'read', 'access_mode' => 'read', 'target_cardinality' => 'single', 'permission_match' => 'all',
            'permissions' => ['fixture.project.read'], 'conditions' => [['key' => 'core.specified_objects', 'selector_resource_key' => 'fixture.project']],
            'target_types' => [['target_role' => 'primary', 'target_resource_key' => 'fixture.project', 'input_mode' => 'explicit',
                'policy_selection_permission' => 'fixture.project.select']]];
        $manifest = ManifestDocument::fromObject('/fixture', (object) ['key' => 'fixture.projects', 'version' => '1.0.0', 'schema_version' => 1,
            'catalog' => ['target_types' => [$target], 'protected_resources' => [['key' => 'fixture.project', 'provider' => 'fixture.project',
                'ownership' => 'tenant', 'operations' => [$operation]]]]]);
        $registry = new CompiledModuleRegistry([$manifest], [], [], [], 'fixture');
        $this->db->prepare("INSERT INTO pa_module_installation VALUES ('fixture.projects','active','1.0.0',1,?,1)")->execute([$manifest->digest]);
        $this->registry = $registry;
        $this->seedMenus();

        $entitlements = new TenantEntitlementService($registry);
        $this->nodes = new TenantRoleNodeAuthorization(new ApiPermissionCatalog(), new ModuleAvailabilityService($registry), $entitlements, new TenantRoleNodeGrantStore());
        $this->app->instance(TenantRoleNodeAuthorization::class, $this->nodes);
        $catalog = new ThinkPhpResourceOperationCatalog($registry, $entitlements);
        $permissions = new TenantAuthorizationEvaluator(new ThinkPhpTenantAuthorizationRepository($entitlements, new TenantAuthorizationQuery(new ThinkPhpTenantMemberDirectory(), $registry)));
        $targets = new TargetResolverRegistry();
        $targets->register('fixture.project', new FixtureTargetResolver('fixture.project'));
        $this->contexts = new ExecutionContextStore();
        $this->app->instance(CurrentExecutionContext::class, new CurrentExecutionContext($this->contexts));
        $this->controller = new DataPolicyController($this->app, new DataPolicyAdminService($catalog, $targets, new AuditService(), $permissions), $catalog);
        $this->actor = TenantContext::fromValidatedSession(new ValidatedTenantSession(1, 'fixture', 1, 101, 11, 'admin-web', new \DateTimeImmutable(), 1, 1), 'fixture-request');
    }

    private function seedMenus(): void
    {
        $definitions = array_column(CoreMenuCatalog::definitions(), null, 'key');
        $endpoints = array_intersect_key(CoreMenuCatalog::tenantPageDefaults(), $definitions);
        foreach (CoreMenuCatalog::tenantOperationDefaults() as $entry) {
            $definition = $entry['definition'];
            $definitions[$definition->key] = $definition;
            $endpoints[$definition->key] = $entry['endpoints'];
        }
        $menu = $this->db->prepare('INSERT INTO pa_system_menu (key,module_key,type) VALUES (?,?,?)');
        $api = $this->db->prepare('INSERT OR IGNORE INTO pa_system_api (id,method,path,default_permission_keys) VALUES (?,?,?,?)');
        foreach ($endpoints as $key => $bindings) {
            $definition = $definitions[$key];
            $menu->execute([$key, $definition->moduleKey, $definition->type]);
            foreach ($bindings as [$method, $path]) {
                $api->execute([hash('sha256', "$method $path"), $method, $path, json_encode(array_filter([$definition->requiredPermission]), JSON_THROW_ON_ERROR)]);
            }
        }
        $this->synchronizeCapabilities();
        $this->saveId = (int) Db::name('system_menu')->where('key', self::SAVE)->value('id');
        foreach (['fixture.project.read', 'fixture.project.select'] as $key) {
            $menu->execute([$key, 'fixture.projects', 'operation']);
            $id = (int) $this->db->lastInsertId();
            Db::name('tenant_node_capability')->insert(['menu_id' => $id, 'capability_key' => $key, 'module_key' => 'fixture.projects', 'is_core' => 0]);
            Db::name('plan_menu')->insert(['plan_id' => 31, 'menu_id' => $id]);
            Db::name('tenant_role_node')->insert(['tenant_id' => 1, 'role_id' => 21, 'menu_id' => $id]);
        }
    }

    private function synchronizeCapabilities(): void
    {
        $sync = new MenuCatalogSynchronizer($this->createStub(MenuCatalogRepository::class));
        Db::transaction(fn() => $sync->synchronize($this->registry, MenuCatalogSynchronizer::MENU_STEP_API_DEFAULTS));
    }

    private function save(int $role = 22, string $target = 'local', ?int $revision = null): array
    {
        $input = ['role_id' => $role, 'resource_key' => 'fixture.project', 'operation' => 'read', 'expected_revision' => $revision,
            'policy' => ['status' => 'active', 'groups' => [['name' => 'Only selected projects', 'conditions' => [[
                'condition_key' => 'core.specified_objects', 'target_set' => ['name' => 'Projects', 'target_resource_key' => 'fixture.project',
                    'targets' => [['target_id' => $target]]],
            ]]]]]];
        $this->app->request->withHeader(['Content-Type' => 'application/json'])->withInput(json_encode($input, JSON_THROW_ON_ERROR));
        $context = new AdminExecutionContext($this->actor, self::PATH);
        return $this->contexts->run($context, fn() => $this->controller->replace()->getData()['data']);
    }

    private function assertRejected(callable $save, string $code, int $status = 403): void
    {
        try {
            $save();
            self::fail("Expected {$code}");
        } catch (AdminAccessException $error) {
            self::assertSame($code, $error->errorCode);
            self::assertSame($status, $error->httpStatus);
        }
    }

    public function testPrecisePolicyRequiresBothRoleAndPlanAndRetainsTenantBoundaries(): void
    {
        $roleEdge = ['tenant_id' => 1, 'role_id' => 21, 'menu_id' => $this->saveId];
        $planEdge = ['plan_id' => 31, 'menu_id' => $this->saveId];
        Db::name('plan_menu')->insert($planEdge);
        self::assertFalse($this->nodes->allowsEndpoint($this->actor, 'PUT', self::PATH));
        $this->assertRejected(fn() => $this->save(), 'AUTHZ_PERMISSION_DENIED');

        Db::name('plan_menu')->where($planEdge)->delete();
        Db::name('tenant_role_node')->insert($roleEdge);
        self::assertFalse($this->nodes->allowsEndpoint($this->actor, 'PUT', self::PATH));
        $this->assertRejected(fn() => $this->save(), 'AUTHZ_PERMISSION_DENIED');
        self::assertSame(0, Db::name('data_permission')->count());

        Db::name('plan_menu')->insert($planEdge);
        self::assertTrue($this->nodes->allowsEndpoint($this->actor, 'PUT', self::PATH));
        // Existing installations can have a bound PUT and selected node before this named edge is synchronized.
        $capability = ['menu_id' => $this->saveId, 'capability_key' => 'core.role.data-policy.manage'];
        self::assertSame(1, Db::name('tenant_node_capability')->where($capability)->delete());
        self::assertTrue($this->nodes->allowsEndpoint($this->actor, 'PUT', self::PATH));
        $this->assertRejected(fn() => $this->save(), 'AUTHZ_PERMISSION_DENIED');
        self::assertSame(0, Db::name('data_permission')->count());
        self::assertSame(0, Db::name('tenant_audit_event')->count());
        $this->synchronizeCapabilities();

        $saved = $this->save();
        self::assertSame('1', $saved['revision']);
        self::assertSame(['target_id' => 'local'], $saved['groups'][0]['conditions'][0]['target_set']['targets'][0]);
        $this->assertRejected(fn() => $this->save(role: 23), 'RESOURCE_NOT_FOUND', 404);
        $this->assertRejected(fn() => $this->save(target: 'foreign', revision: 1), 'AUTHZ_TARGET_TENANT_MISMATCH');

        foreach (['fixture.project.read', 'fixture.project.select', self::SAVE] as $key) {
            $edge = ['tenant_id' => 1, 'role_id' => 21, 'menu_id' => Db::name('system_menu')->where('key', $key)->value('id')];
            Db::name('tenant_role_node')->where($edge)->delete();
            $this->assertRejected(fn() => $this->save(revision: 1), 'AUTHZ_PERMISSION_DENIED');
            Db::name('tenant_role_node')->insert($edge);
        }
        Db::name('plan_menu')->where($planEdge)->delete();
        self::assertFalse($this->nodes->allowsEndpoint($this->actor, 'PUT', self::PATH));
        $this->assertRejected(fn() => $this->save(revision: 1), 'AUTHZ_PERMISSION_DENIED');
        self::assertSame(1, Db::name('data_permission')->count());
        self::assertSame(1, (int) Db::name('data_permission')->where('tenant_id', 1)->where('role_id', 22)->value('revision'));
        self::assertSame(1, Db::name('tenant_audit_event')->where('event_type', 'tenant.data_policy.replaced')->count());
    }
}
