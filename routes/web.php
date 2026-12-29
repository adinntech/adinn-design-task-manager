<?php

use App\Http\Controllers\ActivityFlagController;
use App\Http\Controllers\AppDownloadController;
use App\Http\Controllers\Bd\AssignedTaskController;
use App\Http\Controllers\Bd\HowToController;
use App\Http\Controllers\Bd\InhouseProjectController as BdInhouseProjectController;
use App\Http\Controllers\Bd\TaskController;
use App\Http\Controllers\Bd\TaskExportController;
use App\Http\Controllers\FileUploadController;
use App\Http\Controllers\LocalStorageController;
use Illuminate\Support\Facades\Route;

// Shared across all authenticated roles — not role-scoped, since every role
// uses the same refresh-flag mechanics (see App\Services\TaskNotificationUrlResolver
// for the role→route dispatch the bell's notification links use directly).
Route::middleware('auth')->group(function () {
    Route::post('/activity/{scope}/ack', [ActivityFlagController::class, 'ack'])->name('activity.ack');
});

// STORAGE_TYPE=local only: receives upload parts and serves files kept on this machine (the bucket does this otherwise).
Route::put('/local-files/parts/{uuid}/{part}', [LocalStorageController::class, 'part'])->withoutMiddleware('web')->middleware('signed')->whereUuid('uuid')->whereNumber('part')->name('local-storage.part');
Route::get('/local-files/{path}', [LocalStorageController::class, 'show'])->withoutMiddleware('web')->where('path', '.*')->name('local-storage.show');

// "Get the app" in the top bar: BD and Designers download the Android APK.
Route::middleware(['auth', 'role:bd,designer'])->get('/app/download', [AppDownloadController::class, 'android'])->name('app.download');

Route::middleware(['auth', 'role:bd'])
    ->prefix('bd')
    ->name('bd.')
    ->group(function () {
        // "How To Do ?" — tutorial videos played from the Spaces bucket.
        Route::get('/how-to', [HowToController::class, 'index'])->name('how-to');

        Route::get('/tasks/create', [TaskController::class, 'create'])->name('tasks.create');

        // In-house Projects: Kanban of Designer-Head-approved In-house jobs, Review and Move to Print File.
        Route::get('/inhouse-projects', [BdInhouseProjectController::class, 'index'])->name('inhouse.index');
        Route::get('/inhouse-projects/{task}/review', [BdInhouseProjectController::class, 'review'])->name('inhouse.review');
        Route::get('/inhouse-projects/{task}/files/{index}', [BdInhouseProjectController::class, 'file'])->whereNumber('index')->middleware('throttle:120,1')->name('inhouse.file');
        Route::post('/inhouse-projects/{task}/move-to-print', [BdInhouseProjectController::class, 'moveToPrint'])->name('inhouse.print');
        Route::post('/inhouse-projects/{task}/rework', [BdInhouseProjectController::class, 'sendBack'])->name('inhouse.rework');
        Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
        Route::post('/tasks/in-house', [TaskController::class, 'storeInhouse'])->name('tasks.storeInhouse');

        Route::post('/drafts', [TaskController::class, 'storeDraft'])->name('drafts.store');
        Route::post('/drafts/in-house', [TaskController::class, 'storeInhouseDraft'])->name('drafts.storeInhouse');
        Route::put('/drafts/{task}', [TaskController::class, 'updateDraft'])->name('drafts.update');

        Route::get('/designers/{designer}/availability', [TaskController::class, 'availability'])->name('designers.availability');

        // Direct-to-Spaces multipart uploads for task-chat attachments (purpose "comment" only —
        // FileUploadController refuses every other purpose for a BD).
        Route::post('/uploads/initiate', [FileUploadController::class, 'initiate'])->name('uploads.initiate');
        Route::get('/uploads/active', [FileUploadController::class, 'active'])->name('uploads.active');
        Route::get('/uploads/{upload}/part-url', [FileUploadController::class, 'partUrl'])->name('uploads.part-url');
        Route::get('/uploads/{upload}/parts', [FileUploadController::class, 'parts'])->name('uploads.parts');
        Route::post('/uploads/{upload}/complete', [FileUploadController::class, 'complete'])->name('uploads.complete');
        Route::post('/uploads/{upload}/abort', [FileUploadController::class, 'abort'])->name('uploads.abort');

        Route::get('/clients/search', [TaskController::class, 'searchClients'])->name('clients.search');

        // Registered ahead of the /tasks/{task} wildcard below (same group, same
        // request cycle) so "export" is never swallowed by task-show's route model
        // binding — see the matching /tasks/export registration in premium-ui.php.
        Route::get('/tasks/export', [TaskExportController::class, 'export'])->name('tasks.export');

        // Also ahead of /tasks/{task} for the same reason — "clone-search" is a
        // literal single-segment path and would otherwise be swallowed by show's
        // route model binding.
        Route::get('/tasks/clone-search', [TaskController::class, 'cloneSearch'])->name('tasks.cloneSearch');

        Route::get('/tasks/{task}', [AssignedTaskController::class, 'show'])->name('tasks.show');

        Route::get('/tasks/{task}/clone-data', [TaskController::class, 'cloneData'])->name('tasks.cloneData');
    });

require __DIR__.'/auth.php';
require __DIR__.'/admin.php';
require __DIR__.'/designer.php';
require __DIR__.'/designer-head.php';
require __DIR__.'/operations.php';
require __DIR__.'/operations-head.php';
require __DIR__.'/printing.php';
require __DIR__.'/job-chat.php';

// WeTransfer artwork link for Operations handover (replaces the removed Printing File mail).
Route::middleware(['auth', 'role:admin,operations,designer,bd'])->group(function () {
    Route::post('/tasks/{task}/wetransfer-links', [\App\Http\Controllers\WeTransferLinkController::class, 'store'])->name('tasks.wetransfer-links.store');
    Route::delete('/tasks/{task}/wetransfer-links/{index}', [\App\Http\Controllers\WeTransferLinkController::class, 'destroy'])->whereNumber('index')->name('tasks.wetransfer-links.destroy');
    Route::get('/tasks/{task}/printing-attachments/{index}', \App\Http\Controllers\PrintingAttachmentDownloadController::class)->whereNumber('index')->name('tasks.printing-attachments.download');
    Route::get('/tasks/{task}/operations-remarks/{remark}/voice', \App\Http\Controllers\OperationsRemarkVoiceController::class)->name('tasks.operations-remarks.voice');
    // Preview check: printing files against Progress Update previews.
    Route::post('/tasks/{task}/preview-check', [\App\Http\Controllers\PreviewCheckController::class, 'run'])->name('tasks.preview-check.run');
    Route::get('/tasks/{task}/preview-check/{item}', [\App\Http\Controllers\PreviewCheckController::class, 'artwork'])->where('item', '[a-f0-9]{40}')->name('tasks.preview-check.artwork');
    Route::get('/tasks/{task}/printing-previews/{key}', [\App\Http\Controllers\PrintingAttachmentPreviewController::class, 'show'])->where('key', '[a-f0-9]{20}')->name('tasks.printing-attachments.preview');
    Route::get('/tasks/{task}/printing-previews/{key}/{item}/{size}', [\App\Http\Controllers\PrintingAttachmentPreviewController::class, 'picture'])->where('key', '[a-f0-9]{20}')->whereNumber('item')->whereIn('size', ['thumb', 'view'])->name('tasks.printing-attachments.preview.picture');
});
require __DIR__.'/premium-ui.php';
require __DIR__.'/profile.php';
require __DIR__.'/push.php';
