<?php

declare(strict_types=1);

use PeanutAdmin\Modules\Task\Controller\CrontabController;
use PeanutAdmin\Modules\Task\Controller\TaskJobController;
use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use think\facade\Route;

if (($peanutRouteApplication ?? null) !== 'adminapi') {
    return;
}

Route::group(function (): void {
    Route::get('v1/task/crontab/lists', [CrontabController::class, 'lists'])->option(['peanut_permission' => 'peanut.task.list']);
    Route::get('v1/task/crontab/detail', [CrontabController::class, 'detail'])->option(['peanut_permission' => 'peanut.task.detail']);
    Route::get('v1/task/crontab/expression', [CrontabController::class, 'expression'])->option(['peanut_permission' => 'peanut.task.expression']);
    Route::post('v1/task/crontab/add', [CrontabController::class, 'add'])->option(['peanut_permission' => 'peanut.task.add']);
    Route::post('v1/task/crontab/edit', [CrontabController::class, 'edit'])->option(['peanut_permission' => 'peanut.task.edit']);
    Route::post('v1/task/crontab/delete', [CrontabController::class, 'delete'])->option(['peanut_permission' => 'peanut.task.delete']);
    Route::post('v1/task/crontab/operate', [CrontabController::class, 'operate'])->option(['peanut_permission' => 'peanut.task.operate']);
    Route::get('v1/task/task-job/index', [TaskJobController::class, 'index'])
        ->option(['peanut_permission' => 'peanut.task.jobs.read']);
    Route::post('v1/task/task-job/cancel/:jobKey', [TaskJobController::class, 'cancel'])
        ->option(['peanut_permission' => 'peanut.task.jobs.manage']);
    Route::post('v1/task/task-job/retry/:jobKey', [TaskJobController::class, 'retry'])
        ->option(['peanut_permission' => 'peanut.task.jobs.manage']);
})->middleware(LoginMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.task', 'http.admin')
    ->middleware(AuthMiddleware::class)
    ->middleware(OperationLogMiddleware::class);
