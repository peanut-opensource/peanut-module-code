<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Service;

use PeanutAdmin\Kernel\Tenancy\TenantScope;
use Throwable;

final readonly class TaskRefresh
{
    public function __construct(private TaskStore $store, private ProviderClient $provider) {}

    public function run(TenantScope $scope): array
    {
        $now = time();
        $counts = ['checked' => 0, 'running' => 0, 'succeeded' => 0, 'failed' => 0, 'unknown' => 0, 'deferred' => 0];
        // Keep a scheduled pass inside the native worker's lease with bounded provider GETs.
        $due = $this->store->query($scope)->whereIn('status', ['queued', 'sending', 'running', 'unknown'])
            ->where('next_check_at', '<=', $now)->order('next_check_at')->order('id')->limit(3)->select();
        foreach ($due as $task) {
            ++$counts['checked'];
            $previous = $task['status'];
            $outcome = $this->store->pendingFailure($task);
            if ($outcome === null) {
                if ($task['remote_id'] === null || !in_array($previous, ['running', 'unknown'], true)) {
                    continue;
                }
                try {
                    $outcome = $this->provider->query($scope, $task);
                } catch (Throwable $error) {
                    $updated = $this->store->query($scope)->where('id', $task['id'])->where('status', $previous)
                        ->update(['next_check_at' => time() + 60]);
                    if ($updated === 1) {
                        $this->store->logFailure('ai.task.poll_deferred', $task, ['exception_type' => $error::class]);
                    }
                    ++$counts['deferred'];
                    continue;
                }
            }
            ++$counts[$this->store->finish($scope, $task, $outcome, $previous)];
        }
        return $counts;
    }
}
