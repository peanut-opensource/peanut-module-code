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
            self::assertEquals($deadline, SessionLifetime::accessExpiry($now, $deadline, $client, $deadline));
            self::assertEquals($deadline, SessionLifetime::idleExpiry($now, $deadline, $deadline, $client));
        }
        foreach (['member-pc', 'member-h5', 'admin-pc'] as $client) {
            $this->assertLifetime($now, $client, 86400, 28800);
        }
    }

    public function testPreviouslyBoundedSessionDoesNotBecomeLegacyAfterDisablingOptIn(): void
    {
        // The real cli-server branch, with only a temporary synthetic router.
        $dir = sys_get_temp_dir() . '/peanut-session-lifetime-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $source = (new \ReflectionClass(SessionLifetime::class))->getFileName();
        $router = <<<'PHP'
<?php
require __SOURCE__;
use PeanutAdmin\Modules\Identity\Auth\SessionLifetime;
$GLOBALS['long_session'] = true;
function env($key, $default = null) { return $key === 'APP_ENV' ? 'development' : $default; }
function config($key, $default = null) { return $GLOBALS['long_session'] && $key === 'peanut.development_admin_session.refresh_seconds' ? 604800 : $default; }
$now = new DateTimeImmutable('2026-12-12T12:00:00Z');
$out = ['sapi' => PHP_SAPI, 'remote' => $_SERVER['REMOTE_ADDR'], 'host' => $_SERVER['SERVER_NAME']];
foreach (['platform-web', 'admin-web'] as $client) {
    $GLOBALS['long_session'] = true;
    $refresh = SessionLifetime::refreshExpiry($now, $client);
    $absolute = SessionLifetime::newSessionExpiry($now, $refresh, $client);
    $GLOBALS['long_session'] = false;
    $later = $now->modify('+1 day');
    $access = SessionLifetime::accessExpiry($later, $absolute, $client, min($refresh, $absolute));
    $legacyRefresh = SessionLifetime::refreshExpiry($now, $client);
    $legacyAbsolute = SessionLifetime::newSessionExpiry($now, $legacyRefresh, $client);
    $legacy = SessionLifetime::accessExpiry($now, $legacyAbsolute, $client, $legacyRefresh);
    $out[$client] = [$access->getTimestamp() - $later->getTimestamp(), $legacy->getTimestamp() - $now->getTimestamp()];
}
header('Content-Type: application/json');
echo json_encode($out, JSON_THROW_ON_ERROR);
PHP;
        file_put_contents($dir . '/router.php', str_replace('__SOURCE__', var_export($source, true), $router));
        $process = null;
        try {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($socket);
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            $process = proc_open([PHP_BINARY, '-S', $address, $dir . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . '/server.log', 'a'], 2 => ['file', $dir . '/server.log', 'a']], $pipes, $dir);
            self::assertIsResource($process);
            $body = false;
            for ($attempt = 0; $attempt < 40 && $body === false; ++$attempt) {
                $body = @file_get_contents('http://' . $address . '/', false, stream_context_create(['http' => ['timeout' => 0.5]]));
                if ($body === false) { usleep(50000); }
            }
            self::assertIsString($body);
            $result = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('cli-server', $result['sapi']);
            self::assertSame('127.0.0.1', $result['remote']);
            self::assertSame('127.0.0.1', $result['host']);
            self::assertSame([900, 604800], $result['platform-web']);
            self::assertSame([900, 604800], $result['admin-web']);
        } finally {
            if (is_resource($process)) { proc_terminate($process); proc_close($process); }
            foreach (['router.php', 'server.log'] as $file) { if (is_file($dir . '/' . $file)) { unlink($dir . '/' . $file); } }
            rmdir($dir);
        }
    }

    public function testTrustedDevelopmentAdminClientsCanRenewDuringTheSecondDay(): void
    {
        new \think\App(sys_get_temp_dir());
        require_once dirname(__DIR__, 5) . '/vendor/topthink/framework/src/helper.php';
        \think\facade\Config::set(['development_admin_session' => [
            'refresh_seconds' => 86400, 'renewal_grace_seconds' => 86400, 'idle_seconds' => 172800,
        ]], 'peanut');
        $now = new DateTimeImmutable('2026-12-12T12:00:00Z');
        $return = $now->modify('+36 hours');

        foreach (['admin-web', 'platform-web'] as $client) {
            $this->assertLifetime($now, $client, 172800, 172800);
            $deadline = SessionLifetime::refreshExpiry($now, $client);
            self::assertEquals($return->modify('+48 hours'), SessionLifetime::renewedRefreshExpiry($return, $client, $deadline, $deadline));
        }

        $deadline = SessionLifetime::refreshExpiry($now, 'member-h5');
        self::assertEquals($now->modify('+24 hours'), $deadline);
        self::assertEquals($deadline, SessionLifetime::renewedRefreshExpiry($now->modify('+12 hours'), 'member-h5', $deadline, $deadline));
    }

    private function assertLifetime(DateTimeImmutable $now, string $client, int $refreshSeconds, int $idleSeconds): void
    {
        $refresh = SessionLifetime::refreshExpiry($now, $client);
        $absolute = SessionLifetime::newSessionExpiry($now, $refresh, $client);
        $access = SessionLifetime::accessExpiry($now, $absolute, $client, $refresh);
        $idle = SessionLifetime::idleExpiry($now, $access, $refresh, $client);
        self::assertSame($refreshSeconds, $refresh->getTimestamp() - $now->getTimestamp());
        self::assertEquals($refresh, $absolute);
        self::assertSame(900, $access->getTimestamp() - $now->getTimestamp());
        self::assertSame($idleSeconds, $idle->getTimestamp() - $now->getTimestamp());
    }
}
