<?php

declare(strict_types=1);

use PeanutAdmin\Kernel\Tenancy\TenantScope;
use PeanutAdmin\Modules\Ai\Persistence\AiCatalogRecord;
use PeanutAdmin\Modules\Ai\Persistence\AiTaskRecord;
use PeanutAdmin\Modules\Document\Service\DocumentOwnerLifecycle;
use PeanutAdmin\Modules\Identity\Authorization\Persistence\TenantAuthorizationRows;
use PeanutAdmin\Modules\Identity\Authorization\TenantRoleNodeGrantStore;
use PeanutAdmin\Modules\Identity\Menu\MenuBindingRows;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Support/ThinkPhpTestConnection.php';

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class TenantQueryBoundaryTest extends TestCase
{
    public function testAiQueriesPreserveArrayRowsAndTenantIsolation(): void
    {
        $pdo = new PDO('sqlite::memory:');
        ThinkPhpTestConnection::fromPdo($pdo);
        foreach (['ai_catalog', 'ai_task'] as $table) {
            $pdo->exec("CREATE TABLE pa_$table (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, status TEXT)");
            $pdo->exec("INSERT INTO pa_$table VALUES (1,101,'original'),(2,202,'original')");
        }
        $scope = TenantScope::fromTrustedContext(101, 'synthetic-tenant-query-test');
        foreach ([AiCatalogRecord::class, AiTaskRecord::class] as $record) {
            $row = $record::rows($scope)->find();
            self::assertIsArray($row);
            self::assertSame(101, (int) $row['tenant_id']);
            self::assertNull($record::rows($scope)->where('id', 2)->find());
            self::assertSame(0, $record::rows($scope)->where('id', 2)->update(['status' => 'changed']));
            self::assertSame(1, $record::rows($scope)->where('id', 1)->update(['status' => 'changed']));
            $other = $record::rows(TenantScope::fromTrustedContext(202, 'synthetic-other'))->find();
            self::assertSame('original', $other['status']);
        }
    }

    public function testDocumentOwnerTransitionOnlyChangesSelectedTenantAndOwner(): void
    {
        $pdo = new PDO('sqlite::memory:');
        ThinkPhpTestConnection::fromPdo($pdo);
        $pdo->exec("CREATE TABLE pa_document (id INTEGER PRIMARY KEY, tenant_id INTEGER, owner_module_key TEXT, owner_object_type TEXT)");
        $pdo->exec("INSERT INTO pa_document VALUES (1,101,'custom.ai-assistant','task'),(2,202,'custom.ai-assistant','task'),(3,101,'custom.ai-assistant','other')");
        $service = new DocumentOwnerLifecycle();
        $pdo->beginTransaction();
        self::assertSame(1, $service->transferAiTaskOwnerIdentity(101));
        self::assertSame(['peanut.ai-assistant','custom.ai-assistant','custom.ai-assistant'],
            $pdo->query('SELECT owner_module_key FROM pa_document ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(0, $service->transferAiTaskOwnerIdentity(101));
        $pdo->rollBack();
        self::assertSame('custom.ai-assistant', $pdo->query('SELECT owner_module_key FROM pa_document WHERE id=1')->fetchColumn());
        $this->expectException(InvalidArgumentException::class);
        $service->transferAiTaskOwnerIdentity(0);
    }

    public function testIdentityRoleReplacementCannotCrossTenantBoundary(): void
    {
        $pdo = new PDO('sqlite::memory:');
        ThinkPhpTestConnection::fromPdo($pdo);
        $pdo->exec("CREATE TABLE pa_tenant_role_node (tenant_id INTEGER, role_id INTEGER, menu_id INTEGER)");
        $pdo->exec("CREATE TABLE pa_tenant_role_node_state (tenant_id INTEGER, role_id INTEGER)");
        $pdo->exec("CREATE TABLE pa_tenant_role_api (tenant_id INTEGER, role_id INTEGER, api_id TEXT)");
        $pdo->exec("CREATE TABLE pa_system_menu (id INTEGER, scope TEXT, `key` TEXT)");
        $pdo->exec("INSERT INTO pa_system_menu VALUES (10,'tenant','old'),(11,'tenant','new'),(12,'tenant','other')");
        $pdo->exec("INSERT INTO pa_tenant_role_node VALUES (101,7,10),(202,7,12)");
        $pdo->exec("INSERT INTO pa_tenant_role_node_state VALUES (101,7),(202,7)");
        $pdo->exec("INSERT INTO pa_tenant_role_api VALUES (101,7,'old'),(202,7,'other')");
        $store = new TenantRoleNodeGrantStore();
        self::assertSame(['old'], $store->nodeKeys(101, 7));
        $store->replace(101, 7, [11]);
        $store->replaceApis(101, 7, ['new']);
        self::assertSame(['new'], $store->nodeKeys(101, 7));
        self::assertSame(['new'], $store->apiIds(101, 7));
        self::assertSame(['other'], $store->nodeKeys(202, 7));
        self::assertSame(['other'], $store->apiIds(202, 7));
        self::assertSame(0, TenantAuthorizationRows::nodes(101)->where('tenant_id', 202)->delete());
        $this->expectException(InvalidArgumentException::class);
        TenantAuthorizationRows::nodeState(0);
    }

    public function testMenuDefaultAndTenantOwnersStaySeparate(): void
    {
        $pdo = new PDO('sqlite::memory:');
        ThinkPhpTestConnection::fromPdo($pdo);
        $pdo->exec("CREATE TABLE pa_menu_api_binding (tenant_id INTEGER, menu_id INTEGER, api_id TEXT)");
        $pdo->exec("CREATE TABLE pa_menu_api_binding_state (tenant_id INTEGER, menu_id INTEGER, revision INTEGER)");
        $pdo->exec("INSERT INTO pa_menu_api_binding VALUES (0,1,'default'),(101,1,'a'),(202,1,'b')");
        $pdo->exec("INSERT INTO pa_menu_api_binding_state VALUES (0,1,1),(101,1,2),(202,1,3)");
        self::assertSame(['default'], MenuBindingRows::visibleEdges(null)->column('api_id'));
        self::assertSame(['default', 'a'], MenuBindingRows::visibleEdges(101, true)->order('binding.tenant_id')->column('binding.api_id'));
        self::assertSame([0, 202], array_map('intval', MenuBindingRows::visibleStates(202)->order('tenant_id')->column('tenant_id')));
        self::assertSame(1, MenuBindingRows::edges(0)->where('menu_id', 1)->delete());
        self::assertSame(['a'], MenuBindingRows::visibleEdges(101)->column('api_id'));
        self::assertSame(['b'], MenuBindingRows::visibleEdges(202)->column('api_id'));
        self::assertSame(0, MenuBindingRows::state(101)->where('tenant_id', 202)->delete());
        $this->expectException(InvalidArgumentException::class);
        MenuBindingRows::visibleEdges(0);
    }

    public function testInstanceCapabilityTransferRequiresTransactionAndExactKey(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $connection = ThinkPhpTestConnection::fromPdo($pdo);
        $pdo->exec("CREATE TABLE pa_tenant_role_operation (tenant_id INTEGER, role_id INTEGER, capability_key TEXT)");
        $pdo->exec("INSERT INTO pa_tenant_role_operation VALUES (101,7,'source.key'),(202,7,'source.key'),(202,8,'other.key')");
        try {
            TenantAuthorizationRows::transferCapability('source.key', 'target.key');
            self::fail('An instance lifecycle transaction is required.');
        } catch (LogicException) {
            self::assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM pa_tenant_role_operation WHERE capability_key='source.key'")->fetchColumn());
        }
        $connection->startTrans();
        self::assertSame(2, TenantAuthorizationRows::transferCapability('source.key', 'target.key'));
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM pa_tenant_role_operation WHERE capability_key='other.key'")->fetchColumn());
        $connection->rollback();
        self::assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM pa_tenant_role_operation WHERE capability_key='source.key'")->fetchColumn());
    }
}
