<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Notification\Delivery\Task;

use PeanutAdmin\Modules\Notification\Delivery\Application\NotificationException;
use PeanutAdmin\Modules\Task\Contract\TaskHandler;

/** Source-owned channel keys map to notification.<key> handlers; never resolve classes from input. */
final class ExternalChannels
{
    /** @var array<string, array{handler: class-string<TaskHandler>, attempts: int}> */
    public const DEFINITIONS = [
        'sms' => ['handler' => SmsTaskHandler::class, 'attempts' => 6],
    ];

    public static function templateKeys(): array
    {
        return ['inbox', ...array_keys(self::DEFINITIONS)];
    }

    public static function attempts(string $key): int
    {
        return self::DEFINITIONS[$key]['attempts'] ?? throw NotificationException::invalid();
    }
}
