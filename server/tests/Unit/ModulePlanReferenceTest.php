<?php

declare(strict_types=1);

use PeanutAdmin\Modules\Identity\Contract\TenantModuleStateQueries;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/ThinkPhpTestConnection.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ModulePlanReferenceTest extends TestCase
{
    public function testCountsDistinctPlansAndProtectsCrossModuleOwners(): void
    {
        new think\App(sys_get_temp_dir());
        $pdo = new PDO('sqlite::memory:');
        ThinkPhpTestConnection::fromPdo($pdo);
        $pdo->exec(<<<'SQL'
            CREATE TABLE pa_plan_menu (plan_id INTEGER, menu_id INTEGER);
            CREATE TABLE pa_system_menu (id INTEGER, module_key TEXT);
            CREATE TABLE pa_menu_api_binding (menu_id INTEGER, tenant_id INTEGER, api_id TEXT);
            CREATE TABLE pa_system_api (id TEXT, module_key TEXT);
            CREATE TABLE pa_tenant_license (plan_id INTEGER, tenant_id INTEGER);
            CREATE TABLE pa_tenant_node_capability (menu_id INTEGER, module_key TEXT);
            CREATE TABLE pa_plan_api_entitlement (plan_id INTEGER, api_id TEXT);
            CREATE TABLE pa_tenant_standalone_api (api_id TEXT, required_module_key TEXT);
            CREATE TABLE pa_plan_node_capability (plan_id INTEGER, capability_key TEXT);
            CREATE TABLE pa_tenant_direct_operation (capability_key TEXT, module_key TEXT);
            CREATE TABLE pa_plan_permission (plan_id INTEGER, permission_key TEXT);
            CREATE TABLE pa_permission (id INTEGER, "key" TEXT, module_key TEXT);
            CREATE TABLE pa_permission_api (permission_id INTEGER, api_id TEXT);
            CREATE TABLE pa_plan (id INTEGER, menu_selection_configured INTEGER);
            INSERT INTO pa_plan VALUES (1,1),(2,1),(3,0);
            INSERT INTO pa_plan_menu VALUES (1,7),(2,7),(1,9);
            INSERT INTO pa_system_menu VALUES (7,'article'),(9,'article');
            INSERT INTO pa_menu_api_binding VALUES (7,0,'read'),(7,11,'write'),(7,12,'unrelated');
            INSERT INTO pa_system_api VALUES ('read','files'),('write','attachments'),('unrelated','unused');
            INSERT INTO pa_tenant_license VALUES (1,11);
            INSERT INTO pa_tenant_node_capability VALUES (9,'workflow');
            INSERT INTO pa_plan_api_entitlement VALUES (1,'read');
            INSERT INTO pa_tenant_standalone_api VALUES ('read','payments');
            INSERT INTO pa_plan_node_capability VALUES (3,'file.upload');
            INSERT INTO pa_tenant_direct_operation VALUES ('file.upload','files');
            INSERT INTO pa_plan_permission VALUES (1,'legacy.view'),(3,'legacy.view');
            INSERT INTO pa_permission VALUES (9,'legacy.view','legacy');
            INSERT INTO pa_permission_api VALUES (9,'write');
            SQL);
        $queries = new TenantModuleStateQueries();
        $counts = $queries->planReferenceCounts();
        ksort($counts);
        self::assertSame(['article' => 2, 'attachments' => 2, 'files' => 3, 'legacy' => 1, 'payments' => 1, 'workflow' => 1], $counts);
        self::assertFalse($queries->hasPlanReferences(['unused']));
        self::assertTrue($queries->hasPlanReferences(['payments']));
        foreach ([false, true] as $lock) {
            self::assertSame(['attachments', 'files'], $queries->referencedModuleKeys(['files', 'attachments', 'unused'], $lock));
            self::assertSame([], $queries->referencedModuleKeys([], $lock));
        }
    }
}
