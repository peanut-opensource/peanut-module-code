<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Notification\Contract;

use PeanutAdmin\Kernel\Tenancy\TenantScope;

interface CommittedNotificationProducer extends NotificationProducer
{
    /**
     * Confirm the source module and its immutable event are still available for
     * this recipient and channel. Throw if the tenant, event or delivery is invalid.
     */
    public function assertCommittedDelivery(
        TenantScope $scope,
        NotificationPublicationIdentity $identity,
        int $recipientMemberId,
        string $channel,
    ): void;
}
