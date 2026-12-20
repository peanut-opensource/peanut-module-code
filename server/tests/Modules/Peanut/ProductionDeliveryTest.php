<?php
declare(strict_types=1);

use PeanutAdmin\Modules\Ops\Infrastructure\ThinkPhpUpgradeTaskExecutionService;
use PeanutAdmin\Modules\Ops\Service\DeliveryTransport;
use PHPUnit\Framework\TestCase;
use PeanutAdmin\Modules\Ops\Service\ProductionDelivery;

require_once dirname(__DIR__,3).'/app/modules/peanut/ops/src/Service/ProductionDelivery.php';

require_once dirname(__DIR__,2).'/Support/ThinkPhpTestConnection.php';
require_once dirname(__DIR__,3).'/app/modules/peanut/ops/src/Infrastructure/ThinkPhpUpgradeTaskExecutionService.php';

final class ProductionDeliveryTest extends TestCase
{
    public function testAdviceRequiresHttpsDigestAndMigrationCount(): void
    {
        $advice = ['version'=>'v2','sha256'=>str_repeat('a',64),'url'=>'https://example.org/server-v2.zip','migrations'=>1];
        self::assertSame($advice, ProductionDelivery::validate($advice+['command'=>'ignored']));
        foreach ([['version'=>'../tmp'],['url'=>'http://example.org'],['sha256'=>'bad'],['migrations'=>-1]] as $invalid) {
            try {
                ProductionDelivery::validate($invalid+$advice);
                self::fail('invalid advice accepted');
            } catch (RuntimeException $e) {
                self::assertSame('OPS_INVALID_ADVICE',$e->getMessage());
            }
        }
    }

    public function testForwardRepairSkipsExistingColumnAndRepairsMissingColumnOnce(): void
    {
        require_once dirname(__DIR__,3).'/app/modules/peanut/ops/database/migrations/20261220000003_repair_standalone_upgrade_actor.php';
        $adapter = $this->createMock(\Phinx\Db\Adapter\AdapterInterface::class);
        $adapter->method('getOption')->with('table_prefix')->willReturn('custom_');
        $adapter->expects(self::exactly(2))->method('fetchRow')
            ->with(self::stringContains("TABLE_NAME = 'custom_ops_task'"))
            ->willReturn(false, ['COLUMN_NAME'=>'submitted_by_member_id']);
        $adapter->expects(self::once())->method('execute')
            ->with(self::stringContains('ALTER TABLE `custom_ops_task`'))->willReturn(0);
        $repair = new RepairStandaloneUpgradeActor('test', 20261220000003);
        $repair->setAdapter($adapter);
        $repair->up();
        $repair->up();
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testCenterCommandsRequireLocalConsentAndExecuteOnlyOnce(): void
    {
        require_once dirname(__DIR__,2).'/Support/ProductionDeliveryTransport.php';
        $app = new think\App();
        $db = new PDO('sqlite::memory:');
        $db->sqliteCreateFunction('UTC_TIMESTAMP', static fn(int $precision): string => '2026-12-20 00:00:00.000');
        ThinkPhpTestConnection::fromPdo($db);
        $db->exec("CREATE TABLE pa_ops_task (
            id INTEGER PRIMARY KEY, task_key TEXT UNIQUE, task_type TEXT, handler_key TEXT, revision INTEGER,
            status TEXT, payload_json TEXT, updated_at TEXT, completed_at TEXT, last_error_code TEXT,
            center_command_id TEXT UNIQUE, attempt_count INTEGER, max_attempts INTEGER, available_at TEXT,
            created_at TEXT, idempotency_digest TEXT, request_digest TEXT, concurrency_key TEXT);
            CREATE TABLE pa_platform_audit_event (id INTEGER PRIMARY KEY, event_type TEXT, action TEXT,
            outcome TEXT, reason_code TEXT, operator_id INTEGER, account_id INTEGER, target_type TEXT,
            target_id TEXT, request_id TEXT, operation_id TEXT, ip_address TEXT, user_agent_hash TEXT,
            before_json TEXT, after_json TEXT, metadata_json TEXT, created_at TEXT)");
        $site = sys_get_temp_dir().'/ops-'.bin2hex(random_bytes(8));
        $root = $site.'/releases/v2';
        mkdir($root.'/server/private',0700,true);
        symlink($root,$site.'/current');
        file_put_contents($root.'/production.json','{"version":"v2"}');
        file_put_contents($root.'/deploy.sh', 'echo \'{"version":"3.0.0"}\' > current/production.json');
        $config = $root.'/server/private/delivery.json';
        $base = ['url'=>'https://fixture.invalid','token'=>str_repeat('x',32)];
        try {
            $delivery = new ProductionDelivery($root);
            $tasks = new \PeanutAdmin\Modules\Ops\Infrastructure\ThinkPhpOpsTaskDispatcher(
                new \app\common\services\audit\AuditContractHost(null));
            $command = ['id'=>'12345678-1234-4123-8123-123456789abc','version'=>'3.0.0'];
            foreach ([[],['allow_center_upgrade_command'=>false],['allow_center_upgrade_command'=>'true']] as $flag) {
                file_put_contents($config,json_encode($base+$flag));
                $delivery->report([new \app\common\contract\module\ModuleQualification('peanut.ops', '1.0.42', 1, 'fixture', [])]);
                self::assertFalse(DeliveryTransport::$receipt['accepts_center_commands']);
                $delivery->receive($command,$tasks);
                self::assertSame('OPS_CENTER_DISABLED',DeliveryTransport::$receipt['error_code']);
                self::assertSame(0,$db->query('SELECT COUNT(*) FROM pa_ops_task')->fetchColumn());
            }
            DeliveryTransport::$download = true;
            DeliveryTransport::$digest = hash('sha256','');
            $enabled = json_encode($base+['allow_center_upgrade_command'=>true]);
            file_put_contents($config,$enabled);
            $delivery->report([new \app\common\contract\module\ModuleQualification('peanut.ops', '1.0.42', 1, 'fixture', [])]);
            self::assertSame(['peanut.ops'=>'1.0.42'], DeliveryTransport::$receipt['modules']);
            self::assertTrue(DeliveryTransport::$receipt['accepts_center_commands']);
            $stub = new stdClass();
            $worker = new ThinkPhpUpgradeTaskExecutionService($stub,$stub,$stub,$root,$stub,$stub,$stub);
            $db->exec("INSERT INTO pa_ops_task (task_key,concurrency_key,status)
                VALUES ('local','ops.upgrade.execute.production','queued')");
            $delivery->receive($command,$tasks);
            self::assertSame(1,$db->query('SELECT COUNT(*) FROM pa_ops_task')->fetchColumn());
            $db->exec("UPDATE pa_ops_task SET status='dead' WHERE task_key='local'");
            foreach ([false,true] as $allow) {
                $command['id'] = $allow ? '12345678-1234-4123-8123-123456789abd' : $command['id'];
                $delivery->receive($command,$tasks);
                $delivery->receive($command,$tasks);
                $job = $worker->claim();
                self::assertSame('job_'.str_replace('-','',$command['id']),$job['task_key']);
                if (!$allow) file_put_contents($config,json_encode($base));
                $result = $worker->advance($job['task_key'],$job['execution_revision']);
                self::assertSame($allow ? 'succeeded' : 'dead',$result['status']);
                self::assertSame($allow ? null : 'OPS_CENTER_DISABLED',DeliveryTransport::$receipt['error_code']);
                $receipt = DeliveryTransport::$receipt;
                DeliveryTransport::$receipt = [];
                $delivery->receive($command,$tasks);
                self::assertSame($receipt,DeliveryTransport::$receipt);
                self::assertNull($worker->claim());
                file_put_contents($config,$enabled);
            }
            self::assertSame(2,$db->query('SELECT COUNT(*) FROM pa_platform_audit_event')->fetchColumn());
        } finally {
            unlink($site.'/current');
            unlink($root.'/production.json');
            unlink($root.'/deploy.sh');
            if (is_file($config)) unlink($config);
            foreach ([$root.'/server/private',$root.'/server',$root,$site.'/releases',$site] as $dir) rmdir($dir);
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testRejectedPackageUsesNativeTerminalState(): void
    {
        require_once dirname(__DIR__,2).'/Support/ProductionDeliveryTransport.php';
        $app = new think\App();
        $db = new PDO('sqlite::memory:');
        $db->sqliteCreateFunction('UTC_TIMESTAMP', static fn(int $precision): string => '2026-12-20 00:00:00.000');
        ThinkPhpTestConnection::fromPdo($db);
        $db->exec("CREATE TABLE pa_ops_task (
            task_key TEXT, task_type TEXT, revision INTEGER, status TEXT CHECK(status IN ('running','dead','succeeded')),
            payload_json TEXT, updated_at TEXT, completed_at TEXT, last_error_code TEXT)");
        $site = sys_get_temp_dir().'/ops-'.bin2hex(random_bytes(8));
        $root = $site.'/releases/v2';
        mkdir($root.'/server/private',0700,true);
        symlink($root,$site.'/current');
        file_put_contents($root.'/production.json','{"version":"v2"}');
        file_put_contents($root.'/server/private/delivery.json',json_encode([
            'url'=>'https://fixture.invalid','token'=>str_repeat('x',32)]));
        $stub = new stdClass();
        $worker = new ThinkPhpUpgradeTaskExecutionService($stub,$stub,$stub,$root,$stub,$stub,$stub);
        try {
            foreach (['OPS_DOWNLOAD_FAILED','OPS_CHECKSUM_FAILED'] as $index => $code) {
                DeliveryTransport::$download = (bool)$index;
                DeliveryTransport::$receipt = [];
                $key = 'job_'.str_repeat((string)$index,32);
                $payload = ['source_release_key'=>'v2','target_release_key'=>'3.0.0',
                    'sha256'=>str_repeat('a',64),'migrations'=>1];
                $db->prepare("INSERT INTO pa_ops_task (task_key,task_type,revision,status,payload_json)
                    VALUES (?,'ops.upgrade.execute',2,'running',?)")->execute([$key,json_encode($payload)]);
                self::assertSame('dead',$worker->advance($key,2)['status']);
                self::assertSame($code,$db->query("SELECT last_error_code FROM pa_ops_task
                    WHERE task_key='$key' AND status='dead' AND completed_at IS NOT NULL")->fetchColumn());
                self::assertSame('failed',DeliveryTransport::$receipt['result']);
                self::assertSame($code,DeliveryTransport::$receipt['error_code']);
                self::assertSame('v2',DeliveryTransport::$receipt['version']);
                self::assertSame([],glob($site.'/release-*'));
            }
        } finally {
            unlink($site.'/current');
            unlink($root.'/production.json');
            unlink($root.'/server/private/delivery.json');
            foreach ([$root.'/server/private',$root.'/server',$root,$site.'/releases',$site] as $dir) rmdir($dir);
        }
    }
}
