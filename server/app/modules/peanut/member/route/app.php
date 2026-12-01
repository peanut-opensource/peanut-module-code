<?php

declare(strict_types=1);

use PeanutAdmin\Modules\Member\Controller\MemberController;
use PeanutAdmin\Modules\Member\Controller\MemberTagController;
use PeanutAdmin\Modules\Member\Controller\AccountLogController;
use PeanutAdmin\Modules\Member\Controller\MemberLoginController as ApiLoginController;
use PeanutAdmin\Modules\Member\Controller\MemberSelfController as ApiUserController;
use PeanutAdmin\Modules\Member\Controller\MemberAccountLogController as ApiAccountLogController;
use app\api\middleware\CheckTokenMiddleware;
use app\api\middleware\PublicTenantModuleMiddleware;
use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use think\facade\Route;

if (($peanutRouteApplication ?? null) === 'adminapi') {
    Route::group(function (): void {
        Route::get('v1/member/member/lists', [MemberController::class, 'lists'])->option(['peanut_permission' => 'peanut.member.list']);
        Route::get('v1/member/member/detail', [MemberController::class, 'detail'])->option(['peanut_permission' => 'peanut.member.detail']);
        Route::post('v1/member/member/add', [MemberController::class, 'add'])->option(['peanut_permission' => 'peanut.member.add']);
        Route::post('v1/member/member/edit', [MemberController::class, 'edit'])->option(['peanut_permission' => 'peanut.member.edit']);
        Route::post('v1/member/member/update-status', [MemberController::class, 'updateStatus'])->option(['peanut_permission' => 'peanut.member.update-status']);
        Route::post('v1/member/member/adjust-money', [MemberController::class, 'adjustMoney'])->option(['peanut_permission' => 'peanut.member.balance.adjust']);
        Route::get('v1/member/member-tag/lists', [MemberTagController::class, 'lists'])->option(['peanut_permission' => 'peanut.member.tag.list']);
        Route::post('v1/member/member-tag/add', [MemberTagController::class, 'add'])->option(['peanut_permission' => 'peanut.member.tag.add']);
        Route::post('v1/member/member-tag/edit', [MemberTagController::class, 'edit'])->option(['peanut_permission' => 'peanut.member.tag.edit']);
        Route::post('v1/member/member-tag/delete', [MemberTagController::class, 'delete'])->option(['peanut_permission' => 'peanut.member.tag.delete']);
        Route::get('v1/member/account-log/lists', [AccountLogController::class, 'lists'])->option(['peanut_permission' => 'peanut.member.account-log.list']);
        Route::get('v1/member/account-log/get-um-change-type', [AccountLogController::class, 'getUmChangeType'])->option(['peanut_permission' => 'peanut.member.account-log.change-types']);
    })->middleware(LoginMiddleware::class)
        ->middleware(OfficialModuleMiddleware::class, 'peanut.member', 'http.admin')
        ->middleware(AuthMiddleware::class)
        ->middleware(OperationLogMiddleware::class);
}

if (($peanutRouteApplication ?? null) !== 'api') {
    return;
}

Route::post('v1/member/member-login/logout', [ApiLoginController::class, 'logout'])->option(['peanut_member_operation' => 'http.member.post.v1/login/logout'])
    ->middleware(CheckTokenMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.member', 'http.member');

Route::post('v1/member/member-login/register', [ApiLoginController::class, 'register'])
    ->middleware(PublicTenantModuleMiddleware::class, 'peanut.member.public-auth', 'peanut.member', 'member.register');
Route::post('v1/member/member-login/account', [ApiLoginController::class, 'account'])
    ->middleware(PublicTenantModuleMiddleware::class, 'peanut.member.public-auth', 'peanut.member', 'member.login');
if (isset($peanutRouteModules['peanut.notification'])) {
    Route::post('v1/member/member-verification/send-code', [\PeanutAdmin\Modules\Member\Controller\MemberVerificationController::class, 'sendCode'])
        ->middleware(PublicTenantModuleMiddleware::class, 'peanut.notice.verification', 'peanut.notification', 'notice.verification.send');
    foreach ([
        ['v1/member/member-login/mobile', 'mobile', 'notice.verification.verify', 'http.mobile-login'],
        ['v1/member/member-login/reset-password', 'resetPassword', 'notice.verification.verify', 'http.reset-password'],
    ] as [$path, $action, $noticeOperation, $memberOperation]) {
        Route::post($path, [ApiLoginController::class, $action])
            ->middleware(PublicTenantModuleMiddleware::class, 'peanut.notice.verification', 'peanut.notification', $noticeOperation)
            ->middleware(OfficialModuleMiddleware::class, 'peanut.member', $memberOperation);
    }
}

$peanutRouteModules = $peanutRouteModules ?? [];
Route::group(function () use ($peanutRouteModules): void {
    Route::get('v1/member/member-self/center', [ApiUserController::class, 'center'])->option(['peanut_member_operation' => 'http.member.get.v1/user/center']);
    Route::get('v1/member/member-self/info', [ApiUserController::class, 'info'])->option(['peanut_member_operation' => 'http.member.get.v1/user/info']);
    Route::post('v1/member/member-self/set-info', [ApiUserController::class, 'setInfo'])->option(['peanut_member_operation' => 'http.member.post.v1/user/setInfo']);
    Route::post('v1/member/member-self/change-password', [ApiUserController::class, 'changePassword'])->option(['peanut_member_operation' => 'http.member.post.v1/user/changePassword']);
    if (isset($peanutRouteModules['peanut.notification'])) {
        Route::post('v1/member/member-self/bind-mobile', [ApiUserController::class, 'bindMobile'])->option(['peanut_member_operation' => 'http.member.post.v1/user/bindMobile']);
    }
    Route::get('v1/member/member-account-log/lists', [ApiAccountLogController::class, 'lists'])->option(['peanut_member_operation' => 'http.member.get.v1/account_log/lists']);
})->middleware(CheckTokenMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.member', 'http.member');
