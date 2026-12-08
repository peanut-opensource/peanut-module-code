<?php
declare(strict_types=1);

namespace PeanutAdmin\Modules\AiAccess;

use PeanutAdmin\Modules\AiAccess\Contract\AiClient;
use PeanutAdmin\Modules\AiAccess\Service\ProviderClient;
use PeanutAdmin\Kernel\Module\ModuleProvider as ModuleProviderContract;

final class ModuleProvider implements ModuleProviderContract
{
    public function moduleKey(): string
    {
        return 'peanut.ai-access';
    }

    public function bindings(): array
    {
        return [AiClient::class => ProviderClient::class];
    }
}
