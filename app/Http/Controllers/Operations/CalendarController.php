<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewCycle;
use App\Models\PrintingAllocation;
use App\Models\PrintingCollection;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsCalendarService;
use App\Services\Operations\OutsourceDetailsService;
use App\Services\Operations\PrintQueueService;
use App\Services\Printing\DeadlinePlanner;
use App\Services\Printing\MachineCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/** Calendar of the approved In-house jobs on their Flex Ready Deadline (Google Calendar layout), shared by the Operational Team and the Printing Team. */
class CalendarController extends Controller
{
    public function __invoke(Request $request, OperationsCalendarService $calendar): View
    {
        $user = $request->user();
        $printingTeam = $user->isPrintingTeam();
        // The Operations Head's own calendar (read only): every vertical, with the jobs On Hold and Aborted.
        // An admin's Printing Calendar shows the same, without the job controls.
        $admin = $user->role === 'admin';
        $head = $admin || ($user->isOperationsHead() && $request->routeIs('ops-head.*'));
        $routeName = $admin ? 'admin.printing-calendar' : ($head ? 'ops-head.calendar' : ($printingTeam ? 'printing.calendar' : 'operations.calendar'));
        $statuses = $head ? OperationsCalendarService::HEAD_STATUSES : OperationsCalendarService::PRINT_STATUSES;
        $filters = $this->headFilters($request, $statuses); // the Head's calendar UI (cards, filters, search, range) is used by every calendar role

        // Final approval: the same calendar, opened over the page to choose the Flex Ready Deadline of a job.
        $pick = in_array($routeName, ['operations.calendar', 'printing.calendar'], true) && is_string($request->query('deadline')) ? $this->deadlinePick($request, $request->query('deadline')) : null;

        $range = $this->headRange($request); // custom date range picked in the mini calendar
        $built = $calendar->build($user, $pick ? 'month' : (is_string($request->query('view')) ? $request->query('view') : 'month'), is_string($request->query('date')) ? $request->query('date') : ($pick['start'] ?? null), $printingTeam, $head, $filters, $range, true);

        if ($pick) {
            $built['events'] = $pick['method'] === 'outsource'
                ? $calendar->vendorEvents($user, $pick['vendor'], $pick['vendor_name'], $pick['task'], $built['from'], $built['to'])->groupBy('date')
                : $built['events']->map(fn ($jobs) => $this->withoutMachines($jobs));
        }

        return view('operations.calendar', $built + [
            'pick' => $pick,
            'views' => OperationsCalendarService::VIEWS,
            'statuses' => $pick ? array_diff_key($statuses, ['machine_not_assigned' => 1]) : $statuses,
            'routeName' => $routeName,
            'printingTeam' => $printingTeam,
            'headView' => true,
            'today' => now()->toImmutable()->startOfDay(),
            'filters' => $filters,
            'range' => $range,
            'actionList' => fn () => $pick ? collect() : $calendar->actionList($user, $printingTeam, $head, $filters), // read only by the design that shows it
            'headBar' => $this->headBar($built, $filters, $range !== null, $user, $head, $routeName),
        ]);
    }

    /**
     * The job whose deadline is being chosen. In-house: the dates DeadlinePlanner found open. Outsource (or the planner
     * switched off): any future date, so there is no list of days.
     *
     * @return array{task: DesignTask, method: string, vendor: ?string, vendor_name: string, plan: ?array, before: ?\Carbon\CarbonImmutable, start: string, at: ?string}
     */
    private function deadlinePick(Request $request, string $taskId): array
    {
        if ($request->user()->isPrintingTeam()) { // the Printing Manager moves an approved In-house job to Outsource
            $task = $request->user()->role === 'printing_manager' ? app(PrintQueueService::class)->approvedTask($request->user(), $taskId) : null;
            abort_if($task === null || $task->printing_method !== 'in_house', 404);
            $method = 'outsource';
        } else {
            $submissions = app(IncomingSubmissionService::class);
            $task = $submissions->findFor($request->user(), $taskId);
            abort_if($task === null || ! $submissions->canReview($request->user(), $task), 404);
            $method = $request->query('method') === 'outsource' ? 'outsource' : 'in_house';
        }
        $plan = $method === 'in_house' && DeadlinePlanner::enabled() ? app(DeadlinePlanner::class)->plan($task) : null;
        $at = is_string($request->query('at')) && preg_match('/^(\d{4}-\d{2}-\d{2})T\d{2}:\d{2}$/', $request->query('at'), $m) && $m[1] >= now()->format('Y-m-d') ? $request->query('at') : null;

        $text = fn (string $key) => is_string($request->query($key)) ? mb_substr(trim($request->query($key)), 0, 191) : '';

        return ['task' => $task, 'method' => $method, 'vendor' => OutsourceDetailsService::vendorCode($text('vendor')), 'vendor_name' => $text('vendor_name'), 'plan' => $plan, 'before' => $plan ? null : DeadlinePlanner::campaignStart($task), 'at' => $at, 'start' => substr($at ?? $plan['earliest'] ?? now()->format('Y-m-d'), 0, 10)];
    }

    /** The Operational Team sees no machine while choosing a deadline. */
    private function withoutMachines(Collection $jobs): Collection
    {
        return $jobs->map(fn (array $job) => array_merge($job, ['machine' => null, 'machine_key' => null, 'timeline' => [], 'note' => null], $job['key'] === 'machine_not_assigned' ? ['status' => 'Yet to Print'] : []));
    }

    /**
     * Change marker of everything the calendar shows (jobs, allocations, collections, review rounds, printing events,
     * outsource details). The page asks for it every few seconds and reloads its own data only when it changed.
     */
    public function version(): JsonResponse
    {
        $parts = [];
        foreach ([[DesignTask::class, 'updated_at'], [PrintingAllocation::class, 'updated_at'], [PrintingCollection::class, 'updated_at'], [OperationsReviewCycle::class, 'updated_at'], [PrintingEvent::class, 'created_at'], [OperationsOutsourceJob::class, 'updated_at']] as [$model, $column]) {
            $row = (new $model)->newQuery()->toBase()->selectRaw('COUNT(*) as c, MAX('.$column.') as m')->first();
            $parts[] = $row->c.'|'.$row->m;
        }

        return response()->json(['v' => md5(implode(';', $parts))])->header('Cache-Control', 'no-store');
    }

    /** A valid custom range (from <= to, at most 92 days) as [from, to], else null. */
    private function headRange(Request $request): ?array
    {
        $ok = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));
        if (! $ok($request->query('from')) || ! $ok($request->query('to'))) {
            return null;
        }
        $from = CarbonImmutable::parse($request->query('from'))->startOfDay();
        $to = CarbonImmutable::parse($request->query('to'))->startOfDay();

        return $from->lte($to) && $from->diffInDays($to) <= 92 ? [$from, $to] : null;
    }

    /** The Head's filter values, each checked against what it may be (anything else is ignored). */
    private function headFilters(Request $request, array $statuses): array
    {
        $pick = fn (string $key, array $allowed) => is_string($request->query($key)) && in_array($request->query($key), $allowed, true) ? $request->query($key) : '';
        $q = $request->query('q');

        return array_filter([
            'status' => $pick('status', array_keys($statuses)),
            'vertical' => $pick('vertical', array_keys(User::OPERATION_VERTICALS)),
            'machine' => $pick('machine', array_keys(MachineCatalog::names())),
            'operator' => $pick('operator', array_map('strval', array_keys($this->operators()))),
            'q' => is_string($q) ? mb_substr(trim($q), 0, 60) : '',
        ], fn ($v) => $v !== '');
    }

    /** @return array<int, string> every Printing Operator (user id => name); a deactivated one is marked, their jobs stay findable */
    private function operators(): array
    {
        return once(fn () => User::query()->where('role', 'printer')->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'is_active'])
            ->mapWithKeys(fn (User $u) => [$u->id => $u->name.($u->is_active ? '' : ' (inactive)')])->all());
    }

    /** Options and links of the Head's filter bar and status cards. */
    private function headBar(array $built, array $filters, bool $ranged, User $user, bool $head, string $routeName): array
    {
        $route = fn (array $query) => route($routeName, $query + $filters);
        $today = now()->toImmutable()->startOfDay();
        $view = $built['view'];
        $date = $built['date'];

        $periods = [
            'week' => ['label' => 'This Week', 'url' => $route(['view' => 'week', 'date' => $today->format('Y-m-d')]), 'on' => $view === 'week' && $date->isSameWeek($today)],
            'month' => ['label' => 'This Month', 'url' => $route(['view' => 'month', 'date' => $today->format('Y-m-d')]), 'on' => $view === 'month' && $date->isSameMonth($today)],
            'last' => ['label' => 'Last Month', 'url' => $route(['view' => 'month', 'date' => $today->startOfMonth()->subMonth()->format('Y-m-d')]), 'on' => $view === 'month' && $date->isSameMonth($today->startOfMonth()->subMonth())],
            'next' => ['label' => 'Next Month', 'url' => $route(['view' => 'month', 'date' => $today->startOfMonth()->addMonth()->format('Y-m-d')]), 'on' => $view === 'month' && $date->isSameMonth($today->startOfMonth()->addMonth())],
        ];

        $cards = [];
        foreach ($head ? OperationsCalendarService::HEAD_STATUSES : OperationsCalendarService::PRINT_STATUSES as $key => $status) {
            $active = ($filters['status'] ?? '') === $key;
            $query = ['view' => $view, 'date' => $date->format('Y-m-d')] + array_diff_key($filters, ['status' => 1]);
            $cards[$key] = $status + [
                'count' => (int) ($built['counts'][$key] ?? 0),
                'active' => $active,
                // Click to show only this status; click again to clear.
                'url' => route($routeName, $active ? $query : $query + ['status' => $key]),
            ];
        }

        return [
            'periods' => $periods,
            'period' => $ranged ? 'custom' : (collect($periods)->search(fn ($p) => $p['on']) ?: 'custom'),
            'cards' => $cards,
            'verticals' => $user->role === 'operations' ? $user->operationVerticalOptions() : User::OPERATION_VERTICALS,
            'machines' => MachineCatalog::names(),
            'operators' => $this->operators(),
            'reset' => route($routeName, ['view' => $view, 'date' => $date->format('Y-m-d')]),
            'filtered' => $filters !== [] || $ranged,
            'active' => count($filters),
        ];
    }
}
