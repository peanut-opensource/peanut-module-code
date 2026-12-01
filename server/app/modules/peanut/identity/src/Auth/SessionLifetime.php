<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Auth;

use DateTimeImmutable;

final class SessionLifetime
{
    public static function accessExpiry(DateTimeImmutable $now, DateTimeImmutable $sessionExpiry): DateTimeImmutable
    {
        $duration = self::isLocalDevelopment() ? '+7 days' : '+15 minutes';
        return min($now->modify($duration), $sessionExpiry);
    }

    public static function newSessionExpiry(DateTimeImmutable $now, DateTimeImmutable $refreshExpiry): DateTimeImmutable
    {
        return self::isLocalDevelopment() ? $now->modify('+7 days') : $refreshExpiry;
    }

    public static function idleExpiry(
        DateTimeImmutable $now,
        DateTimeImmutable $accessExpiry,
        DateTimeImmutable $refreshExpiry,
    ): DateTimeImmutable {
        // A local development credential stays usable through its fixed access deadline.
        return $accessExpiry > $refreshExpiry ? $accessExpiry : min($now->modify('+8 hours'), $refreshExpiry);
    }

    private static function isLocalDevelopment(): bool
    {
        return PHP_SAPI === 'cli-server'
            && env('APP_ENV', false) === 'development'
            && ($_SERVER['SERVER_NAME'] ?? '') === '127.0.0.1'
            && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1';
    }
}
