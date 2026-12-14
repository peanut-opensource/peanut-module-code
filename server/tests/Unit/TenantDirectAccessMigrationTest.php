<?php

declare(strict_types=1);

use app\common\execution\InstanceExecutionContext;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Authorization\Application\AdminAccessException;
use PeanutAdmin\Modules\Identity\Platform\Application\PlanDirectEntitlements;
use PeanutAdmin\Kernel\Auth\ValidatedTenantSession;
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Modules\Identity\Audit\AuditService;
use PeanutAdmin\Modules\Identity\Authorization\ApiPermissionCatalog;
use PeanutAdmin\Modules\Identity\Authorization\TenantDirectAccessMigration;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeAuthorization;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeGrantStore;
use PeanutAdmin\Modules\Identity\Module\ModuleAvailabilityService;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/ThinkPhpTestConnection.php';
require_once dirname(__DIR__, 2) . '/vendor/topthink/framework/src/helper.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TenantDirectAccessMigrationTest extends TestCase
{
    private PDO $db;
    private TenantDirectAccessMigration $migration;
    private TenantRoleNodeAuthorization $authorization;
    private InstanceExecutionContext $context;

    protected function setUp(): void
    {
        new think\App(sys_get_temp_dir());
        $this->db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA foreign_keys=ON');
        $this->db->sqliteCreateFunction('UTC_TIMESTAMP', static fn(int $precision): string => '2026-11-28 00:00:00.000', 1);
        ThinkPhpTestConnection::fromPdo($this->db);
        $this->db->exec(<<<'SQL'
            CREATE TABLE pa_tenant (id INTEGER PRIMARY KEY, status TEXT, role_authorization_source TEXT, authorization_revision INTEGER);
            CREATE TABLE pa_tenant_member (id INTEGER, tenant_id INTEGER, account_id INTEGER, status TEXT);
            CREATE TABLE pa_member_role (tenant_id INTEGER, tenant_member_id INTEGER, role_id INTEGER);
            CREATE TABLE pa_role (id INTEGER, tenant_id INTEGER, "key" TEXT, status TEXT, is_builtin INTEGER);
            CREATE TABLE pa_role_permission (tenant_id INTEGER, role_id INTEGER, permission_id INTEGER);
            CREATE TABLE pa_permission (id INTEGER, "key" TEXT, status TEXT, module_key TEXT);
            CREATE TABLE pa_permission_api (id INTEGER PRIMARY KEY, permission_id INTEGER, api_id TEXT);
            CREATE TABLE pa_system_api (id TEXT PRIMARY KEY, audience TEXT, access_mode TEXT, status TEXT, module_key TEXT,
                method TEXT, path TEXT, default_permission_keys TEXT, prerequisite_permission_keys TEXT);
            CREATE TABLE pa_system_menu (id INTEGER, "key" TEXT, type TEXT, route_path TEXT, scope TEXT, status TEXT, is_disable INTEGER,
                module_key TEXT, required_permission_id INTEGER, instance_permission_id INTEGER, client_keys_json TEXT);
            CREATE TABLE pa_menu_api_binding_state (menu_id INTEGER, tenant_id INTEGER);
            CREATE TABLE pa_menu_api_binding (menu_id INTEGER, tenant_id INTEGER, api_id TEXT);
            CREATE TABLE pa_tenant_role_node_state (tenant_id INTEGER, role_id INTEGER, PRIMARY KEY(tenant_id,role_id));
            CREATE TABLE pa_tenant_role_node (tenant_id INTEGER,role_id INTEGER,menu_id INTEGER,
                FOREIGN KEY(tenant_id,role_id) REFERENCES pa_tenant_role_node_state(tenant_id,role_id) ON DELETE CASCADE);
            CREATE TABLE pa_tenant_role_api (tenant_id INTEGER,role_id INTEGER,api_id TEXT,
                FOREIGN KEY(tenant_id,role_id) REFERENCES pa_tenant_role_node_state(tenant_id,role_id) ON DELETE CASCADE);
            CREATE TABLE pa_tenant_role_operation (tenant_id INTEGER,role_id INTEGER,capability_key TEXT,
                FOREIGN KEY(tenant_id,role_id) REFERENCES pa_tenant_role_node_state(tenant_id,role_id) ON DELETE CASCADE);
            CREATE TABLE pa_tenant_standalone_api (api_id TEXT PRIMARY KEY, required_module_key TEXT);
            CREATE TABLE pa_tenant_direct_operation (capability_key TEXT PRIMARY KEY,module_key TEXT,is_core INTEGER);
            CREATE TABLE pa_tenant_node_capability (menu_id INTEGER,capability_key TEXT,module_key TEXT,is_core INTEGER);
            CREATE TABLE pa_tenant_core_api (api_id TEXT);
            CREATE TABLE pa_plan (id INTEGER PRIMARY KEY,code TEXT,name TEXT,status TEXT,revision INTEGER,
                direct_entitlements_ready INTEGER,menu_selection_configured INTEGER);
            CREATE TABLE pa_plan_menu (plan_id INTEGER,menu_id INTEGER);
            CREATE TABLE pa_plan_permission (plan_id INTEGER,permission_key TEXT);
            CREATE TABLE pa_plan_api_entitlement (plan_id INTEGER,api_id TEXT);
            CREATE TABLE pa_plan_node_capability (plan_id INTEGER, capability_key TEXT);
            CREATE TABLE pa_tenant_license (id INTEGER PRIMARY KEY,tenant_id INTEGER,plan_id INTEGER, status TEXT,
                effective_at TEXT, expires_at TEXT,revision INTEGER);
            CREATE TABLE pa_module_installation (module_key TEXT,status TEXT);
            CREATE TABLE pa_platform_audit_event (id INTEGER PRIMARY KEY,event_type TEXT,action TEXT,outcome TEXT,reason_code TEXT,
                operator_id INTEGER,account_id INTEGER,target_type TEXT,target_id TEXT,request_id TEXT,operation_id TEXT,
                ip_address TEXT,user_agent_hash TEXT,before_json TEXT,after_json TEXT,metadata_json TEXT,occurred_at TEXT);
            CREATE TABLE pa_tenant_audit_event (id INTEGER PRIMARY KEY,tenant_id INTEGER,event_type TEXT,action TEXT,outcome TEXT,
                actor_tenant_id INTEGER,actor_type TEXT,target_count INTEGER,request_id TEXT,metadata_json TEXT,occurred_at TEXT);
            INSERT INTO pa_tenant VALUES (1,'active','legacy',1),(2,'active','legacy',1);
            INSERT INTO pa_plan VALUES (1,'fixture','Fixture','active',1,0,0);
            INSERT INTO pa_tenant_license VALUES (1,1,1,'active','2000-01-01',NULL,1);
            INSERT INTO pa_permission VALUES
                (1,'core.role.update','active','core'),(2,'core.role.read','active','core'),(3,'fixture.standalone','active','peanut.admin');
            INSERT INTO pa_plan_permission VALUES (1,'fixture.standalone');
            INSERT INTO pa_role VALUES
                (1,1,'core.tenant-owner','active',1),(2,1,'fixture.writer','active',0),(3,1,'fixture.reader','active',0),
                (1,2,'fixture.other-role','active',0);
            INSERT INTO pa_role_permission VALUES (1,2,1),(1,3,2),(1,3,3),(2,1,3);
            INSERT INTO pa_tenant_member VALUES (1,1,10,'active'),(2,1,20,'active');
            INSERT INTO pa_member_role VALUES (1,1,1),(1,2,2),(1,2,3);
            INSERT INTO pa_system_menu VALUES
                (1,'fixture.page','page','/one','tenant','active',0,'core',1,NULL,'["admin-web"]'),
                (2,'fixture.action','action',NULL,'tenant','active',0,'core',1,NULL,'[]');
            INSERT INTO pa_menu_api_binding_state VALUES (1,0),(2,0);
            SQL);
        $endpoint = $this->db->prepare(
            "INSERT INTO pa_system_api VALUES (?,'tenant','tenant_permission','active','peanut.admin','GET',?,?,?)",
        );
        $endpoint->execute([$this->api('a'), '/adminapi/v1/test/with-prerequisite', '["core.role.update"]', '["core.role.read"]']);
        $endpoint->execute([$this->api('b'), '/adminapi/v1/test/independent', '["fixture.standalone"]', '[]']);
        $endpoint->execute([$this->api('c'), '/adminapi/v1/test/no-binding', '["fixture.standalone"]', '[]']);
        $primary = $this->db->prepare('INSERT INTO pa_permission_api (permission_id,api_id) VALUES (?,?)');
        $primary->execute([1,$this->api('a')]);
        $primary->execute([3,$this->api('b')]);
        $node = $this->db->prepare('INSERT INTO pa_menu_api_binding VALUES (?,0,?)');
        $node->execute([1,$this->api('a')]);
        $node->execute([2,$this->api('a')]);
        $registry = new CompiledModuleRegistry([], [], [], [], 'tenant-direct-access-test');
        $entitlements = new TenantEntitlementService($registry);
        $store = new TenantRoleNodeGrantStore();
        $catalog = new ApiPermissionCatalog();
        $modules = new ModuleAvailabilityService($registry);
        $this->migration = new TenantDirectAccessMigration($registry, $entitlements, $store, new AuditService(), $catalog, $modules);
        $this->authorization = new TenantRoleNodeAuthorization($catalog, $modules, $entitlements, $store);
        $this->context = new InstanceExecutionContext('console.identity:tenant-access-source', 'cli-test-direct-access');
    }

    public function testPlanSelectionAcceptsIndependentAndMenuPrerequisitesAfterMigration(): void
    {
        $this->runMigration('apply');
        $service = new PlanDirectEntitlements(new TenantEntitlementService(new CompiledModuleRegistry([], [], [], [], 'plan-test')));
        $plan = ['id' => 1, 'menu_selection_configured' => 1];
        $api = $this->api('a');
        $deny = static function (string $code, array $ids, array $keys) use ($service, $plan): void {
            try {
                $service->assertSelection($plan, $ids, $keys);
                self::fail('Unexpected direct plan selection');
            } catch (AdminAccessException $e) {
                self::assertSame($code, $e->errorCode);
            }
        };

        // A bound endpoint is eligible for independent selection only after registration.
        $deny('PLAN_API_MODULE_REQUIRED', [$api], ['core.role.read']);
        $this->db->exec("INSERT INTO pa_tenant_standalone_api VALUES ('$api',NULL)");
        $this->db->exec("INSERT INTO pa_tenant_core_api VALUES ('$api')");
        $service->assertSelection($plan, [$api], ['core.role.read']);
        $deny('PLAN_PREREQUISITE_REQUIRED', [$api], []);
        $service->assertSelection(['id' => 1, 'menu_selection_configured' => 0], [$api], []);

        // A selected menu can supply a prerequisite independently of a direct operation.
        $this->db->exec("UPDATE pa_system_api SET prerequisite_permission_keys='[\"menu.only\"]' WHERE id='$api'");
        $this->db->exec("INSERT INTO pa_tenant_node_capability VALUES (1,'menu.only','core',0)");
        $service->assertSelection($plan, [$api], []);
        $deny('PLAN_CAPABILITY_INVALID', [], ['menu.only']);
        $this->db->exec("DELETE FROM pa_plan_menu WHERE plan_id=1 AND menu_id=1");
        $deny('PLAN_PREREQUISITE_REQUIRED', [$api], []);

        $this->db->exec("UPDATE pa_tenant_standalone_api SET required_module_key='absent' WHERE api_id='$api'");
        $deny('PLAN_API_MODULE_REQUIRED', [$api], []);
        $this->db->exec("UPDATE pa_tenant_standalone_api SET required_module_key=NULL WHERE api_id='$api'");
        $this->db->exec("UPDATE pa_system_api SET path='/adminapi/v1/auth/admin/super-admin-recovery-candidates' WHERE id='$api'");
        $deny('PLAN_API_INVALID', [$api], []);
        $this->db->exec("INSERT INTO pa_tenant_direct_operation VALUES ('core.member.super-admin.recover','core',1)");
        $deny('PLAN_CAPABILITY_INVALID', [], ['core.member.super-admin.recover']);
    }

    public function testPreviewAndApplyPreserveMixedRolePrerequisitesAndIndependentApi(): void
    {
        $preview = $this->runMigration();
        self::assertTrue($preview['can_activate']);
        self::assertSame([$this->api('c')], $preview['unbound_denied_api_ids']);
        self::assertSame(0, $preview['effective_comparison']['roles'][1]['current']['apis']['before_count']);
        self::assertSame(2, $preview['effective_comparison']['member_role_sets'][1]['current']['apis']['after_count']);
        self::assertSame('legacy', $this->source());
        self::assertSame('0', (string) $this->db->query('SELECT COUNT(*) FROM pa_tenant_role_node_state')->fetchColumn());

        self::assertSame('direct', $this->runMigration('apply')['written_source']);
        self::assertSame('direct', $this->source());
        self::assertSame('legacy', $this->source(2));
        self::assertSame('2', (string) $this->db->query('SELECT COUNT(*) FROM pa_tenant_role_node WHERE tenant_id=1 AND role_id=2')->fetchColumn());
        self::assertSame($this->api('b'), $this->db->query('SELECT api_id FROM pa_tenant_role_api WHERE tenant_id=1 AND role_id=3')->fetchColumn());
        $principal = TenantContext::fromValidatedSession(
            new ValidatedTenantSession(1, 'fixture', 1, 20, 2, 'admin-web', new DateTimeImmutable(), 1, 2), 'fixture',
        );
        $apiRows = $this->db->query('SELECT * FROM pa_system_api ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        self::assertTrue($this->authorization->allows($principal, $apiRows[0]));
        self::assertTrue($this->authorization->allows($principal, $apiRows[1]));
        self::assertFalse($this->authorization->allows($principal, $apiRows[2]));
        $this->db->exec("UPDATE pa_tenant_standalone_api SET required_module_key='peanut.settings'");
        self::assertFalse($this->authorization->allows($principal, $apiRows[1]));
        $this->db->exec('UPDATE pa_tenant_standalone_api SET required_module_key=NULL');
        $this->db->exec('DELETE FROM pa_tenant_role_api WHERE tenant_id=1 AND role_id=3');
        self::assertFalse($this->authorization->allows($principal, $apiRows[1]));
        try {
            $this->runMigration('rollback');
            self::fail('Rollback must not restore a revoked API.');
        } catch (DomainException $e) {
            self::assertSame('TENANT_DIRECT_ROLLBACK_ROLE_CHANGED', $e->getMessage());
        }
        self::assertSame('direct', $this->source());
        $this->db->prepare('INSERT INTO pa_tenant_role_api VALUES (1,3,?)')->execute([$this->api('b')]);
        self::assertSame('legacy', $this->runMigration('rollback')['written_source']);
        self::assertSame('legacy', $this->source());
        self::assertSame('0', (string) $this->db->query('SELECT COUNT(*) FROM pa_tenant_role_node_state')->fetchColumn());
        self::assertSame('4', (string) $this->db->query('SELECT COUNT(*) FROM pa_role_permission')->fetchColumn());
    }

    public function testManualEmptyIsKeptAndExpiredLicenseHasNoCommercialApisBeforeOrAfterMigration(): void
    {
        $this->db->exec('UPDATE pa_plan SET menu_selection_configured=1 WHERE id=1');
        $preview = $this->runMigration();
        self::assertFalse($preview['can_activate']);
        self::assertSame(['1','2'], $preview['plan']['differences']['menu_ids']['removed']);
        try {
            $this->runMigration('apply');
            self::fail('An explicit empty plan cannot be overwritten.');
        } catch (DomainException $e) {
            self::assertSame('TENANT_DIRECT_MIGRATION_NOT_EQUIVALENT', $e->getMessage());
        }
        self::assertSame('0', (string) $this->db->query('SELECT COUNT(*) FROM pa_plan_menu')->fetchColumn());

        $this->db->exec("UPDATE pa_plan SET menu_selection_configured=0 WHERE id=1;
            UPDATE pa_tenant_license SET expires_at='2001-01-01' WHERE tenant_id=1");
        $expired = $this->runMigration();
        self::assertTrue($expired['can_activate']);
        self::assertSame('expired', $expired['effective_comparison']['license_state']);
        $apis = $expired['effective_comparison']['member_role_sets'][1]['current']['apis'];
        self::assertSame(0, $apis['before_count']);
        self::assertSame(0, $apis['after_count']);
        self::assertTrue($expired['effective_comparison']['roles'][0]['if_license_effective']['equivalent']);
    }

    public function testAuditFailureRollsBackEveryStagedRecord(): void
    {
        $this->db->exec("CREATE TRIGGER fail_cutover_audit BEFORE INSERT ON pa_tenant_audit_event
            BEGIN SELECT RAISE(ABORT, 'fixture audit rejected'); END");
        try {
            $this->runMigration('apply');
            self::fail('The migration transaction should fail with its audit write.');
        } catch (Throwable $e) {
            self::assertStringContainsString('fixture audit rejected', $e->getMessage());
        }
        self::assertSame('legacy', $this->source());
        self::assertSame('0', (string) $this->db->query('SELECT COUNT(*) FROM pa_tenant_role_node_state')->fetchColumn());
        self::assertSame('0', (string) $this->db->query('SELECT COUNT(*) FROM pa_plan_menu')->fetchColumn());
        self::assertSame('0', (string) $this->db->query('SELECT COUNT(*) FROM pa_tenant_standalone_api')->fetchColumn());
    }

    private function runMigration(string $action = 'preview'): array
    {
        return $this->migration->run($this->context, $action, 1, null, ['standalone_api_ids' => [$this->api('b')]], 'fixture');
    }

    private function source(int $tenantId = 1): string
    {
        return $this->db->query('SELECT role_authorization_source FROM pa_tenant WHERE id=' . $tenantId)->fetchColumn();
    }

    private function api(string $byte): string
    {
        return str_repeat($byte, 64);
    }
}
