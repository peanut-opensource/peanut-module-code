<?php

declare(strict_types=1);

use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use PeanutAdmin\Modules\Ai\Controller\CatalogController;
use think\facade\Route;

if (($peanutRouteApplication ?? null) !== 'adminapi') {
    return;
}

Route::group(function (): void {
    Route::get('v1/ai/catalog/catalog', [CatalogController::class, 'catalog'])
        ->option(['peanut_permission' => 'peanut.ai.view']);
    Route::post('v1/ai/catalog/save', [CatalogController::class, 'save'])
        ->option(['peanut_permission' => 'peanut.ai.configure']);
    Route::post('v1/ai/catalog/discover', [CatalogController::class, 'discover'])
        ->option(['peanut_permission' => 'peanut.ai.configure']);
    Route::post('v1/ai/catalog/generate', [CatalogController::class, 'generate'])
        ->option(['peanut_permission' => 'peanut.ai.use']);
    Route::post('v1/ai/catalog/generate-text', [CatalogController::class, 'generateText'])
        ->option(['peanut_permission' => 'peanut.ai.use']);
    Route::post('v1/ai/catalog/stream-text', [CatalogController::class, 'streamText'])
        ->option(['peanut_permission' => 'peanut.ai.use']);
    Route::get('v1/ai/catalog/request-status', [CatalogController::class, 'requestStatus'])
        ->option(['peanut_permission' => 'peanut.ai.use']);
    Route::get('v1/ai/catalog/tasks', [CatalogController::class, 'tasks'])
        ->option(['peanut_permission' => 'peanut.ai.use']);
    Route::get('v1/ai/catalog/task-thumbnails', [CatalogController::class, 'taskThumbnails'])
        ->option(['peanut_permission' => 'peanut.ai.use']);
    Route::post('v1/ai/catalog/run-task', [CatalogController::class, 'runTask'])
        ->option(['peanut_permission' => 'peanut.ai.use']);
})->middleware(LoginMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.ai', 'http.admin')
    ->middleware(AuthMiddleware::class);
