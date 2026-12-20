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
    public function testAdviceRequiresHttpsDigestAndDefaultsMigrationCount(): void
    {
        $advice = ['version'=>'v2','sha256'=>str_repeat('a',64),'url'=>'https://example.org/server-v2.zip','migrations'=>1];
        self::assertSame($advice, ProductionDelivery::validate($advice+['command'=>'ignored']));
        self::assertSame(0, ProductionDelivery::validate(array_diff_key($advice,['migrations'=>1]))['migrations']);
        foreach ([['version'=>'../tmp'],['url'=>'http://example.org'],['sha256'=>'bad'],['migrations'=>-1]] as $invalid) {
            try {
                ProductionDelivery::validate($invalid+$advice);
                self::fail('invalid advice accepted');
            } catch (RuntimeException $e) {
                self::assertSame('OPS_INVALID_ADVICE',$e->getMessage());
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testOptimizedModulePaths(): void
    {
        $root = sys_get_temp_dir().'/paths-'.bin2hex(random_bytes(8));
        $modules = dirname(__DIR__,3).'/app/modules/peanut';
        $vendor = $root.'/vendor/peanut-business';
        mkdir($vendor,0700,true);
        mkdir($root.'/config');
        mkdir($root.'/runtime/upgrade',0700,true);
        $loader = new \Composer\Autoload\ClassLoader();
        $files = [
            \PeanutAdmin\Modules\Settings\Infrastructure\BrandDefaults::class=>'settings/src/Infrastructure/BrandDefaults.php',
            \PeanutAdmin\Modules\Ops\Contract\InstanceSafetyQueries::class=>'ops/src/Contract/InstanceSafetyQueries.php',
        ];
        try {
            new think\App($root);
            foreach ($files as $class=>$source) {
                $path = $vendor.'/peanut-'.$source;
                mkdir(dirname($path),0700,true);
                copy($modules.'/'.$source,$path);
                $loader->addClassMap([$class=>$path]);
            }
            $loader->register(true);
            file_put_contents($root.'/config/brand.json','{"schema_version":1,"website":{"name":"fixture"}}');
            $marker = ['maintenance_key'=>'maintenance_'.str_repeat('a',32),'reason_key'=>'upgrade'];
            file_put_contents($root.'/runtime/upgrade/maintenance.json',json_encode($marker+[
                'schema_version'=>1,'protocol'=>'peanut.server-update-maintenance.v1','status'=>'active']));
            self::assertSame(['name'=>'fixture'],\PeanutAdmin\Modules\Settings\Infrastructure\BrandDefaults::website());
            self::assertSame($marker,(new \PeanutAdmin\Modules\Ops\Contract\InstanceSafetyQueries())->blockingMaintenanceWindow());
            foreach ($files as $class=>$source) self::assertSame(realpath($vendor.'/peanut-'.$source),(new ReflectionClass($class))->getFileName());
        } finally {
            $loader->unregister();
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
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
        file_put_contents($root.'/deploy.sh', 'echo \'{"version":"3.0.0"}\' > current/production.json'.PHP_EOL);
        file_put_contents($root.'/deploy.sh', <<<'SH'
head -c 131072 /dev/zero >&2
echo '{"backup_created":true,"rollback_status":"not_needed"}'
SH, FILE_APPEND);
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
                if ($allow) self::assertSame('single_database_sql', DeliveryTransport::$receipt['backup_hint']);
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
            foreach (['OPS_DOWNLOAD_FAILED','OPS_CHECKSUM_FAILED','OPS_DEPLOY_FAILED'] as $index => $code) {
                if ($index===2) {
                    DeliveryTransport::$digest = hash('sha256','');
                    file_put_contents($root.'/deploy.sh', <<<'SH'
echo '{"failed_step":"health","backup_created":true,"rollback_status":"rolled_back","error_detail":"brand failure password=hidden"}'
exit 1
SH);
                }
                DeliveryTransport::$download = (bool)$index;
                DeliveryTransport::$receipt = [];
                $key = 'job_'.str_repeat((string)$index,32);
                $payload = ['source_release_key'=>'v2','target_release_key'=>'3.0.0',
                    'sha256'=>DeliveryTransport::$digest ?? str_repeat('a',64),'migrations'=>1];
                $db->prepare("INSERT INTO pa_ops_task (task_key,task_type,revision,status,payload_json)
                    VALUES (?,'ops.upgrade.execute',2,'running',?)")->execute([$key,json_encode($payload)]);
                self::assertSame('dead',$worker->advance($key,2)['status']);
                self::assertSame($code,$db->query("SELECT last_error_code FROM pa_ops_task
                    WHERE task_key='$key' AND status='dead' AND completed_at IS NOT NULL")->fetchColumn());
                self::assertSame('failed',DeliveryTransport::$receipt['result']);
                self::assertSame($code,DeliveryTransport::$receipt['error_code']);
                if ($index===2) {
                    self::assertSame('health',DeliveryTransport::$receipt['failed_step']);
                    self::assertSame('rolled_back',DeliveryTransport::$receipt['rollback_status']);
                    self::assertSame('brand failure [redacted]',DeliveryTransport::$receipt['error_detail']);
                    self::assertSame('single_database_sql',DeliveryTransport::$receipt['backup_hint']);
                } elseif (!$index) {
                    self::assertStringStartsWith('HTTP ',DeliveryTransport::$receipt['error_detail']);
                }
                self::assertSame('v2',DeliveryTransport::$receipt['version']);
                self::assertSame([],glob($site.'/release-*'));
            }
        } finally {
            unlink($site.'/current');
            unlink($root.'/production.json');
            if (is_file($root.'/deploy.sh')) unlink($root.'/deploy.sh');
            unlink($root.'/server/private/delivery.json');
            foreach ([$root.'/server/private',$root.'/server',$root,$site.'/releases',$site] as $dir) rmdir($dir);
        }
    }
}
