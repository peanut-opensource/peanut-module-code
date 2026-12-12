<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Auth;

use DateTimeImmutable;

final class SessionLifetime
{
    public static function accessExpiry(
        DateTimeImmutable $now,
        DateTimeImmutable $sessionExpiry,
        string $clientKey,
    ): DateTimeImmutable
    {
        $longAdminSession = self::adminSetting($clientKey, 'refresh_seconds', 86400) > 86400;
        $duration = self::isLocalDevelopment() && !$longAdminSession
            ? '+7 days' : '+15 minutes';
        return min($now->modify($duration), $sessionExpiry);
    }

    public static function refreshExpiry(DateTimeImmutable $now, string $clientKey): DateTimeImmutable
    {
        return $now->modify('+' . self::adminSetting($clientKey, 'refresh_seconds', 86400) . ' seconds');
    }

    public static function newSessionExpiry(DateTimeImmutable $now, DateTimeImmutable $refreshExpiry): DateTimeImmutable
    {
        return self::isLocalDevelopment() ? $now->modify('+7 days') : $refreshExpiry;
    }

    public static function idleExpiry(
        DateTimeImmutable $now,
        DateTimeImmutable $accessExpiry,
        DateTimeImmutable $refreshExpiry,
        string $clientKey,
    ): DateTimeImmutable {
        // A local development credential stays usable through its fixed access deadline.
        $idleSeconds = self::adminSetting($clientKey, 'idle_seconds', 28800);
        return $accessExpiry > $refreshExpiry
            ? $accessExpiry : min($now->modify('+' . $idleSeconds . ' seconds'), $refreshExpiry);
    }

    private static function adminSetting(string $clientKey, string $setting, int $default): int
    {
        return function_exists('config') && in_array($clientKey, ['admin-web', 'platform-web'], true)
            ? (int) config('peanut.development_admin_session.' . $setting, $default)
            : $default;
    }

    private static function isLocalDevelopment(): bool
    {
        return PHP_SAPI === 'cli-server'
            && env('APP_ENV', false) === 'development'
            && ($_SERVER['SERVER_NAME'] ?? '') === '127.0.0.1'
            && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1';
    }
}
