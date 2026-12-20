<?php
declare(strict_types=1);

namespace PeanutAdmin\Modules\Ops\Infrastructure;

use PeanutAdmin\Modules\Ops\Contract\UpgradeTaskExecution;
use PeanutAdmin\Modules\Ops\Service\PlatformUpgradeExecutionService as Upgrade;
use PeanutAdmin\Modules\Ops\Service\ProductionDelivery;
use RuntimeException;
use think\facade\Db;

final readonly class ThinkPhpUpgradeTaskExecutionService implements UpgradeTaskExecution
{
    public function __construct(
        object $audit, object $tasks, object $maintenance, private string $projectRoot,
        object $backupProviders, object $runtimeStatus, object $operators,
    ) {}

    public function claim(): ?array
    {
        if (PHP_SAPI !== 'cli') throw new RuntimeException('OPS_CLI_REQUIRED');
        return Db::transaction(function () {
            $task = Db::name('ops_task')->where('task_type',Upgrade::TASK_TYPE)
                ->where('handler_key',Upgrade::HANDLER_KEY)->where('status','queued')
                ->where('available_at','<=',Db::raw('UTC_TIMESTAMP(3)'))->order('id')->lock(true)->find();
            if (!$task) return null;
            $revision = (int)$task['revision'] + 1;
            $updated = Db::name('ops_task')->where('id',$task['id'])->where('revision',$task['revision'])
                ->where('status','queued')->update(['status'=>'running','revision'=>$revision,
                    'attempt_count'=>Db::raw('attempt_count+1'),'updated_at'=>Db::raw('UTC_TIMESTAMP(3)')]);
            if ($updated !== 1) throw new RuntimeException('OPS_UPGRADE_CLAIM_CONFLICT');
            return ['task_key'=>$task['task_key'],'execution_revision'=>$revision];
        });
    }

    private function running(string $key, int $revision)
    {
        if (PHP_SAPI !== 'cli') throw new RuntimeException('OPS_CLI_REQUIRED');
        return Db::name('ops_task')->where('task_key',$key)->where('task_type',Upgrade::TASK_TYPE)
            ->where('status','running')->where('revision',$revision);
    }

    public function advance(string $taskKey, int $revision): array
    {
        $payload = $this->running($taskKey,$revision)->value('payload_json');
        if (!$payload) throw new RuntimeException('OPS_UPGRADE_CONFLICT');
        $task = json_decode($payload,true,16,JSON_THROW_ON_ERROR);
        $step = function (string $name) use (&$task, $taskKey, $revision): void {
            $task['step'] = $name;
            if (!$this->running($taskKey,$revision)->update(['payload_json'=>json_encode($task,JSON_THROW_ON_ERROR),
                'updated_at'=>Db::raw('UTC_TIMESTAMP(3)')])) throw new RuntimeException('OPS_UPGRADE_CONFLICT');
        };
        $delivery = new ProductionDelivery($this->projectRoot);
        $start = hrtime(true);
        $site = dirname($this->projectRoot,2);
        $archive = null;
        $ok = false;
        $deployment = [];
        $detail = null;
        $task['step'] = 'preflight';
        try {
            if (isset($task['center_command_id']) && !$delivery->acceptsCommands()) {
                throw new RuntimeException('OPS_CENTER_DISABLED');
            }
            $step('preflight');
            $advice = $delivery->advice();
            if (!$advice || $delivery->identity()['version'] !== $task['source_release_key']
                || $advice['version'] !== $task['target_release_key'] || $advice['sha256'] !== $task['sha256']) throw new RuntimeException('OPS_UPGRADE_CHANGED');
            $step('download');
            $archive = tempnam($site, 'release-');
            $file = fopen($archive, 'wb');
            try {
                $curl = curl_init($advice['url']);
                curl_setopt_array($curl,[CURLOPT_FILE=>$file, CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>600,
                    CURLOPT_FAILONERROR=>true, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS]);
                $downloaded = curl_exec($curl);
                $http = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                if (!$downloaded || $http !== 200) {
                    $detail = "HTTP $http " . curl_error($curl);
                    throw new RuntimeException('OPS_DOWNLOAD_FAILED');
                }
            } finally {
                fclose($file);
            }
            $step('verify');
            if (!hash_equals($advice['sha256'],hash_file('sha256',$archive))) throw new RuntimeException('OPS_CHECKSUM_FAILED');
            $step('deploy');
            [$exit, $out, $err] = self::deploy(['/bin/sh',$this->projectRoot.'/deploy.sh',
                $archive,$advice['version'],'--sha256',$advice['sha256']], $site);
            $lines = explode("\n", trim($out));
            $deployment = json_decode(end($lines), true, 8);
            if (!is_array($deployment)) $deployment = [];
            if ($exit !== 0) {
                $detail = $deployment['error_detail'] ?? (trim($err) ?: (trim($out) ?: "deploy exit $exit"));
                throw new RuntimeException('OPS_DEPLOY_FAILED');
            }
            $ok = true;
        } catch (\Throwable $e) {
            $detail ??= $e->getMessage();
            $failure = in_array($e->getMessage(),['OPS_CENTER_DISABLED','OPS_UPGRADE_CHANGED','OPS_DOWNLOAD_FAILED','OPS_CHECKSUM_FAILED','OPS_DEPLOY_FAILED'],true)
                ? $e->getMessage() : 'OPS_UPGRADE_FAILED';
        } finally {
            if ($archive && is_file($archive)) unlink($archive);
        }
        clearstatcache(true);
        $version = (new ProductionDelivery($site.'/current'))->identity()['version'];
        if ($ok && $version !== $task['target_release_key']) {
            $ok = false;
            $failure = 'OPS_UPGRADE_VERSION_MISMATCH';
        }
        $receipt = ['task_key'=>$taskKey,'version'=>$version,'result'=>$ok?'succeeded':'failed',
            'duration_ms'=>(int)((hrtime(true)-$start)/1000000),'error_code'=>$failure ?? null,
            'failed_step'=>$ok ? null : ($deployment['failed_step'] ?? $task['step']),
            'error_detail'=>$ok ? null : ProductionDelivery::diagnostic($detail ?? $failure),
            'rollback_status'=>$deployment['rollback_status'] ?? null,
            'backup_hint'=>($deployment['backup_created'] ?? false) ? 'single_database_sql' : null];
        $task['receipt'] = $receipt;
        $step('receipt');
        $result = $ok ? $this->succeed($taskKey,$revision) : $this->fail($taskKey,$revision,$failure);
        $delivery->receipt($receipt);
        return $result;
    }

    /** Drain both streams concurrently, retaining only the last 8 KiB each. */
    private static function deploy(array $command, string $site): array
    {
        $process = proc_open($command, [['file','/dev/null','r'],['pipe','w'],['pipe','w']], $pipes, $site);
        if (!is_resource($process)) throw new RuntimeException('OPS_DEPLOY_FAILED');
        $tail = [1=>'', 2=>''];
        try {
            foreach ($pipes as $pipe) stream_set_blocking($pipe, false);
            while ($pipes) {
                $read = $pipes;
                $write = $except = null;
                if (stream_select($read, $write, $except, null) === false) throw new RuntimeException('OPS_DEPLOY_FAILED');
                foreach ($read as $index=>$pipe) {
                    $chunk = fread($pipe, 8192);
                    if ($chunk === false) throw new RuntimeException('OPS_DEPLOY_FAILED');
                    $tail[$index] = substr($tail[$index].$chunk, -8192);
                    if (feof($pipe)) {
                        fclose($pipe);
                        unset($pipes[$index]);
                    }
                }
            }
        } finally {
            foreach ($pipes as $pipe) fclose($pipe);
            $exit = proc_close($process);
        }
        return [$exit, $tail[1], $tail[2]];
    }

    public function heartbeat(string $taskKey, int $revision): array
    {
        $this->running($taskKey,$revision)->update(['updated_at'=>Db::raw('UTC_TIMESTAMP(3)')]);
        return ['task_key'=>$taskKey];
    }

    public function succeed(string $taskKey, int $revision): array
    {
        $task = $this->running($taskKey,$revision)->value('payload_json');
        $expected = json_decode((string)$task,true,16,JSON_THROW_ON_ERROR)['target_release_key'];
        if ((new ProductionDelivery(dirname($this->projectRoot,2).'/current'))->identity()['version'] !== $expected) {
            throw new RuntimeException('OPS_UPGRADE_VERSION_MISMATCH');
        }
        return $this->finish($taskKey,$revision,'succeeded',null);
    }

    public function fail(string $taskKey, int $revision, string $errorCode): array
    {
        if (!preg_match('/^OPS_[A-Z_]{1,60}$/D',$errorCode)) throw new RuntimeException('OPS_INVALID_ERROR');
        return $this->finish($taskKey,$revision,'dead',$errorCode);
    }

    private function finish(string $key, int $revision, string $status, ?string $error): array
    {
        if ($this->running($key,$revision)->update(['status'=>$status,'last_error_code'=>$error,
            'updated_at'=>Db::raw('UTC_TIMESTAMP(3)'),'completed_at'=>Db::raw('UTC_TIMESTAMP(3)'),
            'revision'=>$revision+1])!==1) throw new RuntimeException('OPS_UPGRADE_CONFLICT');
        return ['task_key'=>$key,'status'=>$status];
    }
}
