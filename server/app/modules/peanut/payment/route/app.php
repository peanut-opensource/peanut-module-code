<?php

declare(strict_types=1);

use PeanutAdmin\Modules\Payment\Controller\PayConfigController;
use PeanutAdmin\Modules\Payment\Controller\RechargeSettingController;
use PeanutAdmin\Modules\Payment\Controller\RechargeController;
use PeanutAdmin\Modules\Payment\Controller\RefundController;
use PeanutAdmin\Modules\Payment\Controller\PaymentNotifyController as ApiPaymentNotifyController;
use PeanutAdmin\Modules\Payment\Controller\MemberRechargeController as ApiRechargeController;
use app\api\middleware\CheckTokenMiddleware;
use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use think\facade\Route;

if (($peanutRouteApplication ?? null) === 'adminapi') {
    Route::group(function (): void {
        Route::get('v1/payment/pay-config/get-config', [PayConfigController::class, 'getConfig'])->option(['peanut_permission' => 'peanut.payment.settings.detail']);
        Route::post('v1/payment/pay-config/set-config', [PayConfigController::class, 'setConfig'])->option(['peanut_permission' => 'peanut.payment.settings.save']);
        Route::get('v1/payment/recharge-setting/config', [RechargeSettingController::class, 'config'])->option(['peanut_permission' => 'peanut.payment.recharge-settings.detail']);
        Route::post('v1/payment/recharge-setting/save', [RechargeSettingController::class, 'save'])->option(['peanut_permission' => 'peanut.payment.recharge-settings.save']);
        Route::get('v1/payment/recharge/lists', [RechargeController::class, 'lists'])->option(['peanut_permission' => 'peanut.payment.recharge.list']);
        Route::post('v1/payment/recharge/refund', [RechargeController::class, 'refund'])->option(['peanut_permission' => 'peanut.payment.recharge.refund']);
        Route::post('v1/payment/recharge/refund-again', [RechargeController::class, 'refundAgain'])->option(['peanut_permission' => 'peanut.payment.refund.retry']);
        Route::get('v1/payment/refund/stat', [RefundController::class, 'stat'])->option(['peanut_permission' => 'peanut.payment.refund.stat']);
        Route::get('v1/payment/refund/record', [RefundController::class, 'record'])->option(['peanut_permission' => 'peanut.payment.refund.list']);
        Route::get('v1/payment/refund/log', [RefundController::class, 'log'])->option(['peanut_permission' => 'peanut.payment.refund.log']);
    })->middleware(LoginMiddleware::class)
        ->middleware(OfficialModuleMiddleware::class, 'peanut.payment', 'http.admin')
        ->middleware(AuthMiddleware::class)
        ->middleware(OperationLogMiddleware::class);
}

if (($peanutRouteApplication ?? null) !== 'api') {
    return;
}

Route::post('v1/payment/notify/wechat/:binding', [ApiPaymentNotifyController::class, 'wechat']);
Route::post('v1/payment/notify/alipay/:binding', [ApiPaymentNotifyController::class, 'alipay']);

Route::group(function (): void {
    Route::get('v1/payment/member-recharge/config', [ApiRechargeController::class, 'config'])->option(['peanut_member_operation' => 'http.member.get.v1/recharge/config']);
    Route::post('v1/payment/member-recharge/create', [ApiRechargeController::class, 'create'])->option(['peanut_member_operation' => 'http.member.post.v1/recharge/create']);
    Route::post('v1/payment/member-recharge/prepay', [ApiRechargeController::class, 'prepay'])->option(['peanut_member_operation' => 'http.member.post.v1/recharge/prepay']);
    Route::get('v1/payment/member-recharge/detail', [ApiRechargeController::class, 'detail'])->option(['peanut_member_operation' => 'http.member.get.v1/recharge/detail']);
    Route::get('v1/payment/member-recharge/lists', [ApiRechargeController::class, 'lists'])->option(['peanut_member_operation' => 'http.member.get.v1/recharge/lists']);
})->middleware(CheckTokenMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.payment', 'http.member');
