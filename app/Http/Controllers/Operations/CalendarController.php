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
use App\Services\Operations\OperationsCalendarService;
use App\Services\Printing\MachineCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Calendar of the approved In-house jobs on their Flex Ready Deadline (Google Calendar layout), shared by the Operational Team and the Printing Team. */
class CalendarController extends Controller
{
    public function __invoke(Request $request, OperationsCalendarService $calendar): View
    {
        $user = $request->user();
        $printingTeam = $user->isPrintingTeam() || $user->actsAsPrintingManager(); // the Designer Head: the Printing Manager's calendar
        // The Operations Head's own calendar (read only): every vertical, with the jobs On Hold and Aborted.
        $head = $user->isOperationsHead() && $request->routeIs('ops-head.*');
        $routeName = $head ? 'ops-head.calendar' : ($printingTeam ? 'printing.calendar' : 'operations.calendar');
        // Printing Manager: Yet to Print, Allocated, Printed, Collected (OperationsCalendarService::PM_STATUSES).
        // Printing Operator: Allocated, Printed, Partially Collected, Fully Collected (OP_STATUSES).
        $statuses = match (true) {
            $head => OperationsCalendarService::HEAD_STATUSES,
            $printingTeam && $user->actsAsPrintingManager() => OperationsCalendarService::PM_STATUSES,
            $printingTeam && $user->role === 'printer' => OperationsCalendarService::OP_STATUSES,
            default => OperationsCalendarService::PRINT_STATUSES,
        };
        $filters = $this->headFilters($request, $statuses); // the Head's calendar UI (cards, filters, search, range) is used by every calendar role

        $range = $this->headRange($request); // custom date range picked in the mini calendar
        $built = $calendar->build($user, is_string($request->query('view')) ? $request->query('view') : 'month', is_string($request->query('date')) ? $request->query('date') : null, $printingTeam, $head, $filters, $range, true);

        return view('operations.calendar', $built + [
            'views' => OperationsCalendarService::VIEWS,
            'statuses' => $statuses,
            'routeName' => $routeName,
            'printingTeam' => $printingTeam,
            'headView' => true,
            'today' => now()->toImmutable()->startOfDay(),
            'filters' => $filters,
            'range' => $range,
            'actionList' => fn () => $calendar->actionList($user, $printingTeam, $head, $filters), // read only by the design that shows it
            'headBar' => $this->headBar($built, $filters, $range !== null, $user, $statuses, $routeName),
        ]);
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
        $from = \Carbon\CarbonImmutable::parse($request->query('from'))->startOfDay();
        $to = \Carbon\CarbonImmutable::parse($request->query('to'))->startOfDay();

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
    private function headBar(array $built, array $filters, bool $ranged, User $user, array $statuses, string $routeName): array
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
        foreach ($statuses as $key => $status) {
            $active = ($filters['status'] ?? '') === $key;
            $query = ['view' => $view, 'date' => $date->format('Y-m-d')] + array_diff_key($filters, ['status' => 1]);
            $cards[$key] = $status + [
                'count' => (int) ($built['counts'][$key] ?? 0),
                'active' => $active,
                // Click to show only this status; click again to clear.
                'url' => route($routeName, $active ? $query : $query + ['status' => $key]),
            ];
            // Printing Manager's Collected card: how many are Partially and Fully Collected.
            if ($key === 'collected' && isset($statuses['allocated'])) {
                $cards[$key]['detail'] = (int) ($built['collected']['partial'] ?? 0).' partial · '.(int) ($built['collected']['full'] ?? 0).' full';
                $cards[$key]['partial'] = (int) ($built['collected']['partial'] ?? 0);
                $cards[$key]['full'] = (int) ($built['collected']['full'] ?? 0);
            }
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
