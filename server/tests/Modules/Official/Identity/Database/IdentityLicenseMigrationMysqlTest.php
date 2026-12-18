<?php

declare(strict_types=1);

use app\common\module\ModuleMigrationRun;
use PeanutAdmin\Kernel\Module\CompiledModuleRegistry;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

function requireMigrationFact(bool $matches, string $message): void
{
    if (!$matches) {
        throw new UnexpectedValueException($message);
    }
}

try {
    $server = dirname(__DIR__, 5);
    $mode = $argv[1] ?? '';
    requireMigrationFact(in_array($mode, ['fresh', 'upgrade'], true), 'Select fresh or upgrade.');
    $schema = 'peanut_identity_migration_' . $mode;
    requireMigrationFact(getenv('PEANUT_SERVER_ENV_FILE') === $server . '/.env.ci-' . $mode,
        'The selected mode requires its dedicated CI environment file.');

    require_once $server . '/database/install.php';
    $app = ensureThinkPhpApplication($server);
    $connection = Db::connect();
    requireMigrationFact($connection->getConfig('type') === 'mysql' && $connection->getConfig('hostname') === '127.0.0.1'
        && $connection->getConfig('database') === $schema && $connection->getConfig('prefix') === 'pa_',
        'Expected the dedicated loopback MySQL CI schema with the pa_ prefix.');
    $connection->query('SELECT 1', [], true);
    $pdo = $connection->getPdo();
    requireMigrationFact($pdo instanceof PDO && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql',
        'The native connection must be MySQL.');
    [$actualSchema, $mysqlVersion] = $pdo->query('SELECT DATABASE(), VERSION()')->fetch(PDO::FETCH_NUM);
    requireMigrationFact($actualSchema === $schema && str_starts_with($mysqlVersion, '8.4.'),
        'The MySQL 8.4 service must be connected to the selected CI schema.');
    requireMigrationFact((int) $pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn() === 0,
        'This test requires a newly allocated empty schema.');

    $identity = $app->make(CompiledModuleRegistry::class)->requireManifest('peanut.identity');
    $versions = [
        20261101010001 => 'InitialIdentitySchema',
        20261201010001 => 'EstablishIdentityAuthorizationSchema',
        20261202010001 => 'TrackAuthoredNodeCapabilities',
    ];
    $readLedger = static fn(): array => $pdo->query(
        'SELECT version,migration_name FROM pa_migrations ORDER BY version',
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    if ($mode === 'fresh') {
        $result = installFreshDatabase($server, installationCredentialsFromEnvironment(), null);
        requireMigrationFact($result['database'] === $schema && $result['migration'] === 'native'
            && $result['configs'] > 0 && $result['owner_member_id'] > 0,
            'Fresh install must complete native migrations, seed configuration and create the owner.');
    } else {
        $sources = ModuleMigrationRun::sources(['peanut.identity' => $identity], $server);
        $run = static function (array $arguments = []) use ($app, $sources): void {
            $migration = new ModuleMigrationRun($sources);
            $migration->setApp($app);
            requireMigrationFact($migration->run(new Input($arguments), new Output('buffer')) === 0,
                'The scoped native Identity runner must succeed.');
        };
        $run(['--target=20261101010001']);
        requireMigrationFact($readLedger() === [20261101010001 => 'InitialIdentitySchema'],
            'The existing database must have only the original Identity migration recorded.');

        // Recreate the prior one-license-per-tenant contract before inserting history.
        $pdo->exec('ALTER TABLE pa_tenant_license ADD UNIQUE INDEX uk_tenant_license (tenant_id), DROP INDEX idx_tenant_license_tenant');
        $pdo->exec("INSERT INTO pa_tenant (id,code,name,display_name,status,created_at,updated_at)
            VALUES (11,'history-a','A','A','active',NOW(3),NOW(3)),(12,'history-b','B','B','active',NOW(3),NOW(3))");
        $pdo->exec("INSERT INTO pa_plan (id,code,name,created_at,updated_at)
            VALUES (21,'history-plan','Historical plan',NOW(3),NOW(3)),(22,'next-plan','Next plan',NOW(3),NOW(3))");
        $pdo->exec("INSERT INTO pa_tenant_license (id,tenant_id,plan_id,status,effective_at,revision,created_at,updated_at)
            VALUES (31,11,21,'active','2025-01-01',3,NOW(3),NOW(3)),(32,12,21,'suspended','2025-01-01',7,NOW(3),NOW(3))");
        $licenses = static fn(): array => $pdo->query('SELECT * FROM pa_tenant_license ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $historical = $licenses();
        $run(['--target=20261201010001']);
        $beforeFailureLedger = $readLedger();
        requireMigrationFact($beforeFailureLedger === array_slice($versions, 0, 2, true),
            'The earlier forward migration must be committed before the recovery test.');

        // Only the already admitted, empty-at-entry loopback CI fixture is mutated.
        // Reproduce an inconsistent legacy menu that cannot satisfy the next CHECK.
        $pdo->exec('ALTER TABLE pa_system_menu DROP CHECK chk_menu_page');
        $pdo->exec("INSERT INTO pa_system_menu (`key`,module_key,source,scope,type,name,client_keys_json,manifest_digest,created_at,updated_at)
            VALUES ('ci.recovery.invalid-menu','peanut.identity','module','platform','page','Synthetic recovery fixture','[]',REPEAT('0',64),NOW(3),NOW(3))");
        $fixtureMenu = static fn(): array => $pdo->query("SELECT * FROM pa_system_menu WHERE `key`='ci.recovery.invalid-menu'")->fetch(PDO::FETCH_ASSOC);
        $beforeFailureMenu = $fixtureMenu();
        $expectedFailure = false;
        try {
            $run();
        } catch (Throwable $failure) {
            do {
                if ($failure instanceof PDOException && (int) ($failure->errorInfo[1] ?? 0) === 3819
                    && str_contains($failure->getMessage(), 'chk_menu_page_node_access')) {
                    $expectedFailure = true;
                }
                $failure = $failure->getPrevious();
            } while ($failure !== null);
        }
        requireMigrationFact($expectedFailure, 'The real MySQL CHECK must reject the synthetic incompatible legacy row.');
        requireMigrationFact($readLedger() === $beforeFailureLedger && $licenses() === $historical
            && $fixtureMenu() === $beforeFailureMenu,
            'The failed migration must not be recorded or discard historical or incompatible rows.');
        // Correct the sole synthetic data incompatibility, preserving the original row identity.
        $pdo->exec("UPDATE pa_system_menu SET type='group' WHERE `key`='ci.recovery.invalid-menu' AND type='page'");
        $repairedMenu = $fixtureMenu();
        requireMigrationFact($repairedMenu === array_replace($beforeFailureMenu, ['type' => 'group']),
            'Recovery must change only the fixture incompatibility.');
        $run(['--target=20261202010001']);
        requireMigrationFact($licenses() === $historical, 'The upgrade must preserve both historical license rows.');
        requireMigrationFact($fixtureMenu() === $repairedMenu && $readLedger() === $versions,
            'Retry must preserve the corrected row and record the failed migration exactly once.');
        echo "Identity native CHECK failure and forward recovery PASS on isolated MySQL 8.4\n";
        // Continue all later migrations through their normal native ordering.
        $run();
        $pdo->exec("INSERT INTO pa_tenant_license (tenant_id,plan_id,status,effective_at,created_at,updated_at)
            VALUES (11,22,'active','2026-01-01',NOW(3),NOW(3))");
        requireMigrationFact((int) $pdo->query('SELECT COUNT(*) FROM pa_tenant_license WHERE tenant_id=11')->fetchColumn() === 2,
            'The upgraded schema must accept a second license for the same tenant.');
        $allRows = $licenses();
        $ledger = $pdo->query('SELECT * FROM pa_migrations ORDER BY version')->fetchAll(PDO::FETCH_ASSOC);
        $run();
        requireMigrationFact($licenses() === $allRows && $pdo->query('SELECT * FROM pa_migrations ORDER BY version')->fetchAll(PDO::FETCH_ASSOC) === $ledger,
            'Re-entering the scoped migration must preserve all licenses and ledger records.');
    }

    requireMigrationFact(array_intersect_key($readLedger(), $versions) === $versions,
        'The native ledger must contain the original and both forward Identity migrations.');
    $indexes = $pdo->query('SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'pa_tenant_license\'
        AND INDEX_NAME IN (\'uk_tenant_license\',\'idx_tenant_license_tenant\') ORDER BY SEQ_IN_INDEX')->fetchAll(PDO::FETCH_ASSOC);
    requireMigrationFact(array_column($indexes, 'INDEX_NAME') === ['idx_tenant_license_tenant', 'idx_tenant_license_tenant']
        && array_map('intval', array_column($indexes, 'NON_UNIQUE')) === [1, 1]
        && array_column($indexes, 'COLUMN_NAME') === ['tenant_id', 'id'], 'The scoped nonunique license index must replace the legacy unique index.');
    requireMigrationFact((int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='pa_tenant_node_capability' AND COLUMN_NAME='is_authored'")->fetchColumn() === 1,
        'The node capability migration must install its ownership column.');
    requireMigrationFact((int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()
        AND TABLE_NAME='pa_system_menu' AND CONSTRAINT_NAME='chk_menu_page_node_access' AND CONSTRAINT_TYPE='CHECK'")->fetchColumn() === 1,
        'The node capability migration must install the page access check.');

    echo 'Identity ' . $identity->data['version'] . " {$mode} migration PASS on MySQL {$mysqlVersion}\n";
} catch (Throwable $error) {
    do {
        $diagnostic = $error::class . ' at ' . basename($error->getFile()) . ':' . $error->getLine();
        if ($error->getFile() === __FILE__ && $error instanceof UnexpectedValueException) {
            $diagnostic .= ' ' . $error->getMessage();
        } elseif ($error instanceof PDOException && isset($error->errorInfo[0], $error->errorInfo[1])) {
            $diagnostic .= sprintf(' SQLSTATE %s, driver %d', $error->errorInfo[0], $error->errorInfo[1]);
        } elseif (preg_match('/^(?:INSTALL|MODULE|FILE|AUTHZ|SCHEMA)_[A-Z0-9_]{1,90}$/D', $error->getMessage())) {
            $diagnostic .= ' ' . $error->getMessage();
        } elseif (str_starts_with($error->getMessage(), 'Prepare the host storage layout before migrating File database paths.')) {
            $diagnostic .= ' Host storage layout is not ready for the File migration.';
        }
        fwrite(STDERR, $diagnostic . PHP_EOL);
        $error = $error->getPrevious();
    } while ($error !== null);
    exit(1);
}
