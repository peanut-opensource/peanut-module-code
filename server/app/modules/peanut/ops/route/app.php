<?php

declare(strict_types=1);

use PeanutAdmin\Modules\Ops\Controller\UpgradeController;
use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use think\facade\Route;

if (($peanutRouteApplication ?? null) !== 'adminapi') {
    return;
}

Route::group(function (): void {
    Route::get('v1/ops/upgrade', [UpgradeController::class, 'index'])->option(['peanut_permission'=>'peanut.ops.upgrade']);
    Route::post('v1/ops/upgrade', [UpgradeController::class, 'index'])->option(['peanut_permission'=>'peanut.ops.upgrade']);
})->middleware(LoginMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.ops', 'http.admin')
    ->middleware(AuthMiddleware::class)
    ->middleware(OperationLogMiddleware::class);
