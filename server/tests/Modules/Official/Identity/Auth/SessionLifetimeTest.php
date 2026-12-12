<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Tests\Auth;

use DateTimeImmutable;
use PeanutAdmin\Modules\Identity\Auth\SessionLifetime;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SessionLifetimeTest extends TestCase
{
    public function testUnconfiguredClientsRetainExistingLifetime(): void
    {
        $now = new DateTimeImmutable('2026-12-12T12:00:00Z');
        foreach (['admin-web', 'platform-web', 'member-pc', 'member-h5'] as $client) {
            $this->assertLifetime($now, $client, 86400, 28800);
        }
    }

    public function testLongSessionIsLimitedToAdminClientsAndFixedDeadlines(): void
    {
        new \think\App(sys_get_temp_dir());
        require_once dirname(__DIR__, 5) . '/vendor/topthink/framework/src/helper.php';
        \think\facade\Config::set(['development_admin_session' => ['refresh_seconds' => 604800, 'idle_seconds' => 172800]], 'peanut');
        $now = new DateTimeImmutable('2026-12-12T12:00:00Z');
        foreach (['admin-web', 'platform-web'] as $client) {
            $this->assertLifetime($now, $client, 604800, 172800);
            $deadline = $now->modify('+5 minutes');
            self::assertEquals($deadline, SessionLifetime::accessExpiry($now, $deadline, $client));
            self::assertEquals($deadline, SessionLifetime::idleExpiry($now, $deadline, $deadline, $client));
        }
        foreach (['member-pc', 'member-h5', 'admin-pc'] as $client) {
            $this->assertLifetime($now, $client, 86400, 28800);
        }
    }

    private function assertLifetime(DateTimeImmutable $now, string $client, int $refreshSeconds, int $idleSeconds): void
    {
        $refresh = SessionLifetime::refreshExpiry($now, $client);
        $absolute = SessionLifetime::newSessionExpiry($now, $refresh);
        $access = SessionLifetime::accessExpiry($now, $absolute, $client);
        $idle = SessionLifetime::idleExpiry($now, $access, $refresh, $client);
        self::assertSame($refreshSeconds, $refresh->getTimestamp() - $now->getTimestamp());
        self::assertEquals($refresh, $absolute);
        self::assertSame(900, $access->getTimestamp() - $now->getTimestamp());
        self::assertSame($idleSeconds, $idle->getTimestamp() - $now->getTimestamp());
    }
}
