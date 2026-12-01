<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Ai\Console;

use app\common\execution\ContextualCommand;
use app\common\execution\CurrentExecutionContext;
use app\common\execution\ExecutionContextStore;
use app\common\execution\SystemExecutionContext;
use app\common\infrastructure\module\ModuleExecutionBoundary;
use PeanutAdmin\Kernel\Context\TenantSystemContext;
use PeanutAdmin\Kernel\Tenancy\ScheduledTenantContext;
use PeanutAdmin\Kernel\Tenancy\TenantScope;
use PeanutAdmin\Kernel\Tenancy\ThinkPhpTenantLockStore;
use PeanutAdmin\Modules\Ai\Service\TaskRefresh;
use PeanutAdmin\Modules\Identity\Contract\TenantModuleStateQueries;
use think\App;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

final class Refresh extends ContextualCommand
{
    public static function __make(App $app): self
    {
        return new self(
            $app->make(ExecutionContextStore::class),
            $app->make(CurrentExecutionContext::class),
            $app->make(ThinkPhpTenantLockStore::class),
            $app->make(ModuleExecutionBoundary::class),
            $app->make(TenantModuleStateQueries::class),
            $app->make(TaskRefresh::class),
        );
    }

    public function __construct(
        private readonly ?ExecutionContextStore $contexts = null,
        ?CurrentExecutionContext $execution = null,
        private readonly ?ThinkPhpTenantLockStore $locks = null,
        private readonly ?ModuleExecutionBoundary $modules = null,
        private readonly ?TenantModuleStateQueries $tenants = null,
        private readonly ?TaskRefresh $refresh = null,
    ) {
        parent::__construct($contexts, $execution);
    }

    protected function configure(): void
    {
        $this->setName('ai:refresh')
            ->setDescription('查询到期的 AI 任务结果')
            ->addOption('tenant-id', null, Option::VALUE_REQUIRED, '手动执行时指定租户 ID');
    }

    protected function establishesInstanceContext(): bool
    {
        return false;
    }

    protected function handle(Input $input, Output $output): int
    {
        $tenantInput = $input->getOption('tenant-id');
        $scope = ScheduledTenantContext::current();
        if ($scope !== null) {
            if ($tenantInput !== null) {
                throw new \InvalidArgumentException('定时任务使用其所属租户，不接受 --tenant-id');
            }
            return $this->runForTenant($scope, $output);
        }

        if (PHP_SAPI !== 'cli' || $this->executionContext()->current() !== null) {
            throw new \DomainException('AI_REFRESH_CONSOLE_CONTEXT_REQUIRED');
        }
        $tenantId = filter_var($tenantInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($tenantId === false || !$this->tenants->tenantIsActive($tenantId)) {
            throw new \InvalidArgumentException('请通过 --tenant-id 指定有效且启用的租户');
        }
        $identity = 'cli-' . getmypid() . '-' . bin2hex(random_bytes(8));
        $system = new TenantSystemContext($tenantId, 'console.ai:refresh', 'ai.refresh', $identity);
        $scope = TenantScope::fromTrustedContext($tenantId, $identity);
        return $this->contexts->run(
            new SystemExecutionContext($system),
            fn (): int => ScheduledTenantContext::run($scope, fn (): int => $this->runForTenant($scope, $output)),
        );
    }

    private function runForTenant(TenantScope $scope, Output $output): int
    {
        $this->modules->assertScheduled('peanut.ai');
        $lockKey = 'peanut.ai:refresh';
        if (!$this->locks->acquire($scope, $lockKey)) {
            $output->writeln('当前租户已有 AI 刷新任务在运行，本轮跳过。');
            return 0;
        }
        try {
            $output->writeln(json_encode($this->refresh->run($scope), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            return 0;
        } finally {
            $this->locks->release($scope, $lockKey);
        }
    }
}
