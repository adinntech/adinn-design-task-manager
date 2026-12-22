<?php

namespace App\Services\Printing;

use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Support\Printing\Duration;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Read side of the printing workflow: production time, the operators' history and the performance
 * charts. Time always comes from the start / stop / resume / complete events, never from the
 * allocation, and stopped time is never counted as printing.
 */
class PrintingReportService
{
    public const PERIODS = ['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'custom' => 'Custom Range'];

    public const HISTORY_STATUSES = ['completed' => 'Completed', 'printing' => 'Printing', 'stopped' => 'Paused', 'all' => 'All'];

    /**
     * Printing and stopped periods of one job, with the machine each ran on. A job still printing or
     * stopped runs up to $now.
     *
     * @param  iterable<PrintingEvent>  $events  in order
     * @return array{printing: array<int, array>, stopped: array<int, array>} [start, end, machine]
     */
    public static function periods(iterable $events, int $now): array
    {
        $out = ['printing' => [], 'stopped' => []];
        $state = null;
        foreach ($events as $event) {
            if (! in_array($event->action, PrintingEvent::PRODUCTION, true)) {
                continue;
            }
            $at = $event->created_at->getTimestamp();
            if ($state) {
                $out[$state[0]][] = [$state[1], $at, $state[2]];
            }
            $state = match ($event->action) {
                'started', 'resumed' => ['printing', $at, $event->machine],
                'stopped' => ['stopped', $at, $event->machine],
                default => null,
            };
        }
        if ($state && $now > $state[1]) {
            $out[$state[0]][] = [$state[1], $now, $state[2]];
        }

        return $out;
    }

    /** @return array{active: string, stopped: string, stops: int} */
    public function durations(PrintingAllocation $allocation): array
    {
        $periods = self::periods($allocation->events, now()->getTimestamp());

        return [
            'active' => Duration::format(self::seconds($periods['printing'])),
            'stopped' => Duration::format(self::seconds($periods['stopped'])),
            'stops' => $allocation->events->where('action', 'stopped')->count(),
        ];
    }

    /** Production timeline of a job (printing events only; nothing of the Operations review). */
    public function timeline(DesignTask $task): Collection
    {
        return PrintingEvent::query()->where('design_task_id', $task->id)->orderByDesc('id')->get();
    }

    /** @param array{search: string, machine: string, status: string, from: string, to: string} $filters */
    public function history(User $user, array $filters): LengthAwarePaginator
    {
        $like = '%'.addcslashes($filters['search'], '%_\\').'%';

        return PrintingAllocation::query()->with(['task.designer:id,name', 'events', 'starter:id,name', 'completer:id,name', ...PrintingAllocation::shown()])
            ->whereNotNull('started_at')->live()
            ->when($filters['status'] !== 'all', fn ($q) => $q->where('status', $filters['status']))
            ->when($filters['machine'] !== '', fn ($q) => $q->where('machine', $filters['machine']))
            ->when($filters['from'] !== '', fn ($q) => $q->whereRaw('coalesce(completed_at, started_at) >= ?', [$filters['from'].' 00:00:00']))
            ->when($filters['to'] !== '', fn ($q) => $q->whereRaw('coalesce(completed_at, started_at) <= ?', [$filters['to'].' 23:59:59']))
            ->whereHas('task', fn ($q) => $q->when($filters['search'] !== '', fn ($w) => $w->where(fn ($s) => $s
                ->where('task_id', 'like', $like)->orWhere('print_id', 'like', $like)->orWhere('zoho_project_number', 'like', $like)->orWhere('party_name', 'like', $like)->orWhere('task_name', 'like', $like))))
            ->orderByRaw('coalesce(completed_at, started_at) desc')->orderByDesc('id')
            ->paginate(20)->withQueryString();
    }

    /** From and to of a period containing $date (week: Monday to Sunday). @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public static function range(string $period, CarbonImmutable $date, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        return match ($period) {
            'weekly' => [$date->startOfWeek(CarbonImmutable::MONDAY), $date->endOfWeek(CarbonImmutable::SUNDAY)],
            'monthly' => [$date->startOfMonth(), $date->endOfMonth()],
            'custom' => [($from ?? $date)->startOfDay(), ($to ?? $date)->endOfDay()],
            default => [$date->startOfDay(), $date->endOfDay()],
        };
    }

    /**
     * Figures of the performance charts. Only jobs whose Printing Complete was recorded in the period
     * count, each exactly once, with the Sq. Ft. recorded then.
     *
     * @param  string  $by  machine | printer
     * @param  ?User  $only  only this operator's own figures (with $by printer)
     * @return array{rows: array<int, array{key: string, name: string, completed: int, sq_ft: float, trend: array<int, ?int>, sq_ft_trend: array<int, ?float>}>, buckets: array<int, string>, completed: int, sq_ft: float}
     */
    public function performance(string $by, CarbonImmutable $from, CarbonImmutable $to, ?User $only = null): array
    {
        $jobs = PrintingAllocation::query()->with('events')->where('status', 'completed')->whereBetween('completed_at', [$from, $to])->get()
            ->map(fn (PrintingAllocation $a) => ['key' => (string) ($by === 'printer' ? $this->operatorOf($a) : $a->machine), 'at' => $a->completed_at, 'sq_ft' => (float) $a->printed_sq_ft]);

        // Every machine, or every active operator, is listed even without a job in the period.
        $names = $by === 'printer'
            ? User::query()->where(fn ($q) => $q->where('role', 'printer')->where('is_active', true))->orWhereIn('id', $jobs->pluck('key')->filter()->unique())->orderBy('id')->pluck('name', 'id')
            : collect(MachineCatalog::names())->union($jobs->pluck('key')->unique()->mapWithKeys(fn ($k) => [$k => $k]));

        if ($only) {
            $names = collect([$only->id => $only->name]);
            $jobs = $jobs->where('key', (string) $only->id);
        }

        [$format, $buckets] = $this->buckets($from, $to);
        $rows = $names->map(function (string $name, $key) use ($jobs, $format, $buckets) {
            $own = $jobs->where('key', (string) $key);
            $per = $own->groupBy(fn ($j) => $j['at']->format($format));
            // Later than now: no value yet, so the line ends today.
            $trend = fn (callable $value) => collect($buckets)->map(fn ($b, $id) => $b['future'] ? null : $value($per->get($id, collect())))->values()->all();

            return [
                'key' => (string) $key, 'name' => $name, 'completed' => $own->count(), 'sq_ft' => round($own->sum('sq_ft'), 2),
                'trend' => $trend(fn ($jobs) => $jobs->count()),
                'sq_ft_trend' => $trend(fn ($jobs) => round($jobs->sum('sq_ft'), 2)),
            ];
        })->values()->all();

        return ['rows' => $rows, 'buckets' => array_values(array_column($buckets, 'label')), 'completed' => $jobs->count(), 'sq_ft' => round($jobs->sum('sq_ft'), 2)];
    }

    /**
     * The operator a completed job counts for: the one who clicked Start Printing, even when another
     * printer resumed or completed it (for example after a shift hand-over).
     */
    public function operatorOf(PrintingAllocation $allocation): ?int
    {
        return $allocation->started_by ?? $allocation->completed_by;
    }

    /**
     * Every pause of the job, oldest first: when, who, the reason, the printer it was handed over to,
     * and when and by whom it was resumed (with the paused time).
     *
     * @return array<int, array{at: \Carbon\CarbonInterface, by: ?string, reason: ?string, handed_to: ?string, resumed_at: ?\Carbon\CarbonInterface, resumed_by: ?string, duration: ?string}>
     */
    public function pauses(PrintingAllocation $allocation): array
    {
        $events = $allocation->events->sortBy(fn ($e) => [$e->created_at->getTimestamp(), $e->id])->values();
        $names = User::query()->whereIn('id', $events->map->handedOverTo()->filter()->unique())->pluck('name', 'id');
        $out = [];
        foreach ($events as $i => $event) {
            if ($event->action !== 'stopped') {
                continue;
            }
            $end = $events->slice($i + 1)->first(fn ($e) => in_array($e->action, ['resumed', 'completed'], true));
            $out[] = [
                'at' => $event->created_at, 'by' => $event->user_name, 'reason' => $event->reason,
                'handed_to' => $event->handedOverTo() ? ($names[$event->handedOverTo()] ?? 'Another printer') : null,
                'resumed_at' => $end?->created_at, 'resumed_by' => $end?->user_name,
                'duration' => Duration::format(($end?->created_at ?? now())->getTimestamp() - $event->created_at->getTimestamp()),
            ];
        }

        return $out;
    }

    /** Points of the trend: hours of one day, days up to two months, otherwise months. @return array{0: string, 1: array<string, array{label: string, future: bool}>} */
    private function buckets(CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$format, $label, $step] = match (true) {
            $from->isSameDay($to) => ['Y-m-d H', 'g A', 'addHour'],
            $from->diffInDays($to) <= 62 => ['Y-m-d', 'd M', 'addDay'],
            default => ['Y-m', 'M Y', 'addMonthNoOverflow'],
        };
        $out = [];
        for ($at = $format === 'Y-m' ? $from->startOfMonth() : $from->startOfDay(); $at->lte($to); $at = $at->{$step}()) {
            $out[$at->format($format)] = ['label' => $at->format($label), 'future' => $at->isFuture()];
        }

        return [$format, $out];
    }

    /** @param array<int, array> $periods [start, end, ...] */
    private static function seconds(array $periods): int
    {
        return array_sum(array_map(fn ($p) => $p[1] - $p[0], $periods));
    }
}
