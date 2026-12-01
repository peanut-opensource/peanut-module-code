<?php

declare(strict_types=1);

use PeanutAdmin\Modules\Article\Controller\ArticleCateController;
use PeanutAdmin\Modules\Article\Controller\ArticleController;
use PeanutAdmin\Modules\Article\Controller\DocumentController;
use PeanutAdmin\Modules\Article\Controller\HelloController;
use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\http\middleware\LoginMiddleware;
use app\adminapi\http\middleware\OperationLogMiddleware;
use app\common\infrastructure\module\OfficialModuleMiddleware;
use think\facade\Route;
use PeanutAdmin\Modules\Article\Controller\ConsumerArticleController;
use app\api\middleware\PublicTenantModuleMiddleware;
use app\api\middleware\CheckTokenMiddleware;

if (($peanutRouteApplication ?? null) === 'api') {
    Route::get('v1/article/consumer-article/mobile-index', [ConsumerArticleController::class, 'mobileIndex'])
        ->middleware(PublicTenantModuleMiddleware::class, 'peanut.article.public-read', 'peanut.article', 'article.index');
    Route::get('v1/article/consumer-article/cate', [ConsumerArticleController::class, 'cate'])
        ->middleware(PublicTenantModuleMiddleware::class, 'peanut.article.public-read', 'peanut.article', 'article.cate');
    Route::get('v1/article/consumer-article/lists', [ConsumerArticleController::class, 'lists'])
        ->middleware(PublicTenantModuleMiddleware::class, 'peanut.article.public-read', 'peanut.article', 'article.lists');
    Route::get('v1/article/consumer-article/detail', [ConsumerArticleController::class, 'detail'])
        ->middleware(PublicTenantModuleMiddleware::class, 'peanut.article.public-read', 'peanut.article', 'article.detail');
    Route::get('v1/article/consumer-article/pc-index', [ConsumerArticleController::class, 'pcIndex'])
        ->middleware(PublicTenantModuleMiddleware::class, 'peanut.article.public-read', 'peanut.article', 'article.pc-index');
    Route::get('v1/article/consumer-article/info-center', [ConsumerArticleController::class, 'infoCenter'])
        ->middleware(PublicTenantModuleMiddleware::class, 'peanut.article.public-read', 'peanut.article', 'article.info-center');
    Route::get('v1/article/consumer-article/pc-detail', [ConsumerArticleController::class, 'pcDetail'])
        ->middleware(PublicTenantModuleMiddleware::class, 'peanut.article.public-read', 'peanut.article', 'article.pc-detail');
    if (isset($peanutRouteModules['peanut.member'])) {
        Route::group(function (): void {
            Route::post('v1/article/consumer-article/add-collect', [ConsumerArticleController::class, 'addCollect'])->option(['peanut_member_operation' => 'http.member.post.v1/article/addCollect']);
            Route::post('v1/article/consumer-article/cancel-collect', [ConsumerArticleController::class, 'cancelCollect'])->option(['peanut_member_operation' => 'http.member.post.v1/article/cancelCollect']);
            Route::get('v1/article/consumer-article/collect', [ConsumerArticleController::class, 'collect'])->option(['peanut_member_operation' => 'http.member.get.v1/article/collect']);
        })->middleware(CheckTokenMiddleware::class)
            ->middleware(OfficialModuleMiddleware::class, 'peanut.article', 'http.member');
    }
    return;
}

if (($peanutRouteApplication ?? null) !== 'adminapi') {
    return;
}

Route::group(function (): void {
    Route::get('v1/article/hello/index', [HelloController::class, 'index'])->option(['peanut_permission' => 'peanut.article.list']);
    Route::get('v1/article/article-cate/lists', [ArticleCateController::class, 'lists'])->option(['peanut_permission' => 'peanut.article.category.list']);
    Route::get('v1/article/article-cate/all', [ArticleCateController::class, 'all'])->option(['peanut_permission' => 'peanut.article.category.all']);
    Route::get('v1/article/article-cate/detail', [ArticleCateController::class, 'detail'])->option(['peanut_permission' => 'peanut.article.category.detail']);
    Route::post('v1/article/article-cate/add', [ArticleCateController::class, 'add'])->option(['peanut_permission' => 'peanut.article.category.add']);
    Route::post('v1/article/article-cate/edit', [ArticleCateController::class, 'edit'])->option(['peanut_permission' => 'peanut.article.category.edit']);
    Route::post('v1/article/article-cate/delete', [ArticleCateController::class, 'delete'])->option(['peanut_permission' => 'peanut.article.category.delete']);
    Route::post('v1/article/article-cate/update-status', [ArticleCateController::class, 'updateStatus'])->option(['peanut_permission' => 'peanut.article.category.update-status']);
    Route::get('v1/article/article-cate/recycle-lists', [ArticleCateController::class, 'recycleLists'])->option(['peanut_permission' => 'peanut.article.category.recycle.list']);
    Route::get('v1/article/article-cate/recycle-detail', [ArticleCateController::class, 'recycleDetail'])->option(['peanut_permission' => 'peanut.article.category.recycle.detail']);
    Route::post('v1/article/article-cate/restore', [ArticleCateController::class, 'restore'])->option(['peanut_permission' => 'peanut.article.category.restore']);
    Route::post('v1/article/article-cate/force-delete', [ArticleCateController::class, 'forceDelete'])->option(['peanut_permission' => 'peanut.article.category.force-delete']);
    Route::get('v1/article/article/lists', [ArticleController::class, 'lists'])->option(['peanut_permission' => 'peanut.article.list']);
    Route::get('v1/article/article/detail', [ArticleController::class, 'detail'])->option(['peanut_permission' => 'peanut.article.detail']);
    Route::post('v1/article/article/add', [ArticleController::class, 'add'])->option(['peanut_permission' => 'peanut.article.add']);
    Route::post('v1/article/article/edit', [ArticleController::class, 'edit'])->option(['peanut_permission' => 'peanut.article.edit']);
    Route::post('v1/article/document/ensure', [DocumentController::class, 'ensure'])->option(['peanut_permission' => 'peanut.article.edit']);
    Route::get('v1/article/document/html-preview', [DocumentController::class, 'htmlPreview'])->option(['peanut_permission' => 'peanut.article.edit']);
    Route::post('v1/article/document/html-migrate', [DocumentController::class, 'htmlMigrate'])->option(['peanut_permission' => 'peanut.article.edit']);
    Route::get('v1/article/document/editor', [DocumentController::class, 'editor'])->option(['peanut_permission' => 'peanut.article.edit']);
    Route::post('v1/article/document/transport', [DocumentController::class, 'transport'])->option(['peanut_permission' => 'peanut.article.edit']);
    Route::post('v1/article/document/save', [DocumentController::class, 'save'])->option(['peanut_permission' => 'peanut.article.edit']);
    Route::get('v1/article/document/save-operation', [DocumentController::class, 'saveOperation'])->option(['peanut_permission' => 'peanut.article.edit']);
    Route::post('v1/article/article/delete', [ArticleController::class, 'delete'])->option(['peanut_permission' => 'peanut.article.delete']);
    Route::post('v1/article/article/update-status', [ArticleController::class, 'updateStatus'])->option(['peanut_permission' => 'peanut.article.update-status']);
    Route::get('v1/article/article/recycle-lists', [ArticleController::class, 'recycleLists'])->option(['peanut_permission' => 'peanut.article.recycle.list']);
    Route::get('v1/article/article/recycle-detail', [ArticleController::class, 'recycleDetail'])->option(['peanut_permission' => 'peanut.article.recycle.detail']);
    Route::post('v1/article/article/restore', [ArticleController::class, 'restore'])->option(['peanut_permission' => 'peanut.article.restore']);
    Route::post('v1/article/article/force-delete', [ArticleController::class, 'forceDelete'])->option(['peanut_permission' => 'peanut.article.force-delete']);
})->middleware([
    LoginMiddleware::class,
    [OfficialModuleMiddleware::class, ['peanut.article', 'http.admin']],
    AuthMiddleware::class,
    OperationLogMiddleware::class,
]);
