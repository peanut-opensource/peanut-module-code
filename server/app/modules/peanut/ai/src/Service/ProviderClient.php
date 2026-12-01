<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Service;

use app\common\contract\http\OutboundHttpTransport;
use app\common\exception\BusinessException;
use app\common\value\http\OutboundHttpRequest;
use PeanutAdmin\Kernel\Context\AuthorizedOperationContext;
use PeanutAdmin\Kernel\Tenancy\TenantScope;
use PeanutAdmin\Modules\Ai\Contract\SubscriptionAdapter;
use Throwable;

final readonly class ProviderClient
{
    private const VIDEO_PATH = '/api/v1';
    private const REJECTION_MESSAGES = [
        'content_policy_violation' => '服务商因内容政策拒绝了生成请求',
        'moderation_blocked' => '生成请求被服务商的内容审核拦截',
        'invalid_prompt' => '服务商认定提示词无效',
    ];

    public function __construct(
        private Catalog $catalog,
        private OutboundHttpTransport $http,
        private ?SubscriptionAdapter $subscription,
    ) {}

    public function accounts(TenantScope $scope): array
    {
        return $this->subscription?->accounts($scope) ?? [];
    }

    public function discover(TenantScope $scope, mixed $provider, mixed $credential): array
    {
        $provider = $this->catalog->identifier($provider);
        $credential = $this->catalog->identifier($credential);
        $connection = $this->connection($scope, $provider, $credential);
        try {
            if (isset($connection['account'])) {
                $models = $this->subscription->discover($scope, $connection['account']);
            } else {
                [$status, $body] = $this->exchange('GET', $connection['base'] . '/models', $connection['headers']);
                if ($status !== 200 || !is_array($body['data'] ?? null)) {
                    throw new \UnexpectedValueException('AI_DISCOVERY_RESPONSE_INVALID');
                }
                $models = $body['data'];
            }
        } catch (Throwable) {
            throw BusinessException::conflict('AI_DISCOVERY_FAILED', '未能读取服务商模型列表，可以手动登记模型接入');
        }

        $items = [];
        foreach ($models as $model) {
            $id = $model['id'] ?? null;
            if (is_string($id) && trim($id) !== '' && mb_strlen($id) <= 200) {
                $owner = $model['owner'] ?? $model['owned_by'] ?? '';
                $items[$id] = ['id' => $id, 'owner' => is_string($owner) ? mb_substr($owner, 0, 120) : ''];
            }
        }
        return ['items' => array_values($items)];
    }

    public function choose(TenantScope $scope, string $capability, string $prompt, array $target, array $parameters, ?string $textMode = null): array
    {
        $default = $target['model'] === null ? $this->catalog->query($scope, 'default')
            ->where('entry_key', $capability)->where('enabled', 1)->find() : null;
        $default = $default === null ? null : $this->catalog->details($default);
        $providers = $this->catalog->query($scope, 'provider')->where('enabled', 1);
        if ($target['provider'] !== null) {
            $providers->where('entry_key', $target['provider']);
        } elseif ($target['credential'] !== null) {
            $owners = $this->catalog->query($scope, 'credential')->where('entry_key', $target['credential'])
                ->where('enabled', 1)->limit(2)->column('provider');
            if (count($owners) > 1) {
                throw BusinessException::invalid('AI_CREDENTIAL_AMBIGUOUS', '多个服务商使用此凭据标识，请同时指定服务商');
            }
            $providers->where('entry_key', $owners[0] ?? '');
        }
        if ($default !== null) {
            $providers->orderRaw('CASE WHEN entry_key = ? THEN 0 ELSE 1 END', [$default['provider']]);
        }
        $authors = $this->catalog->query($scope, 'author')->where('enabled', 1)->column('entry_key');
        $definitions = [];
        foreach ($this->catalog->query($scope, 'definition')->where('enabled', 1)->select() as $definition) {
            if (in_array($this->catalog->details($definition)['author'], $authors, true)) {
                $definitions[$definition['entry_key']] = true;
            }
        }

        $eligibleAccounts = null;
        $subscriptionExcluded = false;
        $outsideCredentialScope = false;
        $matchingCredentialScope = false;
        $length = mb_strlen($prompt);
        $videoProtocol = isset($parameters['image_url']) ? 'dashscope_image_video' : 'dashscope_video';
        foreach ($providers->order('priority', 'desc')->order('entry_key')->select() as $candidate) {
            $provider = $candidate['entry_key'];
            $endpoint = $this->catalog->query($scope, 'provider')->where('entry_key', $provider)
                ->where('enabled', 1)->lock(true)->find();
            if ($endpoint === null) {
                continue;
            }
            $address = $this->catalog->details($endpoint);
            $models = $this->catalog->query($scope, 'model')->where('provider', $provider)->where('enabled', 1);
            if ($default !== null && $provider === $default['provider']) {
                $models->orderRaw('CASE WHEN entry_key = ? THEN 0 ELSE 1 END', [$default['offering']]);
            }
            $tokens = $this->catalog->query($scope, 'credential')->where('provider', $provider)->where('enabled', 1);
            if ($target['credential'] !== null) {
                $tokens->where('entry_key', $target['credential']);
            }
            $available = $tokens->order('selection_order')->order('entry_key')->select();
            foreach ($models->order('priority', 'desc')->order('entry_key')->select() as $choice) {
                $details = $this->catalog->details($choice);
                $protocol = $details['protocols'][$capability] ?? null;
                if ($protocol === null || ($textMode === 'stream' && !TextStream::supports($protocol)) || !isset($definitions[$details['definition']])
                    || $details['input_limit_chars'] < $length
                    || ($capability === 'video' && $protocol !== $videoProtocol)
                    || ($target['model'] !== null && !in_array($target['model'], [$choice['entry_key'], $details['definition']], true))
                    || ($parameters['max_output_tokens'] ?? 0) > $details['max_output_tokens']) {
                    continue;
                }
                foreach ($available as $token) {
                    $credential = $this->catalog->details($token);
                    if ($credential['models'] !== ['*'] && !in_array($choice['entry_key'], $credential['models'], true)) {
                        $outsideCredentialScope = true;
                        continue;
                    }
                    $matchingCredentialScope = true;
                    if (isset($credential['subscription_account'])) {
                        if ($textMode !== null) {
                            $subscriptionExcluded = true;
                            continue;
                        }
                        $eligibleAccounts ??= array_column($this->accounts($scope), 'key');
                        if (!in_array($credential['subscription_account'], $eligibleAccounts, true)) {
                            continue;
                        }
                    } elseif ($token['secret_payload'] === null || !$this->catalog->isApprovedOrigin($address['origin'])
                        || ($credential['secret_origin'] ?? $address['origin']) !== $address['origin']
                        || ($capability === 'video' && $address['api_prefix'] !== self::VIDEO_PATH)) {
                        continue;
                    }
                    if ($target['credential'] === null) {
                        $order = $this->catalog->query($scope, 'credential')->where('provider', $provider)->max('selection_order');
                        $this->catalog->query($scope)->where('id', $token['id'])->update(['selection_order' => (int) $order + 1]);
                    }

                    return [$provider, $choice['entry_key'], $token['entry_key'], [
                        'capability' => $capability,
                        'protocol' => $protocol,
                        'model' => $details['remote_model'],
                        'prompt' => $prompt,
                        'max_output_tokens' => $parameters['max_output_tokens'] ?? $details['max_output_tokens'],
                        'parameters' => $parameters,
                    ]];
                }
            }
        }
        if ($subscriptionExcluded) {
            throw BusinessException::conflict('AI_SUBSCRIPTION_ASYNC_ONLY', '当前订阅接入仅支持后台任务');
        }
        if ($outsideCredentialScope && !$matchingCredentialScope) {
            throw BusinessException::conflict(
                'AI_CREDENTIAL_SCOPE_MISSING',
                '当前凭据未授权此模型。请选择已授权的模型，或请租户管理员在 AI 配置中将此模型加入凭据的模型范围。',
            );
        }
        throw BusinessException::conflict('AI_TARGET_UNAVAILABLE', '没有符合条件的服务商、模型及可用凭据');
    }

    public function connection(TenantScope $scope, string $provider, string $credential, ?string $protocol = null, ?string $modelKey = null): array
    {
        $endpoint = $this->catalog->query($scope, 'provider')->where('entry_key', $provider)->where('enabled', 1)->find();
        $token = $this->catalog->query($scope, 'credential')->where('provider', $provider)
            ->where('entry_key', $credential)->where('enabled', 1)->find();
        if ($endpoint === null || $token === null) {
            throw BusinessException::conflict('AI_TARGET_UNAVAILABLE', '服务商或凭据当前不可用');
        }
        $address = $this->catalog->details($endpoint);
        $credentialDetails = $this->catalog->details($token);
        if ($modelKey !== null) {
            $choice = $this->catalog->query($scope, 'model')->where('provider', $provider)->where('entry_key', $modelKey)
                ->where('enabled', 1)->find();
            if ($choice === null) {
                throw BusinessException::conflict('AI_TARGET_UNAVAILABLE', '模型或凭据当前不可用');
            }
            if ($credentialDetails['models'] !== ['*'] && !in_array($modelKey, $credentialDetails['models'], true)) {
                throw BusinessException::conflict(
                    'AI_CREDENTIAL_SCOPE_MISSING',
                    '原凭据未授权此模型。请租户管理员在 AI 配置中检查该凭据的模型范围。',
                );
            }
            $modelDetails = $this->catalog->details($choice);
            $definition = $this->catalog->query($scope, 'definition')->where('entry_key', $modelDetails['definition'])
                ->where('enabled', 1)->find();
            if ($definition === null || !$this->catalog->query($scope, 'author')
                ->where('entry_key', $this->catalog->details($definition)['author'])->where('enabled', 1)->find()) {
                throw BusinessException::conflict('AI_TARGET_UNAVAILABLE', '模型目录当前不可用');
            }
        }
        $account = $credentialDetails['subscription_account'] ?? null;
        if ($account !== null) {
            if ($this->subscription === null) {
                throw BusinessException::conflict('AI_SUBSCRIPTION_UNAVAILABLE', '订阅连接当前不可用');
            }
            return ['account' => $account];
        }

        if (!$this->catalog->isApprovedOrigin($address['origin'])) {
            throw BusinessException::forbidden('AI_ORIGIN_DENIED', '该 HTTPS 地址未由实例维护者登记');
        }
        if (($credentialDetails['secret_origin'] ?? $address['origin']) !== $address['origin']) {
            throw BusinessException::conflict('AI_CREDENTIAL_ORIGIN_CHANGED', '令牌须重新绑定当前服务地址');
        }
        $secret = $this->catalog->reveal($scope, $token);
        $headers = $protocol === 'anthropic_messages' || ($protocol === null && $address['origin'] === 'https://api.anthropic.com')
            ? ['x-api-key' => $secret, 'anthropic-version' => '2023-06-01']
            : ['Authorization' => 'Bearer ' . $secret];
        return ['base' => $address['origin'] . $address['api_prefix'], 'headers' => $headers];
    }

    public function submit(
        TenantScope $scope,
        array $connection,
        array $request,
        string $idempotencyKey,
        AuthorizedOperationContext $authorization,
    ): array {
        if (isset($connection['account'])) {
            return $this->subscription->submit($scope, $connection['account'], $request, $idempotencyKey, $authorization);
        }

        [$path, $body] = GenerationParameters::outbound($request);
        $headers = $connection['headers'] + ['X-Client-Request-Id' => $idempotencyKey];
        if ($request['capability'] === 'video') {
            $headers['X-DashScope-Async'] = 'enable';
        }
        [$status, $payload, $rejection] = $this->exchange('POST', $connection['base'] . $path, $headers, $body);
        if ($status < 200 || $status >= 300) {
            if ($status < 400 || $status >= 500 || $status === 408) {
                return ['status' => 'unknown', 'http_status' => $status];
            }
            $message = self::REJECTION_MESSAGES[$rejection] ?? '服务商拒绝了生成请求';
            return [
                'status' => 'failed',
                'http_status' => $status,
                'safe_error' => $message . '（HTTP ' . $status . '）',
            ] + ($rejection === null ? [] : ['reason_code' => $rejection]);
        }

        return $request['capability'] === 'video'
            ? $this->video($payload, true)
            : ['status' => 'succeeded', 'result' => $this->result($request['protocol'], $payload), 'usage' => $payload['usage'] ?? []];
    }

    public function generateText(array $connection, array $request, string $upstreamKey): array
    {
        [$path, $body] = GenerationParameters::outbound($request);
        [$status, $payload] = TextHttp::post($connection['base'] . $path, $connection['headers'], $body, $upstreamKey);
        if ($status < 200 || $status >= 300) {
            return ($status >= 400 && $status < 500 && $status !== 408)
                ? ['status' => 'failed', 'safe_error' => '服务商拒绝了生成请求（HTTP ' . $status . '）']
                : ['status' => 'unknown'];
        }
        $payload = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || isset($payload['error'])
            || ($request['protocol'] === 'openai_responses' && ($payload['status'] ?? null) !== 'completed')) {
            return ['status' => 'failed', 'safe_error' => 'AI 服务未完成文字生成'];
        }
        return ['status' => 'succeeded', 'result' => $this->result($request['protocol'], $payload), 'usage' => $payload['usage'] ?? []];
    }

    public function query(TenantScope $scope, array $task): array
    {
        $connection = $this->connection($scope, $task['provider_key'], $task['credential_key']);
        if (isset($connection['account'])) {
            return $this->subscription->query($scope, $connection['account'], $task['remote_id']);
        }

        [$status, $payload] = $this->exchange('GET', $connection['base'] . '/tasks/' . rawurlencode($task['remote_id']), $connection['headers']);
        if ($status < 200 || $status >= 300) {
            throw new \UnexpectedValueException('AI_POLL_UNAVAILABLE');
        }
        return $this->video($payload, false);
    }

    private function exchange(string $method, string $url, array $headers, ?array $body = null): array
    {
        $file = tempnam(sys_get_temp_dir(), 'peanut-ai-');
        if ($file === false) {
            throw new \RuntimeException('AI_RESPONSE_FILE_UNAVAILABLE');
        }
        $sink = null;
        try {
            $sink = ResponseSink::uri($file);
            $response = $this->http->send(new OutboundHttpRequest(
                $method, $url, $headers + ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                connectTimeoutSeconds: 5, timeoutSeconds: $method === 'POST' ? 45 : 10, sink: $sink,
            ));
            if ($response->status >= 200 && $response->status < 300) {
                $payload = json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
                return [$response->status, is_array($payload) ? $payload : [], null];
            }
            $rejection = $method === 'POST' && $response->status >= 400 && $response->status < 500 && $response->status !== 408
                ? $this->rejectionCode($file) : null;
            return [$response->status, [], $rejection];
        } finally {
            if ($sink !== null) {
                ResponseSink::release($sink);
            }
            unlink($file);
        }
    }

    private function rejectionCode(string $file): ?string
    {
        $body = file_get_contents($file, false, null, 0, 8193);
        if ($body === false || strlen($body) > 8192) {
            return null;
        }
        $envelope = json_decode($body, true, 16);
        $code = $envelope['error']['code'] ?? $envelope['code'] ?? null;
        return is_string($code) && isset(self::REJECTION_MESSAGES[$code]) ? $code : null;
    }

    private function video(array $payload, bool $submission): array
    {
        $output = $payload['output'] ?? [];
        return match ($output['task_status'] ?? null) {
            'PENDING', 'RUNNING' => ['status' => 'running', 'remote_id' => $output['task_id'] ?? null],
            'SUCCEEDED' => [
                'status' => 'succeeded',
                'result' => ['video' => $output['video_url'] ?? null, 'mime_type' => 'video/mp4'],
                'usage' => $payload['usage'] ?? [],
            ],
            'FAILED', 'CANCELED' => ['status' => 'failed', 'safe_error' => '视频服务报告生成失败'],
            'UNKNOWN' => ['status' => 'unknown', 'remote_id' => $output['task_id'] ?? null],
            default => $submission && is_string($payload['code'] ?? null)
                ? ['status' => 'failed', 'safe_error' => '视频服务拒绝了生成请求']
                : throw new \UnexpectedValueException('AI_VIDEO_RESPONSE_INVALID'),
        };
    }

    private function result(string $protocol, array $payload): array
    {
        if ($protocol === 'openai_image') {
            return ['image' => $payload['data'][0]['b64_json'] ?? null, 'mime_type' => 'image/png'];
        }
        if ($protocol === 'openai_text') {
            return ['text' => $payload['choices'][0]['message']['content'] ?? null];
        }
        $parts = [];
        $groups = $protocol === 'anthropic_messages' ? [$payload] : ($payload['output'] ?? []);
        $type = $protocol === 'anthropic_messages' ? 'text' : 'output_text';
        foreach ($groups as $group) {
            foreach ($group['content'] ?? [] as $block) {
                if (($block['type'] ?? null) === $type && is_string($block['text'] ?? null)) {
                    $parts[] = $block['text'];
                }
            }
        }
        return ['text' => implode("\n", $parts)];
    }
}
