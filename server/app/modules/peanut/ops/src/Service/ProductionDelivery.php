<?php
declare(strict_types=1);

namespace PeanutAdmin\Modules\Ops\Service;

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

    public function report(): array
    {
        $identity = $this->identity();
        $identity['modules'] = Db::name('module_installation')->where('status','active')
            ->column('installed_version', 'module_key');
        $identity['status'] = 'online';
        return $this->request('report', $identity);
    }

    public function advice(): ?array
    {
        $data = $this->request('upgrade-advice');
        if (($data['available'] ?? null) === false) return null;
        return self::validate($data);
    }

    public static function validate(array $data): array
    {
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

    public function receipt(array $payload): void
    {
        $this->request('upgrade-receipt', $payload);
    }

    private function request(string $operation, ?array $payload = null): array
    {
        $file = $this->root . '/server/private/delivery.json';
        if (!is_file($file)) throw new RuntimeException('OPS_DELIVERY_NOT_CONFIGURED');
        $config = json_decode(file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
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
