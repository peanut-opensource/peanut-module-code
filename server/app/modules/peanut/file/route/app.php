<?php

declare(strict_types=1);

use PeanutAdmin\Modules\File\Controller\FileController;
use PeanutAdmin\Modules\File\Controller\UploadController;
use app\api\controller\UploadController as ApiUploadController;
use app\api\controller\StorageController as ApiStorageController;
use app\platform\controller\PlatformStorageController;
use app\api\middleware\CheckTokenMiddleware;
use app\platform\http\middleware\PlatformLoginMiddleware;
use app\platform\http\middleware\PlatformPermissionMiddleware;
use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use think\facade\Route;

if (($peanutRouteApplication ?? null) === 'adminapi') {
    Route::group(function (): void {
        Route::post('v1/file/upload/image', [UploadController::class, 'image'])->option(['peanut_permission' => 'peanut.file.upload.image']);
        Route::post('v1/file/upload/video', [UploadController::class, 'video'])->option(['peanut_permission' => 'peanut.file.upload.video']);
        Route::post('v1/file/upload/file', [UploadController::class, 'file'])->option(['peanut_permission' => 'peanut.file.upload.file']);
        Route::get('v1/file/file/lists', [FileController::class, 'lists'])->option(['peanut_permission' => 'peanut.file.list']);
        Route::post('v1/file/file/resolve', [FileController::class, 'resolve'])->option(['peanut_authenticated_module' => 'peanut.file']);
        Route::post('v1/file/file-visibility/preview', [\PeanutAdmin\Modules\File\Controller\FileVisibilityController::class, 'preview'])
            ->completeMatch()
            ->option(['peanut_permission' => 'peanut.file.visibility.change']);
        Route::post('v1/file/file-visibility/submit', [\PeanutAdmin\Modules\File\Controller\FileVisibilityController::class, 'submit'])
            ->completeMatch()
            ->option(['peanut_permission' => 'peanut.file.visibility.change']);
        Route::get('v1/file/file-visibility/recent', [\PeanutAdmin\Modules\File\Controller\FileVisibilityController::class, 'recent'])
            ->completeMatch()
            ->option(['peanut_permission' => 'peanut.file.visibility.change']);
        Route::get('v1/file/file-visibility/status/:batchKey', [\PeanutAdmin\Modules\File\Controller\FileVisibilityController::class, 'status'])
            ->completeMatch()
            ->option(['peanut_permission' => 'peanut.file.visibility.change']);
        Route::post('v1/file/file-visibility/resume/:batchKey', [\PeanutAdmin\Modules\File\Controller\FileVisibilityController::class, 'resume'])
            ->completeMatch()
            ->option(['peanut_permission' => 'peanut.file.visibility.change']);
        Route::get('v1/file/file/assets', [FileController::class, 'assets'])
            ->option(['peanut_permission' => 'peanut.file.list']);
        Route::post('v1/file/file/move', [FileController::class, 'move'])->option(['peanut_permission' => 'peanut.file.move']);
        Route::post('v1/file/file/rename', [FileController::class, 'rename'])->option(['peanut_permission' => 'peanut.file.rename']);
        Route::post('v1/file/file/delete', [FileController::class, 'delete'])->option(['peanut_permission' => 'peanut.file.delete']);
        Route::get('v1/file/file/pending-snapshots', [FileController::class,'pendingSnapshots'])->option(['peanut_permission' => 'peanut.file.manage']);
        Route::post('v1/file/file/recover-snapshot', [FileController::class,'recoverSnapshot'])->option(['peanut_permission' => 'peanut.file.delete']);
        Route::get('v1/file/file/list-cate', [FileController::class, 'listCate'])->option(['peanut_permission' => 'peanut.file.category.list']);
        Route::post('v1/file/file/add-cate', [FileController::class, 'addCate'])->option(['peanut_permission' => 'peanut.file.category.add']);
        Route::post('v1/file/file/edit-cate', [FileController::class, 'editCate'])->option(['peanut_permission' => 'peanut.file.category.edit']);
        Route::post('v1/file/file/del-cate', [FileController::class, 'delCate'])->option(['peanut_permission' => 'peanut.file.category.delete']);
    })->middleware(LoginMiddleware::class)
        ->middleware(OfficialModuleMiddleware::class, 'peanut.file', 'http.admin')
        ->middleware(AuthMiddleware::class)
        ->middleware(OperationLogMiddleware::class);
}

if (($peanutRouteApplication ?? null) === 'api') {
    Route::get('v1/file/storage/delivery', [ApiStorageController::class, 'delivery']);
    if (isset($peanutRouteModules['peanut.member'])) {
        Route::post('v1/file/upload/image', [ApiUploadController::class, 'image'])->option(['peanut_member_operation' => 'http.member.post.v1/upload/image'])
            ->middleware(CheckTokenMiddleware::class)
            ->middleware(OfficialModuleMiddleware::class, 'peanut.file', 'http.member-upload');
    }
}

if (($peanutRouteApplication ?? null) === 'platform') {
    Route::get('v1/file/platform-storage/accounts', [PlatformStorageController::class, 'accounts'])
        ->completeMatch()->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.storage.account.read');
    Route::get('v1/file/platform-storage/spaces', [PlatformStorageController::class, 'spaces'])
        ->completeMatch()->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.storage.space.read');
    Route::get('v1/file/platform-storage/routes', [PlatformStorageController::class, 'routes'])
        ->completeMatch()->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.storage.route.read');
    Route::get('v1/file/platform-storage/snapshot', [PlatformStorageController::class, 'snapshot'])
        ->completeMatch()->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.storage.legacy.read');
    Route::post('v1/file/platform-storage/create-account', [PlatformStorageController::class, 'createAccount'])
        ->completeMatch()->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.ops.maintenance.manage');
    Route::post('v1/file/platform-storage/update-account', [PlatformStorageController::class, 'updateAccount'])
        ->completeMatch()->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.ops.maintenance.manage');
    Route::post('v1/file/platform-storage/create-space', [PlatformStorageController::class, 'createSpace'])
        ->completeMatch()->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.ops.maintenance.manage');
    Route::post('v1/file/platform-storage/update-space', [PlatformStorageController::class, 'updateSpace'])
        ->completeMatch()->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.ops.maintenance.manage');
    Route::post('v1/file/platform-storage/set-route', [PlatformStorageController::class, 'setRoute'])
        ->completeMatch()->middleware(PlatformLoginMiddleware::class)
        ->middleware(PlatformPermissionMiddleware::class, 'platform.ops.maintenance.manage');
}
