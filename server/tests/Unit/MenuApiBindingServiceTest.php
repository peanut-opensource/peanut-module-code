<?php

declare(strict_types=1);

use app\common\execution\AdminExecutionContext;
use app\common\execution\ConsumerExecutionContext;
use app\common\execution\CurrentExecutionContext;
use app\common\execution\SystemExecutionContext;
use app\common\infrastructure\module\ModuleExecutionBoundary;
use app\common\services\authorization\AllowActiveTenantConsumerPolicy;
use app\common\services\authorization\AllowAuthenticatedMemberPolicy;
use app\common\execution\ExecutionContextStore;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Auth\ValidatedPlatformSession;
use PeanutAdmin\Kernel\Auth\ValidatedTenantSession;
use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Kernel\Authorization\EffectivePermissionSet;
use PeanutAdmin\Kernel\Context\PlatformContext;
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Kernel\Module\ModuleAvailability;
use PeanutAdmin\Kernel\Module\ModuleException;
use PeanutAdmin\Kernel\Module\ModuleInstallationRecord;
use PeanutAdmin\Kernel\Module\ModuleRuntimeRepository;
use PeanutAdmin\Kernel\Context\TenantSystemContext;
use PeanutAdmin\Modules\Identity\Contract\AdminDirectoryQuery;
use PeanutAdmin\Kernel\Platform\Authorization\PlatformAuthorizationRepository;
use PeanutAdmin\Modules\Identity\Audit\AuditService;
use PeanutAdmin\Modules\Identity\Authorization\ApiPermissionCatalog;
use PeanutAdmin\Modules\Identity\Authorization\Application\RoleAdminService;
use PeanutAdmin\Modules\Identity\Authorization\TenantPublicRoleAuthorization;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeAuthorization;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeGrantStore;
use PeanutAdmin\Modules\Identity\Menu\MenuApiBindingService;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once (getenv('PEANUT_MENU_BINDING_TEST_SUPPORT') ?: dirname(__DIR__) . '/Support') . '/ThinkPhpTestConnection.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MenuApiBindingServiceTest extends TestCase
{
    private PDO $db;
    private MenuApiBindingService $service;
    private TenantRoleNodeAuthorization $authorization;
    private RoleAdminService $roles;
    private ExecutionContextStore $contexts;

    protected function setUp(): void
    {
        self::assertSame(realpath(__DIR__ . '/../../app/modules/peanut/identity/src/Menu/MenuApiBindingService.php'),
            (new ReflectionClass(MenuApiBindingService::class))->getFileName());
        new think\App(sys_get_temp_dir());
        $this->db = new class ('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {
            public array $statements = [];

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $this->statements[] = $query;
                return parent::prepare($query, $options);
            }
        };
        $this->db->exec('PRAGMA foreign_keys=ON');
        $this->db->sqliteCreateFunction('UTC_TIMESTAMP', static fn(int $precision): string => '2031-01-02 00:00:00.000', 1);
        ThinkPhpTestConnection::fromPdo($this->db);
        $this->db->exec(<<<'SQL'
            CREATE TABLE pa_system_menu (id INTEGER PRIMARY KEY, "key" TEXT, scope TEXT, type TEXT, route_path TEXT, status TEXT,
              module_key TEXT NOT NULL DEFAULT 'peanut.admin', is_disable INTEGER NOT NULL DEFAULT 0, parent_key TEXT,
              name TEXT NOT NULL DEFAULT 'Fixture', source TEXT NOT NULL DEFAULT 'module',
              client_keys_json TEXT NOT NULL DEFAULT '["admin-web"]', is_show INTEGER NOT NULL DEFAULT 1);
            CREATE TABLE pa_tenant_menu_presentation (tenant_id INTEGER, menu_id INTEGER, name TEXT, icon TEXT, sort_order INTEGER, is_show INTEGER);
            CREATE TABLE pa_system_api (id TEXT PRIMARY KEY, audience TEXT, access_mode TEXT, status TEXT,
              module_key TEXT, method TEXT, path TEXT, default_permission_keys TEXT, prerequisite_permission_keys TEXT);
            CREATE TABLE pa_menu_api_binding_state (menu_id INTEGER, tenant_id INTEGER, revision INTEGER, platform_override INTEGER NOT NULL DEFAULT 0,
              PRIMARY KEY(menu_id,tenant_id), FOREIGN KEY(menu_id) REFERENCES pa_system_menu(id));
            CREATE TABLE pa_menu_api_binding (menu_id INTEGER, tenant_id INTEGER, api_id TEXT,
              PRIMARY KEY(menu_id,tenant_id,api_id), FOREIGN KEY(menu_id,tenant_id) REFERENCES pa_menu_api_binding_state(menu_id,tenant_id),
              FOREIGN KEY(api_id) REFERENCES pa_system_api(id));
            CREATE TABLE pa_permission (id INTEGER PRIMARY KEY, "key" TEXT, status TEXT, module_key TEXT);
            CREATE TABLE pa_permission_api (id INTEGER PRIMARY KEY, permission_id INTEGER, api_id TEXT);
            CREATE TABLE pa_tenant (id INTEGER PRIMARY KEY, status TEXT, role_authorization_source TEXT,
              authorization_revision INTEGER NOT NULL DEFAULT 1, revision INTEGER NOT NULL DEFAULT 1, updated_at TEXT);
            CREATE TABLE pa_tenant_member (id INTEGER, tenant_id INTEGER, account_id INTEGER, status TEXT,
              authorization_revision INTEGER DEFAULT 1, security_revision INTEGER DEFAULT 1, PRIMARY KEY(tenant_id,id));
            CREATE TABLE pa_member_role (tenant_id INTEGER, tenant_member_id INTEGER, role_id INTEGER);
            CREATE TABLE pa_role (id INTEGER, tenant_id INTEGER, "key" TEXT, status TEXT, is_builtin INTEGER NOT NULL DEFAULT 0,
              authorization_revision INTEGER NOT NULL DEFAULT 1, updated_at TEXT, PRIMARY KEY(tenant_id,id));
            CREATE TABLE pa_tenant_role_node_state (tenant_id INTEGER, role_id INTEGER, PRIMARY KEY(tenant_id,role_id));
            CREATE TABLE pa_tenant_role_node (tenant_id INTEGER, role_id INTEGER, menu_id INTEGER,
              PRIMARY KEY(tenant_id,role_id,menu_id), FOREIGN KEY(tenant_id,role_id) REFERENCES pa_tenant_role_node_state(tenant_id,role_id));
            CREATE TABLE pa_tenant_node_capability (menu_id INTEGER, capability_key TEXT, module_key TEXT, is_core INTEGER);
            CREATE TABLE pa_tenant_core_api (api_id TEXT PRIMARY KEY);
            CREATE TABLE pa_tenant_standalone_api (api_id TEXT PRIMARY KEY, required_module_key TEXT);
            CREATE TABLE pa_tenant_role_api (tenant_id INTEGER, role_id INTEGER, api_id TEXT);
            CREATE TABLE pa_tenant_public_role_node_config (role_key TEXT PRIMARY KEY, revision INTEGER, menu_ids TEXT);
            INSERT INTO pa_tenant_public_role_node_config VALUES ('core.tenant-member',0,NULL);
            CREATE TABLE pa_tenant_direct_operation (capability_key TEXT, module_key TEXT, is_core INTEGER);
            CREATE TABLE pa_tenant_role_operation (tenant_id INTEGER, role_id INTEGER, capability_key TEXT);
            CREATE TABLE pa_plan_menu (plan_id INTEGER, menu_id INTEGER, PRIMARY KEY(plan_id,menu_id));
            CREATE TABLE pa_plan_api_entitlement (plan_id INTEGER, api_id TEXT);
            CREATE TABLE pa_plan_node_capability (plan_id INTEGER, capability_key TEXT);
            CREATE TABLE pa_platform_operator (id INTEGER PRIMARY KEY, account_id INTEGER, status TEXT);
            CREATE TABLE pa_tenant_license (id INTEGER PRIMARY KEY, tenant_id INTEGER, plan_id INTEGER,
              status TEXT, effective_at TEXT, expires_at TEXT, revision INTEGER DEFAULT 1);
            CREATE TABLE pa_plan (id INTEGER PRIMARY KEY, code TEXT, name TEXT, revision INTEGER, menu_selection_configured INTEGER DEFAULT 0);
            CREATE TABLE pa_platform_audit_event (
              id INTEGER PRIMARY KEY, event_type TEXT, action TEXT, outcome TEXT, operator_id INTEGER,
              account_id INTEGER, target_type TEXT, target_id TEXT, request_id TEXT, before_json TEXT,
              after_json TEXT, metadata_json TEXT, occurred_at TEXT
            );
            CREATE TABLE pa_tenant_audit_event (
              id INTEGER PRIMARY KEY, tenant_id INTEGER, event_type TEXT, action TEXT, outcome TEXT,
              actor_tenant_id INTEGER, actor_tenant_member_id INTEGER, actor_account_id INTEGER,
              actor_type TEXT, target_resource_type TEXT, target_resource_id TEXT, boundary_target_type TEXT,
              boundary_target_id TEXT, target_count INTEGER, target_set_digest TEXT, request_id TEXT,
              metadata_json TEXT, occurred_at TEXT, operation_id TEXT, revocation_fact_key TEXT, revocation_fact_sha256 TEXT,
              actor_platform_operator_id INTEGER
            );
            INSERT INTO pa_system_menu (id,"key",scope,type,route_path,status) VALUES
              (1,'platform.group','platform','group',NULL,'active'),
              (2,'platform.action','platform','action',NULL,'active'),
              (3,'tenant.page','tenant','page','/ordinary','active'),
              (4,'tenant.operation','tenant','operation',NULL,'active'),
              (5,'tenant.instance','tenant','page','/system/storage','active'),
              (6,'tenant.operation.parent','tenant','group',NULL,'active'),
              (7,'tenant.manage','tenant','operation',NULL,'active'),
              (8,'tenant.prereq','tenant','operation',NULL,'active'),
              (9,'tenant.disabled','tenant','action',NULL,'active'),
              (10,'tenant.sibling','tenant','action',NULL,'active');
            UPDATE pa_system_menu SET parent_key='tenant.operation.parent' WHERE id IN (4,10);
            UPDATE pa_system_menu SET is_disable=1 WHERE id=9;
            INSERT INTO pa_tenant (id,status,role_authorization_source) VALUES (71,'active','direct'),(72,'active','direct'),(73,'active','legacy');
            INSERT INTO pa_tenant_member (id,tenant_id,account_id,status) VALUES
              (20,71,10,'active'),(20,72,10,'active'),(30,71,30,'active'),(40,71,40,'active'),(50,71,50,'active');
            INSERT INTO pa_role (id,tenant_id,"key",status,is_builtin) VALUES
              (10,71,'tenant.actor','active',0),(10,72,'tenant.actor','active',0),(11,71,'tenant.target','active',0),
              (12,71,'tenant.parent-only','active',0),(13,71,'core.tenant-owner','active',1),(14,71,'tenant.before-migration','active',0);
            INSERT INTO pa_member_role VALUES (71,20,10),(72,20,10),(71,30,11),(71,40,12),(71,50,13);
            INSERT INTO pa_tenant_role_node_state VALUES (71,10),(72,10),(71,11),(71,12),(71,13);
            INSERT INTO pa_tenant_role_node VALUES
              (71,10,3),(71,10,4),(71,10,7),(71,10,8),(72,10,3),(72,10,7),(71,11,8),(71,12,6),(71,12,8),(71,13,7);
            INSERT INTO pa_plan (id,code,name,revision) VALUES (91,'test-a','Test A',1),(92,'test-b','Test B',1);
            INSERT INTO pa_tenant_license (id,tenant_id,plan_id,status,effective_at,expires_at) VALUES
              (91,71,91,'active','2000-01-01 00:00:00','2100-01-01 00:00:00'),
              (92,72,92,'active','2000-01-01 00:00:00','2100-01-01 00:00:00');
            INSERT INTO pa_plan_menu VALUES (91,3),(91,4),(91,6),(91,7),(91,8),(91,10),(92,3),(92,4),(92,6),(92,7);
            INSERT INTO pa_tenant_node_capability VALUES
              (7,'core.menu.manage','core',1),(7,'core.role.permission.assign','core',1),(8,'core.role.read','core',1);
            INSERT INTO pa_platform_operator VALUES (20,10,'active');
            INSERT INTO pa_permission VALUES
              (11,'core.menu.read','active','core'),(12,'core.role.read','active','core'),
              (13,'fixture.forbidden','active','peanut.admin');
            SQL);

        $this->api('a', 'platform', 'platform_permission');
        $this->api('1', 'platform', 'platform_permission');
        $this->api('b', 'tenant', 'tenant_permission', ['core.role.read']);
        $this->api('c', 'tenant', 'authenticated');
        $this->api('d', 'tenant', 'tenant_permission', [], 'retired');
        $this->api('e', 'tenant', 'tenant_permission');
        $this->api('f', 'tenant', 'tenant_permission', [], 'active', ['storage/setup']);
        $platformAuth = $this->createStub(PlatformAuthorizationRepository::class);
        $platformAuth->method('permissions')->willReturn(new EffectivePermissionSet(
            ['platform.permission.menu.manage', 'platform.tenant.menu.manage', 'platform.permission.api.manage'],
        ));
        $cap = $this->db->prepare('INSERT INTO pa_tenant_core_api VALUES (?)');
        foreach (['b', 'c', 'd', 'f'] as $id) {
            $cap->execute([self::id($id)]);
        }
        $state = $this->db->prepare('INSERT INTO pa_menu_api_binding_state (menu_id,tenant_id,revision) VALUES (?,0,?)');
        $binding = $this->db->prepare('INSERT INTO pa_menu_api_binding VALUES (?,0,?)');
        foreach ([3 => ['b', 'f'], 4 => ['b'], 9 => ['b'], 10 => ['b']] as $menu => $ids) {
            $state->execute([$menu, 3]);
            foreach ($ids as $id) {
                $binding->execute([$menu, self::id($id)]);
            }
        }
        $catalog = new ApiPermissionCatalog();
        $modules = $this->createStub(ModuleAvailability::class);
        $entitlements = new TenantEntitlementService(new CompiledModuleRegistry([], [], [], [], 'menu-bindings-fixture'));
        $store = new TenantRoleNodeGrantStore();
        $this->contexts = new ExecutionContextStore();
        $audit = new AuditService(new CurrentExecutionContext($this->contexts));
        $this->authorization = new TenantRoleNodeAuthorization($catalog, $modules, $entitlements, $store);
        $this->service = new MenuApiBindingService(
            $catalog,
            $modules,
            $this->authorization,
            $platformAuth,
            $audit,
            new \PeanutAdmin\Modules\Identity\Authorization\ModuleAuthorizationCatalogSynchronizer(
                $this->createStub(\PeanutAdmin\Kernel\Authorization\Persistence\AuthorizationCatalogRepository::class),
            ),
        );
        $this->roles = new RoleAdminService($audit, $entitlements, $store, $this->authorization);
    }

    public function testPlatformGroupsAndActionsHaveIndependentSetsAndRevision(): void
    {
        $actor = PlatformContext::fromValidatedSession(new ValidatedPlatformSession(
            1, 'menu-binding-fixture', 10, 20, 'platform-web', new DateTimeImmutable(),
        ), 'menu-binding-fixture');
        $id = self::id('a');

        foreach (['platform.group', 'platform.action'] as $key) {
            self::assertSame('unset', $this->service->platform($key)['origin']);
            self::assertSame(['menu_key' => $key, 'api_ids' => [$id], 'revision' => 'platform:1', 'origin' => 'platform', 'staged' => true],
                $this->service->replacePlatform($actor, $key, 'unset:0', [$id], 'Set direct binding'));
        }
        self::assertSame([$id], $this->service->platform('platform.group')['api_ids']);
        self::assertSame([$id], $this->service->platform('platform.action')['api_ids']);
        self::assertSame([self::id('1'), $id], $this->service->replacePlatform(
            $actor, 'platform.action', 'platform:1', [$id, self::id('1')], 'Add another API',
        )['api_ids']);
        $this->rejects('REVISION_MISMATCH', fn() => $this->service->replacePlatform($actor, 'platform.group', 'unset:0', [], 'Clear'));
        $this->rejects('MENU_API_NOT_BINDABLE', fn() => $this->service->replacePlatform($actor, 'platform.group', 'platform:1', [self::id('b')], 'Wrong domain'));
        $this->rejects('MENU_API_IDS_INVALID', fn() => $this->service->replacePlatform($actor, 'platform.group', 'platform:1', [$id, $id], 'Duplicate'));
        self::assertSame([], $this->service->replacePlatform($actor, 'platform.group', 'platform:1', [], 'Clear direct binding')['api_ids']);
        self::assertSame('platform:2', $this->service->platform('platform.group')['revision']);
        self::assertSame([self::id('1'), $id], $this->service->platform('platform.action')['api_ids']);
        self::assertSame(4, (int) $this->db->query('SELECT COUNT(*) FROM pa_platform_audit_event')->fetchColumn());

        $this->db->exec("CREATE TRIGGER fail_audit BEFORE INSERT ON pa_platform_audit_event
            BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->service->replacePlatform($actor, 'platform.action', 'platform:2', [], 'Clear with failing audit');
            self::fail('The binding was accepted without its audit event.');
        } catch (think\db\exception\PDOException $exception) {
            self::assertStringContainsString('fixture audit failure', $exception->getMessage());
        }
        self::assertSame('platform:2', $this->service->platform('platform.action')['revision']);
        self::assertSame([self::id('1'), $id], $this->service->platform('platform.action')['api_ids']);
    }

    public function testDirectPlatformWriterRequiresItsExactApiAndIndependentMenuCapabilityWithoutBundleTables(): void
    {
        require_once dirname(__DIR__, 2) . '/vendor/topthink/framework/src/helper.php';
        $this->db->exec(<<<'SQL'
            CREATE TABLE pa_platform_role_authorization_source (id INTEGER, mode TEXT);
            INSERT INTO pa_platform_role_authorization_source VALUES (1,'direct');
            CREATE TABLE pa_platform_role (id INTEGER, "key" TEXT, status TEXT, is_builtin INTEGER, revision INTEGER);
            CREATE TABLE pa_platform_operator_role (platform_operator_id INTEGER, platform_role_id INTEGER);
            CREATE TABLE pa_platform_role_direct_state (platform_role_id INTEGER,role_revision INTEGER,explicit_empty INTEGER,auxiliary_permission_keys_json TEXT);
            CREATE TABLE pa_platform_role_node (platform_role_id INTEGER,node_key TEXT);
            CREATE TABLE pa_platform_role_node_api (platform_role_id INTEGER,node_key TEXT,api_id TEXT);
            INSERT INTO pa_platform_role VALUES (33,'platform.fixture.member','active',0,1),
               (34,'platform.bootstrap-owner','active',1,1);
            INSERT INTO pa_platform_operator_role VALUES (20,33);
            INSERT INTO pa_platform_role_direct_state VALUES (33,1,0,'[]');
            DROP TABLE pa_permission_api;
            DROP TABLE pa_permission;
            SQL);
        $insertApi = $this->db->prepare(<<<'SQL'
            INSERT INTO pa_system_api
            (id,method,path,audience,access_mode,status,module_key,default_permission_keys,prerequisite_permission_keys)
            VALUES (?,?,?,'platform','platform_permission','active','platform',?,?)
            SQL);
        foreach ([
            ['2', 'PUT', '/platformapi/v1/platform-menu-api-binding/replace', 'platform.permission.api.manage', ['platform.permission.menu.manage']],
            ['3', 'PUT', '/platformapi/v1/fixture/other', 'platform.permission.api.manage', []],
            ['4', 'GET', '/platformapi/v1/fixture/independent', 'platform.permission.menu.manage', []],
            ['5', 'GET', '/platformapi/v1/fixture/dependent', 'platform.permission.menu.manage', ['platform.permission.api.manage']],
        ] as [$id, $method, $path, $primary, $prerequisites]) {
            $insertApi->execute([self::id($id), $method, $path, json_encode([$primary], JSON_THROW_ON_ERROR),
                json_encode($prerequisites, JSON_THROW_ON_ERROR)]);
        }
        $setApis = function (array $ids): void {
            $this->db->exec('DELETE FROM pa_platform_role_node; DELETE FROM pa_platform_role_node_api');
            $node = $this->db->prepare('INSERT INTO pa_platform_role_node VALUES (33,?)');
            $binding = $this->db->prepare('INSERT INTO pa_platform_role_node_api VALUES (33,?,?)');
            foreach ($ids as $id) {
                $apiId = self::id($id);
                $node->execute(['platform.api.' . $apiId]);
                $binding->execute(['platform.api.' . $apiId, $apiId]);
            }
        };
        $actor = PlatformContext::fromValidatedSession(new ValidatedPlatformSession(
            1, 'menu-binding-fixture', 10, 20, 'platform-web', new DateTimeImmutable(),
        ), 'menu-binding-fixture');
        $replace = fn() => $this->service->replacePlatform($actor, 'platform.group', 'unset:0', [self::id('a')], 'Set direct binding');

        $setApis(['3', '4']);
        $this->rejects('MENU_API_WRITE_FORBIDDEN', $replace);
        $setApis(['2', '5']);
        $this->rejects('MENU_API_WRITE_FORBIDDEN', $replace);
        $setApis(['2', '4']);
        self::assertFalse($replace()['staged']);
        self::assertSame([self::id('a')], $this->service->platform('platform.group')['api_ids']);

        $this->db->exec('UPDATE pa_platform_operator_role SET platform_role_id=34 WHERE platform_operator_id=20');
        self::assertFalse($this->service->replacePlatform($actor, 'platform.group', 'platform:1', [], 'Owner recovery')['staged']);
        self::assertSame([], $this->service->platform('platform.group')['api_ids']);
    }

    public function testPlatformCanSetTenantDefaultsWithoutReplacingAnIndividualTenantBinding(): void
    {
        $actor = PlatformContext::fromValidatedSession(new ValidatedPlatformSession(
            1, 'menu-binding-fixture', 10, 20, 'platform-web', new DateTimeImmutable(),
        ), 'menu-binding-fixture');
        $menu = 'tenant.operation';
        $tenant = self::tenant(71);
        $this->db->exec('INSERT INTO pa_menu_api_binding_state (menu_id,tenant_id,revision) VALUES (4,71,1)');
        $this->db->prepare('INSERT INTO pa_menu_api_binding VALUES (4,71,?)')->execute([self::id('b')]);

        $this->rejects('MENU_API_NOT_BINDABLE', fn() => $this->service->replaceTenantDefaults(
            $actor, $menu, 'default:3', [self::id('a')], 'Reject platform API',
        ));
        $this->rejects('RESOURCE_NOT_FOUND', fn() => $this->service->replaceTenantDefaults(
            $actor, 'platform.group', 'unset:0', [], 'Reject platform menu',
        ));

        $stored = $this->service->replaceTenantDefaults($actor, $menu, 'default:3', [], 'Clear default');
        self::assertSame('default:4', $stored['revision']);
        self::assertSame([], $this->service->tenantDefaults($menu)['api_ids']);
        self::assertFalse($this->authorization->allows(self::tenant(72), ['id' => self::id('b')]));
        self::assertTrue($this->authorization->allows($tenant, ['id' => self::id('b')]));
        self::assertSame(1, (int) $this->db->query('SELECT platform_override FROM pa_menu_api_binding_state WHERE menu_id=4 AND tenant_id=0')->fetchColumn());
        self::assertSame(2, (int) $this->db->query('SELECT authorization_revision FROM pa_tenant WHERE id=72')->fetchColumn());
    }

    public function testRoleGrantAndRevocationReevaluateAnExistingTenantSession(): void
    {
        $admin = self::tenant(71);
        $target = self::tenant(71, account: 30, member: 30);
        $parentOnly = self::tenant(71, account: 40, member: 40);
        $endpoint = ['id' => self::id('b')];
        self::assertSame('legacy', $this->authorization->source(self::tenant(73)));
        $this->rejects('TENANT_DIRECT_AUTHORIZATION_INACTIVE',
            fn() => $this->roles->replaceNodes(self::tenant(73), 11, ['tenant.operation'], 1, 'Legacy must stay closed'));
        $this->rejects('TENANT_LEGACY_AUTHORIZATION_CLOSED', fn() => $this->roles->replacePermissions($admin, 11, [], 1));
        $this->rejects('TENANT_OWNER_PERMISSIONS_FIXED', fn() => $this->roles->replaceNodes($admin, 13, [], 1, 'Fixed owner'));
        $this->rejects('TENANT_ROLE_NODES_NOT_MIGRATED', fn() => $this->roles->nodes($admin, 14));
        $this->rejects('TENANT_ROLE_NODE_NOT_ASSIGNABLE', fn() => $this->roles->replaceNodes($admin, 11, ['tenant.page'], 1, 'Reserved API is outside delegation'));
        $this->rejects('TENANT_ROLE_NODE_NOT_ASSIGNABLE', fn() => $this->roles->replaceNodes($admin, 11, ['tenant.disabled'], 1, 'Disabled'));
        $this->rejects('RESOURCE_NOT_FOUND', fn() => $this->roles->replaceNodes(self::tenant(72), 11, [], 1, 'Foreign tenant'));

        self::assertFalse($this->authorization->allows($target, $endpoint));
        self::assertFalse($this->authorization->allows($parentOnly, $endpoint));
        self::assertTrue($this->authorization->allows($admin, $endpoint));
        self::assertNotContains('tenant.sibling', $this->authorization->selectedNodeKeys($admin));
        $this->rejects('TENANT_ROLE_NODE_NOT_ASSIGNABLE', fn() => $this->roles->replaceNodes(
            $admin, 11, ['tenant.sibling'], 1, 'Shared endpoint does not own its sibling',
        ));
        $this->rejects('TENANT_ROLE_API_NOT_ASSIGNABLE', fn() => $this->roles->replaceNodes(
            $admin, 11, ['tenant.prereq'], 1, 'Menu access does not imply standalone delegation', [self::id('b')],
        ));
        $standalone = self::id('e');
        $this->db->prepare('INSERT INTO pa_tenant_standalone_api (api_id) VALUES (?)')->execute([$standalone]);
        $this->db->prepare('INSERT INTO pa_plan_api_entitlement VALUES (91,?)')->execute([$standalone]);
        $this->db->prepare('INSERT INTO pa_tenant_role_api VALUES (71,10,?)')->execute([$standalone]);
        $grant = $this->roles->replaceNodes($admin, 11, ['tenant.prereq', 'tenant.operation'], 1, 'Grant role access', [$standalone]);
        self::assertSame(['tenant.operation', 'tenant.prereq'], $grant['node_keys']);
        self::assertSame([$standalone], $grant['api_ids']);
        self::assertSame($grant, $this->roles->nodes($admin, 11));
        self::assertTrue($this->authorization->allows($target, $endpoint));
        self::assertTrue($this->authorization->allows($target, ['id' => $standalone]));
        self::assertFalse($this->authorization->allows(self::tenant(72), $endpoint));
        self::assertFalse($this->authorization->allows(self::tenant(72), ['id' => $standalone]));
        $this->rejects('REVISION_MISMATCH', fn() => $this->roles->replaceNodes($admin, 11, [], 1, 'Stale'));
        self::assertSame([], $this->contexts->run(new AdminExecutionContext($admin, 'adminapi/v1/auth/role-permission/replace'),
            fn(): array => $this->roles->replaceNodes($admin, 11, [], 2, 'Revoke role access', [])['node_keys']));
        $fact = $this->db->query("SELECT metadata_json FROM pa_tenant_audit_event WHERE action = 'role_nodes_removed'")->fetchColumn();
        self::assertSame([4,8], json_decode($fact, true, flags: JSON_THROW_ON_ERROR)['before']['node_ids']);
        self::assertFalse($this->authorization->allows($target, $endpoint));
        self::assertFalse($this->authorization->allows($target, ['id' => $standalone]));
        self::assertSame([], $this->roles->nodes($admin, 11)['api_ids']);
        self::assertSame(['workbench/index'], $this->authorization->grantedOperations($target));
        self::assertSame(3, (int) $this->db->query('SELECT authorization_revision FROM pa_tenant WHERE id = 71')->fetchColumn());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM pa_permission_api')->fetchColumn());
    }

    public function testDirectCommercialCeilingExpiresOnTheSameAuthenticatedContext(): void
    {
        $actor = self::tenant(71);
        $endpoint = ['id' => self::id('e')];
        $this->db->exec('INSERT INTO pa_menu_api_binding_state (menu_id,tenant_id,revision) VALUES (3,71,1)');
        $this->db->prepare('INSERT INTO pa_menu_api_binding VALUES (3,71,?)')->execute([$endpoint['id']]);
        $this->db->exec("INSERT INTO pa_tenant_node_capability VALUES (7,'paid.action.open','peanut.admin',0)");
        self::assertTrue($this->authorization->allows($actor, $endpoint));
        self::assertSame(['paid.action.open'], $this->authorization->grantedOperations($actor, ['paid.action.open']));
        self::assertFalse($this->authorization->allows(self::tenant(72), $endpoint));
        $this->db->exec('DELETE FROM pa_plan_menu WHERE plan_id=91 AND menu_id=3');
        self::assertFalse($this->authorization->allows($actor, $endpoint));
        self::assertNotContains('tenant.page', $this->authorization->selectedNodeKeys($actor));
        $this->db->exec('INSERT INTO pa_plan_menu VALUES (91,3)');
        self::assertTrue($this->authorization->allows($actor, $endpoint));
        $this->db->exec("UPDATE pa_tenant_license SET expires_at='2001-01-01 00:00:00' WHERE tenant_id=71");
        self::assertFalse($this->authorization->allows($actor, $endpoint));
        self::assertSame([], $this->authorization->grantedOperations($actor, ['paid.action.open']));
        self::assertFalse($this->authorization->allows($actor, ['id' => self::id('b')]));
        $this->db->prepare("UPDATE pa_system_api SET path = '/adminapi/v1/auth/role-permission/detail' WHERE id = ?")
            ->execute([self::id('b')]);
        self::assertTrue($this->authorization->allows(self::tenant(71, account: 50, member: 50), ['id' => self::id('b')]));
        self::assertFalse($this->authorization->allows($actor, ['id' => self::id('b')]));
    }

    public function testPlatformBindingRemovalPreservesTenantOwnerRecovery(): void
    {
        $actor = PlatformContext::fromValidatedSession(new ValidatedPlatformSession(
            1, 'menu-binding-fixture', 10, 20, 'platform-web', new DateTimeImmutable(),
        ), 'menu-binding-fixture');
        $this->db->prepare("UPDATE pa_system_api SET path = '/adminapi/v1/auth/role-permission/detail' WHERE id = ?")
            ->execute([self::id('b')]);
        $this->rejects('TENANT_AUTHORIZATION_RECOVERY_REQUIRED', fn() => $this->service
            ->replaceTenantDefaults($actor, 'tenant.operation', 'default:3', [], 'Would remove owner recovery'));
        self::assertSame('default:3', $this->service->tenantDefaults('tenant.operation')['revision']);
    }

    public function testRoleEditorOnlyOffersOwnedVisibleMenusAndIndependentActions(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO pa_system_menu (id,"key",scope,type,route_path,status,module_key,parent_key,is_show) VALUES
              (21,'fixture.visible','tenant','page','/visible','active','core',NULL,1),
              (22,'fixture.hidden','tenant','page','/hidden','active','core',NULL,0),
              (23,'fixture.override','tenant','page','/overridden','active','core',NULL,1),
              (24,'fixture.hidden.group','tenant','group',NULL,'active','core',NULL,0),
              (25,'fixture.child','tenant','page','/hidden-child','active','core','fixture.hidden.group',1),
              (26,'fixture.action','tenant','action',NULL,'active','core','fixture.hidden.group',0),
              (27,'fixture.unowned','tenant','page','/unowned','active','core',NULL,1);
            INSERT INTO pa_tenant_role_node VALUES (71,10,21),(71,10,22),(71,10,23),(71,10,24),(71,10,25),(71,10,26),(71,11,22);
            INSERT INTO pa_plan_menu VALUES (91,21),(91,22),(91,23),(91,24),(91,25),(91,26),(91,27);
            INSERT INTO pa_tenant_menu_presentation VALUES (71,21,'Visible override',NULL,NULL,1),(71,23,NULL,NULL,NULL,0);
            SQL);
        $actor = self::tenant(71);
        $view = $this->roles->nodes($actor, 11);
        $nodes = array_column($view['nodes'], null, 'key');
        self::assertSame('Visible override', $nodes['fixture.visible']['label']);
        self::assertArrayHasKey('fixture.action', $nodes);
        self::assertContains('fixture.hidden', $view['node_keys']);
        foreach (['fixture.hidden', 'fixture.override', 'fixture.hidden.group', 'fixture.child', 'fixture.unowned'] as $key) {
            self::assertArrayNotHasKey($key, $nodes);
        }
        foreach (['fixture.override', 'fixture.hidden.group', 'fixture.child', 'fixture.unowned'] as $key) {
            $this->rejects('TENANT_ROLE_NODE_NOT_ASSIGNABLE', fn() => $this->roles->replaceNodes(
                $actor, 11, ['fixture.hidden', $key], 1, 'Attempt to grant an unavailable node',
            ));
        }
        self::assertSame(['fixture.action', 'fixture.hidden', 'fixture.visible', 'tenant.prereq'], $this->roles->replaceNodes(
            $actor, 11, ['fixture.action', 'fixture.hidden', 'fixture.visible', 'tenant.prereq'], 1,
            'Grant available nodes and preserve history',
        )['node_keys']);
    }

    public function testDocumentFenceUsesDirectRolePlanAndMenuFactsAfterLegacyRetirement(): void
    {
        $actor = self::tenant(71);
        $this->db->exec(<<<'SQL'
            DROP TABLE pa_permission;
            ALTER TABLE pa_tenant ADD COLUMN security_revision INTEGER DEFAULT 1;
            CREATE TABLE pa_account (id INTEGER PRIMARY KEY, status TEXT, security_revision INTEGER);
            INSERT INTO pa_account VALUES (10,'active',1);
            CREATE TABLE pa_tenant_session (id INTEGER PRIMARY KEY, tenant_id INTEGER, account_id INTEGER,
              tenant_member_id INTEGER, session_key TEXT, client_key TEXT, status TEXT, account_security_revision INTEGER,
              tenant_security_revision INTEGER, member_security_revision INTEGER, idle_expires_at TEXT, absolute_expires_at TEXT);
            INSERT INTO pa_tenant_session VALUES (1,71,10,20,'menu-binding-fixture','admin-web','active',1,1,1,'2099-01-01','2099-02-01');
            CREATE TABLE pa_module_installation (module_key TEXT, status TEXT, revision INTEGER, installed_version TEXT, manifest_digest TEXT);
            INSERT INTO pa_tenant_direct_operation VALUES ('peanut.document.share','peanut.admin',0);
            INSERT INTO pa_tenant_role_operation VALUES (71,10,'peanut.document.share');
            INSERT INTO pa_plan_node_capability VALUES (91,'peanut.document.share');
            SQL);
        $this->db->exec("UPDATE pa_tenant_license SET status='active', expires_at='2099-01-01' WHERE tenant_id=71");
        $registry = new CompiledModuleRegistry([], [], [], [], 'document-fence-fixture');
        $entitlements = new TenantEntitlementService($registry);
        require_once dirname(__DIR__, 2) . '/vendor/topthink/framework/src/helper.php';
        app()->instance(TenantRoleNodeAuthorization::class, $this->authorization);
        $repo = new \PeanutAdmin\Modules\Identity\Authorization\ThinkPhpTenantAuthorizationRepository($entitlements,
            new \PeanutAdmin\Modules\Identity\Contract\TenantAuthorizationQuery(
                $this->createStub(\PeanutAdmin\Modules\Identity\Contract\TenantMemberDirectory::class), $registry));
        $keys = ['core.role.read', 'peanut.document.share'];
        $inspect = static fn() => $repo->fenceFacts($actor, $keys, ['peanut.document'], false);
        $initial = $inspect();
        self::assertSame('direct', $initial['source']);
        self::assertContains('peanut.document.share', $initial['license']['permissions']);
        self::assertContains('node:8:core.role.read', array_column($initial['grants'], 'permission_id'));
        self::assertContains('operation:peanut.document.share', array_column($initial['grants'], 'permission_id'));
        self::assertSame($initial, \think\facade\Db::transaction(static fn() => $repo->fenceFacts($actor, $keys, ['peanut.document'], true)));

        $this->db->exec("DELETE FROM pa_tenant_role_operation WHERE tenant_id=71 AND role_id=10 AND capability_key='peanut.document.share'");
        $revoked = $inspect();
        self::assertNotSame($repo::fenceDigest($initial), $repo::fenceDigest($revoked));
        self::assertNotContains('operation:peanut.document.share', array_column($revoked['grants'], 'permission_id'));
        $this->db->exec("DELETE FROM pa_plan_node_capability WHERE plan_id=91 AND capability_key='peanut.document.share'");
        $plan = $inspect();
        self::assertNotSame($repo::fenceDigest($revoked), $repo::fenceDigest($plan));
        self::assertNotContains('peanut.document.share', $entitlements->permissionKeys(71));
        $this->db->exec('UPDATE pa_menu_api_binding_state SET revision=revision+1 WHERE menu_id=3 AND tenant_id=0');
        self::assertNotSame($repo::fenceDigest($plan), $repo::fenceDigest($inspect()));
        $this->db->exec('INSERT INTO pa_menu_api_binding_state (menu_id,tenant_id,revision) VALUES (3,71,1)');
        $override = $inspect();
        $this->db->exec('UPDATE pa_menu_api_binding_state SET revision=revision+1 WHERE menu_id=3 AND tenant_id=0');
        self::assertSame($repo::fenceDigest($override), $repo::fenceDigest($inspect()));
        $this->db->exec('UPDATE pa_menu_api_binding_state SET revision=revision+1 WHERE menu_id=3 AND tenant_id=71');
        self::assertNotSame($repo::fenceDigest($override), $repo::fenceDigest($inspect()));
    }

    public function testActiveTenantBaseAndSystemRoleCommercialProjection(): void
    {
        $ordinary = self::tenant(71, account: 30, member: 30);
        $super = self::tenant(71, account: 40, member: 40);
        $ordinaryKey = 'core.tenant-member';
        $superKey = 'core.tenant-super-admin';
        $this->db->exec(<<<'SQL'
            ALTER TABLE pa_system_menu ADD COLUMN default_member INTEGER NOT NULL DEFAULT 0;
            CREATE TABLE pa_tenant_default_member_api (menu_id INTEGER, api_id TEXT, PRIMARY KEY(menu_id,api_id));
            UPDATE pa_system_menu SET default_member=1,module_key='application' WHERE id=3;
            UPDATE pa_role SET "key"='core.tenant-member',is_builtin=1 WHERE tenant_id=71 AND id=11;
            UPDATE pa_role SET "key"='core.tenant-super-admin',is_builtin=1 WHERE tenant_id=71 AND id=12;
            INSERT INTO pa_tenant_license (id,tenant_id,plan_id,status,effective_at,expires_at) VALUES
              (93,73,91,'active','2000-01-01','2100-01-01');
            INSERT INTO pa_menu_api_binding_state (menu_id,tenant_id,revision) VALUES (3,71,1);
            SQL);
        self::assertSame([$ordinaryKey, $superKey], $this->db->query('SELECT "key" FROM pa_role WHERE tenant_id=71 AND id IN(11,12) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $this->api('2', 'tenant', 'tenant_permission');
        $this->api('3', 'tenant', 'tenant_permission');
        $this->db->prepare("UPDATE pa_system_api SET path='/adminapi/v1/workbench/index' WHERE id=?")->execute([self::id('2')]);
        $this->db->prepare("UPDATE pa_system_api SET method='POST',path='/adminapi/v1/fixture/article-edit' WHERE id=?")->execute([self::id('3')]);
        $this->db->prepare('INSERT INTO pa_tenant_default_member_api VALUES (3,?)')->execute([self::id('e')]);
        $binding = $this->db->prepare('INSERT INTO pa_menu_api_binding VALUES (3,71,?)');
        foreach (['e', '3'] as $id) {
            $binding->execute([self::id($id)]);
        }
        $workbench = ['id' => self::id('2')];
        $read = ['id' => self::id('e')];
        $write = ['id' => self::id('3')];

        self::assertTrue($this->authorization->allows($ordinary, $workbench));
        self::assertTrue($this->authorization->allows($ordinary, $read));
        self::assertFalse($this->authorization->allows($ordinary, $write));
        self::assertContains('tenant.page', $this->authorization->selectedNodeKeys($ordinary));
        self::assertNotContains('tenant.sibling', $this->authorization->selectedNodeKeys($ordinary));
        self::assertTrue($this->authorization->allows($super, $write));
        self::assertContains('tenant.sibling', $this->authorization->selectedNodeKeys($super));
        self::assertContains('core.role.permission.assign', $this->authorization->grantedOperations($super));
        self::assertNotContains('core.role.permission.assign', $this->authorization->grantedOperations($ordinary));

        $this->db->exec("UPDATE pa_tenant_license SET expires_at='2001-01-01' WHERE tenant_id=71");
        foreach ([$ordinary, $super] as $actor) {
            self::assertSame(['core.workbench.index'], $this->authorization->selectedNodeKeys($actor));
            self::assertSame(['workbench/index'], $this->authorization->grantedOperations($actor));
            self::assertTrue($this->authorization->allows($actor, $workbench));
            self::assertFalse($this->authorization->allows($actor, $read));
            self::assertFalse($this->authorization->allows($actor, $write));
        }
        $this->db->exec('DELETE FROM pa_tenant_license WHERE tenant_id=71');
        self::assertTrue($this->authorization->allows($ordinary, $workbench));
        $this->db->exec("UPDATE pa_tenant SET status='suspended' WHERE id=71");
        self::assertFalse($this->authorization->allows($ordinary, $workbench));
        self::assertSame([], $this->authorization->selectedNodeKeys($super));
        self::assertSame([], $this->authorization->grantedOperations($super));
    }

    public function testPlatformPublicMemberSelectionIsBoundedByTenantMembershipPlanAndBusinessPolicy(): void
    {
        $platform = PlatformContext::fromValidatedSession(new ValidatedPlatformSession(
            1, 'public-role-fixture', 10, 20, 'platform-web', new DateTimeImmutable(),
        ), 'public-role-fixture');
        $roles = new TenantPublicRoleAuthorization(new AuditService(new CurrentExecutionContext($this->contexts)));
        $this->db->exec(<<<'SQL'
            ALTER TABLE pa_system_menu ADD COLUMN default_member INTEGER NOT NULL DEFAULT 0;
            CREATE TABLE pa_tenant_default_member_api (menu_id INTEGER, api_id TEXT);
            UPDATE pa_system_menu SET module_key='application' WHERE id IN (3,10);
            UPDATE pa_system_menu SET default_member=1 WHERE id=3;
            UPDATE pa_role SET "key"='core.tenant-member',is_builtin=1 WHERE id=11 AND tenant_id=71;
            INSERT INTO pa_role (id,tenant_id,"key",status,is_builtin) VALUES (11,72,'core.tenant-member','active',1);
            INSERT INTO pa_tenant_member (id,tenant_id,account_id,status) VALUES (30,72,30,'active');
            INSERT INTO pa_member_role VALUES (72,30,11);
            INSERT INTO pa_tenant_node_capability VALUES (10,'core.role.permission.assign','core',1);
            INSERT INTO pa_system_menu (id,"key",scope,type,status,module_key,parent_key) VALUES
              (18,'core.role.authorization.save','tenant','action','active','core','core.role.list');
            SQL);
        $this->api('9', 'tenant', 'tenant_permission');
        $this->api('8', 'tenant', 'tenant_permission', [], 'active', ['core.role.permission.assign']);
        $default = ['id' => self::id('e')];
        $business = ['id' => self::id('9')];
        $administrative = ['id' => self::id('8')];
        $binding = $this->db->prepare('INSERT INTO pa_menu_api_binding VALUES (?,0,?)');
        $binding->execute([3,$default['id']]);
        $binding->execute([10,$business['id']]);
        $binding->execute([10,$administrative['id']]);
        $this->db->prepare('INSERT INTO pa_tenant_default_member_api VALUES (3,?)')->execute([$default['id']]);
        $first = self::tenant(71, 30, 30);
        $otherPlan = self::tenant(72, 30, 30);
        $noMemberRole = self::tenant(71, 40, 40);

        self::assertSame(['tenant.page'], $roles->memberNodes()['node_keys']);
        self::assertTrue($this->authorization->allows($first, $default));
        self::assertTrue($this->authorization->allows($otherPlan, $default));
        $this->rejects('TENANT_PUBLIC_ROLE_NODE_NOT_ASSIGNABLE', fn() =>
            $roles->replaceMemberNodes($platform, ['core.role.authorization.save'], 0, '拒绝后台动作'));

        $saved = $roles->replaceMemberNodes($platform, ['tenant.sibling'], 0, '选择业务菜单');
        self::assertTrue($saved['configured']);
        self::assertSame(['tenant.sibling'], $saved['node_keys']);
        self::assertTrue($this->authorization->allows($first, $business));
        self::assertFalse($this->authorization->allows($first, $default));
        self::assertFalse($this->authorization->allows($first, $administrative));
        self::assertNotContains('core.role.permission.assign', $this->authorization->grantedOperations($first));
        self::assertFalse($this->authorization->allows($otherPlan, $business));
        self::assertFalse($this->authorization->allows($noMemberRole, $business));
        $this->rejects('REVISION_MISMATCH', fn() => $roles->replaceMemberNodes($platform, [], 0, '并发旧配置'));

        $cleared = $roles->replaceMemberNodes($platform, [], 1, '清空业务菜单');
        self::assertTrue($cleared['configured']);
        self::assertSame([], $cleared['node_keys']);
        self::assertFalse($this->authorization->allows($first, $business));
        self::assertFalse($this->authorization->allows($first, $default));
        $reset = $roles->replaceMemberNodes($platform, null, 2, '恢复模块默认');
        self::assertFalse($reset['configured']);
        self::assertSame(['tenant.page'], $reset['node_keys']);
        self::assertTrue($this->authorization->allows($first, $default));
        self::assertTrue($this->authorization->allows($otherPlan, $default));
        self::assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM pa_platform_audit_event')->fetchColumn());
    }

    public function testOwnerRecoveryRemainsAvailableWithoutCommercialAccess(): void
    {
        $owner = self::tenant(71, account: 50, member: 50);
        $super = self::tenant(71, account: 40, member: 40);
        $ordinary = self::tenant(71, account: 30, member: 30);
        $this->db->exec(<<<'SQL'
            UPDATE pa_tenant_license SET expires_at='2001-01-01' WHERE tenant_id=71;
            UPDATE pa_role SET "key"='core.tenant-super-admin',is_builtin=1 WHERE tenant_id=71 AND id=12;
            INSERT INTO pa_system_menu (id,"key",scope,type,module_key,status) VALUES
              (42,'core.tenant.license.renew','tenant','operation','core','retired');
            SQL);
        $this->api('2', 'tenant', 'tenant_permission');
        $this->api('3', 'tenant', 'tenant_permission');
        $this->api('4', 'tenant', 'tenant_permission');
        $retired = ['id' => self::id('2')];
        $recover = ['id' => self::id('3')];
        $candidates = ['id' => self::id('4')];
        $this->db->prepare("UPDATE pa_system_api SET method='POST',path='/adminapi/v1/core.tenant.license/renewal',status='retired' WHERE id=?")
            ->execute([$retired['id']]);
        $this->db->prepare("UPDATE pa_system_api SET method='POST',path='/adminapi/v1/auth/admin/recover-super-admin' WHERE id=?")
            ->execute([$recover['id']]);
        $this->db->prepare("UPDATE pa_system_api SET path='/adminapi/v1/auth/admin/super-admin-recovery-candidates' WHERE id=?")
            ->execute([$candidates['id']]);

        self::assertTrue($this->authorization->allows($owner, $recover));
        self::assertTrue($this->authorization->allows($owner, $candidates));
        self::assertSame([], $this->authorization->roleAssignableNodes($owner, ['core.tenant.license.renew']));
        foreach ([$super, $ordinary] as $actor) {
            self::assertFalse($this->authorization->allows($actor, $recover));
            self::assertFalse($this->authorization->allows($actor, $candidates));
        }
        foreach ([$owner, $super, $ordinary] as $actor) {
            self::assertFalse($this->authorization->allows($actor, $retired));
            self::assertSame([], $this->authorization->grantedOperations($actor, ['core.tenant.license.renew']));
        }
        $this->db->exec("UPDATE pa_tenant SET status='suspended' WHERE id=71");
        self::assertFalse($this->authorization->allows($owner, $recover));
    }

    public function testSuperAdminSingleApiUsesBoundCandidatesAndOneCommercialCeilingRead(): void
    {
        $actor = self::tenant(71, account: 40, member: 40);
        $this->db->exec(<<<'SQL'
            UPDATE pa_role SET "key"='core.tenant-super-admin',is_builtin=1 WHERE id=12 AND tenant_id=71;
            CREATE TABLE pa_module_installation (module_key TEXT, status TEXT);
            INSERT INTO pa_module_installation VALUES ('fixture.article','active'),('fixture.extra','active');
            UPDATE pa_system_menu SET module_key='fixture.article' WHERE id IN (3,4);
            UPDATE pa_system_menu SET module_key='fixture.extra' WHERE id=10;
            UPDATE pa_tenant_node_capability SET module_key='fixture.article' WHERE menu_id=8;
            SQL);
        $this->db->prepare("UPDATE pa_system_api SET module_key='fixture.article' WHERE id=?")->execute([self::id('b')]);
        $author = \PeanutAdmin\Kernel\Module\ManifestDocument::class;
        $registry = new CompiledModuleRegistry([
            $author::fromObject('/fixture/article', (object) ['key' => 'fixture.article', 'tenant' => (object) ['enableable' => true]]),
            $author::fromObject('/fixture/extra', (object) ['key' => 'fixture.extra', 'tenant' => (object) ['enableable' => true]]),
        ], [], [], [], 'tenant-api-query-shape');
        $authority = new TenantRoleNodeAuthorization(new ApiPermissionCatalog(), $this->createStub(ModuleAvailability::class),
            new TenantEntitlementService($registry), new TenantRoleNodeGrantStore());
        $this->db->statements = [];
        self::assertTrue($authority->allows($actor, ['id' => self::id('b')]));

        $sql = array_map(static fn(string $query): string => str_replace(['`', '"'], '', strtolower($query)), $this->db->statements);
        $reads = static fn(string $table): array => array_values(array_filter($sql,
            static fn(string $query): bool => str_contains($query, 'from ' . $table . ' ')));
        self::assertCount(1, $reads('pa_tenant_license'));
        $bindingReads = $reads('pa_menu_api_binding');
        self::assertCount(1, $bindingReads);
        self::assertStringContainsString('binding.api_id', substr($bindingReads[0], (int) strpos($bindingReads[0], 'where')));
        $menuReads = $reads('pa_system_menu');
        self::assertCount(2, $menuReads); // API binding nodes and the independent prerequisite nodes.
        foreach ($menuReads as $query) {
            self::assertMatchesRegularExpression('/\bid\s+(?:in\s*\(|=)/', $query);
        }
    }

    public function testCrossModuleMenuBindingAndIndependentGrantsWorkWithoutPlanModuleStorage(): void
    {
        require_once dirname(__DIR__, 2) . '/vendor/topthink/framework/src/helper.php';
        $actor = self::tenant(71);
        $this->db->exec(<<<'SQL'
            UPDATE pa_plan SET menu_selection_configured=1;
            UPDATE pa_system_menu SET module_key='fixture.content' WHERE id IN (3,4);
            CREATE TABLE pa_module_installation (module_key TEXT, status TEXT, installed_version TEXT, manifest_schema_version INTEGER, manifest_digest TEXT, revision INTEGER);
            INSERT INTO pa_tenant_node_capability VALUES (3,'fixture.bound','fixture.extra',0);
            INSERT INTO pa_tenant_direct_operation VALUES ('fixture.independent','fixture.extra',0);
            INSERT INTO pa_tenant_role_operation VALUES (71,10,'fixture.independent');
            INSERT INTO pa_plan_node_capability VALUES (91,'fixture.independent');
            SQL);
        $bound = self::id('b');
        $standalone = self::id('e');
        $this->db->prepare("UPDATE pa_system_api SET module_key='fixture.extra' WHERE id=?")->execute([$bound]);
        $this->db->prepare('INSERT INTO pa_tenant_standalone_api VALUES (?,?)')->execute([$standalone, 'fixture.extra']);
        $this->db->prepare('INSERT INTO pa_plan_api_entitlement VALUES (91,?)')->execute([$standalone]);
        $this->db->prepare('INSERT INTO pa_tenant_role_api VALUES (71,10,?)')->execute([$standalone]);
        $module = \PeanutAdmin\Kernel\Module\ManifestDocument::fromObject('/fixture/extra',
            (object) ['key' => 'fixture.extra', 'version' => '1.0.0', 'schema_version' => 1, 'tenant' => (object) ['enableable' => true]]);
        $content = \PeanutAdmin\Kernel\Module\ManifestDocument::fromObject('/fixture/content',
            (object) ['key' => 'fixture.content', 'version' => '1.0.0', 'schema_version' => 1]);
        $registry = new CompiledModuleRegistry([$content, $module], [], [], [], 'direct-grant-coverage');
        $entitlements = new TenantEntitlementService($registry);
        $install = $this->db->prepare("INSERT INTO pa_module_installation VALUES (?,'active','1.0.0',1,?,1)");
        $install->execute(['fixture.content', $content->digest]);
        $install->execute(['fixture.extra', $module->digest]);
        $authority = new TenantRoleNodeAuthorization(new ApiPermissionCatalog(), new \PeanutAdmin\Modules\Identity\Module\ModuleAvailabilityService($registry),
            $entitlements, new TenantRoleNodeGrantStore());
        $keys = ['fixture.bound', 'fixture.independent'];
        self::assertEqualsCanonicalizing($keys, $authority->grantedOperations($actor, $keys));
        self::assertEqualsCanonicalizing($keys, array_intersect($keys, $entitlements->revisionFacts(71, direct: true)['permissions']));
        self::assertTrue($authority->allows($actor, ['id' => $bound]));
        self::assertTrue($authority->allows($actor, ['id' => $standalone]));

        $this->db->exec("UPDATE pa_module_installation SET status='maintenance' WHERE module_key='fixture.extra'");
        self::assertFalse($authority->allows($actor, ['id' => $bound]));
        self::assertFalse($authority->allows($actor, ['id' => $standalone]));
        self::assertSame([], $authority->grantedOperations($actor, $keys));
        $this->db->exec("UPDATE pa_module_installation SET status='active' WHERE module_key='fixture.extra'");

        $this->db->prepare('DELETE FROM pa_menu_api_binding WHERE api_id=?')->execute([$bound]);
        self::assertFalse($authority->allows($actor, ['id' => $bound]));
        $this->db->prepare('DELETE FROM pa_plan_api_entitlement WHERE api_id=?')->execute([$standalone]);
        self::assertFalse($authority->allows($actor, ['id' => $standalone]));
    }

    public function testAdminControllerChecksDeploymentAndTenantStatusWithoutReadingModuleLicense(): void
    {
        $current = new CurrentExecutionContext($this->contexts);
        $modules = $this->createMock(ModuleRuntimeRepository::class);
        $modules->expects(self::exactly(2))->method('installation')->with('fixture.extra')
            ->willReturn(new ModuleInstallationRecord('fixture.extra', '1', 'active', 1, 'fixture'));
        $boundary = new ModuleExecutionBoundary($current, $modules, new AdminDirectoryQuery($current),
            new AllowActiveTenantConsumerPolicy(), new AllowAuthenticatedMemberPolicy());
        $actor = new AdminExecutionContext(self::tenant(71), 'fixture.bound');
        $check = static fn() => $boundary->assertHttp('fixture.extra');
        $this->contexts->run($actor, $check);
        $this->db->exec("UPDATE pa_tenant SET status='suspended' WHERE id=71");
        try {
            $this->contexts->run($actor, $check);
            self::fail('A suspended tenant reached the module controller.');
        } catch (ModuleException $exception) {
            self::assertSame('CONTEXT_TENANT_REQUIRED', $exception->errorCode);
        }
    }

    public function testConsumerAndWorkerNeedAnActiveTenantAndADeployedModule(): void
    {
        $current = new CurrentExecutionContext($this->contexts);
        $modules = $this->createMock(ModuleRuntimeRepository::class);
        $modules->expects(self::exactly(4))->method('installation')->with('fixture.extra')->willReturn(new ModuleInstallationRecord('fixture.extra', '1', 'active', 1, 'fixture'));
        $boundary = new ModuleExecutionBoundary($current, $modules, new AdminDirectoryQuery($current),
            new AllowActiveTenantConsumerPolicy(), new AllowAuthenticatedMemberPolicy());
        $system = new TenantSystemContext(71, 'fixture', 'fixture.extra.read', 'fixture-request');
        $consumer = static fn() => $boundary->assertHttp('fixture.extra');
        $worker = static fn() => $boundary->assertWorker('fixture.extra');
        $entries = [[ConsumerExecutionContext::publicTenant($system), $consumer], [new SystemExecutionContext($system), $worker]];
        foreach ($entries as [$context, $check]) {
            $this->contexts->run($context, $check);
        }
        $this->db->exec("UPDATE pa_tenant SET status='suspended' WHERE id=71");
        foreach ($entries as [$context, $check]) {
            try {
                $this->contexts->run($context, $check);
                self::fail('A suspended tenant reached the module.');
            } catch (ModuleException $exception) {
                self::assertSame('CONTEXT_TENANT_REQUIRED', $exception->errorCode);
            }
        }
    }

    public function testArticleOwnerSeparatesOpeningFromWritingTheSameDocument(): void
    {
        $actor = self::tenant(71);
        require_once __DIR__ . '/../../vendor/topthink/framework/src/helper.php';
        $query = $this->createMock(\app\common\contract\authorization\AdminAuthorizationQuery::class);
        $query->method('principal')->willReturn(\app\common\dto\authorization\AdminPrincipal::fromArray([
            'id' => $actor->memberId, 'account_id' => $actor->accountId, 'tenant_id' => $actor->tenantId,
        ]));
        $query->expects(self::never())->method('decide');
        $query->method('allowsEndpoint')->willReturnCallback(static fn($context, $admin, $method, $path, $legacy) =>
            $method === 'GET' && $path === '/adminapi/v1/article/document/editor');
        $policy = new \PeanutAdmin\Modules\Article\Service\ArticleDocumentOwnerPolicy($query, new CurrentExecutionContext($this->contexts));
        $reference = new \PeanutAdmin\Modules\Document\Contract\DocumentOwnerReference('peanut.article', 'article', '1', 'body');
        $owner = new \PeanutAdmin\Modules\Document\Contract\DocumentOwnerState(71, $reference, false, 'revision');
        $policy->authorize($actor, 'editor.open', $owner);
        foreach (['create', 'edit', 'version.create', 'html.migrate'] as $action) {
            try {
                $policy->authorize($actor, $action, $owner);
                self::fail("Read-only member passed $action");
            } catch (\app\common\exception\BusinessException $error) {
                self::assertSame('ARTICLE_DOCUMENT_DENIED', $error->errorCode);
            }
        }
    }

    public function testStandaloneGeneratorDirectApiAccessIsolatesEachActionAndRespectsRevocation(): void
    {
        $actor = self::tenant(71);
        $this->db->exec('UPDATE pa_plan SET menu_selection_configured=1; DELETE FROM pa_tenant_role_node; DELETE FROM pa_tenant_role_api;');
        $endpoints = [
            'import' => [self::id('6'), '/adminapi/v1/generator/generator/import'],
            'sync' => [self::id('7'), '/adminapi/v1/generator/generator/sync'],
            'update' => [self::id('8'), '/adminapi/v1/generator/generator/update'],
            'delete' => [self::id('9'), '/adminapi/v1/generator/generator/delete'],
        ];
        foreach ($endpoints as [$id, $path]) {
            $this->db->prepare('INSERT INTO pa_system_api VALUES (?,?,?,?,?,?,?,?,?)')->execute([
                $id, 'tenant', 'tenant_permission', 'active', 'peanut.admin',
                'POST', $path, json_encode(['core.generator.manage'], JSON_THROW_ON_ERROR), '[]',
            ]);
            $this->db->prepare('INSERT INTO pa_tenant_standalone_api VALUES (?,NULL)')->execute([$id]);
            $this->db->prepare('INSERT INTO pa_plan_api_entitlement VALUES (91,?)')->execute([$id]);
        }
        $registry = new CompiledModuleRegistry([], [], [], [], 'standalone-generator-test');
        $authority = new TenantRoleNodeAuthorization(
            new ApiPermissionCatalog(),
            new \PeanutAdmin\Modules\Identity\Module\ModuleAvailabilityService($registry),
            new TenantEntitlementService($registry),
            new TenantRoleNodeGrantStore(),
        );

        // Full generator write access: all four endpoints allowed and projected.
        foreach ($endpoints as [$id]) {
            $this->db->prepare('INSERT INTO pa_tenant_role_api VALUES (71,10,?)')->execute([$id]);
        }
        $fullPaths = array_column($authority->grantedApiAccess($actor), 'path');
        foreach ($endpoints as [$id, $path]) {
            self::assertTrue($authority->allows($actor, ['id' => $id]));
            self::assertContains($path, $fullPaths);
        }

        // Single-action grant: only import is allowed; sync, update, delete are denied.
        $this->db->exec('DELETE FROM pa_tenant_role_api');
        $this->db->prepare('INSERT INTO pa_tenant_role_api VALUES (71,10,?)')->execute([$endpoints['import'][0]]);
        $singlePaths = array_column($authority->grantedApiAccess($actor), 'path');
        self::assertTrue($authority->allows($actor, ['id' => $endpoints['import'][0]]));
        self::assertFalse($authority->allows($actor, ['id' => $endpoints['sync'][0]]));
        self::assertFalse($authority->allows($actor, ['id' => $endpoints['update'][0]]));
        self::assertFalse($authority->allows($actor, ['id' => $endpoints['delete'][0]]));
        self::assertTrue($authority->allowsEndpoint($actor, 'POST', $endpoints['import'][1]));
        self::assertFalse($authority->allowsEndpoint($actor, 'GET', $endpoints['import'][1]));
        self::assertFalse($authority->allowsEndpoint($actor, 'POST', $endpoints['sync'][1]));
        self::assertContains($endpoints['import'][1], $singlePaths);
        self::assertNotContains($endpoints['sync'][1], $singlePaths);
        self::assertNotContains($endpoints['update'][1], $singlePaths);
        self::assertNotContains($endpoints['delete'][1], $singlePaths);

        // Revocation on the same session context immediately denies import.
        $this->db->exec('DELETE FROM pa_tenant_role_api');
        self::assertFalse($authority->allows($actor, ['id' => $endpoints['import'][0]]));
        self::assertNotContains($endpoints['import'][1], array_column($authority->grantedApiAccess($actor), 'path'));
    }

    private function api(string $id, string $scope, string $mode, array $prerequisites = [], string $status = 'active', array $default = []): void
    {
        $path = ($scope === 'tenant' ? '/adminapi' : '/platformapi') . '/v1/fixture/' . $id;
        $this->db->prepare('INSERT INTO pa_system_api VALUES (?,?,?,?,?,?,?,?,?)')->execute([
            self::id($id), $scope, $mode, $status, $scope === 'tenant' ? 'peanut.admin' : 'platform',
            'GET', $path, json_encode($default, JSON_THROW_ON_ERROR), json_encode($prerequisites, JSON_THROW_ON_ERROR),
        ]);
    }

    private static function tenant(int $id, int $account = 10, int $member = 20): TenantContext
    {
        return TenantContext::fromValidatedSession(new ValidatedTenantSession(
            1, 'menu-binding-fixture', $id, $account, $member, 'admin-web', new DateTimeImmutable(), 1, 1,
        ), 'menu-binding-fixture');
    }

    private static function id(string $id): string
    {
        return str_repeat($id, 64);
    }

    private function rejects(string $error, Closure $action): void
    {
        try {
            $action();
            self::fail('An unauthorized or stale binding was accepted.');
        } catch (AdminAccessException $exception) {
            self::assertSame($error, $exception->errorCode);
        }
    }
}
