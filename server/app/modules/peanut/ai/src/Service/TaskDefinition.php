<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Service;

use app\common\exception\BusinessException;
use DateTimeImmutable;
use DateTimeZone;
use PeanutAdmin\Kernel\Async\VerifiedJobEnvelope;
use PeanutAdmin\Kernel\Auth\AuthException;
use PeanutAdmin\Kernel\Auth\TenantContext;
use PeanutAdmin\Kernel\Auth\ValidatedTenantSession;
use PeanutAdmin\Kernel\Context\AuthorizationDecision;
use PeanutAdmin\Kernel\Context\AuthorizedOperationContext;
use PeanutAdmin\Kernel\Tenancy\TenantScope;
use PeanutAdmin\Modules\Identity\Contract\TenantMemberDirectory;
use PeanutAdmin\Modules\Task\Contract\JobExecution;
use PeanutAdmin\Modules\Task\Contract\TaskHandler;
use PeanutAdmin\Modules\Task\Contract\TaskSubmission;
use PeanutAdmin\Modules\Task\Contract\TaskSubmissionProvider;
use PeanutAdmin\Modules\Task\Contract\TaskWorkerDefinition;
use PeanutAdmin\Modules\Task\Job\Application\TaskJobException;
use Throwable;

final readonly class TaskDefinition implements TaskWorkerDefinition, TaskSubmissionProvider, TaskHandler
{
    public const KEY = 'peanut.ai.generate';

    public function __construct(
        private Catalog $catalog,
        private TenantMemberDirectory $members,
        private TaskStore $store,
        private ProviderClient $provider,
    ) {}

    public function taskType(): string
    {
        return self::KEY;
    }

    public function ownerModuleKey(): string
    {
        return 'peanut.ai';
    }

    public function resourceKey(): string
    {
        return 'peanut.ai';
    }

    public function operation(): string
    {
        return 'generate';
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function handlers(): array
    {
        return [$this];
    }

    public function build(AuthorizedOperationContext $context, array $input): TaskSubmission
    {
        if (array_keys($input) !== ['task_id'] || !is_int($input['task_id']) || $input['task_id'] < 1) {
            throw TaskJobException::invalid();
        }
        return new TaskSubmission(self::KEY, $input, 1);
    }

    public function authorize(TenantContext $tenant): AuthorizedOperationContext
    {
        if (!$this->catalog->allowed($tenant, 'use')) {
            throw new AuthException('CONTEXT_SYSTEM_ACTOR_INVALID', 403);
        }
        return AuthorizedOperationContext::fromDecision(AuthorizationDecision::allow(
            $tenant, $this->resourceKey(), $this->operation(), [],
            hash('sha256', implode(':', [$tenant->tenantId, $tenant->memberId, $tenant->authorizationRevision, 'peanut.ai.use'])),
        ));
    }

    public function reauthorize(VerifiedJobEnvelope $envelope): AuthorizedOperationContext
    {
        $member = $this->members->activeMembership($envelope->tenantId, $envelope->memberId);
        if ($member === null || $member->accountId !== $envelope->accountId || $envelope->requestedTargets !== []) {
            throw new AuthException('CONTEXT_SYSTEM_ACTOR_INVALID', 403);
        }
        $tenant = TenantContext::fromValidatedSession(new ValidatedTenantSession(
            $envelope->memberId,
            'async-' . hash('sha256', $envelope->operationId),
            $envelope->tenantId,
            $envelope->accountId,
            $envelope->memberId,
            'admin-async-worker',
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            $member->authorizationRevision,
            $member->tenantAuthorizationRevision,
        ), $envelope->traceId);

        return $this->authorize($tenant);
    }

    public function handle(AuthorizedOperationContext $context, JobExecution $execution): void
    {
        $tenant = $context->tenantContext;
        $scope = TenantScope::fromTrustedContext($tenant->tenantId, $execution->jobKey);
        $task = $this->store->query($scope)->where('id', $execution->payload['task_id'])
            ->where('member_id', $tenant->memberId)->where('job_key', $execution->jobKey)->find();
        if ($task === null) {
            throw TaskJobException::notFound();
        }
        if ($task['status'] !== 'queued') {
            return;
        }
        if (($expiry = $this->store->pendingFailure($task)) !== null) {
            $this->store->finish($scope, $task, $expiry, 'queued');
            return;
        }

        $request = json_decode($task['request_payload'], true, 16, JSON_THROW_ON_ERROR);
        try {
            $connection = $this->provider->connection($scope, $task['provider_key'], $task['credential_key'], $request['protocol'], $task['model_key']);
        } catch (BusinessException $error) {
            $this->store->finish($scope, $task, [
                'status' => 'failed', 'safe_error' => $error->getMessage(), 'reason_code' => $error->errorCode,
            ], 'queued');
            return;
        }

        $execution->checkpoint();
        $due = time() + 180;
        // Commit this transition before charging the remote service. A replay sees it and never submits again.
        $claimed = $this->store->query($scope)->where('id', $task['id'])->where('status', 'queued')
            ->where('expires_at', '>', time())->update([
                'status' => 'sending', 'request_payload' => null, 'next_check_at' => $due, 'expires_at' => $due,
            ]);
        if ($claimed !== 1) {
            return;
        }

        try {
            $outcome = $this->provider->submit($scope, $connection, $request, $execution->jobKey, $context);
        } catch (Throwable $error) {
            $outcome = ['status' => 'unknown', 'reason_code' => 'AI_SUBMIT_UNCONFIRMED', 'exception_type' => $error::class];
        }
        $execution->assertLeaseOwned();
        $this->store->finish($scope, $task, $outcome, 'sending');
    }
}
