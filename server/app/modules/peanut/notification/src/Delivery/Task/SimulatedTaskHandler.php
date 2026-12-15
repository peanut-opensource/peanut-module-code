<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Notification\Delivery\Task;

use PeanutAdmin\Kernel\Context\AuthorizedOperationContext;
use PeanutAdmin\Modules\Notification\Delivery\Application\NotificationException;
use PeanutAdmin\Modules\Notification\Delivery\Package;
use PeanutAdmin\Modules\Notification\Delivery\Persistence\NotificationStore;
use PeanutAdmin\Modules\Notification\Infrastructure\Authorization\NotificationAsyncAuthorization;
use PeanutAdmin\Modules\Task\Contract\JobExecution;
use PeanutAdmin\Modules\Task\Contract\RetryableTaskException;
use PeanutAdmin\Modules\Task\Contract\TaskHandler;
use think\facade\Db;

final readonly class SimulatedTaskHandler implements TaskHandler
{
    public function __construct(private NotificationStore $repository) {}

    public function key(): string
    {
        return 'notification.simulated';
    }

    public function handle(AuthorizedOperationContext $context, JobExecution $execution): void
    {
        $outboxKey = $execution->payload['outbox_key'] ?? null;
        if ($context->tenantContext->tenantId !== $execution->tenantId
            || $context->resourceKey !== Package::RESOURCE_KEY || $context->operation !== 'manage'
            || array_keys($execution->payload) !== ['outbox_key']
            || !is_string($outboxKey) || preg_match('/^outbox_[0-9a-f]{32}$/D', $outboxKey) !== 1) {
            throw NotificationException::denied();
        }
        NotificationAsyncAuthorization::usesCommittedOutbox($context, $outboxKey);
        $execution->checkpoint();
        try {
            Db::transaction(function () use ($execution, $outboxKey): void {
                $execution->assertLeaseOwned();
                $this->repository->deliverSimulated($execution->tenantId, $outboxKey, $execution->jobKey);
            });
        } catch (\think\db\exception\PDOException|\PDOException) {
            throw new RetryableTaskException('NOTIFICATION_SIMULATED_WRITE_FAILED');
        }
    }
}
