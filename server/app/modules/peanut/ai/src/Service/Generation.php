<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Service;

use app\common\exception\BusinessException;
use Closure;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Context\AuthorizationDecision;
use PeanutAdmin\Kernel\Context\AuthorizedOperationContext;
use PeanutAdmin\Kernel\Tenancy\TenantScope;
use PeanutAdmin\Modules\Task\Contract\JobRecord;
use PeanutAdmin\Modules\Task\Contract\TaskJobRuntime;
use PeanutAdmin\Modules\Task\Contract\TaskJobService;
use PeanutAdmin\Modules\Task\Job\Application\TaskJobException;
use think\db\BaseQuery;
use think\db\exception\DuplicateException;
use think\facade\Db;
use Throwable;

final readonly class Generation
{
    private const PROMPT_PREVIEW_LENGTH = 64;
    private const THUMBNAIL_EDGE = 120;

    public function __construct(
        private Catalog $catalog,
        private ProviderClient $provider,
        private TaskDefinition $definition,
        private TaskStore $store,
        private TaskJobRuntime $jobs,
    ) {}

    public function submit(TenantContext $tenant, array $input): array
    {
        $authorization = $this->definition->authorize($tenant);
        $scope = TenantScope::fromTrustedContext($tenant->tenantId, $tenant->requestId);
        [$key, $capability, $prompt, $target, $parameters] = $this->validate($input);
        $hash = hash('sha256', TaskStore::json([$capability, $prompt, $target, $parameters]));
        $existing = $this->memberTask($scope, $tenant)->where('request_key', $key)->find();
        if ($existing !== null) {
            return $this->existing($existing, $hash);
        }

        try {
            $id = Db::transaction(function () use ($tenant, $scope, $key, $hash, $capability, $prompt, $target, $parameters, $authorization): int {
                $due = time() + 3600;
                $id = (int) $this->store->query($scope)->insertGetId([
                    'tenant_id' => $tenant->tenantId,
                    'member_id' => $tenant->memberId,
                    'request_key' => $key,
                    'request_hash' => $hash,
                    'original_prompt' => $prompt,
                    'capability' => $capability,
                    'provider_key' => '',
                    'model_key' => '',
                    'credential_key' => '',
                    'status' => 'queued',
                    'next_check_at' => $due,
                    'expires_at' => $due,
                ]);
                [$provider, $model, $credential, $payload] = $this->provider->choose($scope, $capability, $prompt, $target, $parameters);
                $job = $this->jobs->publisher($this->definition)->publish(
                    $authorization, TaskDefinition::KEY, ['task_id' => $id], 'ai:' . hash('sha256', $key),
                );
                $this->memberTask($scope, $tenant)->where('id', $id)->update([
                    'provider_key' => $provider,
                    'model_key' => $model,
                    'credential_key' => $credential,
                    'request_payload' => TaskStore::json($payload),
                    'job_key' => $job->jobKey,
                ]);
                return $id;
            });
        } catch (DuplicateException $exception) {
            $existing = $this->memberTask($scope, $tenant)->where('request_key', $key)->find();
            if ($existing === null) {
                throw $exception;
            }
            return $this->existing($existing, $hash);
        }

        return ['task_id' => $id];
    }

    public function generateText(TenantContext $tenant, array $input): array
    {
        $run = $this->prepareText($tenant, $input, 'complete');
        return $run();
    }

    /** Prepare all authorization, target and idempotency checks before sending SSE headers. */
    public function prepareStreamText(TenantContext $tenant, array $input): Closure
    {
        return $this->prepareText($tenant, $input, 'stream');
    }

    private function prepareText(TenantContext $tenant, array $input, string $mode): Closure
    {
        $this->definition->authorize($tenant);
        $scope = TenantScope::fromTrustedContext($tenant->tenantId, $tenant->requestId);
        [$key, $capability, $prompt, $target, $parameters] = $this->validate($input, textOnly: true);
        $hash = hash('sha256', TaskStore::json([$capability, $prompt, $target, $parameters, $mode]));
        $lookup = fn () => $this->memberTask($scope, $tenant)->where('request_key', $key)->find();
        $existing = $lookup();
        if ($existing !== null) {
            return $this->existingText($existing, $hash, $mode);
        }

        try {
            [$id, $request, $connection] = Db::transaction(function () use ($scope, $tenant, $key, $hash, $capability, $prompt, $target, $parameters, $mode): array {
                $id = (int) $this->store->query($scope)->insertGetId([
                    'tenant_id' => $tenant->tenantId,
                    'member_id' => $tenant->memberId,
                    'request_key' => $key,
                    'request_hash' => $hash,
                    'original_prompt' => $prompt,
                    'capability' => $capability,
                    'provider_key' => '',
                    'model_key' => '',
                    'credential_key' => '',
                    'status' => 'sending',
                ]);
                [$provider, $model, $credential, $request] = $this->provider->choose($scope, $capability, $prompt, $target, $parameters, $mode);
                $connection = $this->provider->connection($scope, $provider, $credential, $request['protocol'], $model);
                $due = time() + 120;
                $this->memberTask($scope, $tenant)->where('id', $id)->update([
                    'provider_key' => $provider,
                    'model_key' => $model,
                    'credential_key' => $credential,
                    'next_check_at' => $due,
                    'expires_at' => $due,
                ]);
                return [$id, $request, $connection];
            });
        } catch (DuplicateException $exception) {
            $existing = $lookup();
            if ($existing === null) {
                throw $exception;
            }
            return $this->existingText($existing, $hash, $mode);
        }

        $started = false;
        return function (?callable $onDelta = null, ?callable $continue = null) use ($scope, $tenant, $id, $mode, $request, $connection, &$started): array {
            if ($started) {
                throw BusinessException::conflict('AI_REQUEST_ALREADY_CLAIMED', '此生成请求已处理，请查询原请求');
            }
            $started = true;
            $continue ??= static fn (): bool => true;
            // The member's stable key is local. An opaque, unique row ID identifies the upstream attempt.
            $upstreamKey = 'peanut-ai-' . $id;
            try {
                $outcome = match (true) {
                    !$continue() => ['status' => 'failed', 'safe_error' => '文字生成已取消'],
                    $mode === 'stream' => TextStream::generate(
                        $connection, $request, $upstreamKey, $onDelta, $continue,
                    ),
                    default => $this->provider->generateText($connection, $request, $upstreamKey),
                };
            } catch (Throwable) {
                $outcome = ['status' => 'unknown'];
            }

            $this->store->finish($scope, ['id' => $id, 'capability' => 'text'], $outcome, 'sending');
            $row = $this->memberTask($scope, $tenant)->where('id', $id)->find();
            if ($row['status'] !== 'succeeded') {
                throw BusinessException::conflict(
                    'AI_TEXT_GENERATION_UNAVAILABLE',
                    $row['error'] ?? '未获得完整文字结果，请查询原请求',
                );
            }
            return $this->receipt($row);
        };
    }

    private function existingText(array $row, string $hash, string $mode): Closure
    {
        $this->existing($row, $hash);
        if ($mode === 'complete' && $row['status'] === 'succeeded') {
            return fn (): array => $this->receipt($row);
        }
        throw BusinessException::conflict('AI_REQUEST_ALREADY_CLAIMED', '此生成请求已受理，请使用原请求标识查询状态');
    }

    private function validate(array $input, bool $textOnly = false): array
    {
        if (array_diff_key($input, array_flip(['capability', 'prompt', 'request_key', 'provider', 'model', 'credential', 'parameters']))) {
            throw BusinessException::invalid('AI_INPUT_INVALID', '生成请求包含不支持的字段');
        }
        $key = $this->requestKey($input['request_key'] ?? null);
        $capability = array_key_exists('capability', $input) ? $input['capability'] : ($textOnly ? 'text' : null);
        if ($textOnly && $capability !== 'text') {
            throw BusinessException::invalid('AI_INPUT_INVALID', '此入口仅支持文字生成');
        }
        $prompt = $input['prompt'] ?? null;
        if (!is_string($capability) || !isset(Catalog::PROTOCOLS[$capability]) || !is_string($prompt)
            || !mb_check_encoding($prompt, 'UTF-8') || trim($prompt) === ''
            || mb_strlen($prompt) > ($capability === 'video' ? 1500 : 200000)) {
            throw BusinessException::invalid('AI_INPUT_INVALID', '请输入有效的生成内容');
        }
        $target = [];
        foreach (['provider', 'model', 'credential'] as $field) {
            $target[$field] = isset($input[$field]) ? $this->catalog->identifier($input[$field]) : null;
        }
        $parameters = GenerationParameters::parse($capability, $input['parameters'] ?? []);
        return [$key, $capability, $prompt, $target, $parameters];
    }

    public function status(TenantContext $tenant, mixed $taskId, mixed $requestKey, bool $includeResult = true): array
    {
        $this->definition->authorize($tenant);
        $scope = TenantScope::fromTrustedContext($tenant->tenantId, $tenant->requestId);
        $query = $this->memberTask($scope, $tenant);
        if ($taskId !== null) {
            $query->where('id', $this->positiveInteger($taskId, 'AI_TASK_ID_INVALID', '任务标识无效'));
        }
        if ($taskId === null || $requestKey !== null) {
            $query->where('request_key', $this->requestKey($requestKey));
        }
        $fields = 'id,request_key,provider_key,model_key,credential_key,capability,status,job_key,next_check_at,expires_at,error,usage_json,original_prompt';
        $row = $query->field($includeResult ? $fields . ',result' : $fields)->find();
        if ($row === null) {
            throw BusinessException::notFound('AI_TASK_NOT_FOUND', '未找到该请求');
        }
        $receipt = $this->receipt($row);
        if ($row['original_prompt'] !== null) {
            $receipt['original_prompt'] = $row['original_prompt'];
        }
        return $receipt;
    }

    public function tasks(TenantContext $tenant, mixed $page): array
    {
        $authorization = $this->definition->authorize($tenant);
        $page = $this->positiveInteger($page, 'AI_TASK_PAGE_INVALID', '页码无效');
        $scope = TenantScope::fromTrustedContext($tenant->tenantId, $tenant->requestId);
        $query = $this->memberTask($scope, $tenant);
        $total = (int) (clone $query)->count();
        $pageSize = 20;
        $prefixLength = self::PROMPT_PREVIEW_LENGTH + 1;
        $rows = $page > max(1, (int) ceil($total / $pageSize)) ? [] : $query
            ->field('id,request_key,capability,provider_key,model_key,credential_key,status,remote_id,job_key,error,next_check_at,expires_at,request_payload IS NOT NULL AS has_payload')
            ->fieldRaw("LEFT(original_prompt, {$prefixLength}) AS prompt_prefix, result IS NOT NULL AS has_result")
            ->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        $items = [];
        foreach ($rows as $row) {
            $job = $this->linkedJob($authorization, $row['job_key']);
            $prompt = $row['prompt_prefix'];
            if ($prompt !== null && mb_strlen($prompt, 'UTF-8') > self::PROMPT_PREVIEW_LENGTH) {
                $prompt = rtrim(mb_substr($prompt, 0, self::PROMPT_PREVIEW_LENGTH, 'UTF-8')) . '...';
            }
            $items[] = $this->receipt($row) + [
                'prompt_preview' => $prompt,
                'has_image' => $row['status'] === 'succeeded' && $row['capability'] === 'image' && (bool) $row['has_result'],
                'job_status' => $job?->status,
                'attempt_count' => $job?->attemptCount,
                'can_run' => $this->canRun($row, $job),
                'queue_expires_at' => $row['status'] === 'queued' && $row['expires_at'] !== null ? (int) $row['expires_at'] : null,
            ];
        }
        return ['items' => $items, 'total' => $total, 'page_size' => $pageSize];
    }

    public function thumbnails(TenantContext $tenant, mixed $taskIds): array
    {
        $this->definition->authorize($tenant);
        if (!is_string($taskIds) || strlen($taskIds) > 79) {
            throw BusinessException::invalid('AI_TASK_ID_INVALID', '任务标识无效');
        }
        $ids = explode(',', $taskIds);
        if (count($ids) > 4) {
            throw BusinessException::invalid('AI_TASK_ID_INVALID', '每次最多读取四张缩略图');
        }
        $ids = array_map(fn (string $id): int => $this->positiveInteger($id, 'AI_TASK_ID_INVALID', '任务标识无效'), $ids);
        if (!function_exists('imagecreatefromstring')) {
            return ['items' => []];
        }
        $scope = TenantScope::fromTrustedContext($tenant->tenantId, $tenant->requestId);
        $rows = $this->memberTask($scope, $tenant)->whereIn('id', $ids)
            ->where('status', 'succeeded')->where('capability', 'image')
            ->field('id')->fieldRaw("JSON_UNQUOTE(JSON_EXTRACT(result, '$.image')) AS image")->select();
        $items = [];
        foreach ($rows as $row) {
            $thumbnail = is_string($row['image']) ? $this->thumbnail($row['image']) : null;
            if ($thumbnail !== null) {
                $items[] = ['task_id' => (int) $row['id'], 'image' => $thumbnail];
            }
        }
        return ['items' => $items];
    }

    private function thumbnail(string $encoded): ?string
    {
        $png = TaskStore::png($encoded);
        if ($png === null || min($png['width'], $png['height']) < 1 || max($png['width'], $png['height']) > 4096) {
            return null;
        }
        $source = @imagecreatefromstring($png['bytes']);
        if ($source === false) {
            return null;
        }
        $scale = min(1, self::THUMBNAIL_EDGE / max($png['width'], $png['height']));
        $image = imagescale($source, max(1, (int) round($png['width'] * $scale)), max(1, (int) round($png['height'] * $scale)));
        if ($image === false) {
            return null;
        }
        imagesavealpha($image, true);
        ob_start();
        try {
            return imagepng($image) ? base64_encode(ob_get_contents()) : null;
        } finally {
            ob_end_clean();
        }
    }

    /** Resolve an AI task handle under the current member before handing off to the native worker. */
    public function manualJob(TenantContext $tenant, mixed $taskId): ?string
    {
        $authorization = $this->definition->authorize($tenant);
        $id = $this->positiveInteger($taskId, 'AI_TASK_ID_INVALID', '任务标识无效');
        $scope = TenantScope::fromTrustedContext($tenant->tenantId, $tenant->requestId);
        $row = $this->memberTask($scope, $tenant)->where('id', $id)
            ->field('id,status,remote_id,job_key,expires_at,request_payload IS NOT NULL AS has_payload')->find();
        if ($row === null) {
            throw BusinessException::notFound('AI_TASK_NOT_FOUND', '未找到该请求');
        }
        $job = $this->linkedJob($authorization, $row['job_key']);
        return $this->canRun($row, $job) ? $row['job_key'] : null;
    }

    /** The key comes only from a tenant/member-owned AI row. This grants no general Task ledger access. */
    private function linkedJob(AuthorizedOperationContext $source, ?string $key): ?JobRecord
    {
        if ($key === null) {
            return null;
        }
        $read = AuthorizedOperationContext::fromDecision(AuthorizationDecision::allow(
            $source->tenantContext, TaskJobService::RESOURCE_KEY, 'read', $source->targets,
            hash('sha256', $source->authorizationBasisDigest . '|owned-ai-job|' . $key),
        ));
        try {
            $job = $this->jobs->jobs()->detail($read, $key);
        } catch (TaskJobException $error) {
            if ($error->status !== 404) {
                throw $error;
            }
            return null;
        }
        return $job->taskType === TaskDefinition::KEY ? $job : null;
    }

    private function canRun(array $row, ?JobRecord $job): bool
    {
        return $row['status'] === 'queued' && $row['remote_id'] === null && (bool) $row['has_payload']
            && $this->store->pendingFailure($row) === null
            && $job?->status === 'queued' && $job->attemptCount === 0;
    }

    private function positiveInteger(mixed $value, string $code, string $message): int
    {
        if ((!is_int($value) && !is_string($value))
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw BusinessException::invalid($code, $message);
        }
        return (int) $value;
    }

    private function receipt(array $row): array
    {
        $projected = $this->store->pendingFailure($row);
        $status = $projected['status'] ?? $row['status'];
        $result = [
            'task_id' => (int) $row['id'],
            'request_key' => $row['request_key'],
            'provider_key' => $row['provider_key'],
            'model_key' => $row['model_key'],
            'credential_key' => $row['credential_key'],
            'capability' => $row['capability'],
            'status' => $status === 'sending' ? 'running' : $status,
        ];
        if ($status === 'unknown' && $projected === null && $row['next_check_at'] !== null) {
            $result['reconciling'] = true;
        }
        if ($row['job_key'] !== null) {
            $result['job_key'] = $row['job_key'];
        }
        if (isset($row['result'])) {
            $result['result'] = json_decode($row['result'], true, 16, JSON_THROW_ON_ERROR);
        }
        if (isset($row['usage_json'])) {
            $result['usage'] = json_decode($row['usage_json'], true, 16, JSON_THROW_ON_ERROR);
        }
        $error = $row['error'] ?? $projected['safe_error'] ?? ($status === 'unknown' ? '生成结果未确认，请保留原任务标识' : null);
        return $error === null ? $result : $result + ['error' => $error];
    }

    private function memberTask(TenantScope $scope, TenantContext $tenant): BaseQuery
    {
        return $this->store->query($scope)->where('member_id', $tenant->memberId);
    }

    private function requestKey(mixed $key): string
    {
        if (!is_string($key) || preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $key) !== 1) {
            throw BusinessException::invalid('AI_REQUEST_KEY_INVALID', '请求标识无效');
        }
        return $key;
    }

    private function existing(array $row, string $hash): array
    {
        if (!hash_equals($row['request_hash'], $hash)) {
            throw BusinessException::conflict('AI_REQUEST_CONFLICT', '请求标识已用于不同的生成参数');
        }
        return ['task_id' => (int) $row['id']];
    }
}
