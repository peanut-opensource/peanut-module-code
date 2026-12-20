<?php
declare(strict_types=1);

namespace PeanutAdmin\Modules\Ops\Controller;

use app\adminapi\controller\BaseAdminController;
use PeanutAdmin\Modules\Ops\Service\PlatformUpgradeExecutionService;
use PeanutAdmin\Modules\Ops\Service\PlatformUpgradeReadinessService;
use PeanutAdmin\Modules\Ops\Service\ProductionDelivery;
use think\response\Json;

final class UpgradeController extends BaseAdminController
{
    public function index(): Json
    {
        $this->tenantAdminActor();
        if ((new ProductionDelivery(dirname(app()->getRootPath())))->identity()['edition'] !== 'standalone') {
            return json(['msg'=>'仅单租户可用'],403);
        }
        $readiness = app(PlatformUpgradeReadinessService::class)->production();
        $tasks = app(PlatformUpgradeExecutionService::class);
        if ($this->request->isPost()) {
            if ($this->request->post() !== []) return json([],400);
            return $this->data($tasks->enqueue($this->tenantAdminContext(), $readiness,
                (string)$this->request->header('Idempotency-Key')));
        }
        return $this->data(['readiness'=>$readiness]+$tasks->history());
    }
}
