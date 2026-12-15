<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\contract\authorization\AdminAuthorizationQuery;
use app\common\dto\authorization\AdminPrincipal;
use app\common\dto\authorization\PermissionDecision;
use app\common\execution\AdminExecutionContext;
use app\common\execution\CurrentExecutionContext;
use app\common\execution\ExecutionContextStore;
use app\common\model\TenantOwnedModel;
use app\common\tenancy\MultiTenantDataScopePolicy;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Auth\ValidatedTenantSession;
use PeanutAdmin\Kernel\Module\ModuleInstallationRecord;
use PeanutAdmin\Kernel\Module\ModuleRuntimeRepository;
use PeanutAdmin\Kernel\Module\TenantModuleRecord;
use PeanutAdmin\Modules\File\Service\FileAdministrationService;
use PeanutAdmin\Modules\File\Service\FileAuthorizationService;
use PeanutAdmin\Modules\File\Service\FileDocumentReferenceRegistry;
use PeanutAdmin\Modules\File\Service\Storage\StorageService;
use PeanutAdmin\Modules\Identity\Contract\TenantSessionAccess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use think\App;
use think\Model;

final class FileDeleteStorageFailureRecoveryTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeleteRestoresSoftDeletedRowWhenStorageDeleteFailsAndBlocksCategoryDelete(): void
    {
        require_once dirname(__DIR__) . '/Support/ThinkPhpTestConnection.php';
        require_once dirname(__DIR__, 2) . '/vendor/topthink/framework/src/helper.php';

        $tmpDir = sys_get_temp_dir() . '/file-delete-recovery-' . bin2hex(random_bytes(6));
        $app = new App($tmpDir);
        $app->config->set([
            'default' => 'file',
            'channels' => [
                'file' => [
                    'type' => 'File',
                    'path' => $tmpDir . '/log',
                ],
            ],
        ], 'log');
        $pdo = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        \ThinkPhpTestConnection::fromPdo($pdo);
        $pdo->exec("
            CREATE TABLE pa_file (
                id INTEGER PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                cid INTEGER NOT NULL DEFAULT 0,
                name TEXT,
                file_key TEXT NOT NULL,
                update_time INTEGER,
                delete_time INTEGER
            );
            CREATE TABLE pa_file_cate (
                id INTEGER PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                pid INTEGER NOT NULL DEFAULT 0,
                type INTEGER NOT NULL DEFAULT 10,
                name TEXT,
                update_time INTEGER,
                delete_time INTEGER
            );
            CREATE TABLE pa_file_object (
                id INTEGER PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                file_key TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'ready',
                delete_time INTEGER
            );
            INSERT INTO pa_file_cate (id, tenant_id, pid, type, name) VALUES
                (10, 101, 0, 10, 'alpha-cate');
            INSERT INTO pa_file (id, tenant_id, cid, name, file_key) VALUES
                (2, 101, 0, 'fail-file', 'tenant-101/fail.png'),
                (3, 101, 10, 'cate-fail-file', 'tenant-101/cate-fail.png'),
                (4, 202, 0, 'other-tenant', 'tenant-202/other.png');
        ");

        $store = new ExecutionContextStore();
        $current = new CurrentExecutionContext($store);
        $scope = new MultiTenantDataScopePolicy($current);
        Model::maker(static function (Model $model) use ($scope): void {
            if ($model instanceof TenantOwnedModel) {
                $model->setDataScopePolicy($scope);
            }
        });

        $sessions = $this->createStub(TenantSessionAccess::class);
        $sessions->method('revalidateSession')->willReturnCallback(static fn() => $current->tenantAdmin());
        $sessions->method('revalidateManagementSession')->willReturnCallback(static fn() => [
            'context' => $current->tenantAdmin(),
            'active_credential' => true,
        ]);

        $authorization = $this->createStub(AdminAuthorizationQuery::class);
        $authorization->method('principal')->willReturnCallback(static fn(TenantContext $actor) => AdminPrincipal::fromArray([
            'id' => $actor->memberId,
            'tenant_id' => $actor->tenantId,
            'account_id' => $actor->accountId,
            'authorization_revision' => 1,
        ]));
        $allowed = ['peanut.file.manage', 'peanut.file.delete', 'peanut.file.category.delete'];
        $decision = static fn(string $key) => in_array($key, $allowed, true)
            ? PermissionDecision::allow($key)
            : PermissionDecision::deny($key, 'NOT_GRANTED');
        $authorization->method('decide')->willReturnCallback(static fn($actor, $principal, string $key) => $decision($key));
        $authorization->method('decisions')->willReturnCallback(static function (TenantContext $actor, array $keys) use ($decision): array {
            $decisions = [];
            foreach ($keys as $key) {
                $decisions[$key] = $decision($key);
            }
            return $decisions;
        });

        $modules = $this->createStub(ModuleRuntimeRepository::class);
        $modules->method('installation')->willReturn(new ModuleInstallationRecord('peanut.file', '1.0', 'active', 1, str_repeat('a', 64)));
        $modules->method('tenantModule')->willReturnCallback(static fn(int $tenant, string $key) => new TenantModuleRecord($tenant, $key, 'enabled', null, null, 1));
        $access = new FileAuthorizationService($authorization, $sessions, $modules, $store, new FileDocumentReferenceRegistry($app, null));

        $storage = (new \ReflectionClass(StorageService::class))->newInstanceWithoutConstructor();
        $files = new FileAdministrationService($storage, $current, $access);
        $actor = TenantContext::fromValidatedSession(new ValidatedTenantSession(
            101,
            'file-delete-101',
            101,
            101,
            101,
            'admin-web',
            new \DateTimeImmutable('2031-01-01T00:00:00Z'),
            1,
            1,
        ), 'delete-test-101');

        $result = $store->run(
            new AdminExecutionContext($actor, 'file.delete.test'),
            static fn() => $files->delete([2]),
        );

        self::assertSame(['files_deleted' => 0, 'storage_deleted' => 0], $result);
        $rows = $pdo->query('SELECT id, delete_time FROM pa_file ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertNull($rows[2], 'File whose storage deletion failed must be restored for retry');
        self::assertNull($rows[4], 'Other tenant file must remain untouched');

        try {
            $store->run(
                new AdminExecutionContext($actor, 'file.category.delete.test'),
                static fn() => $files->deleteCategory(10),
            );
            self::fail('Category deletion should fail when contained file storage deletion fails');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('外部存储删除失败', $error->getMessage());
        }

        $cateDeleteTime = $pdo->query('SELECT delete_time FROM pa_file_cate WHERE id = 10')->fetchColumn();
        $cateFileDeleteTime = $pdo->query('SELECT delete_time FROM pa_file WHERE id = 3')->fetchColumn();
        self::assertNull($cateDeleteTime, 'Category must not be soft-deleted when file storage deletion fails');
        self::assertNull($cateFileDeleteTime, 'File under category must be restored when storage deletion fails');
    }
}
