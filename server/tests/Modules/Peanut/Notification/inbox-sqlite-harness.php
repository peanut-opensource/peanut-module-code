<?php

declare(strict_types=1);

/** Native notification and signed Task delivery on an isolated SQLite connection. */
require_once dirname(__DIR__, 4) . '/vendor/autoload.php';
require_once dirname(__DIR__, 4) . '/vendor/topthink/framework/src/helper.php';
require_once dirname(__DIR__) . '/Task/TaskResourceKeyCompatibilitySupport.php';

use PeanutAdmin\Kernel\Async\{JobHandlerAdapter, VerifiedJobEnvelope};
use PeanutAdmin\Kernel\Auth\{TenantContext, ValidatedTenantSession};
use PeanutAdmin\Kernel\Context\{AuthorizationDecision, AuthorizedOperationContext};
use PeanutAdmin\Kernel\Tenancy\TenantScope;
use PeanutAdmin\Kernel\Module\{CompiledModuleRegistry, ManifestDocument, ModuleAvailability};
use PeanutAdmin\Modules\Identity\Contract\TenantSessionAccess;
use PeanutAdmin\Modules\Identity\Module\TenantEntitlementService;
use PeanutAdmin\Modules\Identity\Contract\TenantMemberDirectory;
use PeanutAdmin\Modules\Identity\Contract\Dto\{TenantMemberSummary, TenantSessionSummary};
use PeanutAdmin\Modules\Notification\Contract\{CommittedNotificationProducer, NotificationProducerRegistry, NotificationPublicationIdentity};
use PeanutAdmin\Modules\Notification\Delivery\Package;
use PeanutAdmin\Modules\Notification\Delivery\Application\{NotificationService, RecipientResolver, RecipientSnapshot, TemplateRenderer};
use PeanutAdmin\Modules\Notification\Delivery\Persistence\NotificationStore;
use PeanutAdmin\Modules\Notification\Delivery\Sms\{LocalDevSmsProvider, SmsProvider, SmsProviderException, SmsReceipt, SmsRecipient, SmsRecipientResolver, SmsSendRequest};
use PeanutAdmin\Modules\Notification\Delivery\Task\{ExternalChannels, InboxTaskHandler, NotificationOutboxDispatcher, NotificationTaskWorkerDefinition, OutboxTaskSubmissionProvider, SimulatedTaskHandler, SmsTaskHandler};
use PeanutAdmin\Modules\Notification\Infrastructure\Authorization\NotificationAsyncAuthorization;
use PeanutAdmin\Modules\Task\Contract\TrustedJobPublisher;
use PeanutAdmin\Modules\Task\Job\Execution\{LocalWorker, TaskHandlerRegistry};
use PeanutAdmin\Modules\Task\Job\Submission\TaskSubmissionRegistry;
use PeanutAdmin\Modules\Task\Service\TaskAuthorizationRouter;
use think\facade\Db;

$fixture = new TaskResourceKeyCompatibilityFixture\Fixture();
$pdo = $fixture->db->connect()->getPdo();
$pdo->exec(<<<'SQL'
CREATE TABLE pa_notification_template(id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, template_key TEXT NOT NULL, name TEXT NOT NULL, subject_template TEXT NOT NULL, body_template TEXT NOT NULL, channels_json TEXT NOT NULL, variable_keys_json TEXT NOT NULL, status TEXT NOT NULL, created_by_member_id INTEGER NOT NULL, revision INTEGER NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL);
CREATE TABLE pa_notification_message(id INTEGER PRIMARY KEY AUTOINCREMENT, message_key TEXT NOT NULL, tenant_id INTEGER NOT NULL, template_key TEXT NOT NULL, template_revision INTEGER NOT NULL, recipient_member_id INTEGER NOT NULL, recipient_account_id INTEGER NOT NULL, recipient_display_name TEXT NOT NULL, subject TEXT NOT NULL, body TEXT NOT NULL, status TEXT NOT NULL, inbox_delivered_at TEXT, created_by_member_id INTEGER NOT NULL, revision INTEGER NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, read_at TEXT, archived_at TEXT, producer_key TEXT, producer_event_key TEXT, producer_business_key TEXT, producer_digest TEXT, producer_payload_sha256 TEXT);
CREATE TABLE pa_notification_outbox(id INTEGER PRIMARY KEY AUTOINCREMENT, outbox_key TEXT NOT NULL, tenant_id INTEGER NOT NULL, message_id INTEGER NOT NULL, channel TEXT NOT NULL CHECK (channel IN ('sms','simulated')), recipient_phone_masked TEXT, recipient_phone_digest TEXT, status TEXT NOT NULL, dispatch_job_key TEXT, delivered_at TEXT, revision INTEGER NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, provider_key TEXT, provider_message_key TEXT, provider_receipt_code TEXT, last_error_code TEXT);
CREATE TABLE pa_notification_attachment(id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, message_id INTEGER NOT NULL, file_key TEXT, original_name TEXT, media_type TEXT, size_bytes INTEGER, sha256 TEXT);
CREATE TABLE pa_notification_event(id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, message_id INTEGER NOT NULL, event_key TEXT, actor_member_id INTEGER, metadata_json TEXT, occurred_at TEXT);
CREATE TABLE pa_sms_rate_bucket(id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, bucket_key TEXT NOT NULL, window_seconds INTEGER NOT NULL, window_started_at TEXT NOT NULL, send_count INTEGER NOT NULL, updated_at TEXT NOT NULL);
SQL);
$members = new class implements TenantMemberDirectory {
    private function projection(int $tenantId, int $memberId): ?TenantMemberSummary {
        $account = match ([$tenantId, $memberId]) {
            [101, 501] => 301,
            [101, 503] => 303,
            [202, 502] => 302,
            default => null,
        };
        return $account === null ? null : new TenantMemberSummary($tenantId, $memberId, $account, 'Synthetic Member', 1, 1, 1, 1, 1);
    }
    public function activeMembership(int $tenantId, int $memberId): ?TenantMemberSummary { return $this->projection($tenantId,$memberId); }
    public function activeMembershipCount(int $accountId): int { return in_array($accountId,[301,302,303],true) ? 1 : 0; }
    public function current(TenantContext $context): ?TenantMemberSummary { $m=$this->projection($context->tenantId,$context->memberId);return $m && $m->accountId===$context->accountId ? $m : null; }
    public function activeMember(TenantContext $context,int $memberId): ?TenantMemberSummary {return $this->current($context) ? $this->projection($context->tenantId,$memberId) : null;}
};
$repo = new NotificationStore($members);
$smsRecipient = new SmsRecipient('+12025550123', str_repeat('fixture', 8));
$recipients = new class($smsRecipient) implements RecipientResolver {
    public function __construct(private SmsRecipient $sms) {}
    public function snapshot(TenantContext $context,int $memberId,bool $requiresSms): RecipientSnapshot {
        if ($context->tenantId !== 101 || $memberId !== 501) throw new RuntimeException('Synthetic recipient boundary violation');
        return new RecipientSnapshot(501,301,'Synthetic Member',$requiresSms ? $this->sms->masked : null,$requiresSms ? $this->sms->digest : null);
    }
};
$available = new class implements ModuleAvailability {
    public function assertAvailable(TenantScope $scope,string $moduleKey,DateTimeImmutable $now,bool $lock=false):void {if ($moduleKey !== Package::MODULE_KEY) throw new LogicException('Only Notification allowed');}
    public function assertDeployment(string $moduleKey,bool $lock=false):void {if($moduleKey!==Package::MODULE_KEY)throw new LogicException('Invalid module');}
    public function assertTenant(TenantScope $scope,string $moduleKey,DateTimeImmutable $now,bool $lock=false):void {$this->assertAvailable($scope,$moduleKey,$now,$lock);}
};
$handler=(new ReflectionClass(InboxTaskHandler::class))->newInstanceWithoutConstructor();
$service=new NotificationService($repo,$recipients,null,new TemplateRenderer(),new NotificationProducerRegistry(),$available,$handler);
function fixtureContext(int $tenant,int $account,int $member,string $operation): AuthorizedOperationContext {
    $session=new ValidatedTenantSession(1,'fixture-session-' . $member,$tenant,$account,$member,'admin-web',new DateTimeImmutable('2026-11-26T00:00:00Z'),1,1);
    return AuthorizedOperationContext::fromDecision(AuthorizationDecision::allow(TenantContext::fromValidatedSession($session,'native-inbox-synthetic'),Package::RESOURCE_KEY,$operation,[],hash('sha256','notification-synthetic')));
}
$manage=fixtureContext(101,301,501,'manage');
$read=fixtureContext(101,301,501,'read');
$other=fixtureContext(202,302,502,'read');
$checks=0;
function check(bool $condition,string $message):void {global $checks;$checks++;if(!$condition)throw new RuntimeException($message);}
$template=$service->putTemplate($manage,'techqa.inbox','Test inbox','Notice {{code}}','Hello {{code}}',['inbox'],['code'],null);
check($template['revision']===1,'template revision');
$published=$service->publish($manage,'techqa.inbox',[['member_id'=>501,'variables'=>['code'=>'R1']]]);
check(count($published['messages']) === 1, 'one inbox-only publication');
check($published['outbox'] === [], 'inbox-only publication returns no outbox');
check((int) $pdo->query('SELECT COUNT(*) FROM pa_notification_outbox')->fetchColumn() === 0, 'publication persists no outbox');
check((int) $pdo->query('SELECT COUNT(*) FROM pa_notification_message WHERE inbox_delivered_at IS NOT NULL')->fetchColumn() === 1, 'publication stamps inbox delivery');
$events = $pdo->query("SELECT metadata_json FROM pa_notification_event WHERE event_key='tenant.notification.delivered'")->fetchAll(PDO::FETCH_COLUMN);
check(count($events) === 1, 'publication records one delivered event');
check((json_decode($events[0], true, 512, JSON_THROW_ON_ERROR)['channel'] ?? null) === 'inbox', 'delivered event is for inbox');
$list=$service->inbox($read,'all',1,20);
check($list['total'] === 1 && $list['items'][0]->messageKey === $published['messages'][0]->messageKey, 'own inbox is visible immediately after publication');
check($list['items'][0]->subject==='Notice R1','template rendered');
check($service->inbox($other,'all',1,20)['total']===0,'cross-tenant denied by read projection');
$readMessage=$service->markRead($read,$list['items'][0]->messageKey,1);
check($readMessage->status==='read' && $readMessage->revision===2,'mark-read CAS');

$pdo->exec(<<<'SQL'
CREATE TRIGGER reject_inbox_delivery BEFORE INSERT ON pa_notification_event
WHEN NEW.event_key = 'tenant.notification.delivered'
BEGIN
    SELECT RAISE(ABORT, 'fixture rejects inbox delivery');
END;
SQL);
$eventCount = (int) $pdo->query('SELECT COUNT(*) FROM pa_notification_event')->fetchColumn();
try {
    $service->publish($manage, 'techqa.inbox', [['member_id' => 501, 'variables' => ['code' => 'ROLLBACK']]]);
    throw new RuntimeException('Expected inbox publication to fail');
} catch (Throwable $error) {
    check(str_contains($error->getMessage(), 'fixture rejects inbox delivery'), 'publication fails at the delivery event write');
}
check((int) $pdo->query('SELECT COUNT(*) FROM pa_notification_message')->fetchColumn() === 1, 'failed delivery event rolls back the message');
check((int) $pdo->query('SELECT COUNT(*) FROM pa_notification_event')->fetchColumn() === $eventCount, 'failed delivery event rolls back publication events');
check((int) $pdo->query('SELECT COUNT(*) FROM pa_notification_outbox')->fetchColumn() === 0, 'failed inbox publication leaves no outbox');
echo "NOTIFICATION_NATIVE_SQLITE_INBOX_PASS checks=$checks published=1 delivered=1 markRead=1 tenant202=0 sms=0\n";

$pdo->exec('DROP TRIGGER reject_inbox_delivery');
$fixture->app->config->set(['environment' => 'development'], 'peanut');
$fixture->app->config->set(['delivery' => ['simulated' => true]], 'notification');
$approver = fixtureContext(101,303,503,'manage');
$identity = new NotificationPublicationIdentity('fixture.approved', 'decision-1', 'order-1');
$producer = new class($approver, $identity) implements CommittedNotificationProducer {
    public bool $committed = false;
    public array $channels = ['inbox', 'sms', 'simulated'];
    public function __construct(private AuthorizedOperationContext $context, private NotificationPublicationIdentity $identity) {}
    public function key(): string { return 'fixture.approved'; }
    public function resourceKey(): string { return Package::RESOURCE_KEY; }
    public function operation(): string { return 'manage'; }
    public function taskType(): string { return 'fixture.approved.dispatch'; }
    public function handlerKey(): string { return 'fixture.approved'; }
    public function authorize(TenantContext $context, NotificationPublicationIdentity $identity): AuthorizedOperationContext
    {
        if ($context->sessionKey !== $this->context->tenantContext->sessionKey || $context->tenantId !== 101 || $identity != $this->identity) {
            throw new PeanutAdmin\Kernel\Auth\AuthException('CONTEXT_SYSTEM_ACTOR_INVALID', 403);
        }
        return $this->context;
    }
    public function authorizeRead(TenantContext $context, NotificationPublicationIdentity $identity): AuthorizedOperationContext
    {
        return $this->authorize($context, $identity);
    }
    public function publication(AuthorizedOperationContext $context, NotificationPublicationIdentity $identity): array
    {
        return [
            'template' => ['template_key' => 'fixture.approved', 'revision' => 1, 'name' => 'Approval',
                'subject_template' => 'Approved', 'body_template' => 'Order approved', 'channels' => $this->channels, 'variables' => []],
            'recipients' => [['member_id' => 501, 'variables' => []]], 'file_keys' => [],
        ];
    }
    public function assertCommittedDelivery(TenantScope $scope, NotificationPublicationIdentity $identity, int $recipientMemberId, string $channel): void
    {
        if (!$this->committed || $scope->tenantId() !== 101 || $identity != $this->identity || $recipientMemberId !== 501
            || !in_array($channel, ['sms', 'simulated'], true)) {
            throw new PeanutAdmin\Kernel\Auth\AuthException('CONTEXT_SYSTEM_ACTOR_INVALID', 403);
        }
    }
};
$registry = new NotificationProducerRegistry();
$registry->register($producer);
$sessions = new class implements TenantSessionAccess {
    public function revalidateSession(int $tenantId, int $accountId, int $memberId, string $sessionKey, string $clientKey, string $requestId): TenantContext
    {
        throw new PeanutAdmin\Kernel\Auth\AuthException('FIXTURE_SESSION_REVOKED', 403);
    }
    public function revalidateManagementSession(int $tenantId, int $accountId, int $memberId, string $sessionKey, string $clientKey, string $requestId): array { throw new LogicException(); }
    public function ownedSessions(TenantContext $context): array { throw new LogicException(); }
    public function revokeOwnedSession(TenantContext $context, string $sessionKey): TenantSessionSummary { throw new LogicException(); }
};
// The committed-source path has no dependency on the member policy service.
$policy = (new ReflectionClass(app\common\services\authorization\AdminAuthorizationService::class))->newInstanceWithoutConstructor();
$async = new NotificationAsyncAuthorization($policy, $sessions, $members, $repo, $registry, $available);
$inboxHandler = new InboxTaskHandler($repo, $async);
$fixture->app->instance(SimulatedTaskHandler::class, new SimulatedTaskHandler($repo));
$smsResolver = new class($smsRecipient) implements SmsRecipientResolver {
    public function __construct(private SmsRecipient $recipient) {}
    public function resolve(TenantContext $context, int $memberId): SmsRecipient
    {
        check($context->tenantId === 101 && $memberId === 501, 'SMS uses its authorized destination');
        return $this->recipient;
    }
};
$smsProvider = new class(new LocalDevSmsProvider()) implements SmsProvider {
    public array $keys = [];
    public function __construct(private LocalDevSmsProvider $transport) {}
    public function key(): string { return $this->transport->key(); }
    public function send(SmsSendRequest $request): SmsReceipt
    {
        $this->keys[] = $request->idempotencyKey();
        $receipt = $this->transport->send($request);
        if (count($this->keys) === 1) {
            throw SmsProviderException::retryable('SMS_FIXTURE_RECEIPT_LOST');
        }
        return $receipt;
    }
    public function acceptedCount(): int { return $this->transport->acceptedCount(); }
};
foreach (['tenant' => 60, 'recipient:' . $smsRecipient->digest => 3600] as $key => $window) {
    Db::name('sms_rate_bucket')->insert([
        'tenant_id' => 101, 'bucket_key' => $key, 'window_seconds' => $window,
        'window_started_at' => gmdate('Y-m-d H:i:s'), 'send_count' => 0, 'updated_at' => gmdate('Y-m-d H:i:s'),
    ]);
}
$fixture->app->instance(SmsTaskHandler::class, new SmsTaskHandler($repo, $smsResolver, $smsProvider));
$definition = new NotificationTaskWorkerDefinition($inboxHandler, $fixture->app, $async);
$submissionProviders = array_map(
    static fn(string $key) => new OutboxTaskSubmissionProvider($key, $async, $definition),
    array_keys(ExternalChannels::definitions()),
);
Db::name('module_installation')->insert(['module_key' => Package::MODULE_KEY, 'status' => 'active']);
$manifest = ManifestDocument::fromObject('/fixture/notification', (object) ['key' => Package::MODULE_KEY, 'tenant' => ['enableable' => true]]);
$entitlements = new TenantEntitlementService(new CompiledModuleRegistry([$manifest], [], [], [], 'notifications-fixture'));
$catalog = (new ReflectionClass(PeanutAdmin\Modules\Identity\DataPermission\Catalog\ThinkPhpResourceOperationCatalog::class))->newInstanceWithoutConstructor();
$publisher = new TrustedJobPublisher($fixture->store, new TaskSubmissionRegistry($submissionProviders), $fixture->codec, $catalog, $entitlements);
$dispatcher = new NotificationOutboxDispatcher($repo, $publisher);
$publishedService = new NotificationService($repo, $recipients, null, new TemplateRenderer(), $registry, $available, $inboxHandler, $publisher, $dispatcher, $async);
$producer->channels = ['inbox', 'unknown'];
try {
    $publishedService->publishProduced($approver, $identity);
    throw new LogicException('unknown channel accepted');
} catch (PeanutAdmin\Modules\Notification\Delivery\Application\NotificationException) {}
$producer->channels = ['inbox', 'sms', 'simulated'];
$publishDecision = static fn(): array => Db::transaction(function () use ($publishedService, $approver, $identity): array {
    $publication = $publishedService->publishProduced($approver, $identity);
    $jobs = [];
    foreach ($publication['outbox'] as $outbox) {
        $jobs[$outbox->channel] = $publishedService->dispatchProduced($approver, $outbox->outboxKey);
    }
    return $jobs;
});
$pdo->exec("CREATE TRIGGER reject_second_job BEFORE INSERT ON pa_task_job
WHEN NEW.task_type = 'notification.simulated.dispatch' BEGIN SELECT RAISE(ABORT, 'fixture rejects second dispatch'); END");
try {
    $publishDecision();
    throw new LogicException('expected transaction rollback');
} catch (think\db\exception\PDOException $error) {
    check(str_contains($error->getMessage(), 'fixture rejects second dispatch'), 'second job write fails inside publication');
}
check((int) $pdo->query('SELECT COUNT(*) FROM pa_notification_outbox')->fetchColumn() === 0
    && (int) $pdo->query('SELECT COUNT(*) FROM pa_task_job')->fetchColumn() === 0
    && $repo->inbox(101, 501, 'unread', 1, 20)['total'] === 0, 'rollback clears inbox and jobs together');
$pdo->exec('DROP TRIGGER reject_second_job');
$jobs = $publishDecision();
check(count($jobs) === 2 && $repo->inbox(101, 501, 'unread', 1, 20)['total'] === 1
    && $repo->inbox(101, 503, 'unread', 1, 20)['total'] === 0, 'mixed delivery commits a recipient inbox and two independent jobs');
$signed = $fixture->codec->verify($fixture->row($jobs['sms']->jobKey)['trusted_envelope']);
try {
    $async->reauthorize($signed);
    throw new LogicException('uncommitted fact granted delivery');
} catch (PeanutAdmin\Kernel\Auth\AuthException) {}
$producer->committed = true;
check($async->reauthorize($signed)->tenantContext->tenantId === 101, 'revoked origin session does not block SMS authorization');
foreach ([new VerifiedJobEnvelope(202, $signed->accountId, $signed->memberId, $signed->resourceKey, $signed->operation, $signed->requestedTargets, $signed->operationId, $signed->traceId),
    new VerifiedJobEnvelope(101, $signed->accountId, $signed->memberId, $signed->resourceKey, $signed->operation, $signed->requestedTargets, $jobs['simulated']->jobKey, $signed->traceId)] as $mismatch) {
    try {
        $async->reauthorize($mismatch);
        throw new LogicException('mismatched delivery authorized');
    } catch (PeanutAdmin\Kernel\Auth\AuthException|PeanutAdmin\Modules\Notification\Delivery\Application\NotificationException) {}
}
$worker = static fn(string $jobKey) => new LocalWorker(101, 'fixture-notification-worker', $fixture->store, new TaskHandlerRegistry($definition->handlers()),
    new JobHandlerAdapter($fixture->codec, new TaskAuthorizationRouter([$definition])),
    static function ($context, $claim, Closure $handle): void { $handle(); },
    jobKey: $jobKey);
$simulation = $worker($jobs['simulated']->jobKey);
$sms = $worker($jobs['sms']->jobKey);
$pdo->exec("CREATE TRIGGER reject_simulation BEFORE UPDATE ON pa_notification_outbox
WHEN NEW.channel = 'simulated' AND NEW.status = 'delivered' BEGIN SELECT RAISE(ABORT, 'fixture temporary write failure'); END");
check($simulation->runOnce() === 'queued', 'simulated channel retries after a temporary write failure');
check($pdo->query("SELECT status FROM pa_notification_outbox WHERE channel='simulated'")->fetchColumn() === 'queued', 'failed simulation leaves no delivered result');
check($sms->runOnce() === 'queued', 'SMS can retry a lost provider receipt after the originating session is revoked');
check($pdo->query("SELECT status FROM pa_notification_outbox WHERE channel='sms'")->fetchColumn() === 'retryable', 'SMS outbox records the retryable failure');
$pdo->exec('DROP TRIGGER reject_simulation');
Db::name('task_job')->whereIn('job_key', [$jobs['sms']->jobKey, $jobs['simulated']->jobKey])->update(['available_at' => '2000-01-01 00:00:00.000']);
check($simulation->runOnce() === 'succeeded' && $simulation->runOnce() === null, 'simulated worker delivers once on retry');
check($pdo->query("SELECT status FROM pa_notification_outbox WHERE channel='simulated'")->fetchColumn() === 'delivered', 'simulation records delivery');
check($pdo->query("SELECT status FROM pa_notification_outbox WHERE channel='sms'")->fetchColumn() === 'retryable', 'other channel retains its independent state');
$smsResult = $sms->runOnce();
check($smsResult === 'succeeded' && $sms->runOnce() === null,
    'SMS reconciles the receipt on retry: ' . $smsResult . ' / ' . $fixture->row($jobs['sms']->jobKey)['last_error_code']);
$smsOutbox = $pdo->query("SELECT outbox_key,status FROM pa_notification_outbox WHERE channel='sms'")->fetch(PDO::FETCH_ASSOC);
check($smsOutbox['status'] === 'delivered' && $smsProvider->keys === [$smsOutbox['outbox_key'], $smsOutbox['outbox_key']]
    && $smsProvider->acceptedCount() === 1, 'business SMS keeps a single provider delivery across retries');
$fixture->app->config->set(['environment' => 'production'], 'peanut');
check(!in_array('simulated', ExternalChannels::templateKeys(), true), 'simulation is disabled in production');
echo "NOTIFICATION_COMMITTED_CHANNELS_SQLITE_PASS checks=$checks\n";

