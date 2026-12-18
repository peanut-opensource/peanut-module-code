<?php

declare(strict_types=1);

use app\common\execution\CurrentExecutionContext;
use app\common\execution\ExecutionContextStore;
use app\common\execution\PlatformExecutionContext;
use app\platform\context\PlatformOperatorContext;
use app\platform\http\middleware\PlatformLoginMiddleware;
use app\platform\http\middleware\PlatformPermissionMiddleware;
use app\platform\infrastructure\module\ThinkPhpModuleGovernanceProvider;
use PeanutAdmin\Kernel\Auth\ValidatedPlatformSession;
use PeanutAdmin\Kernel\Context\PlatformContext;
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use PeanutAdmin\Kernel\Module\ModuleAvailability;
use PeanutAdmin\Modules\Ops\Domain\Application\PlatformPermissionChecker;
use PeanutAdmin\Modules\Ops\Domain\Maintenance\MaintenanceService;
use PeanutAdmin\Modules\Ops\Domain\Status\RuntimeStatusProvider;
use PeanutAdmin\Modules\Ops\Infrastructure\ApplicationRuntimeStatusProvider;
use PeanutAdmin\Modules\Ops\Infrastructure\PairedBackupProvider;
use PeanutAdmin\Modules\Ops\Service\PlatformBackupCenterService;
use PeanutAdmin\Modules\Ops\Service\PlatformDiagnosticBundleService;
use PeanutAdmin\Modules\Ops\Service\PlatformModuleOperationExecutionService;
use PeanutAdmin\Modules\Ops\Service\PlatformUpgradeReadinessService;
use PeanutAdmin\Modules\Ops\Service\ProviderQualificationProjection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use think\App;
use think\Request;
use think\Response;
use think\exception\Handle;

require_once dirname(__DIR__, 2) . '/Support/ThinkPhpTestConnection.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OpsRuntimeIdentityTest extends TestCase
{
    private const TIMESTAMP = 1767225600;
    private string $root;
    private App $app;
    private PDO $db;
    private ApplicationRuntimeStatusProvider $runtime;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/peanut-ops-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/server/.peanut', 0700, true);
        file_put_contents($this->root . '/server/composer.lock', '{}');
        touch($this->root . '/server/composer.lock', self::TIMESTAMP);
        $this->app = new App($this->root . '/server');
        require_once $this->app->getThinkPath() . 'helper.php';
        $this->app->http->name('platform');
        $this->app->bind(Handle::class, \app\ExceptionHandle::class);

        $this->db = new PDO('sqlite::memory:');
        $catalogs = ThinkPhpTestConnection::moduleCatalogs($this->db);
        $this->db->exec(<<<'SQL'
            CREATE TABLE pa_ops_task (id INTEGER PRIMARY KEY, task_key TEXT, task_type TEXT);
            CREATE TABLE pa_ops_backup_evidence (
                id INTEGER PRIMARY KEY, backup_reference_key TEXT, task_key TEXT, provider_key TEXT,
                manifest_sha256 TEXT, source_commit TEXT, source_tree TEXT, source_release_key TEXT,
                consistency_started_at TEXT, consistency_completed_at TEXT, verified_at TEXT, manifest_json TEXT
            );
            CREATE TABLE pa_ops_restore_evidence (
                id INTEGER PRIMARY KEY, backup_reference_key TEXT, target_key TEXT, evidence_sha256 TEXT,
                table_count INTEGER, schema_migration_count INTEGER, account_count INTEGER, tenant_count INTEGER,
                tenant_member_count INTEGER, storage_file_count INTEGER, verified_at TEXT, evidence_json TEXT
            );
            SQL);
        $governance = new ThinkPhpModuleGovernanceProvider(
            $this->root . '/server', [], $catalogs, new CompiledModuleRegistry([], [], [], [], 'ops-fixture'),
        );
        $service = new \app\AppService($this->app);
        (new ReflectionMethod($service, 'registerPlatform'))->invoke($service);
        (new ReflectionMethod($service, 'registerPlatformOps'))->invoke($service, false);
        $availability = $this->createStub(ModuleAvailability::class);
        $availability->method('assertDeployment')->willReturnCallback(static function (string $key): void {
            self::assertSame('peanut.ops', $key);
        });
        $this->app->instance(ModuleAvailability::class, $availability);
        $this->app->instance(ThinkPhpModuleGovernanceProvider::class, $governance);
        $this->app->instance(PlatformPermissionChecker::class, new class implements PlatformPermissionChecker {
            public function allows(PlatformContext $context, string $permissionKey): bool
            {
                return $context->operatorId === 1 && in_array($permissionKey, [
                    'platform.ops.read',
                    'platform.ops.backup.manage',
                    'platform.ops.restore.manage',
                    'platform.ops.upgrade.manage',
                ], true);
            }
        });
        $readiness = new PlatformUpgradeReadinessService(
            $this->root, $governance, $this->app->make(PlatformBackupCenterService::class),
            $this->app->make(MaintenanceService::class), $this->app->make(PlatformPermissionChecker::class),
        );
        $this->runtime = new ApplicationRuntimeStatusProvider($this->root, $readiness, $governance);
        $this->app->instance(ApplicationRuntimeStatusProvider::class, $this->runtime);
        $this->app->instance(RuntimeStatusProvider::class, $this->runtime);
        foreach ([
            PlatformDiagnosticBundleService::class,
            PlatformModuleOperationExecutionService::class,
            ProviderQualificationProjection::class,
        ] as $unusedService) {
            $this->app->instance($unusedService, (new ReflectionClass($unusedService))->newInstanceWithoutConstructor());
        }
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testPlatformRoutesExposeUnknownIdentityAndRejectOperations(): void
    {
        $backups = $this->request('GET', 'backups');
        self::assertSame(200, $backups->getCode());
        self::assertFalse($backups->getData()['data']['source_identity_known']);
        self::assertNull($backups->getData()['data']['latest_verified']);

        $preflight = $this->request('GET', 'upgrade-readiness');
        self::assertSame(200, $preflight->getCode());
        self::assertSame(['state' => 'blocked', 'code' => 'SOURCE_IDENTITY_UNKNOWN'], $preflight->getData()['data']['preflight']);
        self::assertSame([
            'commit' => null, 'tree' => null, 'release_key' => null, 'repository_clean' => null,
        ], $preflight->getData()['data']['source']['runtime']);

        $status = $this->request('GET', 'status');
        self::assertSame(200, $status->getCode());
        self::assertSame('2026-01-01T00:00:00.000Z', $status->getData()['data']['version']['built_at']);

        $backup = $this->request('POST', 'backup', ['provider_key' => PairedBackupProvider::PROVIDER_KEY]);
        self::assertSame(503, $backup->getCode());
        self::assertSame('SOURCE_IDENTITY_UNKNOWN', $backup->getData()['data']['error_code']);

        $restore = $this->request('POST', 'restore', [
            'provider_key' => PairedBackupProvider::PROVIDER_KEY,
            'backup_reference_key' => 'backup_' . str_repeat('a', 32),
            'target_key' => PairedBackupProvider::RESTORE_TARGET_KEY,
        ]);
        self::assertSame(503, $restore->getCode());
        self::assertSame('SOURCE_IDENTITY_UNKNOWN', $restore->getData()['data']['error_code']);

        $upgrade = $this->request('POST', 'upgrade');
        self::assertSame(503, $upgrade->getCode());
        self::assertSame('OPS_PROVIDER_UNAVAILABLE', $upgrade->getData()['data']['error_code']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM pa_ops_task')->fetchColumn());
    }

    #[DataProvider('invalidEvidence')]
    public function testInvalidEvidenceKeepsFailure(string $path, bool $dangling): void
    {
        file_put_contents($this->root . '/RELEASE_METADATA.json', '{"version":"1.2.3"}');
        $marker = $this->root . '/' . $path;
        if ($dangling) {
            symlink($this->root . '/absent', $marker);
        } else {
            file_put_contents($marker, '{}');
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($path === 'server/.peanut/release-identity.json'
            ? 'SERVER_RELEASE_IDENTITY_INVALID' : 'OPS_RELEASE_IDENTITY_UNAVAILABLE');
        $this->runtime->runtimeCommit();
    }

    public static function invalidEvidence(): iterable
    {
        foreach (['.git', 'DEPLOYMENT_RECEIPT.json', 'server/.peanut/release-identity.json'] as $path) {
            yield $path . ' invalid' => [$path, false];
            yield $path . ' dangling' => [$path, true];
        }
    }

    public function testGitIdentityStillUsesExactCommitTreeTagAndCleanliness(): void
    {
        file_put_contents($this->root . '/RELEASE_METADATA.json', '{"version":"1.2.3"}');
        $this->git(['init', '--quiet']);
        $this->git(['add', '.']);
        $this->git(['commit', '--quiet', '-m', 'Synthetic Ops identity fixture']);
        $this->git(['tag', '-a', 'v1.2.3', '-m', 'Synthetic release tag']);
        self::assertSame($this->git(['rev-parse', 'HEAD']), $this->runtime->runtimeCommit());
        $preflight = $this->request('GET', 'upgrade-readiness')->getData()['data'];
        self::assertSame([
            'commit' => $this->git(['rev-parse', 'HEAD']),
            'tree' => $this->git(['rev-parse', 'HEAD^{tree}']),
            'release_key' => 'v1.2.3',
            'repository_clean' => true,
        ], $preflight['source']['runtime']);
        self::assertTrue($this->request('GET', 'backups')->getData()['data']['source_identity_known']);
    }

    public function testDeploymentReceiptStillSuppliesExactReleaseIdentity(): void
    {
        $commit = str_repeat('a', 40);
        $tree = str_repeat('b', 40);
        $digest = str_repeat('c', 64);
        file_put_contents($this->root . '/RELEASE_METADATA.json', '{"version":"1.2.3"}');
        file_put_contents($this->root . '/DEPLOYMENT_RECEIPT.json', json_encode([
            'schema_version' => 1,
            'protocol' => 'peanut.deployment-receipt.v1',
            'target' => 'production',
            'edition' => 'multi-tenant',
            'release' => ['tag' => 'v1.2.3', 'commit' => $commit, 'tree' => $tree],
            'artifact' => ['kind' => 'source', 'archive_sha256' => $digest, 'manifest_sha256' => null],
            'overlay' => null,
            'images' => ['nginx' => 'sha256:' . $digest, 'php' => 'sha256:' . $digest],
            'generated_at' => '2026-01-02T00:00:00Z',
        ], JSON_THROW_ON_ERROR));
        touch($this->root . '/DEPLOYMENT_RECEIPT.json', self::TIMESTAMP + 86400);

        self::assertSame($commit, $this->runtime->runtimeCommit());
        $status = $this->request('GET', 'status');
        self::assertSame(200, $status->getCode());
        self::assertSame([
            'commit' => $commit, 'tree' => $tree, 'release_key' => 'v1.2.3',
            'built_at' => '2026-01-02T00:00:00.000Z',
        ], $status->getData()['data']['version']);
        self::assertTrue($this->request('GET', 'backups')->getData()['data']['source_identity_known']);
    }

    private function git(array $arguments): string
    {
        $process = proc_open(
            ['git', '-C', $this->root, '-c', 'user.name=Ops Fixture', '-c', 'user.email=ops@example.test',
                '-c', 'commit.gpgsign=false', '-c', 'tag.gpgSign=false', '-c', 'core.hooksPath=/dev/null', ...$arguments],
            [1 => ['pipe', 'w'], 2 => STDERR], $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process));
        return trim($output);
    }

    private function request(string $method, string $action, array $post = []): Response
    {
        $request = (new Request())->withServer(['REQUEST_METHOD' => $method])
            ->withHeader(['Idempotency-Key' => 'ops-runtime-identity-fixture'])
            ->withPost($post);
        $request->setPathinfo('v1/platform-ops/' . $action);
        $this->app->instance('request', $request);
        $store = new ExecutionContextStore();
        $this->app->instance(CurrentExecutionContext::class, new CurrentExecutionContext($store));
        $context = PlatformContext::fromValidatedSession(
            new ValidatedPlatformSession(1, 'ops-fixture', 1, 1, 'platform-web', new DateTimeImmutable('2031-01-01T00:00:00Z')),
            'ops-runtime-identity-fixture',
        );
        // Supply a validated fixture session while dispatching the actual Platform routes.
        $this->app->instance(PlatformLoginMiddleware::class, new class ($store, $context) {
            public function __construct(private ExecutionContextStore $store, private PlatformContext $context) {}
            public function handle(Request $request, Closure $next): Response
            {
                $context = new PlatformExecutionContext(
                    PlatformOperatorContext::fromValidatedPlatformSession($this->context),
                    'http.platform.ops-runtime-identity',
                );
                return $this->store->runHttp($context, static fn() => $next($request));
            }
        });
        $this->app->instance(PlatformPermissionMiddleware::class, new class ($this->app->make(PlatformPermissionChecker::class), $context) {
            public function __construct(private PlatformPermissionChecker $permissions, private PlatformContext $context) {}
            public function handle(Request $request, Closure $next, string $permission): Response
            {
                TestCase::assertTrue($this->permissions->allows($this->context, $permission));
                return $next($request);
            }
        });
        $route = new \think\Route($this->app);
        $this->app->instance('route', $route);
        $this->app->instance('middleware', new \think\Middleware($this->app));
        return $route->dispatch($request, static function (): void {
            $peanutRouteApplication = 'platform';
            require dirname(__DIR__, 3) . '/route/platform.php';
        });
    }
}
