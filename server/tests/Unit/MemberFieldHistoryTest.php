<?php

declare(strict_types=1);

namespace tests\Unit;

use app\common\contract\idempotency\IdempotentCommandExecutor;
use app\common\execution\AdminExecutionContext;
use app\common\execution\CurrentExecutionContext;
use app\common\execution\ExecutionContextStore;
use app\common\model\TenantOwnedModel;
use app\common\services\audit\AuditContractHost;
use app\common\services\XlsxExportService;
use app\common\tenancy\MultiTenantDataScopePolicy;
use DateTimeImmutable;
use PDO;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Auth\ValidatedTenantSession;
use PeanutAdmin\Modules\File\Contract\FileReferences;
use PeanutAdmin\Modules\Member\Contract\MemberBalanceCommands;
use PeanutAdmin\Modules\Member\Contract\MemberTagCommands;
use PeanutAdmin\Modules\Member\Service\MemberAdministrationService;
use PeanutAdmin\Modules\Member\Service\MemberProfileContractService;
use PeanutAdmin\Modules\Member\Service\MemberQueryService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use think\App;
use think\Model;

final class MemberFieldHistoryTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAdminChangesAndDetailHistoryAreScopedAndAtomic(): void
    {
        require_once dirname(__DIR__) . '/Support/ThinkPhpTestConnection.php';
        require_once dirname(__DIR__, 2) . '/vendor/topthink/framework/src/helper.php';
        $app = new App(sys_get_temp_dir() . '/member-history-unit');
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn(int $precision): string => '2026-12-15 00:00:00.000', 1);
        \ThinkPhpTestConnection::fromPdo($pdo);
        $pdo->exec(<<<'SQL'
            CREATE TABLE pa_member (id INTEGER PRIMARY KEY, tenant_id INTEGER, sn TEXT, account TEXT, nickname TEXT, avatar TEXT, real_name TEXT, sex INTEGER, mobile TEXT, create_time INTEGER, login_time INTEGER, channel INTEGER, user_money REAL, status INTEGER, delete_time INTEGER, update_time INTEGER);
            INSERT INTO pa_member VALUES (42,1,'M1','account','Old','', 'Old Name',0,'',0,0,1,0,1,NULL,0),(43,2,'M2','foreign','Foreign','','Foreign',0,'',0,0,1,0,1,NULL,0);
            CREATE TABLE pa_tenant_member (id INTEGER, tenant_id INTEGER, display_name TEXT);
            INSERT INTO pa_tenant_member VALUES (3,1,'Operator Alice'),(3,2,'Foreign name');
            CREATE TABLE pa_tenant_audit_event (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, event_type TEXT, action TEXT, outcome TEXT, reason_code TEXT, actor_tenant_id INTEGER, actor_tenant_member_id INTEGER, actor_account_id INTEGER, actor_platform_operator_id INTEGER, actor_type TEXT, target_resource_type TEXT COLLATE NOCASE, target_resource_id TEXT COLLATE NOCASE, boundary_target_type TEXT, boundary_target_id TEXT, target_count INTEGER, target_set_digest TEXT, authorization_basis_json TEXT, request_id TEXT, operation_id TEXT, ip_address TEXT, user_agent_hash TEXT, before_json TEXT, after_json TEXT, metadata_json TEXT, occurred_at TEXT);
            SQL);
        $contexts = new ExecutionContextStore();
        $current = new CurrentExecutionContext($contexts);
        $app->instance(CurrentExecutionContext::class, $current);
        $app->instance(AuditContractHost::class, new AuditContractHost(null));
        $scope = new MultiTenantDataScopePolicy($current);
        Model::maker(static function (Model $model) use ($scope): void {
            if ($model instanceof TenantOwnedModel) {
                $model->setDataScopePolicy($scope);
            }
        });
        $profile = new MemberProfileContractService();
        $service = new MemberAdministrationService($current, $this->createStub(XlsxExportService::class),
            new MemberQueryService($current), $profile, $this->createStub(MemberTagCommands::class),
            $this->createStub(MemberBalanceCommands::class), $this->createStub(IdempotentCommandExecutor::class),
            $this->createStub(FileReferences::class));
        $context = TenantContext::fromValidatedSession(
            new ValidatedTenantSession(1, 'session', 1, 2, 3, 'web', new DateTimeImmutable(), 1, 1), 'member-history-unit',
        );
        $contexts->run(new AdminExecutionContext($context, 'member.history.unit', []), function () use ($profile, $service, $context, $pdo): void {
            $profile->updateAdminField($context, 42, 'real_name', 'New Name');
            $profile->updateAdminField($context, 42, 'real_name', 'New Name');
            $profile->updateAdminMember($context, 42, ['nickname' => 'New', 'sex' => 1], null);
            $detail = $service->memberDetail(42);
            self::assertSame('New Name', $detail['real_name']);
            self::assertSame('New', $detail['nickname']);
            self::assertCount(2, $detail['audit_history']);
            self::assertSame('Old Name', $detail['audit_history'][1]['before']['real_name']);
            self::assertSame('New Name', $detail['audit_history'][1]['after']['real_name']);
            self::assertSame(3, $detail['audit_history'][1]['actor_member_id']);
            self::assertSame('Operator Alice', $detail['audit_history'][1]['actor_name']);
            self::assertSame(1, $detail['audit_history'][0]['after']['sex']);
            self::assertSame([], $service->memberDetail(43));
            $pdo->exec("CREATE TRIGGER fail_audit BEFORE INSERT ON pa_tenant_audit_event BEGIN SELECT RAISE(ABORT, 'audit_write_failed'); END");
            try {
                $profile->updateAdminField($context, 42, 'real_name', 'Rollback');
                self::fail('Expected audit write failure');
            } catch (\think\db\exception\PDOException $failure) {
                self::assertStringContainsString('audit_write_failed', $failure->getMessage());
            }
            self::assertSame('New Name', $service->memberDetail(42)['real_name']);
        });
    }
}
