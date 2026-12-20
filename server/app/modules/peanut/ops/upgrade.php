<?php
declare(strict_types=1);

use PeanutAdmin\Modules\Ops\Infrastructure\ThinkPhpOpsTaskDispatcher;
use PeanutAdmin\Modules\Ops\Contract\UpgradeTaskExecution;
use PeanutAdmin\Modules\Ops\Service\ProductionDelivery;

if (PHP_SAPI !== 'cli') exit(1);
$server = dirname(__DIR__,4);
chdir($server);
require $server.'/vendor/autoload.php';
try {
    $app = new think\App();
    $app->initialize();
    $delivery = new ProductionDelivery(dirname($server));
    $report = $delivery->report($app->make(\app\common\contract\module\ModuleQualificationQuery::class)->installedModules());
    if (isset($report['command'])) {
        $delivery->receive($report['command'], $app->make(ThinkPhpOpsTaskDispatcher::class));
    }
    $worker = $app->make(UpgradeTaskExecution::class);
    $task = $worker->claim();
    if ($task) {
        $result = $worker->advance($task['task_key'],$task['execution_revision']);
        echo $result['status'],PHP_EOL;
        exit($result['status']==='succeeded'?0:1);
    }
    echo "idle\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e::class . ': ' . ProductionDelivery::diagnostic($e->getMessage()) . PHP_EOL);
    exit(1);
}
