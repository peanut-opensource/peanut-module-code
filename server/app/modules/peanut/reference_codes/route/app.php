<?php

declare(strict_types=1);

use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use app\platform\http\middleware\PlatformLoginMiddleware;
use app\platform\http\middleware\PlatformPermissionMiddleware;
use PeanutAdmin\Modules\ReferenceCodes\Controller\DictionaryCatalogController;
use PeanutAdmin\Modules\ReferenceCodes\Controller\PlatformDictionaryController;
use think\facade\Route;

$application = $peanutRouteApplication ?? null;
if ($application === 'platform') {
    Route::get('v1/reference-codes/platform-dictionary/types', [PlatformDictionaryController::class, 'types'])
        ->completeMatch()
        ->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.tenant.read');
    Route::post('v1/reference-codes/platform-dictionary/tenant-mode/:type', [PlatformDictionaryController::class, 'tenantMode'])
        ->pattern(['type' => '[A-Za-z0-9_-]{1,100}'])
        ->completeMatch()
        ->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.ops.maintenance.manage');
    return;
}
if ($application !== 'adminapi') {
    return;
}

Route::group(function (): void {
    Route::get('v1/reference-codes/dictionary-catalog/types', [DictionaryCatalogController::class, 'types'])
        ->option(['peanut_permission' => 'peanut.reference-codes.read']);
    Route::get('v1/reference-codes/dictionary-catalog/detail/:type', [DictionaryCatalogController::class, 'detail'])
        ->option(['peanut_permission' => 'peanut.reference-codes.read']);
    Route::post('v1/reference-codes/dictionary-catalog/mode/:type', [DictionaryCatalogController::class, 'mode'])
        ->option(['peanut_permission' => 'peanut.reference-codes.manage']);
    Route::post('v1/reference-codes/dictionary-catalog/override/:type', [DictionaryCatalogController::class, 'override'])
        ->option(['peanut_permission' => 'peanut.reference-codes.manage']);
    Route::post('v1/reference-codes/dictionary-catalog/clear-override/:type', [DictionaryCatalogController::class, 'clearOverride'])
        ->option(['peanut_permission' => 'peanut.reference-codes.manage']);
})->pattern([
    'type' => '[A-Za-z0-9_-]{1,100}',
])->caseUrl(true)->completeMatch()->middleware(LoginMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.reference-codes', 'http.admin')
    ->middleware(AuthMiddleware::class)
    ->middleware(OperationLogMiddleware::class);
