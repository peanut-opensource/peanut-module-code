<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Task\Service;

use think\facade\Cache;

final class TaskSchedulerHeartbeat
{
    private const KEY = 'peanut.task.scheduler.last-success';

    public static function recordSuccess(): void
    {
        if (!Cache::store('file')->set(self::KEY, ['completed_at' => time()])) {
            throw new \RuntimeException('TASK_SCHEDULER_HEARTBEAT_WRITE_FAILED');
        }
    }

    public static function lastSuccess(): ?int
    {
        $value = Cache::store('file')->get(self::KEY)['completed_at'] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }
}
