<?php

use App\Http\Controllers\DesignerHead\DashboardController;
use App\Http\Controllers\DesignerHead\InhouseProjectController;
use App\Http\Controllers\DesignerHead\RequestActionController;
use App\Http\Controllers\DesignerHead\TaskController;
use App\Http\Controllers\DesignerHead\TaskExportController;
use App\Http\Controllers\DesignerAvailabilityController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'role:designer_head'])
    ->prefix('designer-head')
    ->name('designer-head.')
    ->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('/dashboard/partial', [DashboardController::class, 'fragment'])
            ->name('dashboard.partial');

        Route::get('/dashboard/ratings', [DashboardController::class, 'ratings'])
            ->name('dashboard.ratings');

        Route::view('/assigned-tasks', 'designer-head.assigned-tasks')
            ->name('assigned-tasks');

        // Backward compatibility for olders dashboard/bookmarked links.
        Route::redirect('/all-tasks', '/designer-head/assigned-tasks')
            ->name('all-tasks');

        // In-house Projects: approve / reject new In-house tasks, abort approved ones in progress.
        Route::get('/inhouse-projects', [InhouseProjectController::class, 'index'])->name('inhouse.index');
        Route::get('/inhouse-projects/{task}', [InhouseProjectController::class, 'show'])->name('inhouse.show');
        Route::post('/inhouse-projects/{task}/approve', [InhouseProjectController::class, 'approve'])->name('inhouse.approve');
        Route::post('/inhouse-projects/{task}/reject', [InhouseProjectController::class, 'reject'])->name('inhouse.reject');
        Route::post('/inhouse-projects/{task}/abort', [InhouseProjectController::class, 'abort'])->name('inhouse.abort');

        Route::get('/designers/{designer}/availability', DesignerAvailabilityController::class)
            ->name('designers.availability');

        Route::get('/tasks/export', [TaskExportController::class, 'export'])
            ->name('tasks.export');

        Route::get('/tasks/{task}', [TaskController::class, 'show'])
            ->name('tasks.show');

        Route::post('/tasks/{task}/comments', [TaskController::class, 'addComment'])
            ->name('tasks.comments.store');

        Route::post('/requests/{taskRequest}/approve', [RequestActionController::class, 'approve'])
            ->name('requests.approve');

        Route::post('/requests/{taskRequest}/reject', [RequestActionController::class, 'reject'])
            ->name('requests.reject');
    });
