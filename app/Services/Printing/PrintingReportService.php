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
    public const PERIODS = ['daily' => 'Day', 'weekly' => 'Week', 'monthly' => 'Month', 'custom' => 'Custom Range'];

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
            // A Printing Operator sees only the jobs they printed themselves (started, paused, resumed or completed).
            ->when($user->role === 'printer', fn ($q) => $q->whereHas('events', fn ($e) => $e->where('user_id', $user->id)->whereIn('action', PrintingEvent::PRODUCTION)))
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
            ->map(fn (PrintingAllocation $a) => ['key' => (string) ($by === 'printer' ? $this->operatorOf($a) : $a->machine), 'operator' => (string) $this->operatorOf($a), 'at' => $a->completed_at, 'sq_ft' => (float) $a->printed_sq_ft]);
        if ($only && $by === 'machine') {
            $jobs = $jobs->where('operator', (string) $only->id)->values(); // an operator's own jobs, by machine
        }

        // Every machine, or every active operator, is listed even without a job in the period.
        $names = $by === 'printer'
            ? User::query()->where(fn ($q) => $q->where('role', 'printer')->where('is_active', true))->orWhereIn('id', $jobs->pluck('key')->filter()->unique())->orderBy('id')->pluck('name', 'id')
            : collect(MachineCatalog::names())->union($jobs->pluck('key')->unique()->mapWithKeys(fn ($k) => [$k => $k]));

        if ($only && $by === 'printer') {
            $names = collect([$only->id => $only->name]);
            $jobs = $jobs->where('key', (string) $only->id);
        }
        $machinesUsed = $by === 'printer' ? $this->machinesUsed($from, $to) : collect();

        [$format, $buckets] = $this->buckets($from, $to);
        $rows = $names->map(function (string $name, $key) use ($jobs, $format, $buckets, $machinesUsed) {
            $own = $jobs->where('key', (string) $key);
            $per = $own->groupBy(fn ($j) => $j['at']->format($format));
            // Later than now: no value yet, so the line ends today.
            $trend = fn (callable $value) => collect($buckets)->map(fn ($b, $id) => $b['future'] ? null : $value($per->get($id, collect())))->values()->all();

            return [
                'key' => (string) $key, 'name' => $name, 'completed' => $own->count(), 'sq_ft' => round($own->sum('sq_ft'), 2),
                // Printing Operator tab: the different machines the operator printed on in the period.
                'machines' => $machinesUsed->get((string) $key, []),
                'trend' => $trend(fn ($jobs) => $jobs->count()),
                'sq_ft_trend' => $trend(fn ($jobs) => round($jobs->sum('sq_ft'), 2)),
            ];
        })->values()->all();

        return ['rows' => $rows, 'buckets' => array_values(array_column($buckets, 'label')), 'completed' => $jobs->count(), 'sq_ft' => round($jobs->sum('sq_ft'), 2)];
    }

    /**
     * Machines each operator printed on in the period (start, pause, resume or complete), by name.
     *
     * @return Collection<string, array<int, string>> user id => machine names
     */
    public function machinesUsed(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return PrintingEvent::query()->whereIn('action', PrintingEvent::PRODUCTION)->whereBetween('created_at', [$from, $to])
            ->whereNotNull('user_id')->whereNotNull('machine')->distinct()->get(['user_id', 'machine'])
            ->groupBy(fn ($e) => (string) $e->user_id)
            ->map(fn ($rows) => $rows->pluck('machine')->unique()->map(fn ($m) => MachineCatalog::names()[$m] ?? $m)->sort()->values()->all());
    }

    /**
     * Rows of the performance export: each job completed in the period, one row per material of its
     * Print Details (the Designer's extracted rows), with the machine it was printed on, the material's
     * Sq. Ft. and the Sq. Ft. printed. $only: an operator's own jobs.
     *
     * @return array<int, array{0: string, 1: string, 2: string, 3: string, 4: ?float, 5: ?float}>
     */
    public function exportRows(CarbonImmutable $from, CarbonImmutable $to, ?User $only = null): array
    {
        $out = [];
        PrintingAllocation::query()->with(['task:id,task_id,task_name,print_detail_rows,print_material,print_type,print_sq_ft', 'events'])
            ->where('status', 'completed')->whereBetween('completed_at', [$from, $to])->orderBy('completed_at')->orderBy('id')->get()
            ->when($only, fn ($all) => $all->filter(fn ($a) => (int) $this->operatorOf($a) === (int) $only->id))
            ->each(function (PrintingAllocation $a) use (&$out) {
                $task = $a->task;
                if (! $task) {
                    return;
                }
                $printed = round((float) $a->printed_sq_ft, 2);
                $machine = $a->machine ? $a->machineName() : 'Not allocated';
                $materials = collect(CollectionService::rowsOf($task))
                    ->groupBy(fn ($r) => trim((string) ($r['print_type'] ?? '')) ?: trim((string) ($r['section'] ?? '')) ?: 'Not specified')
                    ->map(fn ($rows) => round($rows->sum(fn ($r) => (float) ($r['sq_ft'] ?? 0)), 2));
                if ($materials->isEmpty()) {
                    $materials = collect([($task->print_material ?: ($task->print_type ? ucwords(str_replace('_', ' ', $task->print_type)) : 'Not specified')) => $task->print_sq_ft !== null ? round((float) $task->print_sq_ft, 2) : null]);
                }
                $first = true;
                foreach ($materials as $material => $sqFt) {
                    // The printed total once per job (on its first material row), so a column sum stays right.
                    $out[] = [(string) $task->task_id, (string) $task->task_name, (string) $material, $machine, $sqFt, $first ? $printed : null];
                    $first = false;
                }
            });

        return $out;
    }

    /**
     * Records of the performance workbook: one per completed job (Printing Complete recorded in the
     * period) x machine x operator x material. All figures come from the job's own records:
     *  - time from the start / pause / resume / complete events (pauses never count as running time);
     *    a printing session belongs to the operator who started or resumed it, a pause to the operator
     *    who paused it, each on the machine of that event;
     *  - Sq. Ft. per material from the ticked Print Details artworks of Printing Complete; a job completed
     *    by quantity shares its printed Sq. Ft. over its materials in proportion to their planned Sq. Ft.;
     *  - a job's printed Sq. Ft. is shared over its operators / machines by their running time, and its
     *    running / pause time over its materials by their Sq. Ft., so every total adds up to the jobs'
     *    own figures without counting anything twice.
     * $only: an operator's own share of the jobs.
     *
     * @return array{records: array<int, array<string, mixed>>, jobs: int, printed_sq_ft: float}
     */
    public function performanceRecords(CarbonImmutable $from, CarbonImmutable $to, ?User $only = null): array
    {
        $jobs = PrintingAllocation::query()
            ->with(['task:id,task_id,task_name,party_name,print_detail_rows,print_material,print_type,print_sq_ft', 'events'])
            ->where('status', 'completed')->whereBetween('completed_at', [$from, $to])->orderBy('completed_at')->orderBy('id')->get()
            ->filter(fn (PrintingAllocation $a) => $a->task !== null)->values();

        $userIds = $jobs->flatMap(fn (PrintingAllocation $a) => [$a->allocated_by, $a->started_by, $a->completed_by, ...$a->events->pluck('user_id')->all()])->filter()->unique();
        $users = User::query()->whereIn('id', $userIds)->get(['id', 'name', 'employee_code'])->keyBy('id');
        $person = fn (?int $id, ?string $fallback = null) => [
            'id' => $id,
            'name' => ($id && isset($users[$id]) ? $users[$id]->name : null) ?: ($fallback ?: 'Not recorded'),
            'code' => ($id && isset($users[$id]) ? trim((string) $users[$id]->employee_code) : '') ?: 'Not recorded',
        ];

        $records = [];
        $printedTotal = 0.0;
        foreach ($jobs as $a) {
            $task = $a->task;
            $printed = (float) $a->printed_sq_ft;
            $printedTotal += $printed;
            [$materials, $basis] = $this->printedMaterials($a);
            $groups = $this->productionGroups($a, $person);
            $runTotal = array_sum(array_column($groups, 'run'));
            $manager = $person($a->allocated_by);
            $partial = $this->partialLabel($a);
            $materialSq = array_sum($materials);

            foreach (array_values($groups) as $g) {
                // Share of the job printed by this operator on this machine: by running time (equal if none was recorded).
                $share = $runTotal > 0 ? $g['run'] / $runTotal : 1 / count($groups);
                $first = true;
                foreach ($materials as $material => $sq) {
                    $part = $materialSq > 0 ? $sq / $materialSq : 1 / count($materials);
                    $records[] = [
                        'completed_at' => $a->completed_at, 'task_id' => (string) $task->task_id, 'task_name' => (string) $task->task_name,
                        'client' => trim((string) $task->party_name) ?: 'Not recorded', 'material' => (string) $material,
                        'machine' => $g['machine'], 'operator_id' => $g['operator']['id'], 'operator' => $g['operator']['name'], 'operator_code' => $g['operator']['code'],
                        'manager' => $manager['name'], 'manager_code' => $manager['code'],
                        'sq_ft' => $sq * $share, 'run' => $g['run'] * $part, 'pause' => $g['pause'] * $part,
                        // Pauses are whole events: counted once, on the first material row of the session group.
                        'pauses' => $first ? $g['pauses'] : 0, 'reasons' => $g['reasons'] !== [] ? implode('; ', $g['reasons']) : ($g['pauses'] ? 'Not given' : 'No pause'),
                        'start' => $g['start'], 'end' => $g['end'], 'task_start' => $a->started_at, 'task_end' => $a->completed_at,
                        'materials_in_task' => count($materials), 'status' => $partial ?? 'Completed', 'basis' => $basis,
                    ];
                    $first = false;
                }
            }
        }

        if ($only) {
            $records = array_values(array_filter($records, fn ($r) => (int) $r['operator_id'] === (int) $only->id));
        }

        return ['records' => $records, 'jobs' => $jobs->count(), 'printed_sq_ft' => round($printedTotal, 2)];
    }

    /**
     * Printed Sq. Ft. of each material of a completed job, and how it was found.
     *
     * @return array{0: array<string, float>, 1: string}
     */
    private function printedMaterials(PrintingAllocation $a): array
    {
        $task = $a->task;
        $printed = (float) $a->printed_sq_ft;
        $rows = PrintingWorkflowService::printRows($task);
        $name = fn (array $r) => $r['print_type'] !== '' ? $r['print_type'] : ($r['section'] !== '' ? $r['section'] : 'Not specified');

        // Ticked artworks of Printing Complete: "Artworks 01, 02, 03 (3 of 4), 14.25 sq. ft."
        $done = $a->events->where('action', 'completed')->last();
        if ($rows !== [] && $done && preg_match('/^Artworks (.+) \((\d+) of (\d+)\)/', (string) $done->new_value, $m)) {
            $byName = [];
            foreach ($rows as $i => $r) {
                $byName[$r['sno'] !== '' ? $r['sno'] : (string) ($i + 1)][] = $i;
            }
            $picked = [];
            foreach (explode(', ', $m[1]) as $label) {
                $i = array_shift($byName[$label]);
                if ($i === null) {
                    $picked = null;
                    break;
                }
                $picked[] = $i;
            }
            if ($picked && count($picked) === (int) $m[2]) {
                $out = [];
                foreach ($picked as $i) {
                    $out[$name($rows[$i])] = ($out[$name($rows[$i])] ?? 0) + $rows[$i]['sq_ft'];
                }

                return [$out, 'Ticked artworks'];
            }
        }

        if ($rows !== []) {
            $planned = [];
            foreach ($rows as $r) {
                $planned[$name($r)] = ($planned[$name($r)] ?? 0) + $r['sq_ft'];
            }
            $sum = array_sum($planned);

            return [array_map(fn ($sq) => $sum > 0 ? $printed * $sq / $sum : $printed / count($planned), $planned), 'Shared by planned Sq. Ft.'];
        }

        $material = trim((string) $task->print_material) ?: ($task->print_type ? ucwords(str_replace('_', ' ', $task->print_type)) : 'Not specified');

        return [[$material => $printed], 'Job total'];
    }

    /**
     * Running and pause time of a job per machine and operator, from its production events.
     *
     * @return array<string, array{machine: string, operator: array, run: int, pause: int, pauses: int, reasons: array<int, string>, start: mixed, end: mixed}>
     */
    private function productionGroups(PrintingAllocation $a, callable $person): array
    {
        $groups = [];
        $group = function (?string $machine, ?int $userId, ?string $userName) use (&$groups, $a, $person) {
            $machine = MachineCatalog::name($machine ?? $a->machine) ?? 'Not allocated';
            $key = $machine.'|'.($userId ?? $userName ?? '');
            $groups[$key] ??= ['machine' => $machine, 'operator' => $person($userId, $userName), 'run' => 0, 'pause' => 0, 'pauses' => 0, 'reasons' => [], 'start' => null, 'end' => null];

            return $key;
        };

        $end = ($a->completed_at ?? now())->getTimestamp();
        $state = null;
        foreach ($a->events->filter(fn ($e) => in_array($e->action, PrintingEvent::PRODUCTION, true))->sortBy(fn ($e) => [$e->created_at->getTimestamp(), $e->id]) as $e) {
            $at = $e->created_at;
            if ($state) {
                $this->closeSession($groups[$state['key']], $state, $at);
            }
            $state = match ($e->action) {
                'started', 'resumed' => ['kind' => 'run', 'key' => $group($e->machine, $e->user_id, $e->user_name), 'at' => $at],
                'stopped' => ['kind' => 'pause', 'key' => $group($e->machine, $e->user_id, $e->user_name), 'at' => $at],
                default => null,
            };
            if ($e->action === 'stopped') {
                $groups[$state['key']]['pauses']++;
                $reason = trim((string) $e->reason);
                if ($reason !== '' && ! in_array($reason, $groups[$state['key']]['reasons'], true)) {
                    $groups[$state['key']]['reasons'][] = $reason;
                }
            }
        }
        if ($state && $end > $state['at']->getTimestamp()) {
            $this->closeSession($groups[$state['key']], $state, $a->completed_at ?? now());
        }

        // No production events (older jobs): the whole job on its machine, by the operator it counts for.
        if ($groups === []) {
            $key = $group($a->machine, $this->operatorOf($a), null);
            $run = $a->started_at && $a->completed_at ? max(0, $a->completed_at->getTimestamp() - $a->started_at->getTimestamp()) : 0;
            $groups[$key] = array_merge($groups[$key], ['run' => $run, 'start' => $a->started_at, 'end' => $a->completed_at]);
        }

        return $groups;
    }

    private function closeSession(array &$group, array $state, $at): void
    {
        $seconds = max(0, $at->getTimestamp() - $state['at']->getTimestamp());
        if ($state['kind'] === 'run') {
            $group['run'] += $seconds;
            $group['start'] ??= $state['at'];
            $group['end'] = $at;
        } else {
            $group['pause'] += $seconds;
        }
    }

    /** "Partially printed (3 of 4 artworks)" when Printing Complete ticked only some of the artworks. */
    private function partialLabel(PrintingAllocation $a): ?string
    {
        $done = $a->events->where('action', 'completed')->last();
        if ($done && preg_match('/\((\d+) of (\d+)\)/', (string) $done->new_value, $m) && (int) $m[1] < (int) $m[2]) {
            return 'Partially printed ('.$m[1].' of '.$m[2].' artworks)';
        }

        return null;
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
                'handed_to' => $event->handedOverTo() ? ($names[$event->handedOverTo()] ?? 'Another Printing Operator') : null,
                'resumed_at' => $end?->created_at, 'resumed_by' => $end?->user_name,
                'event_id' => $event->id, 'voice' => filled($event->voice_path),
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
