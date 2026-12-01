<?php

declare(strict_types=1);

use PeanutAdmin\Modules\ImportExport\Controller\OperationLogExportController;
use PeanutAdmin\Modules\ImportExport\Controller\ConfigurationTransferController;
use PeanutAdmin\Modules\ImportExport\Controller\ImportExportOperationController;
use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use think\facade\Route;

if (($peanutRouteApplication ?? null) !== 'adminapi') {
    return;
}

Route::group(function (): void {
    Route::post('v1/import-export/operation-log-export/export', [OperationLogExportController::class, 'export'])->option(['peanut_permission' => 'peanut.import-export.operation-log.export']);
    Route::get('v1/import-export/operation-log-export/export-status', [OperationLogExportController::class, 'exportStatus'])->option(['peanut_permission' => 'peanut.import-export.operation.status']);
    Route::get('v1/import-export/operation-log-export/export-download', [OperationLogExportController::class, 'exportDownload'])->option(['peanut_permission' => 'peanut.import-export.result.download']);
    Route::get('v1/import-export/configuration-transfer/export', [ConfigurationTransferController::class, 'export'])->option(['peanut_permission' => 'peanut.import-export.configuration.export']);
    Route::post('v1/import-export/configuration-transfer/dry-run', [ConfigurationTransferController::class, 'dryRun'])->option(['peanut_permission' => 'peanut.import-export.configuration.dry-run']);
    Route::post('v1/import-export/configuration-transfer/apply', [ConfigurationTransferController::class, 'apply'])->option(['peanut_permission' => 'peanut.import-export.configuration.apply']);
    Route::get('v1/import-export/import-export-operation/index', [ImportExportOperationController::class, 'index'])
        ->option(['peanut_permission' => 'peanut.import-export.operations.read']);
    Route::post('v1/import-export/import-export-operation/submit-import', [ImportExportOperationController::class, 'submitImport'])
        ->option(['peanut_permission' => 'peanut.import-export.operations.create']);
    Route::post('v1/import-export/import-export-operation/submit-export', [ImportExportOperationController::class, 'submitExport'])
        ->option(['peanut_permission' => 'peanut.import-export.operations.create']);
    Route::post('v1/import-export/import-export-operation/cancel/:operationKey', [ImportExportOperationController::class, 'cancel'])
        ->option(['peanut_permission' => 'peanut.import-export.operations.cancel']);
    Route::get('v1/import-export/import-export-operation/download/:fileKey', [ImportExportOperationController::class, 'download'])
        ->option(['peanut_permission' => 'peanut.import-export.operations.read']);
})->middleware(LoginMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.import-export', 'http.admin')
    ->middleware(AuthMiddleware::class)
    ->middleware(OperationLogMiddleware::class);
