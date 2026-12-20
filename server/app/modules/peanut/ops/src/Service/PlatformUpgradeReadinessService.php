<?php
declare(strict_types=1);

namespace PeanutAdmin\Modules\Ops\Service;

use PeanutAdmin\Kernel\Context\PlatformContext;
use PeanutAdmin\Modules\Ops\Domain\Application\OpsConsoleException;
use PeanutAdmin\Modules\Ops\Domain\Application\PlatformPermissionChecker;
use PeanutAdmin\Modules\Ops\Domain\Package;

final readonly class PlatformUpgradeReadinessService
{
    public function __construct(
        private string $projectRoot,
        object $moduleGovernance,
        object $backups,
        object $maintenance,
        private PlatformPermissionChecker $permissions,
    ) {}

    public function snapshot(PlatformContext $context, array $runtime = []): array
    {
        if (!$this->permissions->allows($context, Package::READ_PERMISSION)) throw OpsConsoleException::denied();
        return $this->production($runtime['identity'] ?? []);
    }

    public function production(array $runtime = []): array
    {
        $delivery = new ProductionDelivery($this->projectRoot);
        $target = null;
        $state = 'blocked';
        $code = 'SOURCE_IDENTITY_UNKNOWN';
        if (is_file($this->projectRoot . '/production.json')) {
            $identity = $delivery->identity();
            $runtime = ['release_key'=>$identity['version']];
            try {
                $advice = $delivery->advice();
                $code = 'UPGRADE_CURRENT';
                if ($advice !== null) {
                    $state = 'ready';
                    $code = 'UPGRADE_READY';
                    $target = ['release_key'=>$advice['version'], 'sha256'=>$advice['sha256'],
                        'migrations'=>$advice['migrations'], 'notes'=>$advice['notes'] ?? ''];
                }
            } catch (\RuntimeException|\JsonException $error) {
                $code = 'OPS_DELIVERY_UNAVAILABLE';
            }
        }
        unset($runtime['built_at']);
        return ['state'=>$state, 'code'=>$code, 'preflight'=>compact('state','code'),
            'source'=>['runtime'=>$runtime], 'target'=>$target];
    }
}
