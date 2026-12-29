<?php

use App\Http\Controllers\Operations\CalendarController;
use App\Http\Controllers\Operations\PrintQueueController;
use App\Http\Controllers\Operations\SubmissionController;
use App\Http\Controllers\Operations\SubmissionFileController;
use App\Http\Controllers\Printing\CollectionController;
use App\Http\Middleware\EnsurePrintingReady;
use Illuminate\Support\Facades\Route;

/*
 * Operational Team module (role: operations = Vertical Operations Executive; operations_head has only
 * its own Calendar, see routes/operations-head.php). Separate from the Design Tool: its own prefix, names and sidebar.
 * Every page reads submissions through IncomingSubmissionService, which limits an Executive to
 * their assigned verticals; review actions are re-authorized in SubmissionReviewService.
 */
Route::middleware(['auth', 'role:operations'])
    ->prefix('operations')
    ->name('operations.')
    ->group(function () {
        Route::get('/', fn () => redirect()->route('operations.dashboard'))->name('home');
        Route::get('/dashboard', [PrintQueueController::class, 'dashboard'])->name('dashboard');
        // Rework and Approved Jobs were folded into Submission Job (its cards list those jobs). The old
        // addresses stay, so links and bookmarks open Submission Job with the matching status or card.
        Route::get('/rework', fn () => redirect()->route('operations.submissions.index', ['status' => 'correction_required']))->name('rework.index');
        Route::get('/print-queue', fn (\Illuminate\Http\Request $request) => redirect()->route('operations.submissions.index', ['group' => $request->query('tab') === 'outsource' ? 'outsource' : 'in_house']))->name('queue');
        // Calendar of Flex Ready Deadlines (the same page is shared with the Printing Team).
        Route::get('/calendar', CalendarController::class)->name('calendar');
        Route::get('/calendar/version', [CalendarController::class, 'version'])->name('calendar.version'); // live updates of the calendar page
        // Collection entries confirmed by the Printing Operators (the Printing Manager sees the same page).
        // Collection Monitoring was folded into Submission Job (Yet to Collect / Partially / Fully Collected cards).
        Route::get('/collection-monitoring', fn () => redirect()->route('operations.submissions.index', ['group' => 'yet_to_collect']))->name('collection.index');
        // Default collector (Employee ID and Name) of one of the user's verticals.
        Route::put('/collection-monitoring/collector/{vertical}', [CollectionController::class, 'saveCollector'])
            ->where('vertical', '[a-z_]+')
            ->middleware(EnsurePrintingReady::class.':collections')->name('collection.collector');
        Route::get('/outsource-tasks', [PrintQueueController::class, 'outsourceTasks'])->name('outsource.index');
        Route::get('/submissions/{printJobId}/outsource', [PrintQueueController::class, 'outsourceDetails'])
            ->where('printJobId', '[A-Za-z0-9\-]+')
            ->name('outsource.edit');
        Route::get('/submissions/{printJobId}/outsource/files/{kind}/{index}', [SubmissionFileController::class, 'outsource'])
            ->where(['printJobId' => '[A-Za-z0-9\-]+', 'kind' => 'po|vendor|design', 'index' => '[0-9]+'])
            ->middleware('throttle:120,1')
            ->name('outsource.files');
        // Voice remark of a failed checklist item (Review tab).
        Route::get('/submissions/{printJobId}/voice/{item}', [SubmissionFileController::class, 'voice'])
            ->where(['printJobId' => '[A-Za-z0-9\-]+', 'item' => '[0-9]+'])
            ->middleware('throttle:240,1')
            ->name('submissions.voice');
        // Voice recording of a review stage (Review tab).
        Route::get('/submissions/{printJobId}/stage-voice/{stage}', [SubmissionFileController::class, 'stageVoice'])
            ->where(['printJobId' => '[A-Za-z0-9\-]+', 'stage' => '[0-9]+'])
            ->middleware('throttle:240,1')
            ->name('submissions.stage-voice');
        Route::get('/submissions', [SubmissionController::class, 'index'])->name('submissions.index');
        // {printJobId} is design_tasks.task_id (e.g. DT-2026-00012).
        Route::get('/submissions/{printJobId}', [SubmissionController::class, 'show'])
            ->where('printJobId', '[A-Za-z0-9\-]+')
            ->name('submissions.show');

        // Screen 03 files: Designer creative files (all versions) and Original BD References.
        // mode "view": the latest printing file version inline (PDF / image) on the Review tab.
        Route::get('/submissions/{printJobId}/files/creative/{index}/{mode}', [SubmissionFileController::class, 'creative'])
            ->where(['printJobId' => '[A-Za-z0-9\-]+', 'index' => '[0-9]+', 'mode' => 'download|preview|view|version'])
            ->middleware('throttle:120,1')
            ->name('submissions.files.creative');
        Route::get('/submissions/{printJobId}/files/reference/{index}/{mode}', [SubmissionFileController::class, 'reference'])
            ->where(['printJobId' => '[A-Za-z0-9\-]+', 'index' => '[0-9]+', 'mode' => 'download|preview'])
            ->middleware('throttle:120,1')
            ->name('submissions.files.reference');
    });
