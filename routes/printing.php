<?php

use App\Http\Controllers\Operations\CalendarController;
use App\Http\Controllers\Printing\CollectionController;
use App\Http\Controllers\Printing\PrintingController;
use App\Http\Controllers\Printing\PrintingJobController;
use App\Http\Controllers\Printing\PrintingReportController;
use App\Http\Controllers\Printing\ShiftTimingController;
use App\Http\Middleware\EnsurePrintingReady;
use Illuminate\Support\Facades\Route;

/*
 * Printing Team.
 *  - printing_manager: Incoming Jobs, Printing Jobs, Outsource Jobs, Shift Timings, Collection Monitoring, Performance
 *  - printer (both operators): Printing Jobs with a machine allocated, Printing History, Collection (own entries), Performance (own figures)
 * The calendar is shared with the Operational Team.
 */
Route::middleware(['auth', 'role:printing_manager,printer'])
    ->prefix('printing')
    ->name('printing.')
    ->group(function () {
        Route::get('/', [PrintingController::class, 'home'])->name('home');
        Route::get('/dashboard', [PrintingController::class, 'home'])->name('dashboard');
        Route::get('/calendar', CalendarController::class)->name('calendar');
        Route::get('/calendar/version', [CalendarController::class, 'version'])->name('calendar.version'); // live updates of the calendar page

        Route::middleware(EnsurePrintingReady::class)->group(function () {
            Route::get('/jobs', [PrintingController::class, 'jobs'])->name('jobs.index');
            Route::get('/performance', [PrintingReportController::class, 'performance'])->name('performance'); // a printer sees only their own figures
            Route::get('/performance/export', [PrintingReportController::class, 'export'])->name('performance.export'); // Excel; a printer gets only their own jobs
            Route::get('/job/{printJobId}', [PrintingJobController::class, 'show'])->name('job.show');
            Route::get('/job/{printJobId}/files/{kind}/{index}', [PrintingJobController::class, 'file'])
                ->whereIn('kind', ['creative', 'reference', 'design', 'po'])->whereNumber('index')->name('job.file');

            Route::middleware('role:printing_manager')->group(function () {
                Route::get('/incoming', [PrintingController::class, 'incoming'])->name('incoming.index');
                Route::get('/outsource', [PrintingController::class, 'outsource'])->name('outsource.index');
                Route::post('/job/{printJobId}/allocate', [PrintingJobController::class, 'allocate'])->name('job.allocate');
                Route::post('/job/{printJobId}/machine', [PrintingJobController::class, 'reallocate'])->name('job.reallocate');
                Route::post('/job/{printJobId}/confirm-route', [PrintingJobController::class, 'confirmRoute'])->name('job.confirm-route');
                Route::get('/job/{printJobId}/outsource', [PrintingJobController::class, 'outsourceForm'])->name('job.outsource');
                Route::post('/job/{printJobId}/outsource', [PrintingJobController::class, 'outsource'])->name('job.outsource.store');

                Route::get('/shifts', [ShiftTimingController::class, 'index'])->name('shifts.index');
                Route::post('/shifts/special', [ShiftTimingController::class, 'saveSpecial'])->name('shifts.special');
                Route::delete('/shifts/special/{date}', [ShiftTimingController::class, 'removeSpecial'])->name('shifts.special.remove');
                Route::post('/shifts/{day}', [ShiftTimingController::class, 'saveDay'])->name('shifts.day');
                Route::get('/collection-monitoring', [CollectionController::class, 'index'])->middleware(EnsurePrintingReady::class.':collections')->name('collection.monitoring');
            });

            Route::middleware(['role:printer', EnsurePrintingReady::class.':collections'])->prefix('collection')->name('collection.')->group(function () {
                Route::get('/', [CollectionController::class, 'index'])->name('index');
                Route::post('/', [CollectionController::class, 'store'])->name('store');
                Route::get('/task', [CollectionController::class, 'task'])->middleware('throttle:60,1')->name('task');
                // Submit, then Edit (once) or Confirm; a confirmed entry is locked. The service checks the owner.
                Route::put('/{entry}', [CollectionController::class, 'update'])->whereNumber('entry')->name('update');
                Route::post('/{entry}/confirm', [CollectionController::class, 'confirm'])->whereNumber('entry')->name('confirm');
                Route::delete('/{entry}', [CollectionController::class, 'destroy'])->whereNumber('entry')->name('destroy');
            });

            Route::middleware('role:printer')->group(function () {
                Route::get('/history', [PrintingReportController::class, 'history'])->name('history');
                Route::post('/job/{printJobId}/{action}', [PrintingJobController::class, 'operate'])
                    ->whereIn('action', ['start', 'stop', 'resume', 'complete'])->name('job.operate');
            });
        });
    });
