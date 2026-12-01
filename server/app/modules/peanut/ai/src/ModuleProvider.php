<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai;

use app\common\composition\ModuleConsoleCommands;
use app\common\contract\http\OutboundHttpTransport;
use PeanutAdmin\Kernel\Module\ModuleProvider as ModuleProviderContract;
use PeanutAdmin\Modules\Ai\Console\Refresh;
use PeanutAdmin\Modules\Ai\Contract\SubscriptionAdapter;
use PeanutAdmin\Modules\Ai\Service\Catalog;
use PeanutAdmin\Modules\Ai\Service\ProviderClient;
use PeanutAdmin\Modules\Ai\Service\TaskDefinition;
use PeanutAdmin\Modules\Task\Contract\TaskWorkerContributor;
use think\App;
use think\Service;

final class ModuleProvider extends Service implements ModuleProviderContract, TaskWorkerContributor
{
    public function register(): void
    {
        ModuleConsoleCommands::register($this->app, $this->moduleKey(), [
            'ai:refresh' => Refresh::class,
        ]);
    }

    public function moduleKey(): string
    {
        return 'peanut.ai';
    }

    public function bindings(): array
    {
        return [
            ProviderClient::class => static fn (App $app): ProviderClient => new ProviderClient(
                $app->make(Catalog::class),
                $app->make(OutboundHttpTransport::class),
                $app->bound(SubscriptionAdapter::class) ? $app->make(SubscriptionAdapter::class) : null,
            ),
        ];
    }

    public function taskWorkerDefinitions(): array
    {
        return [TaskDefinition::class];
    }
}
