<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Document\Service;

use think\facade\Db;

/** Document's fixed owner transition within the authorized native host transaction. */
final readonly class DocumentOwnerLifecycle
{
    public function transferAiTaskOwnerIdentity(int $tenantId): int
    {
        return Db::name('document')->where('tenant_id', $tenantId)
            ->where('owner_module_key', 'custom.ai-assistant')->where('owner_object_type', 'task')
            ->update(['owner_module_key' => 'peanut.ai-assistant']);
    }
}
