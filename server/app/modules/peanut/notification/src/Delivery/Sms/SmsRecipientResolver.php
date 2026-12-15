<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Notification\Delivery\Sms;

use PeanutAdmin\Kernel\Auth\TenantContext;

interface SmsRecipientResolver
{
    /** Workers may supply a signed, fact-bound delivery context. Resolve the target within its tenant. */
    /** Resolves transient delivery data for an active member in one Tenant. */
    public function resolve(TenantContext $context, int $memberId): SmsRecipient;
}
