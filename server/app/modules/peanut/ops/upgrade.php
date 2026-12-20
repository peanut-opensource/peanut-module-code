<?php
declare(strict_types=1);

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
    $delivery->report();
    $worker = $app->make(UpgradeTaskExecution::class);
    $task = $worker->claim();
    if ($task) {
        $result = $worker->advance($task['task_key'],$task['execution_revision']);
        echo $result['status'],PHP_EOL;
        exit($result['status']==='succeeded'?0:1);
    }
    echo "idle\n";
} catch (Throwable $e) {
    fwrite(STDERR,"OPS_UPGRADE_WORKER_FAILED\n");
    exit(1);
}
