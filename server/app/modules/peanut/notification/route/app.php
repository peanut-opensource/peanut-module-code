<?php

declare(strict_types=1);

use PeanutAdmin\Modules\Notification\Controller\NoticeChannelController;
use PeanutAdmin\Modules\Notification\Controller\NoticeLogController;
use PeanutAdmin\Modules\Notification\Controller\NoticeSceneController;
use PeanutAdmin\Modules\Notification\Controller\NotificationInboxController;
use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use think\facade\Route;

if (($peanutRouteApplication ?? null) === 'adminapi') {
    Route::group(function (): void {
        Route::get('v1/notification/notice-channel/detail', [NoticeChannelController::class, 'detail'])->option(['peanut_permission' => 'peanut.notification.channel.detail']);
        Route::post('v1/notification/notice-channel/save', [NoticeChannelController::class, 'save'])->option(['peanut_permission' => 'peanut.notification.channel.save']);
        Route::get('v1/notification/notice-log/lists', [NoticeLogController::class, 'lists'])->option(['peanut_permission' => 'peanut.notification.log.list']);
        Route::get('v1/notification/notice-log/detail', [NoticeLogController::class, 'detail'])->option(['peanut_permission' => 'peanut.notification.log.detail']);
        Route::get('v1/notification/notice-scene/lists', [NoticeSceneController::class, 'lists'])->option(['peanut_permission' => 'peanut.notification.scene.list']);
        Route::get('v1/notification/notice-scene/detail', [NoticeSceneController::class, 'detail'])->option(['peanut_permission' => 'peanut.notification.scene.detail']);
        Route::post('v1/notification/notice-scene/save', [NoticeSceneController::class, 'save'])->option(['peanut_permission' => 'peanut.notification.scene.save']);
        Route::get('v1/notification/notification-inbox/index', [NotificationInboxController::class, 'index'])
            ->option(['peanut_permission' => 'peanut.notification.inbox.read']);
        Route::post('v1/notification/notification-inbox/mark-read/:messageKey', [NotificationInboxController::class, 'markRead'])
            ->option(['peanut_permission' => 'peanut.notification.inbox.manage']);
        Route::post('v1/notification/notification-inbox/bulk', [NotificationInboxController::class, 'bulk'])
            ->option(['peanut_permission' => 'peanut.notification.inbox.manage']);
    })->middleware(LoginMiddleware::class)
        ->middleware(OfficialModuleMiddleware::class, 'peanut.notification', 'http.admin')
        ->middleware(AuthMiddleware::class)
        ->middleware(OperationLogMiddleware::class);
}
