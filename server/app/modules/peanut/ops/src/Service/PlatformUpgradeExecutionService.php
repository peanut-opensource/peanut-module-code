<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ops\Service;

use PeanutAdmin\Modules\Ops\Infrastructure\ApplicationRuntimeStatusProvider;
use PeanutAdmin\Modules\Ops\Infrastructure\ThinkPhpOpsTaskDispatcher;
use PeanutAdmin\Kernel\Context\PlatformContext;
use PeanutAdmin\Modules\Ops\Domain\Application\OpsConsoleException;
use PeanutAdmin\Modules\Ops\Domain\Application\PlatformPermissionChecker;
use PeanutAdmin\Modules\Ops\Domain\Package;
use think\facade\Db;

/** Platform submission and read projection for the production upgrade workflow. */
final readonly class PlatformUpgradeExecutionService
{
    public const TASK_TYPE = 'ops.upgrade.execute';
    public const HANDLER_KEY = 'peanut.application.upgrade';
    public const CONCURRENCY_KEY = 'ops.upgrade.execute.production';
    public const PERMISSION = 'platform.ops.upgrade.manage';

    public function __construct(
        private ThinkPhpOpsTaskDispatcher $tasks,
        private ApplicationRuntimeStatusProvider $runtimeStatus,
        private PlatformPermissionChecker $permissions,
    ) {}

    /** @return array<string,mixed> */
    public function submit(PlatformContext $context, string $idempotencyKey): array
    {
        if (!$this->permissions->allows($context, self::PERMISSION)
            || !$this->permissions->allows($context, Package::READ_PERMISSION)
        ) {
            throw OpsConsoleException::denied();
        }

        $readiness = $this->runtimeStatus
            ->upgradeReadiness($context);
        return $this->enqueue($context, $readiness, $idempotencyKey);
    }

    public function enqueue(PlatformContext|\PeanutAdmin\Kernel\Auth\TenantContext $context, array $readiness, string $key): array
    {
        if (($readiness['preflight']['state'] ?? null) !== 'ready') throw OpsConsoleException::providerUnavailable();
        $target = $readiness['target'];
        if (!str_starts_with($key, 'platform-upgrade-'.$target['sha256'].'-')) throw OpsConsoleException::invalid();
        $payload = ['source_release_key'=>$readiness['source']['runtime']['release_key'],
            'target_release_key'=>$target['release_key'], 'sha256'=>$target['sha256'],
            'migrations'=>$target['migrations'], 'step'=>'queued'];
        return $this->taskProjection($this->tasks->dispatchUpgrade($context, $payload, $key));
    }

    /** @return array{tasks:list<array<string,mixed>>} */
    public function snapshot(PlatformContext $context): array
    {
        $this->assertRead($context);
        return $this->history();
    }

    public function history(): array
    {
        $tasks = array_map(
            fn(array $row): array => $this->taskProjection($row),
            Db::name('ops_task')->where('task_type', self::TASK_TYPE)->order('id', 'desc')->limit(10)->select()->toArray(),
        );
        return ['tasks' => $tasks];
    }

    /** @return array<string,mixed>|null */
    public function taskIfUpgrade(PlatformContext $context, string $taskKey): ?array
    {
        $this->assertRead($context);
        if (preg_match('/^job_[a-f0-9]{32}$/D', $taskKey) !== 1) {
            return null;
        }
        $row = Db::name('ops_task')->where('task_key', $taskKey)->where('task_type', self::TASK_TYPE)->find();
        return is_array($row) ? $this->taskProjection($row) : null;
    }

    /** @param array<string,mixed> $task @return array<string,mixed> */
    private function taskProjection(array $task): array
    {
        $payload = json_decode($task['payload_json'], true, 32, JSON_THROW_ON_ERROR);
        return [
            'task_key' => (string) $task['task_key'],
            'task_type' => self::TASK_TYPE,
            'status' => $task['status'] === 'dead' ? 'failed' : (string) $task['status'],
            'attempt_count' => (int) $task['attempt_count'],
            'max_attempts' => (int) $task['max_attempts'],
            'revision' => (int) $task['revision'],
            'last_error_code' => $task['last_error_code'] === null ? null : (string) $task['last_error_code'],
            'current_step' => $payload['step'] ?? 'queued',
            'source' => ['release_key'=>$payload['source_release_key'] ?? null],
            'target' => ['release_key'=>$payload['target_release_key'] ?? null],
            'available_at' => $this->instant((string) $task['available_at']),
            'created_at' => $this->instant((string) $task['created_at']),
            'updated_at' => $this->instant((string) $task['updated_at']),
            'completed_at' => $task['completed_at'] === null ? null : $this->instant((string) $task['completed_at']),
        ];
    }

    private function assertRead(PlatformContext $context): void
    {
        if (!$this->permissions->allows($context, Package::READ_PERMISSION)) {
            throw OpsConsoleException::denied();
        }
    }

    private function instant(string $value): string
    {
        $normalized = str_replace(' ', 'T', trim($value));
        if (!str_contains($normalized, '.')) {
            $normalized .= '.000';
        }
        return $normalized . 'Z';
    }
}
