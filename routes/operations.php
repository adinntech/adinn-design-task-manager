<?php

use App\Http\Controllers\Operations\TaskController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'role:operations,admin'])
    ->prefix('operations')
    ->name('operations.')
    ->group(function () {
        Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
        Route::get('/tasks/{task}/attachments/download', [TaskController::class, 'download'])->name('tasks.attachments.download');
    });
