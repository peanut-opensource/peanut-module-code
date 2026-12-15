<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Notification\Delivery\Task;

use PeanutAdmin\Kernel\Async\VerifiedJobEnvelope;
use PeanutAdmin\Kernel\Context\AuthorizedOperationContext;
use PeanutAdmin\Modules\Notification\Delivery\Package;
use PeanutAdmin\Modules\Notification\Infrastructure\Authorization\NotificationAsyncAuthorization;
use PeanutAdmin\Modules\Task\Contract\TaskWorkerDefinition;

/** One authorization definition contributes all registered Notification delivery handlers. */
final readonly class NotificationTaskWorkerDefinition implements TaskWorkerDefinition
{
    public function __construct(
        private InboxTaskHandler $inbox,
        private \think\App $app,
        private NotificationAsyncAuthorization $authorization,
    ) {}

    public function ownerModuleKey(): string
    {
        return 'peanut.notification';
    }

    public function resourceKey(): string
    {
        return Package::RESOURCE_KEY;
    }

    public function operation(): string
    {
        return 'manage';
    }

    public function handlers(): array
    {
        $handlers = [$this->inbox]; // Already queued legacy jobs only.
        foreach (ExternalChannels::definitions() as $key => $channel) {
            $handler = $this->app->make($channel['handler']);
            if ($handler->key() !== 'notification.' . $key) {
                throw new \LogicException('NOTIFICATION_HANDLER_KEY_MISMATCH');
            }
            $handlers[] = $handler;
        }
        return $handlers;
    }

    public function reauthorize(VerifiedJobEnvelope $envelope): AuthorizedOperationContext
    {
        return $this->authorization->reauthorize($envelope);
    }
}
