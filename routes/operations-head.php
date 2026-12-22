<?php

use App\Http\Controllers\Operations\CalendarController;
use App\Http\Controllers\OperationsHead\OperationsHeadController;
use Illuminate\Support\Facades\Route;

/*
 * Operations Head (role operations_head): Dashboard, All Jobs, Job Monitoring and Calendar, read
 * only, every vertical. The only actions are Hold / Release and the permanent Reject; each is
 * re-authorized in OperationsHeadService. Review stages and voice notes stream through the existing
 * operations.submissions.* file routes, which already allow this role to view.
 */
Route::middleware(['auth', 'role:operations_head'])
    ->prefix('operations-head')
    ->name('ops-head.')
    ->group(function () {
        Route::get('/', fn () => redirect()->route('ops-head.dashboard'))->name('home');
        Route::get('/dashboard', [OperationsHeadController::class, 'dashboard'])->name('dashboard');
        Route::get('/jobs', [OperationsHeadController::class, 'jobs'])->name('jobs.index');
        Route::get('/jobs/{printJobId}', [OperationsHeadController::class, 'show'])->where('printJobId', '[A-Za-z0-9\-]+')->name('jobs.show');
        Route::get('/printing-jobs', [OperationsHeadController::class, 'printingJobs'])->name('printing.index');
        Route::get('/outsource-jobs', [OperationsHeadController::class, 'outsourceJobs'])->name('outsource.index');
        Route::get('/rejected-jobs', [OperationsHeadController::class, 'rejected'])->name('rejected.index');
        Route::get('/calendar', CalendarController::class)->name('calendar');

        Route::middleware('throttle:30,1')->where(['printJobId' => '[A-Za-z0-9\-]+'])->group(function () {
            Route::post('/jobs/{printJobId}/hold', [OperationsHeadController::class, 'hold'])->name('jobs.hold');
            Route::post('/jobs/{printJobId}/release', [OperationsHeadController::class, 'release'])->name('jobs.release');
            Route::post('/jobs/{printJobId}/reject', [OperationsHeadController::class, 'reject'])->name('jobs.reject');
        });
    });
