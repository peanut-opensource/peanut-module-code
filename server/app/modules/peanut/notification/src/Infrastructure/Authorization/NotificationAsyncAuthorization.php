<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Notification\Infrastructure\Authorization;

use app\common\contract\authorization\AdminAuthorizationQuery;
use PeanutAdmin\Kernel\Async\VerifiedJobEnvelope;
use PeanutAdmin\Kernel\Auth\AuthException;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Auth\ValidatedTenantSession;
use PeanutAdmin\Kernel\Context\AuthorizationDecision;
use PeanutAdmin\Kernel\Context\AuthorizedOperationContext;
use PeanutAdmin\Kernel\Context\RequestedTargetSet;
use PeanutAdmin\Kernel\Tenancy\TenantScope;
use PeanutAdmin\Modules\Identity\Contract\TenantMemberDirectory;
use PeanutAdmin\Modules\Identity\Contract\TenantSessionAccess;
use PeanutAdmin\Modules\Notification\Contract\NotificationProducerRegistry;
use PeanutAdmin\Modules\Notification\Contract\CommittedNotificationProducer;
use PeanutAdmin\Modules\Notification\Delivery\Package;
use PeanutAdmin\Modules\Notification\Delivery\Persistence\NotificationStore;
use think\facade\Db;

/** Explicit member and committed-source authorization paths for signed delivery jobs. */
final readonly class NotificationAsyncAuthorization
{
    private const FACT_ROLE = 'committed-notification';

    public function __construct(private AdminAuthorizationQuery $authorization, private TenantSessionAccess $sessions,
        private TenantMemberDirectory $members, private NotificationStore $repository, private NotificationProducerRegistry $producers,
        private \PeanutAdmin\Kernel\Module\ModuleAvailability $modules) {}

    public function bind(AuthorizedOperationContext $context, string $outboxKey, ?string $channel = null): void
    {
        $pdo = Db::connect()->getPdo();
        if (!$pdo instanceof \PDO || !$pdo->inTransaction()) { throw $this->denied(); }
        $source = $context->tenantContext;
        if ($this->factTarget($context->targets) !== null) {
            $delivery = $this->repository->committedDelivery($source->tenantId, $outboxKey);
            if ($delivery['channel'] !== $channel || !$this->producers->require($delivery['identity']->producerKey) instanceof CommittedNotificationProducer
                || $this->targets($context->targets) !== $this->targets([$this->target($outboxKey, $delivery['digest'])])) {
                throw $this->denied();
            }
            return;
        }
        if ($channel !== null && $this->repository->publicationIdentity($source->tenantId, $outboxKey) !== null) {
            throw $this->denied();
        }
        $current = $this->sessions->revalidateSession($source->tenantId, $source->accountId, $source->memberId, $source->sessionKey, $source->clientKey, $source->requestId);
        if ($current->tenantId !== $source->tenantId || $current->accountId !== $source->accountId || $current->memberId !== $source->memberId
            || $current->authorizationRevision !== $source->authorizationRevision || $current->sessionKey !== $source->sessionKey || $current->clientKey !== $source->clientKey) { throw $this->denied(); }
        $checked = $this->authorizeCurrent($context->tenantContext, $outboxKey);
        if ($checked->resourceKey !== $context->resourceKey || $checked->operation !== $context->operation
            || $this->targets($checked->targets) !== $this->targets($context->targets)) { throw $this->denied(); }
        $this->repository->bindActor($checked, $outboxKey);
    }

    public function reauthorize(VerifiedJobEnvelope $envelope): AuthorizedOperationContext
    {
        if ($envelope->tenantId < 1 || $envelope->accountId < 1 || $envelope->memberId < 1 || $envelope->traceId === '' || $envelope->operationId === '') { throw $this->denied(); }
        $fact = $this->factTarget($envelope->requestedTargets);
        if ($fact !== null) {
            [$outboxKey] = explode(':', $fact, 2);
            $delivery = $this->repository->committedDelivery($envelope->tenantId, $outboxKey);
            if ($delivery['job_key'] !== $envelope->operationId
                || $envelope->resourceKey !== Package::RESOURCE_KEY || $envelope->operation !== 'manage'
                || $this->targets($envelope->requestedTargets) !== $this->targets([$this->target($outboxKey, $delivery['digest'])])) {
                throw $this->denied();
            }
            $scope = TenantScope::fromTrustedContext($envelope->tenantId, $envelope->operationId);
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $this->modules->assertAvailable($scope, Package::MODULE_KEY, $now);
            $producer = $this->producers->require($delivery['identity']->producerKey);
            if (!$producer instanceof CommittedNotificationProducer) { throw $this->denied(); }
            $producer->assertCommittedDelivery($scope, $delivery['identity'], $delivery['member_id'], $delivery['channel']);

            // The signed IDs remain provenance. Only this outbox is authorized,
            // and the synthetic key cannot authenticate a member session.
            $tenant = TenantContext::fromValidatedSession(new ValidatedTenantSession(
                $envelope->memberId, 'notification-fact-' . $delivery['digest'], $envelope->tenantId,
                $envelope->accountId, $envelope->memberId, 'task-worker', $now, 1, 1,
            ), $envelope->traceId);
            $recipient = $this->members->activeMembership($scope->tenantId(), $delivery['member_id']);
            if ($recipient === null || $recipient->accountId !== $delivery['account_id']) { throw $this->denied(); }
            return AuthorizedOperationContext::fromDecision(AuthorizationDecision::allow(
                $tenant, Package::RESOURCE_KEY, 'manage', $envelope->requestedTargets, $delivery['digest'],
            ));
        }
        $reference = $this->repository->actorReference($envelope);
        $tenant = $this->sessions->revalidateSession($envelope->tenantId, $envelope->accountId, $envelope->memberId,
            $reference['session_key'], $reference['client_key'], $envelope->traceId);
        $member = $this->members->current($tenant);
        if ($member === null || $tenant->tenantId !== $envelope->tenantId || $tenant->accountId !== $envelope->accountId || $tenant->memberId !== $envelope->memberId
            || $tenant->sessionKey !== $reference['session_key'] || $tenant->clientKey !== $reference['client_key'] || $tenant->requestId !== $envelope->traceId
            || $member->accountSecurityRevision !== (int) $reference['account_security_revision'] || $member->tenantSecurityRevision !== (int) $reference['tenant_security_revision']
            || $member->securityRevision !== (int) $reference['member_security_revision']) { throw $this->denied(); }
        $checked = $this->authorizeCurrent($tenant, $reference['outbox_key']);
        if ($checked->resourceKey !== $envelope->resourceKey || $checked->operation !== $envelope->operation
            || $this->targets($checked->targets) !== $this->targets($envelope->requestedTargets)) { throw $this->denied(); }
        return $checked;
    }

    public function committedSubmission(AuthorizedOperationContext $source, string $outboxKey): AuthorizedOperationContext
    {
        $delivery = $this->repository->committedDelivery($source->tenantContext->tenantId, $outboxKey);
        return AuthorizedOperationContext::fromDecision(AuthorizationDecision::allow(
            $source->tenantContext, Package::RESOURCE_KEY, 'manage',
            [$this->target($outboxKey, $delivery['digest'])], $delivery['digest'],
        ));
    }

    public static function usesCommittedOutbox(AuthorizedOperationContext $context, string $outboxKey): bool
    {
        foreach ($context->targets as $target) {
            if ($target->targetRole === self::FACT_ROLE) {
                if (!str_starts_with($target->targetIds[0], $outboxKey . ':')) {
                    throw new AuthException('CONTEXT_SYSTEM_ACTOR_INVALID', 403);
                }
                return true;
            }
        }
        return false;
    }

    private function target(string $outboxKey, string $digest): RequestedTargetSet
    {
        return new RequestedTargetSet(Package::RESOURCE_KEY, [$outboxKey . ':' . $digest], self::FACT_ROLE);
    }

    /** @param list<RequestedTargetSet> $targets */
    private function factTarget(array $targets): ?string
    {
        foreach ($targets as $target) {
            if ($target->targetRole === self::FACT_ROLE) {
                $id = $target->targetIds[0];
                if (count($targets) !== 1 || count($target->targetIds) !== 1
                    || preg_match('/^outbox_[0-9a-f]{32}:[0-9a-f]{64}$/D', $id) !== 1) {
                    throw $this->denied();
                }
                return $id;
            }
        }
        return null;
    }

    public function authorizeCurrent(\PeanutAdmin\Kernel\Auth\TenantContext $tenant, string $outboxKey): AuthorizedOperationContext
    {
        $this->modules->assertAvailable(\PeanutAdmin\Kernel\Tenancy\TenantScope::fromTrustedContext($tenant->tenantId, 'notification'), 'peanut.notification', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $identity = $this->repository->publicationIdentity($tenant->tenantId, $outboxKey);
        if ($identity !== null) { return $this->producers->require($identity->producerKey)->authorize($tenant, $identity); }
        $principal = $this->authorization->principal($tenant);
        if (!$this->authorization->decide($tenant, $principal, Package::MANAGE_PERMISSION)->allowed) { throw $this->denied(); }
        return AuthorizedOperationContext::fromDecision(AuthorizationDecision::allow($tenant, Package::RESOURCE_KEY, 'manage', [],
            hash('sha256', $tenant->requestId . ':' . $principal->authorizationRevision . ':' . Package::MANAGE_PERMISSION)));
    }

    private function targets(array $targets): string { return hash('sha256', json_encode($targets, JSON_THROW_ON_ERROR)); }
    private function denied(): AuthException { return new AuthException('CONTEXT_SYSTEM_ACTOR_INVALID', 403); }
}
