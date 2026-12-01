<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Identity\Module;

use app\common\execution\CurrentExecutionContext;
use DateTimeImmutable;
use PeanutAdmin\Modules\Identity\Contract\TenantModuleStateQueries;
use PeanutAdmin\Kernel\Tenancy\TenantScope;

final readonly class ModuleAvailabilityService implements \PeanutAdmin\Kernel\Module\ModuleAvailability
{
    public function __construct(
        private \PeanutAdmin\Kernel\Module\CompiledModuleRegistry $registry,
        private TenantModuleStateQueries $installations = new TenantModuleStateQueries(),
    ) {}

    public function assertAvailable(
        TenantScope $scope,
        string $moduleKey,
        DateTimeImmutable $now,
        bool $lock = false,
    ): void {
        $this->assertDeployment($moduleKey, $lock);
        $this->assertTenant($scope, $moduleKey, $now, $lock);
    }

    public function assertDeployment(string $moduleKey, bool $lock = false): void
    {
        $manifest = $this->registry->requireManifest($moduleKey);
        $installation = $this->installations->installationRecord($moduleKey, $lock);
        if ($installation === null) {
            throw new \PeanutAdmin\Kernel\Module\ModuleException('MODULE_NOT_INSTALLED', "Module {$moduleKey} is not installed.");
        }
        if ($installation['status'] !== 'active') {
            throw new \PeanutAdmin\Kernel\Module\ModuleException('MODULE_INSTALLATION_FAILED', "Module {$moduleKey} is not active.");
        }
        if ((string) $installation['installed_version'] !== (string) ($manifest->data['version'] ?? '')
            || (int) $installation['manifest_schema_version'] !== (int) ($manifest->data['schema_version'] ?? 0)
            || !hash_equals($manifest->digest, (string) $installation['manifest_digest'])) {
            throw new \PeanutAdmin\Kernel\Module\ModuleException(
                'MODULE_INSTALLATION_MISMATCH',
                "Installed Module manifest does not match the compiled registry: {$moduleKey}",
            );
        }
    }

    public function assertTenant(
        TenantScope $scope,
        string $moduleKey,
        DateTimeImmutable $now,
        bool $lock = false,
    ): void {
        $tenantId = $scope->tenantId();
        $current = app(CurrentExecutionContext::class)->current();
        if ($current?->tenantId() !== null && $current->tenantId() !== $tenantId) {
            throw new \DomainException('EXECUTION_TENANT_CONTEXT_MISMATCH');
        }
        if (!$this->installations->tenantIsActive($tenantId, $lock)) {
            throw new \PeanutAdmin\Kernel\Module\ModuleException('CONTEXT_TENANT_REQUIRED', 'Tenant is not active.');
        }
    }
}
