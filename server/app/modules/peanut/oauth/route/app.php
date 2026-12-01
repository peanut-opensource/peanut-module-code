<?php

declare(strict_types=1);

use PeanutAdmin\Modules\OAuth\Controller\MemberOAuthController as ApiOAuthController;
use PeanutAdmin\Modules\OAuth\Controller\OfficialAccountCallbackController as ApiOfficialAccountController;
use app\api\middleware\CheckTokenMiddleware;
use PeanutAdmin\Modules\OAuth\Controller\WebPageController;
use PeanutAdmin\Modules\OAuth\Controller\MiniProgramController;
use PeanutAdmin\Modules\OAuth\Controller\OfficialAccountController;
use PeanutAdmin\Modules\OAuth\Controller\OfficialAccountMenuController;
use PeanutAdmin\Modules\OAuth\Controller\OfficialAccountReplyController;
use PeanutAdmin\Modules\OAuth\Controller\OpenPlatformController;
use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use think\facade\Route;

if (($peanutRouteApplication ?? null) === 'adminapi') {
    Route::group(function (): void {
        Route::get('v1/oauth/web-page/get-config', [WebPageController::class, 'getConfig'])->option(['peanut_permission' => 'peanut.oauth.web-page.config']);
        Route::post('v1/oauth/web-page/set-config', [WebPageController::class, 'setConfig'])->option(['peanut_permission' => 'peanut.oauth.web-page.save']);
        Route::get('v1/oauth/mini-program/get-config', [MiniProgramController::class, 'getConfig'])->option(['peanut_permission' => 'peanut.oauth.mini-program.config']);
        Route::post('v1/oauth/mini-program/set-config', [MiniProgramController::class, 'setConfig'])->option(['peanut_permission' => 'peanut.oauth.mini-program.save']);
        Route::get('v1/oauth/official-account/get-config', [OfficialAccountController::class, 'getConfig'])->option(['peanut_permission' => 'peanut.oauth.official-account.config']);
        Route::post('v1/oauth/official-account/set-config', [OfficialAccountController::class, 'setConfig'])->option(['peanut_permission' => 'peanut.oauth.official-account.save']);
        Route::get('v1/oauth/official-account-menu/detail', [OfficialAccountMenuController::class, 'detail'])->option(['peanut_permission' => 'peanut.oauth.official-account.menu.detail']);
        Route::post('v1/oauth/official-account-menu/save', [OfficialAccountMenuController::class, 'save'])->option(['peanut_permission' => 'peanut.oauth.official-account.menu.save']);
        Route::post('v1/oauth/official-account-menu/save-and-publish', [OfficialAccountMenuController::class, 'saveAndPublish'])->option(['peanut_permission' => 'peanut.oauth.official-account.menu.publish']);
        Route::get('v1/oauth/official-account-reply/lists', [OfficialAccountReplyController::class, 'lists'])->option(['peanut_permission' => 'peanut.oauth.official-account.reply.list']);
        Route::get('v1/oauth/official-account-reply/detail', [OfficialAccountReplyController::class, 'detail'])->option(['peanut_permission' => 'peanut.oauth.official-account.reply.detail']);
        Route::post('v1/oauth/official-account-reply/add', [OfficialAccountReplyController::class, 'add'])->option(['peanut_permission' => 'peanut.oauth.official-account.reply.add']);
        Route::post('v1/oauth/official-account-reply/edit', [OfficialAccountReplyController::class, 'edit'])->option(['peanut_permission' => 'peanut.oauth.official-account.reply.edit']);
        Route::post('v1/oauth/official-account-reply/delete', [OfficialAccountReplyController::class, 'delete'])->option(['peanut_permission' => 'peanut.oauth.official-account.reply.delete']);
        Route::post('v1/oauth/official-account-reply/update-status', [OfficialAccountReplyController::class, 'updateStatus'])->option(['peanut_permission' => 'peanut.oauth.official-account.reply.update-status']);
        Route::get('v1/oauth/open-platform/get-config', [OpenPlatformController::class, 'getConfig'])->option(['peanut_permission' => 'peanut.oauth.open-platform.config']);
        Route::post('v1/oauth/open-platform/set-config', [OpenPlatformController::class, 'setConfig'])->option(['peanut_permission' => 'peanut.oauth.open-platform.save']);
    })->middleware(LoginMiddleware::class)
        ->middleware(OfficialModuleMiddleware::class, 'peanut.oauth', 'http.admin')
        ->middleware(AuthMiddleware::class)
        ->middleware(OperationLogMiddleware::class);
}

if (($peanutRouteApplication ?? null) !== 'api') {
    return;
}

Route::post('v1/oauth/member-o-auth/begin', [ApiOAuthController::class, 'begin']);
Route::post('v1/oauth/wechat/callback', [ApiOAuthController::class, 'callback']);
Route::post('v1/oauth/member-o-auth/mini-program', [ApiOAuthController::class, 'miniProgram']);
Route::post('v1/oauth/member-o-auth/complete', [ApiOAuthController::class, 'complete']);
Route::get('v1/oauth/member-o-auth/redirect-pc', [ApiOAuthController::class, 'redirectPc']);
Route::get('v1/oauth/member-o-auth/redirect-official-account', [ApiOAuthController::class, 'redirectOfficialAccount']);
Route::post('v1/oauth/member-o-auth/bind', [ApiOAuthController::class, 'bind'])->option(['peanut_member_operation' => 'http.member.post.v1/oauth/wechat/bind'])
    ->middleware(CheckTokenMiddleware::class)
    ->middleware(OfficialModuleMiddleware::class, 'peanut.oauth', 'http.member-bind');
Route::get('v1/wechat/official-account/callback/:binding', [ApiOfficialAccountController::class, 'verify']);
Route::post('v1/wechat/official-account/callback/:binding', [ApiOfficialAccountController::class, 'callback']);
