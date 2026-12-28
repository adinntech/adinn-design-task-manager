<?php

use App\Http\Controllers\Bd\AssignedTaskController;
use App\Http\Controllers\Bd\DashboardController;
use App\Http\Controllers\Bd\TaskEditController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'role:bd'])
    ->prefix('bd')
    ->name('bd.')
    ->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('/dashboard/partial', [DashboardController::class, 'fragment'])
            ->name('dashboard.partial');

        Route::get('/dashboard/ratings', [DashboardController::class, 'ratings'])
            ->name('dashboard.ratings');

        Route::get('/tasks', [AssignedTaskController::class, 'index'])->name('tasks.index');

        // /tasks/export itself is registered in web.php's bd group, ahead of the
        // /tasks/{task} wildcard there — see the comment on that route.
        Route::post('/tasks/{task}/comments', [AssignedTaskController::class, 'addComment'])
            ->name('tasks.comments.store');

        Route::post('/tasks/{task}/rework', [AssignedTaskController::class, 'submitRework'])
            ->name('tasks.rework');

        Route::post('/tasks/{task}/complete-with-rating', [AssignedTaskController::class, 'completeWithRating'])
            ->name('tasks.complete-with-rating');

        Route::post('/tasks/{task}/operation-rework/verify', [AssignedTaskController::class, 'verifyOperationRework'])
            ->name('tasks.operation-rework.verify');
        Route::post('/tasks/{task}/operation-rework/return', [AssignedTaskController::class, 'returnOperationRework'])
            ->name('tasks.operation-rework.return');

        Route::get('/tasks/{task}/edit', [TaskEditController::class, 'edit'])
            ->name('tasks.edit');

        Route::put('/tasks/{task}', [TaskEditController::class, 'update'])
            ->name('tasks.update');
    });
