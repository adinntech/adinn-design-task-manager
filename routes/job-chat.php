<?php

use App\Http\Controllers\FileUploadController;
use App\Http\Controllers\Operations\JobChatController;
use Illuminate\Support\Facades\Route;

// Job Chat: the job's one task chat (shared with BD and the Designer), for the Operational Team, Operational Head, Printing Manager
// and Printers (App\Services\Operations\JobGroupChatService decides who may open each job's chat).
Route::middleware(['auth', 'role:operations,operations_head,printing_manager,printer,designer_head'])
    ->prefix('job-chat')
    ->name('job-chat.')
    ->group(function () {
        // Chat attachments: direct-to-Spaces multipart uploads, purpose "comment" only (FileUploadController).
        Route::post('/uploads/initiate', [FileUploadController::class, 'initiate'])->name('uploads.initiate');
        Route::get('/uploads/active', [FileUploadController::class, 'active'])->name('uploads.active');
        Route::get('/uploads/{upload}/part-url', [FileUploadController::class, 'partUrl'])->name('uploads.part-url');
        Route::get('/uploads/{upload}/parts', [FileUploadController::class, 'parts'])->name('uploads.parts');
        Route::post('/uploads/{upload}/complete', [FileUploadController::class, 'complete'])->name('uploads.complete');
        Route::post('/uploads/{upload}/abort', [FileUploadController::class, 'abort'])->name('uploads.abort');

        Route::get('/{printJobId}', [JobChatController::class, 'show'])->name('show');
        Route::get('/{printJobId}/unread', [JobChatController::class, 'unread'])->name('unread');
        Route::post('/{printJobId}/messages', [JobChatController::class, 'store'])->middleware('throttle:60,1')->name('store');
    });
