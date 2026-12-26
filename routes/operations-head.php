<?php

use App\Http\Controllers\Operations\CalendarController;
use App\Http\Controllers\OperationsHead\JobControlController;
use Illuminate\Support\Facades\Route;

/*
 * Operations Head (role operations_head): Calendar only, read only, every vertical. The Calendar is
 * the same page the Operational Team and the Printing Team use; this role has no other page. The old
 * Dashboard, All Jobs, Job Monitoring, Printing / Outsource / Rejected lists and the Hold / Release /
 * Reject actions are no longer routed (OperationsHeadController / OperationsHeadService are unused).
 * Operations Head is also not allowed on the operations.* routes (see routes/operations.php).
 */
Route::middleware(['auth', 'role:operations_head'])
    ->prefix('operations-head')
    ->name('ops-head.')
    ->group(function () {
        Route::get('/', fn () => redirect()->route('ops-head.calendar'))->name('home');
        Route::get('/calendar', CalendarController::class)->name('calendar');
        Route::get('/calendar/version', [CalendarController::class, 'version'])->name('calendar.version'); // live updates of the calendar page

        // Job popup controls: Hold (reason), Continue, Abort (reason, permanent).
        Route::post('/jobs/{printJobId}/hold', [JobControlController::class, 'hold'])->name('job.hold');
        Route::post('/jobs/{printJobId}/continue', [JobControlController::class, 'resume'])->name('job.resume');
        Route::post('/jobs/{printJobId}/abort', [JobControlController::class, 'abort'])->name('job.abort');
    });
