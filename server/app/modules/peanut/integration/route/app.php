<?php

declare(strict_types=1);

use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use PeanutAdmin\Modules\Integration\Controller\MachineIdentityController;
use PeanutAdmin\Modules\Integration\Controller\SessionSecurityController;
use PeanutAdmin\Modules\Integration\Controller\WebhookController;
use PeanutAdmin\Modules\Integration\Controller\WebhookDeliveryController;
use think\facade\Route;

if (($peanutRouteApplication ?? null) !== 'adminapi') {
    return;
}

Route::group(function (): void {
    Route::get('v1/integration/machine-identity/index', [MachineIdentityController::class, 'index'])
        ->option(['peanut_permission' => 'peanut.integration.machine.read']);
    Route::post('v1/integration/machine-identity/create', [MachineIdentityController::class, 'create'])
        ->option(['peanut_permission' => 'peanut.integration.machine.manage']);
    Route::post('v1/integration/machine-identity/rotate/:identityKey', [MachineIdentityController::class, 'rotate'])
        ->option(['peanut_permission' => 'peanut.integration.machine.manage']);
    Route::delete('v1/integration/machine-identity/revoke/:identityKey', [MachineIdentityController::class, 'revoke'])
        ->option(['peanut_permission' => 'peanut.integration.machine.manage']);

    Route::get('v1/integration/webhook/index', [WebhookController::class, 'index'])
        ->option(['peanut_permission' => 'peanut.integration.webhook.read']);
    Route::post('v1/integration/webhook/create', [WebhookController::class, 'create'])
        ->option(['peanut_permission' => 'peanut.integration.webhook.manage']);
    Route::post('v1/integration/webhook/rotate-secret/:endpointKey', [WebhookController::class, 'rotateSecret'])
        ->option(['peanut_permission' => 'peanut.integration.webhook.manage']);
    Route::delete('v1/integration/webhook/disable/:endpointKey', [WebhookController::class, 'disable'])
        ->option(['peanut_permission' => 'peanut.integration.webhook.manage']);

    Route::get('v1/integration/webhook-delivery/index', [WebhookDeliveryController::class, 'index'])
        ->option(['peanut_permission' => 'peanut.integration.delivery.read']);
    Route::get('v1/integration/webhook-delivery/attempts/:deliveryKey', [WebhookDeliveryController::class, 'attempts'])
        ->option(['peanut_permission' => 'peanut.integration.delivery.read']);

    Route::get('v1/integration/session-security/index', [SessionSecurityController::class, 'index'])
        ->option(['peanut_permission' => 'peanut.integration.session.read']);
    Route::post('v1/integration/session-security/revoke/:sessionKey', [SessionSecurityController::class, 'revoke'])
        ->option(['peanut_permission' => 'peanut.integration.session.revoke']);
})->completeMatch()->middleware(LoginMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.integration', 'http.admin')
    ->middleware(AuthMiddleware::class)
    ->middleware(OperationLogMiddleware::class);
