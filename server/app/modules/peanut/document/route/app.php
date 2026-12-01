<?php

declare(strict_types=1);
use PeanutAdmin\Modules\Document\Controller\DocumentController;
use think\facade\Route;

if (($peanutRouteApplication ?? null) !== 'adminapi') {
    return;
}
Route::group(function (): void {
    Route::post('v1/document/document-revision-suggestion/create-suggestion', [\PeanutAdmin\Modules\Document\Controller\DocumentRevisionSuggestionController::class,'createSuggestion'])->option(['peanut_permission' => 'peanut.document.suggestion.create']);
    Route::post('v1/document/document-revision-suggestion/accept-suggestion', [\PeanutAdmin\Modules\Document\Controller\DocumentRevisionSuggestionController::class,'acceptSuggestion'])->option(['peanut_permission' => 'peanut.document.suggestion.accept']);
    Route::post('v1/document/document-revision-suggestion/reject-suggestion', [\PeanutAdmin\Modules\Document\Controller\DocumentRevisionSuggestionController::class,'rejectSuggestion'])->option(['peanut_permission' => 'peanut.document.suggestion.reject']);
    Route::get('v1/document/document/changes', [DocumentController::class,'changes'])->option(['peanut_permission' => 'peanut.document.changes']);
    Route::get('v1/document/document-revision-comment/threads', [\PeanutAdmin\Modules\Document\Controller\DocumentRevisionCommentController::class,'threads'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::get('v1/document/document-revision-comment/thread', [\PeanutAdmin\Modules\Document\Controller\DocumentRevisionCommentController::class,'thread'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document-revision-comment/create-thread', [\PeanutAdmin\Modules\Document\Controller\DocumentRevisionCommentController::class,'createThread'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document-revision-comment/reply', [\PeanutAdmin\Modules\Document\Controller\DocumentRevisionCommentController::class,'reply'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document-revision-comment/resolve', [\PeanutAdmin\Modules\Document\Controller\DocumentRevisionCommentController::class,'resolve'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document-revision-comment/reopen', [\PeanutAdmin\Modules\Document\Controller\DocumentRevisionCommentController::class,'reopen'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::get('v1/document/document/detail', [DocumentController::class,'detail'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::get('v1/document/document/versions', [DocumentController::class,'versions'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::get('v1/document/document/capabilities', [DocumentController::class,'capabilities'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::get('v1/document/document/operation', [DocumentController::class,'operation'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::get('v1/document/document/target', [DocumentController::class,'target'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document/cancel-target', [DocumentController::class,'cancelTarget'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document/solo-save', [DocumentController::class,'soloSave'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document/bind-resource', [DocumentController::class,'bindResource'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document/create-version', [DocumentController::class,'createVersion'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document/restore-version', [DocumentController::class,'restoreVersion'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document/archive', [DocumentController::class,'archive'])->option(['peanut_authenticated_module' => 'peanut.document']);
    Route::post('v1/document/document/restore', [DocumentController::class,'restore'])->option(['peanut_authenticated_module' => 'peanut.document']);
})->middleware([
    \app\adminapi\http\middleware\LoginMiddleware::class,
    [\app\common\infrastructure\module\OfficialModuleMiddleware::class,['peanut.document','http.admin']],
    \app\adminapi\http\middleware\AuthMiddleware::class,
    \app\adminapi\http\middleware\OperationLogMiddleware::class,
]);
