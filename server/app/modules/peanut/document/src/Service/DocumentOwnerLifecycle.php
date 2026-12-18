<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Document\Service;

use PeanutAdmin\Modules\Document\Model\Document;

/** Document's fixed owner transition within the authorized native host transaction. */
final readonly class DocumentOwnerLifecycle
{
    public function transferAiTaskOwnerIdentity(int $tenantId): int
    {
        if ($tenantId < 1) {
            throw new \InvalidArgumentException('A positive lifecycle tenant ID is required.');
        }
        // The native instance transaction supplies the tenant; no HTTP tenant scope is installed.
        return Document::withoutTenantScope()->where('tenant_id', $tenantId)
            ->where('owner_module_key', 'custom.ai-assistant')->where('owner_object_type', 'task')
            ->update(['owner_module_key' => 'peanut.ai-assistant']);
    }
}
