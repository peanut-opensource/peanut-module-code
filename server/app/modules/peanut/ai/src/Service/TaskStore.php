<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Service;

use app\common\execution\CurrentExecutionContext;
use app\common\infrastructure\runtime\OperationalLog;
use PeanutAdmin\Kernel\Tenancy\TenantScope;
use think\db\BaseQuery;
use think\facade\Db;

final class TaskStore
{
    private const VIDEO_DURATION_FIELDS = ['input_video_duration', 'output_video_duration', 'duration'];

    public function __construct(private readonly CurrentExecutionContext $executionContext) {}

    public function query(TenantScope $scope): BaseQuery
    {
        return Db::name('ai_task')->where('tenant_id', $scope->tenantId());
    }

    public function finish(TenantScope $scope, array $task, array $outcome, string $from): string
    {
        $status = $outcome['status'] ?? 'unknown';
        $remoteId = $task['remote_id'] ?? $outcome['remote_id'] ?? null;
        $result = $status === 'succeeded' ? $this->result($task['capability'], $outcome['result'] ?? null) : null;
        if (!in_array($status, ['running', 'failed', 'unknown', 'succeeded'], true)
            || ($status === 'running' && !$this->remoteId($remoteId))
            || ($status === 'succeeded' && $result === null)) {
            $status = 'unknown';
        }
        $now = time();
        $pollUntil = $from === 'sending' ? $now + 86400 : (int) $task['expires_at'];
        $poll = in_array($status, ['running', 'unknown'], true) && $this->remoteId($remoteId) && $pollUntil > $now;
        if ($status === 'running' && !$poll) {
            $status = 'unknown';
        }
        $usage = is_array($outcome['usage'] ?? null) ? $this->receiptUsage($outcome['usage']) : [];
        $error = match ($status) {
            'failed' => $outcome['safe_error'] ?? 'AI 服务报告生成失败',
            'unknown' => '生成结果未确认，请保留原任务标识',
            default => null,
        };

        $written = $this->query($scope)->where('id', $task['id'])->where('status', $from)->update([
            'status' => $status,
            'request_payload' => null,
            'remote_id' => $this->remoteId($remoteId) ? $remoteId : null,
            'result' => $result === null ? null : self::json($result),
            'usage_json' => $usage === [] ? null : self::json($usage),
            'error' => $error,
            'next_check_at' => $poll ? $now + ($status === 'unknown' ? 60 : 15) : null,
            'expires_at' => $poll ? $pollUntil : null,
        ]);
        if ($written === 1 && ($status === 'failed' || ($status === 'unknown' && ($from !== 'unknown' || !$poll)))) {
            $this->logFailure('ai.task.outcome', $task, [
                'from_status' => $from,
                'status' => $status,
                'will_poll' => $poll,
            ] + array_intersect_key($outcome, ['reason_code' => true, 'http_status' => true, 'exception_type' => true]));
        }
        return $status;
    }

    public function logFailure(string $event, array $task, array $attributes): void
    {
        OperationalLog::warning($this->executionContext, $event, [
            'task_id' => (int) $task['id'],
            'generation_job_key' => $task['job_key'] ?? null,
            'capability' => $task['capability'],
        ] + $attributes);
    }

    public function pendingFailure(array $task): ?array
    {
        if ($task['expires_at'] === null || (int) $task['expires_at'] > time()) {
            return null;
        }
        return match ($task['status']) {
            'queued' => ['status' => 'failed', 'reason_code' => 'AI_QUEUE_EXPIRED', 'safe_error' => '任务在提交给 AI 服务前过期'],
            'sending', 'running', 'unknown' => ['status' => 'unknown', 'reason_code' => 'AI_RECONCILIATION_EXPIRED'],
            default => null,
        };
    }

    public static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function remoteId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9._:-]{1,200}$/D', $id) === 1;
    }

    private function receiptUsage(array $usage): array
    {
        $allowed = array_intersect_key($usage, array_flip([
            'prompt_tokens', 'completion_tokens', 'input_tokens', 'output_tokens', 'total_tokens',
            'SR', 'video_count', 'audio', ...self::VIDEO_DURATION_FIELDS,
        ]));

        return array_filter(
            $allowed,
            static fn (mixed $value, string $key): bool => (is_int($value) && $value >= 0) || is_bool($value)
                || (in_array($key, self::VIDEO_DURATION_FIELDS, true) && is_float($value) && is_finite($value) && $value >= 0),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private function result(string $capability, mixed $result): ?array
    {
        if (!is_array($result)) {
            return null;
        }
        $value = $result[$capability] ?? null;
        if (!is_string($value) || trim($value) === '' || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        if ($capability === 'text') {
            return strlen($value) <= 2097152 ? ['text' => $value] : null;
        }
        if ($capability === 'video') {
            return GenerationParameters::httpsUrl($value) ? ['video' => $value, 'mime_type' => 'video/mp4'] : null;
        }

        $png = self::png($value);
        return $png === null ? null : ['image' => base64_encode($png['bytes']), 'mime_type' => 'image/png'];
    }

    /** @return array{bytes:string,width:int,height:int}|null */
    public static function png(string $encoded): ?array
    {
        $bytes = strlen($encoded) <= 16777216 ? base64_decode($encoded, true) : false;
        $size = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (($size['mime'] ?? null) !== 'image/png') {
            return null;
        }
        return ['bytes' => $bytes, 'width' => $size[0], 'height' => $size[1]];
    }
}
