<?php

declare(strict_types=1);

use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use PeanutAdmin\Modules\Settings\Controller\SettingsController;
use think\facade\Route;

if (($peanutRouteApplication ?? null) !== 'adminapi') {
    return;
}

Route::group(function (): void {
    Route::get('v1/settings/settings/index', [SettingsController::class, 'index'])
        ->option(['peanut_permission' => 'peanut.settings.read']);
    Route::put('v1/settings/settings/replace/:moduleKey/:settingKey', [SettingsController::class, 'replace'])
        ->option(['peanut_permission' => 'peanut.settings.manage']);
    Route::delete('v1/settings/settings/unset/:moduleKey/:settingKey', [SettingsController::class, 'unset'])
        ->option(['peanut_permission' => 'peanut.settings.manage']);
})->middleware(LoginMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.settings', 'http.admin')
    ->middleware(AuthMiddleware::class)
    ->middleware(OperationLogMiddleware::class);
