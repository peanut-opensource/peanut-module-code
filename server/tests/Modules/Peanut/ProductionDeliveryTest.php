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
