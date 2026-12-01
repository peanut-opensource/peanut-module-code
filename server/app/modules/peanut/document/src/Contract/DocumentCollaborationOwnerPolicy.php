<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Document\Contract;

use PeanutAdmin\Kernel\Auth\TenantContext;

/** Additional owner grant required to enter a collaboration room. */
interface DocumentCollaborationOwnerPolicy
{
    public function authorizeConnection(TenantContext $context): void;
}
