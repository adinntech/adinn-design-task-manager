<?php

use App\Http\Controllers\Admin\ActivityController;
use App\Http\Controllers\Admin\DailyReportingController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\LiveSheetController;
use App\Http\Controllers\Admin\ManageEmailController;
use App\Http\Controllers\Admin\MasterController;
use App\Http\Controllers\Admin\PrintingModuleController;
use App\Http\Controllers\Admin\ProgressExcelController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\RequestActionController;
use App\Http\Controllers\Admin\TaskActivityController;
use App\Http\Controllers\Admin\TaskMonitoringController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Operations\CalendarController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'role:admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/dashboard/recent-tasks', [DashboardController::class, 'fragment'])->name('dashboard.recentTasks');

        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::patch('/users/{user}/toggle', [UserController::class, 'toggle'])->name('users.toggle');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');

        // Operation users are created on User Onboarding (Role: Operations, with their Verticals). The old
        // Operation Onboarding address only leads there now.
        Route::redirect('/operation-onboarding', '/admin/users/create')->name('operation-onboarding.create');

        Route::get('/tasks', [TaskMonitoringController::class, 'index'])->name('tasks.index');
        // Must stay above /tasks/{task} so "activity" is not bound as a task.
        Route::get('/tasks/activity', [TaskActivityController::class, 'index'])->name('tasks.activity');
        Route::get('/tasks/progress-excel', [ProgressExcelController::class, 'export'])->name('tasks.progress-excel');
        Route::post('/tasks/live-sheet/connect', [LiveSheetController::class, 'connect'])->name('tasks.live-sheet.connect');
        Route::post('/tasks/live-sheet/sync', [LiveSheetController::class, 'sync'])->name('tasks.live-sheet.sync');
        Route::post('/tasks/live-sheet/disconnect', [LiveSheetController::class, 'discon          nect'])->name('tasks.live-sheet.disconnect');
        Route::get('/tasks/{task}/edit', [TaskMonitoringController::class, 'edit'])->name('tasks.edit');
        Route::put('/tasks/{task}', [TaskMonitoringController::class, 'update'])->name('tasks.update');
        Route::get('/tasks/{task}', [TaskMonitoringController::class, 'show'])->name('tasks.show');
        Route::delete('/tasks/{task}', [TaskMonitoringController::class, 'destroy'])->name('tasks.destroy');

        Route::get('/manage-email', [ManageEmailController::class, 'index'])->name('manage-email.index');
        Route::get('/manage-email/table', [ManageEmailController::class, 'table'])->name('manage-email.table');
        Route::post('/manage-email', [ManageEmailController::class, 'store'])->name('manage-email.store');
        Route::post('/manage-email/import', [ManageEmailController::class, 'import'])->name('manage-email.import');
        Route::get('/manage-email/{allUsersMail}/edit', [ManageEmailController::class, 'edit'])->name('manage-email.edit');
        Route::put('/manage-email/{allUsersMail}', [ManageEmailController::class, 'update'])->name('manage-email.update');
        Route::delete('/manage-email/{allUsersMail}', [ManageEmailController::class, 'destroy'])->name('manage-email.destroy');

        Route::get('/daily-reporting', [DailyReportingController::class, 'index'])->name('daily-reporting.index');
        Route::get('/daily-reporting/recipients', [DailyReportingController::class, 'recipients'])->name('daily-reporting.recipients');
        Route::put('/daily-reporting', [DailyReportingController::class, 'update'])->name('daily-reporting.update');
        Route::post('/daily-reporting/send', [DailyReportingController::class, 'sendNow'])->name('daily-reporting.send');

        // Printing Module: the machines as a flow chart; its calendar button opens the Printing Calendar below.
        Route::get('/printing-module', [PrintingModuleController::class, 'index'])->name('printing-module');
        Route::post('/printing-module/machines', [PrintingModuleController::class, 'store'])->name('printing-module.machines.store');
        Route::put('/printing-module/machines/{machine}', [PrintingModuleController::class, 'update'])->name('printing-module.machines.update');
        Route::get('/printing-module/machines/{machine}/jobs', [PrintingModuleController::class, 'jobs'])->name('printing-module.machines.jobs');
        Route::patch('/printing-module/machines/{machine}/speed', [PrintingModuleController::class, 'speed'])->name('printing-module.machines.speed');
        Route::delete('/printing-module/machines/{machine}', [PrintingModuleController::class, 'destroy'])->name('printing-module.machines.destroy');

        // The Operations / Printing calendar, read only: every vertical, with the jobs On Hold and Aborted.
        Route::get('/printing-calendar', CalendarController::class)->name('printing-calendar');
        Route::get('/printing-calendar/version', [CalendarController::class, 'version'])->name('printing-calendar.version'); // live updates of the calendar page

        Route::get('/master-controls', [MasterController::class, 'index'])->name('master.index');
        Route::get('/activity', [ActivityController::class, 'index'])->name('activity.index');

        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/summary', [ReportController::class, 'summary'])->name('reports.summary');
        Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
        Route::get('/reports/preview', [ReportController::class, 'preview'])->name('reports.preview');

        Route::post('/requests/{taskRequest}/approve', [RequestActionController::class, 'approve'])->name('requests.approve');
        Route::post('/requests/{taskRequest}/reject', [RequestActionController::class, 'reject'])->name('requests.reject');
    });
