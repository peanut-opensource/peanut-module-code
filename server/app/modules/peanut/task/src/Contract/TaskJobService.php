<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Task\Contract;

use PeanutAdmin\Kernel\Context\AuthorizedOperationContext;
use think\facade\Db;
use PeanutAdmin\Modules\Task\Job\Application\TaskJobException;
use PeanutAdmin\Modules\Task\Job\Persistence\TaskJobStore;

final readonly class TaskJobService
{
    public const RESOURCE_KEY = 'peanut.task-job';

    public function __construct(
        private TaskJobStore $repository,
    ) {}

    /** Native replacement preflight, after the host identifies the affected tenant. */
    public function hasUnfinishedAiAssistantJobs(int $tenantId): bool
    {
        return $this->repository->hasUnfinishedTaskTypes($tenantId, [
            'custom.ai-assistant.generate', 'custom.ai-assistant.verify-manual',
        ]);
    }

    public static function permits(\app\common\contract\authorization\AdminAuthorizationQuery $authorization, \PeanutAdmin\Kernel\Auth\TenantContext $tenant, string $action): bool
    {
        [$method, $route, $legacy] = match ($action) {
            'read' => ['GET', 'index', 'peanut.task.jobs.read'],
            'cancel', 'retry' => ['POST', $action . '/{jobKey}', 'peanut.task.jobs.manage'],
            default => [null, '', ''],
        };
        return $method !== null && $authorization->allowsEndpoint($tenant, $authorization->principal($tenant), $method, '/adminapi/v1/task/task-job/' . $route, $legacy);
    }

    /** @return array{items: list<JobRecord>, page: int, page_size: int, total: int} */
    public function list(AuthorizedOperationContext $context, string $status, int $page, int $pageSize): array
    {
        $this->assertOperation($context, 'read');
        $this->assertStatus($status);
        if ($page < 1 || $pageSize < 1 || $pageSize > 100) {
            throw TaskJobException::invalid();
        }
        return $this->repository->list($context->tenantContext->tenantId, $status, $page, $pageSize);
    }

    public function detail(AuthorizedOperationContext $context, string $jobKey): JobRecord
    {
        $this->assertOperation($context, 'read');
        $this->assertJobKey($jobKey);
        return $this->repository->get($context->tenantContext->tenantId, $jobKey);
    }

    /**
     * Returns visible jobs by key. Invalid and missing keys are omitted individually.
     *
     * @param array<array-key,mixed> $jobKeys Up to 200 keys.
     * @return array<string,JobRecord>
     */
    public function detailsByKey(AuthorizedOperationContext $context, array $jobKeys): array
    {
        $this->assertOperation($context, 'read');
        if (!array_is_list($jobKeys) || count($jobKeys) > 200) {
            throw TaskJobException::invalid();
        }

        $keys = [];
        foreach ($jobKeys as $jobKey) {
            if (is_string($jobKey) && $this->isJobKey($jobKey)) {
                $keys[$jobKey] = true;
            }
        }

        return $keys === []
            ? []
            : $this->repository->getByKeys($context->tenantContext->tenantId, array_keys($keys));
    }

    /** Locks a confirmed dead job in the caller's transaction; never exposes payload or envelope. */
    public function detailForRecovery(AuthorizedOperationContext $context, string $jobKey, int $expectedRevision): JobRecord
    {
        $this->assertOperation($context, $context->operation === 'read' ? 'read' : 'manage');
        $this->assertJobKey($jobKey);
        return $this->repository->terminalForRecovery($context->tenantContext->tenantId, $jobKey, $expectedRevision);
    }

    public function cancel(AuthorizedOperationContext $context, string $jobKey, int $revision): JobRecord
    {
        $this->assertOperation($context, 'manage');
        $this->assertJobKey($jobKey);
        if ($revision < 1) {
            throw TaskJobException::invalid();
        }
        return Db::transaction(
            fn(): JobRecord => $this->repository->cancel($context->tenantContext->tenantId, $context->tenantContext->memberId, $jobKey, $revision),
        );
    }

    public function retry(AuthorizedOperationContext $context, string $jobKey, int $revision): JobRecord
    {
        $this->assertOperation($context, 'manage');
        $this->assertJobKey($jobKey);
        if ($revision < 1) {
            throw TaskJobException::invalid();
        }
        return Db::transaction(
            fn(): JobRecord => $this->repository->retryDead($context->tenantContext->tenantId, $context->tenantContext->memberId, $jobKey, $revision),
        );
    }

    private function assertOperation(AuthorizedOperationContext $context, string $operation): void
    {
        if (!hash_equals(self::RESOURCE_KEY, $context->resourceKey) || !hash_equals($operation, $context->operation)) {
            throw TaskJobException::denied();
        }
    }

    private function assertStatus(string $status): void
    {
        if (!in_array($status, ['queued', 'running', 'succeeded', 'dead', 'cancelled'], true)) {
            throw TaskJobException::invalid();
        }
    }

    private function assertJobKey(string $jobKey): void
    {
        if (!$this->isJobKey($jobKey)) {
            throw TaskJobException::notFound();
        }
    }

    private function isJobKey(string $jobKey): bool
    {
        return preg_match('/^job_[0-9a-f]{32}$/D', $jobKey) === 1;
    }

}
