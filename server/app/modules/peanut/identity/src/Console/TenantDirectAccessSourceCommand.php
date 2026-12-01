<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Console;

use app\common\execution\ContextualCommand;
use app\common\execution\CurrentExecutionContext;
use app\common\execution\ExecutionContextStore;
use app\common\execution\InstanceExecutionContext;
use PeanutAdmin\Modules\Identity\Authorization\TenantDirectAccessMigration;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/** Native instance CLI entry. It is unavailable to HTTP handlers and tenant schedules. */
final class TenantDirectAccessSourceCommand extends ContextualCommand
{
    public static function __make(\think\App $app): self
    {
        return new self($app->make(TenantDirectAccessMigration::class),
            $app->make(ExecutionContextStore::class), $app->make(CurrentExecutionContext::class));
    }

    public function __construct(
        private readonly ?TenantDirectAccessMigration $migration = null,
        ?ExecutionContextStore $contexts = null,
        ?CurrentExecutionContext $execution = null,
    ) {
        parent::__construct($contexts, $execution);
    }

    protected function configure(): void
    {
        $this->setName('identity:tenant-access-source')
            ->setDescription('Preview or select the direct menu/API authorization source for one tenant')
            ->addOption('tenant', null, Option::VALUE_REQUIRED, 'Exact tenant ID')
            ->addOption('plan', null, Option::VALUE_REQUIRED, 'Exact plan ID, independent of any license')
            ->addOption('action', null, Option::VALUE_REQUIRED, 'preview, apply or rollback', 'preview')
            ->addOption('decisions', null, Option::VALUE_REQUIRED, 'JSON file containing reviewed standalone or retired exact API IDs')
            ->addOption('reason', null, Option::VALUE_REQUIRED, 'Audit reason for apply or rollback');
    }

    protected function handle(Input $input, Output $output): int
    {
        $context = $this->executionContext()->current();
        if (PHP_SAPI !== 'cli' || !$this->establishedInstanceContext() || !$context instanceof InstanceExecutionContext) {
            throw new \DomainException('TENANT_DIRECT_MIGRATION_ROOT_REQUIRED');
        }
        $tenantId = $this->id($input->getOption('tenant'));
        $planId = $this->id($input->getOption('plan'));
        $result = ($this->migration ?? throw new \LogicException('COMMAND_DEPENDENCIES_NOT_INJECTED'))->run(
            $context, (string) $input->getOption('action'), $tenantId, $planId,
            $this->decisions($input->getOption('decisions')), (string) $input->getOption('reason'),
        );
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return 0;
    }

    private function id(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/^[1-9][0-9]{0,17}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('TENANT_DIRECT_MIGRATION_TARGET_INVALID');
        }
        return (int) $value;
    }

    private function decisions(mixed $path): array
    {
        if ($path === null) {
            return [];
        }
        if (!is_string($path) || !is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException('TENANT_DIRECT_DECISIONS_FILE_INVALID');
        }
        $decisions = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($decisions) || array_diff(array_keys($decisions), ['standalone_api_ids', 'retired_api_ids']) !== []
            || array_filter($decisions, static fn(mixed $ids): bool => !is_array($ids)) !== []) {
            throw new \InvalidArgumentException('TENANT_DIRECT_DECISIONS_INVALID');
        }
        return $decisions;
    }
}
