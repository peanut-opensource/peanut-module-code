<?php

declare(strict_types=1);

use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use PeanutAdmin\Modules\AiAccess\Controller\CatalogController;
use think\facade\Route;

if (($peanutRouteApplication ?? null) !== 'adminapi') {
    return;
}

Route::group(function (): void {
    Route::get('v1/custom/ai-access/catalog/catalog', [CatalogController::class, 'catalog'])
        ->option(['peanut_permission' => 'peanut.ai-access.view']);
    Route::post('v1/custom/ai-access/catalog/save', [CatalogController::class, 'save'])
        ->option(['peanut_permission' => 'peanut.ai-access.configure']);
    Route::post('v1/custom/ai-access/catalog/discover', [CatalogController::class, 'discover'])
        ->option(['peanut_permission' => 'peanut.ai-access.configure']);
    Route::post('v1/custom/ai-access/catalog/generate', [CatalogController::class, 'generate'])
        ->option(['peanut_permission' => 'peanut.ai-access.use']);
    Route::get('v1/custom/ai-access/catalog/request-status', [CatalogController::class, 'requestStatus'])
        ->option(['peanut_permission' => 'peanut.ai-access.use']);
})->middleware(LoginMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.ai-access', 'http.admin')
    ->middleware(AuthMiddleware::class);
