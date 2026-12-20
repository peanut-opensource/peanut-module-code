<?php
declare(strict_types=1);

namespace PeanutAdmin\Modules\Ops\Service;

use PeanutAdmin\Modules\Ops\Domain\Application\OpsConsoleException;
use PeanutAdmin\Modules\Ops\Infrastructure\ThinkPhpOpsTaskDispatcher;
use RuntimeException;
use think\facade\Db;

final readonly class ProductionDelivery
{
    public function __construct(private string $root) {}

    public function identity(): array
    {
        $file = $this->root . '/production.json';
        if (!is_file($file)) throw new RuntimeException('OPS_PRODUCTION_NOT_CONFIGURED');
        return json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
    }

    /** @param list<\app\common\contract\module\ModuleQualification> $installed */
    public function report(array $installed): array
    {
        $identity = $this->identity();
        $identity['modules'] = array_column($installed, 'version', 'moduleKey');
        $identity['status'] = 'online';
        $identity['accepts_center_commands'] = $this->acceptsCommands();
        return $this->request('report', $identity);
    }

    public function acceptsCommands(): bool
    {
        return ($this->config()['allow_center_upgrade_command'] ?? false) === true;
    }

    public function receive(array $command, ThinkPhpOpsTaskDispatcher $tasks): void
    {
        $id = $command['id'] ?? '';
        if (PHP_SAPI !== 'cli' || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$id)) {
            throw new RuntimeException('OPS_INVALID_COMMAND');
        }
        $existing = Db::name('ops_task')->where('center_command_id',$id)->find();
        if ($existing) {
            // A lost receipt must never cause a second deployment.
            if (in_array($existing['status'],['succeeded','dead'],true)) {
                $this->receipt(json_decode($existing['payload_json'],true,16,JSON_THROW_ON_ERROR)['receipt']);
            }
            return;
        }
        $source = $this->identity()['version'];
        $allowed = $this->acceptsCommands();
        $advice = $allowed ? $this->advice() : null;
        if (!$advice || $advice['version'] !== ($command['version'] ?? null)) {
            $this->receipt(['task_key'=>'job_'.str_replace('-','',$id),'version'=>$source,'result'=>'failed',
                'duration_ms'=>0,'error_code'=>$allowed ? 'OPS_UPGRADE_CHANGED' : 'OPS_CENTER_DISABLED']);
            return;
        }
        try {
            $tasks->dispatchUpgrade(null, ['center_command_id'=>$id,'source_release_key'=>$source,
                'target_release_key'=>$advice['version'],'sha256'=>$advice['sha256'],
                'step'=>'queued'], 'center-upgrade-'.$id);
        } catch (OpsConsoleException $e) {
            // Let the worker drain the local queue. The center retries on the next report.
            if ($e->problemCode !== 'OPS_OPERATION_IN_PROGRESS') throw $e;
        }
    }

    public function advice(): ?array
    {
        $data = $this->request('upgrade-advice');
        if (($data['available'] ?? null) === false) return null;
        return self::validate($data);
    }

    public static function validate(array $data): array
    {
        $data += ['migrations'=>0];
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.+-]{0,79}$/D', $data['version'] ?? '')
            || !preg_match('/^[a-f0-9]{64}$/D', $data['sha256'] ?? '')
            || !is_int($data['migrations'] ?? null) || $data['migrations'] < 0
            || !filter_var($data['url'] ?? '', FILTER_VALIDATE_URL)
            || parse_url($data['url'], PHP_URL_SCHEME) !== 'https'
            || parse_url($data['url'], PHP_URL_USER) !== null) {
            throw new RuntimeException('OPS_INVALID_ADVICE');
        }
        return array_intersect_key($data, array_flip(['version','sha256','migrations','url','notes']));
    }

    public static function diagnostic(string $text): string
    {
        $text = preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $text) ?? '';
        // Discard the remainder once a credential, assignment or signed URL starts.
        $text = preg_replace('~(?:\b[a-z][\w+.-]*://|[\w.-]+\s*["\x27]?\s*=|password|passwd|secret|token|authorization|bearer|cookie|api[_-]?key|private[_-]?key|db_pass|mysql_pwd|access[_-]?key|credential|(?:DB|MYSQL|REDIS|AWS|APP)_[A-Z_]+["\x27]?\s*:|--?p\S+|\b[A-Za-z0-9_/-]{32,}).*~iu', '[redacted]', $text) ?? '';
        return mb_substr(trim($text), 0, 500);
    }

    public function receipt(array $payload): void
    {
        $this->request('upgrade-receipt', $payload);
    }

    private function config(): array
    {
        $file = $this->root . '/server/private/delivery.json';
        if (!is_file($file)) throw new RuntimeException('OPS_DELIVERY_NOT_CONFIGURED');
        return json_decode(file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
    }

    private function request(string $operation, ?array $payload = null): array
    {
        $config = $this->config();
        $url = rtrim($config['url'], '/') . '/production/instances/' . $operation;
        if (!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME) !== 'https'
            || !preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $config['token'])) {
            throw new RuntimeException('OPS_DELIVERY_CONFIGURATION_INVALID');
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>12, CURLOPT_CONNECTTIMEOUT=>4,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$config['token'], 'Content-Type: application/json']]);
        if ($payload !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        $body = curl_exec($curl);
        if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || !is_string($body)) {
            throw new RuntimeException('OPS_DELIVERY_UNAVAILABLE');
        }
        $response = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        return $response['data'] ?? throw new RuntimeException('OPS_DELIVERY_INVALID_RESPONSE');
    }
}
