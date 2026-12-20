<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ops\Infrastructure;

use app\common\contract\module\ModuleQualification;
use PeanutAdmin\Modules\Ops\Service\PlatformUpgradeReadinessService;
use app\common\module\ModuleMigrationRun;
use app\common\value\installation\ServerReleaseIdentity;
use PeanutAdmin\Kernel\Context\PlatformContext;
use PeanutAdmin\Modules\Ops\Domain\Status\OpsStatusSnapshot;
use PeanutAdmin\Modules\Ops\Domain\Status\RuntimeStatusProvider;
use PeanutAdmin\Modules\Ops\Domain\Application\OpsConsoleException;
use app\platform\infrastructure\module\ThinkPhpModuleGovernanceProvider;
use Throwable;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;

/** Application-owned runtime evidence provider for the Core Ops status contract. */
final readonly class ApplicationRuntimeStatusProvider implements RuntimeStatusProvider
{
    public function __construct(
        private string $projectRoot,
        private PlatformUpgradeReadinessService $readiness,
        private ThinkPhpModuleGovernanceProvider $moduleGovernance,
    ) {}

    public function snapshot(PlatformContext $context): OpsStatusSnapshot
    {
        $runtime = $this->runtimeEvidence();
        $readiness = $this->readiness->snapshot($context, $runtime);
        $backup = is_array($readiness['backup']['latest_verified'] ?? null)
            ? $readiness['backup']['latest_verified']
            : null;

        return new OpsStatusSnapshot(
            $runtime['health'],
            $runtime['checks'],
            $runtime['identity']['commit'],
            $runtime['identity']['tree'],
            $runtime['identity']['release_key'],
            $runtime['identity']['built_at'],
            $runtime['migrations']['applied'],
            $runtime['migrations']['target'],
            $runtime['migrations']['pending'],
            $runtime['migrations']['digest'],
            $runtime['migrations']['drift'],
            $readiness['state'],
            $readiness['code'],
            $runtime['identity']['commit'],
            null,
            $runtime['identity']['repository_clean'],
            $backup !== null,
            ($backup['source_matches_runtime'] ?? false) === true,
        );
    }

    /** @return array<string,mixed> */
    public function upgradeReadiness(PlatformContext $context): array
    {
        return $this->readiness->snapshot($context, is_file($this->projectRoot . '/production.json') ? [] : $this->runtimeEvidence());
    }

    public function runtimeCommit(): string
    {
        return $this->runtimeIdentity()['commit'] ?? throw OpsConsoleException::sourceIdentityUnknown();
    }

    /**
     * @return array{
     *   health:string,
     *   checks:list<array{key:string,status:string,critical:bool,latency_ms:float}>,
     *   identity:array{commit:?string,tree:?string,release_key:?string,built_at:string,repository_clean:?bool},
     *   migrations:array{applied:int,target:int,pending:int,digest:string,drift:bool,files:array<string,string>}
     * }
     */
    private function runtimeEvidence(): array
    {
        $identity = $this->runtimeIdentity();
        $checks = [];

        [$databaseStatus, $databaseLatency] = $this->probe(function (): void {
            $result = Db::query('SELECT 1 AS healthy'); // @phpstan-ignore peanut.rawDbQuery (The scalar health probe selects a constant and accesses no table.)
            if ((int) ($result[0]['healthy'] ?? 0) !== 1) {
                throw new \RuntimeException('database probe failed');
            }
        });
        $checks[] = $this->check('database.connection', $databaseStatus, true, $databaseLatency);

        $moduleStarted = hrtime(true);
        try {
            $installed = $this->moduleGovernance->qualification()->installedModules();
        } catch (Throwable) {
            $installed = null;
        }
        $moduleLatency = $this->elapsedMilliseconds($moduleStarted);

        // Both probes refer to the same verified deployment; only the migration probe reads the ledger.
        $migrationStarted = hrtime(true);
        if ($installed === null) {
            $migrations = $this->unavailableMigrationState([]);
        } else {
            $expected = [];
            try {
                $expected = $this->expectedMigrations($installed);
                $migrations = $this->migrationState($expected);
            } catch (Throwable) {
                $migrations = $this->unavailableMigrationState($expected);
            }
        }
        $checks[] = $this->check(
            'database.migrations',
            !$migrations['drift'] && $migrations['pending'] === 0 ? 'up' : 'down',
            true,
            $this->elapsedMilliseconds($migrationStarted),
        );
        $checks[] = $this->check('module.catalog', $installed !== null ? 'up' : 'down', true, $moduleLatency);

        [$cacheStatus, $cacheLatency] = $this->probe(static function (): void {
            Cache::get('application:v1:ops-readonly-health');
        });
        $checks[] = $this->check('cache.read', $cacheStatus, false, $cacheLatency);

        [$storageStatus, $storageLatency] = $this->probe(function (): void {
            // The HTTP program tree is read-only; only these mounted runtime
            // directories are expected to be writable by the worker.
            foreach ([
                'server/runtime/cache', 'server/runtime/log', 'server/runtime/session',
                'server/runtime/temp', 'server/runtime/storage', 'server/runtime/generator',
                'server/runtime/file', 'server/storage/public', 'server/storage/private',
            ] as $relative) {
                $path = $this->projectRoot . '/' . $relative;
                if (!is_dir($path) || !is_readable($path) || !is_writable($path)) {
                    throw new \RuntimeException('runtime storage unavailable');
                }
            }
        });
        $checks[] = $this->check('storage.runtime', $storageStatus, true, $storageLatency);

        $criticalDown = false;
        $anyDown = false;
        foreach ($checks as $check) {
            $isDown = $check['status'] === 'down';
            $anyDown = $anyDown || $isDown;
            $criticalDown = $criticalDown || ($isDown && $check['critical']);
        }
        $health = $criticalDown ? 'unhealthy' : ($anyDown ? 'degraded' : 'healthy');

        return [
            'health' => $health,
            'checks' => $checks,
            'identity' => $identity,
            'migrations' => $migrations,
        ];
    }

    /** @return array{commit:?string,tree:?string,release_key:?string,built_at:string,repository_clean:?bool} */
    private function runtimeIdentity(): array
    {
        $manifest = $this->projectRoot . '/production.json';
        if (is_file($manifest)) {
            $release = json_decode(file_get_contents($manifest), true, 16, JSON_THROW_ON_ERROR);
            return ['commit'=>null, 'tree'=>null, 'release_key'=>$release['version'],
                'built_at'=>$this->builtAt($manifest), 'repository_clean'=>null];
        }
        if ($this->serverReleaseAvailable()) {
            $identity = ServerReleaseIdentity::resolve($this->projectRoot . '/server');
            $source = $identity->runtimeSourceIdentity();
            $versions = $identity->versions();
            $releaseVersion = (string) ($versions['release_sequence_version'] ?? '');
            return [
                'commit' => $this->commit($source['commit']),
                'tree' => $this->commit($source['tree']),
                // A server release identity binds the version and source bytes but
                // does not by itself prove that an immutable public Git tag exists.
                'release_key' => preg_match('/^(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)$/D', $releaseVersion) === 1
                    ? 'v' . $releaseVersion
                    : null,
                'built_at' => $this->builtAt($this->projectRoot . '/server/.peanut/release-identity.json'),
                'repository_clean' => true,
            ];
        }

        $gitPath = $this->projectRoot . '/.git';
        $hasGit = file_exists($gitPath) || is_link($gitPath);
        $receiptPath = $this->projectRoot . '/DEPLOYMENT_RECEIPT.json';
        if (!$hasGit && !file_exists($receiptPath) && !is_link($receiptPath)) {
            $lockPath = $this->projectRoot . '/server/composer.lock';
            if (!is_file($lockPath)) {
                throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
            }
            return [
                'commit' => null,
                'tree' => null,
                'release_key' => null,
                'built_at' => $this->builtAt($lockPath),
                'repository_clean' => null,
            ];
        }

        $metadata = $this->releaseMetadata();
        if ($hasGit) {
            if (!is_readable($gitPath) || $this->git(['rev-parse', '--show-toplevel']) !== realpath($this->projectRoot)) {
                throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
            }
            $commit = $this->git(['rev-parse', 'HEAD']);
            $tree = $this->git(['rev-parse', 'HEAD^{tree}']);
            // The fixed deployment-staged target is operational evidence, not
            // application source. Every other tracked/untracked change remains
            // part of the repository-clean upgrade gate.
            $clean = $this->git([
                'status', '--porcelain', '--untracked-files=all', '--', '.',
                ':(exclude).peanut/upgrade-target',
                ':(exclude).peanut/upgrade-target/**',
            ]) === '';
            $releaseKey = $this->exactReleaseKey($metadata, $commit);

            return [
                'commit' => $this->commit($commit),
                'tree' => $this->commit($tree),
                'release_key' => $releaseKey,
                'built_at' => $this->builtAt($this->projectRoot . '/server/composer.lock'),
                'repository_clean' => $clean,
            ];
        }

        $receipt = $this->deploymentReceipt($metadata);
        $release = $receipt['release'];
        return [
            'commit' => $this->commit((string) $release['commit']),
            'tree' => $this->commit((string) $release['tree']),
            'release_key' => $receipt['overlay'] === null ? $release['tag'] : null,
            'built_at' => $this->builtAt($this->deploymentReceiptPath()),
            'repository_clean' => $receipt['overlay'] === null,
        ];
    }

    /** @param array<string,mixed> $metadata */
    private function exactReleaseKey(array $metadata, string $commit): ?string
    {
        $releaseKey = $this->releaseKey($metadata);
        if ($releaseKey === null) {
            return null;
        }
        try {
            return $this->git(['cat-file', '-t', $releaseKey]) === 'tag'
                && hash_equals($commit, $this->git(['rev-parse', $releaseKey . '^{commit}']))
                ? $releaseKey
                : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string,mixed> $metadata @return array<string,mixed> */
    private function deploymentReceipt(array $metadata): array
    {
        $raw = file_get_contents($this->deploymentReceiptPath());
        $receipt = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;
        if (is_array($receipt) && ($receipt['protocol'] ?? null) === 'peanut.product-git-deployment.v1') {
            $path = $this->deploymentReceiptPath();
            $stat = stat($path);
            if (!in_array(realpath($this->projectRoot), ['/', '/run/peanut-owner'], true)
                || $stat === false || $stat['uid'] !== 0 || $stat['nlink'] !== 1 || ($stat['mode'] & 0777) !== 0444
                || array_keys($receipt) !== ['protocol', 'target', 'application', 'edition', 'compose_project', 'release']
                || $receipt['target'] !== 'production'
                || !is_string($receipt['application']) || $receipt['application'] !== ($metadata['application_identity'] ?? null)
                || !in_array($receipt['edition'], ['multi-tenant', 'standalone'], true)
                || $receipt['edition'] !== Config::get('deployment.mode')
                || !is_string($receipt['compose_project']) || preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/D', $receipt['compose_project']) !== 1
                || !is_array($receipt['release']) || array_keys($receipt['release']) !== ['tag', 'commit', 'tree']
                || !is_string($metadata['instance_version'] ?? null)
                || ($receipt['release']['tag'] !== null && ($receipt['release']['tag'] !== 'v' . $metadata['instance_version']
                    || $receipt['release']['tag'] !== $this->releaseKey($metadata)))
                || !is_string($receipt['release']['commit']) || preg_match('/^[a-f0-9]{40}$/D', $receipt['release']['commit']) !== 1
                || !is_string($receipt['release']['tree']) || preg_match('/^[a-f0-9]{40}$/D', $receipt['release']['tree']) !== 1) {
                throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
            }
            return $receipt + ['overlay' => null];
        }
        if (is_array($receipt) && ($receipt['protocol'] ?? null) === 'peanut.product-upgrade-runtime-receipt.v1') {
            if (!$this->validProductUpgradeReceipt($receipt)) {
                throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
            }
            return array_replace($receipt, [
                'release' => [
                    'tag' => 'v' . $receipt['release']['version'],
                    'commit' => $receipt['release']['commit'],
                    'tree' => $receipt['release']['tree'],
                ],
                'overlay' => null,
            ]);
        }
        if (!is_array($receipt)
            || array_keys($receipt) !== [
                'schema_version', 'protocol', 'target', 'edition', 'release',
                'artifact', 'overlay', 'images', 'generated_at',
            ]
            || $receipt['schema_version'] !== 1
            || $receipt['protocol'] !== 'peanut.deployment-receipt.v1'
            || !in_array($receipt['target'], ['production', 'production-candidate'], true)
            || !in_array($receipt['edition'], ['standalone', 'multi-tenant'], true)
            || !is_array($receipt['release'])
            || array_keys($receipt['release']) !== ['tag', 'commit', 'tree']
            || !is_array($receipt['artifact'])
            || array_keys($receipt['artifact']) !== ['kind', 'archive_sha256', 'manifest_sha256']
            || !in_array($receipt['artifact']['kind'], ['source', 'edition', 'upgrade'], true)
            || preg_match('/^[a-f0-9]{64}$/D', (string) $receipt['artifact']['archive_sha256']) !== 1
            || ($receipt['artifact']['kind'] === 'source'
                && $receipt['artifact']['manifest_sha256'] !== null)
            || (in_array($receipt['artifact']['kind'], ['edition', 'upgrade'], true)
                && preg_match('/^[a-f0-9]{64}$/D', (string) $receipt['artifact']['manifest_sha256']) !== 1)
            || !$this->validImageReceipt($receipt['images'])
            || preg_match('/^v(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)$/D', (string) $receipt['release']['tag']) !== 1
            || preg_match('/^[a-f0-9]{40}$/D', (string) $receipt['release']['commit']) !== 1
            || preg_match('/^[a-f0-9]{40}$/D', (string) $receipt['release']['tree']) !== 1
            || $receipt['release']['tag'] !== $this->releaseKey($metadata)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', (string) $receipt['generated_at']) !== 1
            || !$this->validOverlayReceipt($receipt['overlay'], (string) $receipt['target'])) {
            throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
        }
        return $receipt;
    }

    /** @param array<string,mixed> $receipt */
    private function validProductUpgradeReceipt(array $receipt): bool
    {
        return array_keys($receipt) === [
            'schema_version', 'protocol', 'target', 'edition', 'release',
            'upgrade_package', 'images', 'generated_at',
        ]
            && $receipt['schema_version'] === 1
            && in_array($receipt['target'], ['production', 'production-candidate'], true)
            && in_array($receipt['edition'], ['standalone', 'multi-tenant'], true)
            && is_array($receipt['release'])
            && array_keys($receipt['release']) === ['version', 'commit', 'tree']
            && preg_match('/^(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)$/D', (string) $receipt['release']['version']) === 1
            && preg_match('/^[a-f0-9]{40}$/D', (string) $receipt['release']['commit']) === 1
            && preg_match('/^[a-f0-9]{40}$/D', (string) $receipt['release']['tree']) === 1
            && is_array($receipt['upgrade_package'])
            && array_keys($receipt['upgrade_package']) === [
                'candidate', 'plan_sha256', 'inventory_sha256', 'manifest_sha256',
            ]
            && preg_match('/^[A-Za-z0-9._-]{1,128}$/D', (string) $receipt['upgrade_package']['candidate']) === 1
            && preg_match('/^sha256:[a-f0-9]{64}$/D', (string) $receipt['upgrade_package']['plan_sha256']) === 1
            && preg_match('/^sha256:[a-f0-9]{64}$/D', (string) $receipt['upgrade_package']['inventory_sha256']) === 1
            && preg_match('/^sha256:[a-f0-9]{64}$/D', (string) $receipt['upgrade_package']['manifest_sha256']) === 1
            && $this->validImageReceipt($receipt['images'])
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', (string) $receipt['generated_at']) === 1;
    }

    private function validImageReceipt(mixed $images): bool
    {
        if (!is_array($images)) {
            return false;
        }
        $keys = array_keys($images);
        sort($keys, SORT_STRING);
        if (!in_array($keys, [['nginx', 'php'], ['nginx', 'pc', 'php']], true)) {
            return false;
        }
        foreach ($images as $digest) {
            if (!is_string($digest) || preg_match('/^sha256:[a-f0-9]{64}$/D', $digest) !== 1) {
                return false;
            }
        }
        return true;
    }

    private function validOverlayReceipt(mixed $overlay, string $target): bool
    {
        if ($overlay === null) {
            return true;
        }
        return $target === 'production-candidate'
            && is_array($overlay)
            && array_keys($overlay) === ['commit', 'archive_sha256', 'metadata_sha256']
            && preg_match('/^[a-f0-9]{40}$/D', (string) $overlay['commit']) === 1
            && preg_match('/^[a-f0-9]{64}$/D', (string) $overlay['archive_sha256']) === 1
            && preg_match('/^[a-f0-9]{64}$/D', (string) $overlay['metadata_sha256']) === 1;
    }

    private function serverReleaseAvailable(): bool
    {
        $directory = $this->projectRoot . '/server/.peanut';
        if ((file_exists($directory) || is_link($directory)) && (!is_dir($directory) || !is_executable($directory))) {
            throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
        }
        $path = $directory . '/release-identity.json';
        return file_exists($path) || is_link($path);
    }

    private function deploymentReceiptPath(): string
    {
        $path = $this->projectRoot . '/DEPLOYMENT_RECEIPT.json';
        if (!is_file($path) || is_link($path)) {
            throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
        }
        return $path;
    }

    /** @return array<string,mixed> */
    private function releaseMetadata(): array
    {
        $raw = file_get_contents($this->metadataPath());
        $decoded = is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
        }
        return $decoded;
    }

    private function metadataPath(): string
    {
        foreach ([$this->projectRoot . '/RELEASE_METADATA.json', $this->projectRoot . '/legal/RELEASE_METADATA.json'] as $path) {
            if (is_file($path) && !is_link($path)) {
                return $path;
            }
        }
        throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
    }

    /** @param array<string,mixed> $metadata */
    private function releaseKey(array $metadata): ?string
    {
        $version = in_array([
            $metadata['schema_version'] ?? null,
            $metadata['protocol'] ?? null,
        ], [
            [2, 'peanut.release-metadata.v2'],
            [3, 'peanut.release-metadata.v3'],
        ], true)
            ? (string) ($metadata['instance_version'] ?? $metadata['source_product_version'] ?? '')
            : (string) ($metadata['version'] ?? '');
        return preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D', $version) === 1
            ? 'v' . $version
            : null;
    }

    /** @param list<string> $arguments */
    private function git(array $arguments): string
    {
        $pipes = [];
        $process = proc_open(
            ['git', '--no-optional-locks', '-C', $this->projectRoot, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
        }
        $stdout = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || !is_string($stdout)) {
            throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
        }
        return trim($stdout);
    }

    private function commit(string $value): string
    {
        if (preg_match('/^[a-f0-9]{40}$/D', $value) !== 1) {
            throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
        }
        return $value;
    }

    private function builtAt(string $path): string
    {
        $timestamp = filemtime($path);
        if (!is_int($timestamp)) {
            throw new \RuntimeException('OPS_RELEASE_IDENTITY_UNAVAILABLE');
        }
        return gmdate('Y-m-d\TH:i:s', $timestamp) . '.000Z';
    }

    /** @param array<string,array{name:string,sha256:string}> $expected
     * @return array{applied:int,target:int,pending:int,digest:string,drift:bool,files:array<string,string>}
     */
    private function migrationState(array $expected): array
    {
        // ThinkPHP migration uses the configured connection prefix and native ledger.
        // Read it directly: constructing a migration adapter may create the ledger.
        $table = (string) Db::connect()->getConfig('prefix') . (string) Config::get('database.migration_table', 'migrations');
        $actual = Db::table($table)->column('migration_name', 'version'); // @phpstan-ignore peanut.rawDbQuery (The dynamic name is the configured instance migration ledger, not a tenant table.)
        $actualNames = [];
        foreach ($actual as $version => $name) {
            $actualNames[strtolower((string) $name)] = (string) $version;
        }
        $files = [];
        $drift = false;
        foreach ($expected as $version => $source) {
            $files[$version] = $source['sha256'];
            $name = $source['name'];
            if ((isset($actual[$version]) && $actual[$version] !== $name)
                || (isset($actualNames[strtolower($name)]) && $actualNames[strtolower($name)] !== (string) $version)) {
                $drift = true;
            }
        }
        $applied = count(array_intersect_key($expected, $actual));
        return [
            'applied' => $applied,
            'target' => count($expected),
            'pending' => count($expected) - $applied,
            'digest' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            'drift' => $drift,
            'files' => $files,
        ];
    }

    /** Current native migration source versions and their source digests.
     * @param list<ModuleQualification> $installed
     */
    private function expectedMigrations(array $installed): array
    {
        $registry = $this->moduleGovernance->registry()->compiled();
        $manifests = [];
        foreach ($installed as $module) {
            $manifests[$module->moduleKey] = $registry->requireManifest($module->moduleKey);
        }
        $expected = [];
        foreach (ModuleMigrationRun::sources($manifests, $this->projectRoot . '/server', true) as $source) {
            $expected[$source['migration_key']] = ['name' => $source['name'], 'sha256' => $source['sha256']];
        }
        return $expected;
    }

    /** @param array<string,array{name:string,sha256:string}> $expected
     * @return array{applied:int,target:int,pending:int,digest:string,drift:bool,files:array<string,string>}
     */
    private function unavailableMigrationState(array $expected): array
    {
        $files = array_map(static fn(array $source): string => $source['sha256'], $expected);
        return [
            'applied' => 0,
            'target' => count($expected),
            'pending' => count($expected),
            'digest' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            'drift' => true,
            'files' => $files,
        ];
    }

    /** @return array{string,float} */
    private function probe(callable $probe): array
    {
        $started = hrtime(true);
        try {
            $probe();
            return ['up', $this->elapsedMilliseconds($started)];
        } catch (Throwable) {
            return ['down', $this->elapsedMilliseconds($started)];
        }
    }

    /** @return array{key:string,status:string,critical:bool,latency_ms:float} */
    private function check(string $key, string $status, bool $critical, float $latency): array
    {
        return ['key' => $key, 'status' => $status, 'critical' => $critical, 'latency_ms' => $latency];
    }

    private function elapsedMilliseconds(int $started): float
    {
        return min(60000.0, max(0.0, round((hrtime(true) - $started) / 1_000_000, 3)));
    }
}
