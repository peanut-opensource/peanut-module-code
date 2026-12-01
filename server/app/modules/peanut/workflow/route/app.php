<?php

declare(strict_types=1);

use PeanutAdmin\Modules\Workflow\Controller\WorkflowController;
use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use think\facade\Route;

if (($peanutRouteApplication ?? null) !== 'adminapi') {
    return;
}

if (is_file(__DIR__ . '/design.php')) {
    require __DIR__ . '/design.php';
}

Route::group('v1/workflow/workflow', function (): void {
    Route::get('summary/:moduleKey/:workflowKey', [WorkflowController::class, 'summary'])->option(['peanut_permission' => 'peanut.workflow.instance.start']);
    Route::get('inbox', [WorkflowController::class, 'inbox'])->option(['peanut_permission' => 'peanut.workflow.instance.read']);
    Route::post('start', [WorkflowController::class, 'start'])->option(['peanut_permission' => 'peanut.workflow.instance.start']);
    Route::get('events/:instanceKey', [WorkflowController::class, 'events'])->option(['peanut_permission' => 'peanut.workflow.instance.read']);
    Route::get('materials/:instanceKey', [WorkflowController::class, 'materials'])->option(['peanut_permission' => 'peanut.workflow.instance.read']);
    Route::get('instance/:instanceKey', [WorkflowController::class, 'instance'])->option(['peanut_permission' => 'peanut.workflow.instance.read']);
    Route::post('reconcile/:instanceKey', [WorkflowController::class, 'reconcile'])->option(['peanut_permission' => 'peanut.workflow.diagnostics.read']);
    Route::get('diagnostics/:instanceKey', [WorkflowController::class, 'diagnostics'])->option(['peanut_permission' => 'peanut.workflow.diagnostics.read']);
    Route::post('recover/:instanceKey', [WorkflowController::class, 'recover'])->option(['peanut_permission' => 'peanut.workflow.diagnostics.retry']);
    Route::get('notification-diagnostics/:instanceKey', [WorkflowController::class, 'notificationDiagnostics'])->option(['peanut_permission' => 'peanut.workflow.diagnostics.read']);
    Route::post('recover-notification/:instanceKey', [WorkflowController::class, 'recoverNotification'])->option(['peanut_permission' => 'peanut.workflow.diagnostics.retry']);
    foreach (['claim', 'release', 'decide', 'complete', 'returnTask', 'resubmit'] as $method) {
        $permission = $method === 'returnTask' ? 'return' : $method;
        Route::post(($method === 'returnTask' ? 'return-task' : $method) . '/:workItemKey', [WorkflowController::class, $method])->option(['peanut_permission' => 'peanut.workflow.' . ($method === 'resubmit' ? 'instance.resubmit' : 'task.' . $permission)]);
    }
    foreach (['withdraw', 'terminate', 'retry', 'reassign'] as $method) {
        Route::post($method . '/:instanceKey', [WorkflowController::class, $method])->option(['peanut_permission' => 'peanut.workflow.' . (in_array($method, ['retry', 'reassign'], true) ? 'diagnostics.' : 'instance.') . $method]);
    }
})->pattern([
    'moduleKey' => '[a-z][a-z0-9]*(?:-[a-z0-9]+)*(?:\.[a-z][a-z0-9]*(?:-[a-z0-9]+)*)*',
    'workflowKey' => '[a-z][a-z0-9]*(?:[.-][a-z0-9]+)*',
])->completeMatch()->middleware(LoginMiddleware::class)->middleware(OfficialModuleMiddleware::class, 'peanut.workflow', 'http.admin')->middleware(AuthMiddleware::class)->middleware(OperationLogMiddleware::class);
