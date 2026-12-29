<?php

use App\Http\Controllers\Operations\CalendarController;
use App\Http\Controllers\Printing\CollectionController;
use App\Http\Controllers\Printing\PrintingController;
use App\Http\Controllers\Printing\PrintingJobController;
use App\Http\Controllers\Printing\PrintingReportController;
use App\Http\Middleware\EnsurePrintingReady;
use App\Http\Middleware\PrintingManagerToCalendar;
use Illuminate\Support\Facades\Route;

/*
 * Printing Team.
 *  - printing_manager: the Calendar only; a job click opens the job popup (Overview), then the allocation steps.
 *  - printer (both operators): the Calendar only (jobs with a machine allocated); the popup holds Start, Pause,
 *    Resume, Complete and the collection entry.
 *  The old page addresses (Printing Jobs, History, Collection, Performance, the job page) go to the Calendar.
 * The calendar is shared with the Operational Team.
 */
Route::middleware(['auth', 'role:printing_manager,printer,designer_head'])
    ->prefix('printing')
    ->name('printing.')
    ->group(function () {
        Route::get('/', [PrintingController::class, 'home'])->name('home');
        Route::get('/dashboard', [PrintingController::class, 'home'])->name('dashboard');
        Route::get('/calendar', CalendarController::class)->name('calendar');
        Route::get('/calendar/version', [CalendarController::class, 'version'])->name('calendar.version'); // live updates of the calendar page
        // Handover form: employee suggestions from the Admin user records (Employee Code + name).
        Route::get('/employees', \App\Http\Controllers\Printing\EmployeeLookupController::class)->middleware(['role:printing_manager,printer', 'throttle:120,1'])->name('employees');

        Route::middleware(EnsurePrintingReady::class)->group(function () {
            Route::middleware(PrintingManagerToCalendar::class)->group(function () {
                // The old pages: the names stay (notification and older links), the address goes to the calendar.
                Route::get('/jobs', [PrintingController::class, 'home'])->name('jobs.index');
                Route::get('/performance', [PrintingController::class, 'home'])->name('performance');
                Route::get('/performance/export', [PrintingReportController::class, 'export'])->name('performance.export'); // Excel; a printer gets only their own jobs
                Route::get('/job/{printJobId}', [PrintingController::class, 'home'])->name('job.show');
            });
            Route::get('/job/{printJobId}/files/{kind}/{index}', [PrintingJobController::class, 'file'])
                ->whereIn('kind', ['creative', 'reference', 'design', 'po'])->whereNumber('index')->name('job.file');

            // The job popup on the Printing calendar (Printing Manager and Printing Operator) and its inline file preview.
            // The Designer Head opens the same popup as the Printing Manager (User::actsAsPrintingManager).
            Route::middleware('role:printing_manager,printer,designer_head')->group(function () {
                Route::get('/job/{printJobId}/panel', [PrintingJobController::class, 'panel'])->name('job.panel');
                // Optional voice notes of the Printing Operator (handover entry, pause), streamed for the popup's player.
                Route::get('/job/{printJobId}/voice/handover/{entry}', [\App\Http\Controllers\Printing\PrintingVoiceController::class, 'handover'])->whereNumber('entry')->middleware('throttle:240,1')->name('voice.handover');
                Route::get('/job/{printJobId}/voice/pause/{event}', [\App\Http\Controllers\Printing\PrintingVoiceController::class, 'pause'])->whereNumber('event')->middleware('throttle:240,1')->name('voice.pause');
                Route::get('/job/{printJobId}/files/creative/{index}/preview', [PrintingJobController::class, 'preview'])->whereNumber('index')->name('job.file.preview'); // inline PDF / image in the popup
            });

            Route::middleware('role:printing_manager,designer_head')->group(function () {
                Route::post('/job/{printJobId}/allocate', [PrintingJobController::class, 'allocate'])->name('job.allocate');
                // Allocation steps inside the job popup: Machine Selection -> (Machine Queue) -> Passes -> Confirmation -> Confirm.
                Route::get('/job/{printJobId}/allocate', [\App\Http\Controllers\Printing\AllocationFlowController::class, 'select'])->name('allocation.select');
                Route::get('/job/{printJobId}/allocate/passes', [\App\Http\Controllers\Printing\AllocationFlowController::class, 'passes'])->name('allocation.passes');
                Route::get('/job/{printJobId}/allocate/summary', [\App\Http\Controllers\Printing\AllocationFlowController::class, 'summary'])->name('allocation.summary');
                Route::post('/job/{printJobId}/allocate/confirm', [\App\Http\Controllers\Printing\AllocationFlowController::class, 'confirm'])->name('allocation.confirm');
                Route::get('/machines/{machine}/queue', [\App\Http\Controllers\Printing\AllocationFlowController::class, 'queue'])->where('machine', '[a-z0-9_]+')->name('allocation.queue');
                Route::post('/job/{printJobId}/machine', [PrintingJobController::class, 'reallocate'])->name('job.reallocate');
                // Move to Outsource inside the job popup, before a machine is allocated (PrintingWorkflowService::routeToOutsource).
                Route::get('/job/{printJobId}/outsource', [\App\Http\Controllers\Printing\AllocationFlowController::class, 'outsourceForm'])->name('allocation.outsource');
                Route::post('/job/{printJobId}/outsource', [\App\Http\Controllers\Printing\AllocationFlowController::class, 'outsource'])->name('allocation.outsource.store');
            });

            Route::middleware(['role:printer', EnsurePrintingReady::class.':collections', PrintingManagerToCalendar::class])->prefix('collection')->name('collection.')->group(function () {
                Route::get('/', [PrintingController::class, 'home'])->name('index'); // the old Collection page: to the calendar
                Route::post('/', [CollectionController::class, 'store'])->name('store');
                Route::get('/task', [CollectionController::class, 'task'])->middleware('throttle:60,1')->name('task');
                // Submit, then Edit (once) or Confirm; a confirmed entry is locked. The service checks the owner.
                Route::put('/{entry}', [CollectionController::class, 'update'])->whereNumber('entry')->name('update');
                Route::post('/{entry}/confirm', [CollectionController::class, 'confirm'])->whereNumber('entry')->name('confirm');
                Route::delete('/{entry}', [CollectionController::class, 'destroy'])->whereNumber('entry')->name('destroy');
            });

            // Printing Operator: the printing actions inside the job popup (PrinterFlowController -> the existing services).
            Route::middleware('role:printer')->prefix('job/{printJobId}/work')->name('op.')->group(function () {
                Route::get('/{step}', [\App\Http\Controllers\Printing\PrinterFlowController::class, 'step'])->whereIn('step', ['start', 'pause', 'complete', 'collect'])->name('step');
                Route::post('/collect', [\App\Http\Controllers\Printing\PrinterFlowController::class, 'collect'])->middleware(EnsurePrintingReady::class.':collections')->name('collect');
                Route::post('/entry/{entry}/{action}', [\App\Http\Controllers\Printing\PrinterFlowController::class, 'entry'])->whereNumber('entry')->whereIn('action', ['confirm', 'discard'])->middleware(EnsurePrintingReady::class.':collections')->name('entry');
                Route::post('/{action}', [\App\Http\Controllers\Printing\PrinterFlowController::class, 'operate'])->whereIn('action', ['start', 'stop', 'resume', 'complete'])->name('operate');
            });

            Route::middleware('role:printer')->group(function () {
                Route::get('/history', [PrintingController::class, 'home'])->name('history'); // the old Printing History page: to the calendar
                Route::post('/job/{printJobId}/{action}', [PrintingJobController::class, 'operate'])
                    ->whereIn('action', ['start', 'stop', 'resume', 'complete'])->name('job.operate');
            });
        });
    });
