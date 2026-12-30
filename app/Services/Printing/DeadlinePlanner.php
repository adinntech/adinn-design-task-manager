<?php

namespace App\Services\Printing;

use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Models\PrintingMachine;
use App\Support\Printing\Duration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Which Flex Ready Deadlines an In-house job can get. A deadline is open when a machine that suits the job can print
 * it by then after everything already waiting for that machine, and no job with a later deadline becomes late.
 *
 *  - Machines, their media, width and sq.ft per hour: Admin > Printing Module (only those that can be allocated).
 *  - Working time: the Shift Timings, less config('printing.planning.break_hours') per shift.
 *  - Waiting work: every approved In-house job that is not printed yet. An unfinished job of an earlier day is still
 *    in it, so it takes the first hours. Jobs On Hold or Aborted are left out.
 *  - Width: the shorter side of the largest piece runs across the machine (an 8 x 3 ft creative is turned and needs 3 ft).
 */
class DeadlinePlanner
{
    private const STEP = 1800; // deadlines are offered every half hour

    /** Working time from now on: [start, end, share of it that is printing time], timestamps. @var array<int, array{int, int, float}> */
    private array $segments = [];

    private int $now;

    public function __construct(private readonly ShiftScheduleService $shifts, private readonly MachineCatalog $catalog) {}

    public static function enabled(): bool
    {
        return (bool) config('printing.planning.enabled');
    }

    /**
     * Every day of the planning period, open or not, for the calendar of the approval popup. It names no machine: the
     * Operational Team does not see them.
     *
     * @return array{days: array<string, array{open: bool, from?: string, until?: string, reason?: string}>, earliest: ?string, job: array<string, ?string>, notes: array<int, string>}
     */
    public function plan(DesignTask $task): array
    {
        $this->prepare();
        [$fits, $notes] = $this->suitable($task);
        $options = $this->options($task, $fits);
        if ($fits->isNotEmpty() && $options === []) {
            $notes[] = $this->unknown($task);
        }

        $days = [];
        $earliest = null;
        $today = CarbonImmutable::createFromTimestamp($this->now, config('app.timezone'))->startOfDay();
        for ($i = 0; $i < (int) config('printing.planning.days'); $i++) {
            $day = $today->addDays($i);
            $days[$day->format('Y-m-d')] = $found = $this->day($day, $options, $fits->isNotEmpty());
            if ($found['open'] && $earliest === null) {
                $earliest = $day->format('Y-m-d').'T'.$found['from'];
            }
        }

        // The print has to be ready before the campaign starts. Without an open day before it, the later ones stay open.
        $campaign = self::campaignStart($task);
        if ($campaign && $earliest !== null) {
            if ($earliest < $campaign->format('Y-m-d')) {
                foreach ($days as $key => $day) {
                    if ($key >= $campaign->format('Y-m-d')) {
                        $days[$key] = ['open' => false, 'reason' => 'The campaign has started'];
                    }
                }
            } else {
                $notes[] = 'No date is available before the campaign starts on '.$campaign->format('d M Y').'.';
            }
        }

        $width = $this->widthFt($task);

        return [
            'days' => $days, 'earliest' => $earliest, 'notes' => $notes,
            'job' => [
                'Media Type' => $task->mediaTypeLabel(),
                'Print Area' => $task->print_sq_ft > 0 ? Duration::number((float) $task->print_sq_ft).' sq.ft' : null,
                'Width Needed' => $width ? Duration::number($width).' ft' : null,
            ],
        ];
    }

    /** The campaign start a deadline has to stay before; null when there is none or it is today or past. */
    public static function campaignStart(DesignTask $task): ?CarbonImmutable
    {
        $start = $task->campaign_start_date?->toImmutable()->startOfDay();

        return $start?->isAfter(CarbonImmutable::today()) ? $start : null;
    }

    /** Any future date before the campaign starts: Outsource, or In-house with the planner switched off. */
    public static function ensureBeforeCampaign(DesignTask $task, \DateTimeInterface $deadline, string $field = 'flexDeadline', string $label = 'Flex Ready Deadline'): void
    {
        $start = self::campaignStart($task);
        if ($start && CarbonImmutable::instance($deadline)->gte($start)) {
            throw ValidationException::withMessages([$field => 'The '.$label.' must be before the campaign starts on '.$start->format('d M Y').'.']);
        }
    }

    /** Names of the machines considered for the job. Not shown to the Operational Team. @return array<int, string> */
    public function machinesFor(DesignTask $task): array
    {
        $this->machines = null;

        return $this->suitable($task)[0]->pluck('name')->all();
    }

    /** Refuses a deadline that is not open. Call it inside the transaction that saves the deadline. */
    public function ensureOpen(DesignTask $task, \DateTimeInterface $deadline): void
    {
        if (! self::enabled()) {
            self::ensureBeforeCampaign($task, $deadline);

            return;
        }
        PrintingMachine::query()->lockForUpdate()->get(['id']); // two approvals at the same moment cannot take the same hours
        $this->prepare();
        [$fits] = $this->suitable($task);
        $options = $this->options($task, $fits);
        $at = CarbonImmutable::instance($deadline);
        $day = $this->day($at->startOfDay(), $options, $fits->isNotEmpty());
        $last = CarbonImmutable::createFromTimestamp($this->now, config('app.timezone'))->startOfDay()->addDays((int) config('printing.planning.days'));

        $error = match (true) {
            $at->gte($last) => 'can be at most '.config('printing.planning.days').' days ahead',
            ! $day['open'] => 'is not available on '.$at->format('d M Y').': '.lcfirst($day['reason']),
            $at->format('H:i') < $day['from'] => 'on '.$at->format('d M Y').' can be '.$at->setTimeFromTimeString($day['from'])->format('g:i A').' at the earliest',
            default => null,
        };
        $next = null;
        $campaign = self::campaignStart($task);
        if ($error === null && $campaign && $at->gte($campaign)) {
            $next = $this->plan($task)['earliest'];
            $error = $next !== null && $next < $campaign->format('Y-m-d') ? 'must be before the campaign starts on '.$campaign->format('d M Y') : null;
        }
        if ($error !== null) {
            $next ??= $this->plan($task)['earliest'];
            throw ValidationException::withMessages(['flexDeadline' => "The Flex Ready Deadline {$error}.".($next ? ' Earliest available: '.CarbonImmutable::parse($next)->format('d M Y, g:i A').'.' : '')]);
        }
    }

    // ------------------------------------------------------------------ the job and its machines

    /** The machines that can print the job, and what the user should know about it. @return array{Collection<int, PrintingMachine>, array<int, string>} */
    private function suitable(DesignTask $task): array
    {
        $notes = [];
        $machines = $this->machines();
        $media = $task->mediaTypeLabel();
        $fits = $media === null ? $machines
            : $machines->filter(fn ($m) => in_array(mb_strtolower($media), array_map('mb_strtolower', $m->media_types ?? []), true));
        if ($media === null && $machines->isNotEmpty()) {
            $notes[] = 'The media type is not recorded, so it is not checked.';
        }
        if ($fits->isEmpty()) {
            return [$fits, ['In-house printing is not available for '.($media ?? 'this job').'. Choose Outsource.']];
        }

        $width = $this->widthFt($task);
        if ($width === null) {
            $notes[] = 'The creative size is not recorded, so the width is not checked.';
        } else {
            $wide = $fits->filter(fn ($m) => ! $m->max_width_ft || $width <= $m->max_width_ft + 0.01);
            if ($wide->isEmpty()) {
                $max = $fits->max('max_width_ft');
                $wide = $fits->where('max_width_ft', $max);
                $notes[] = 'The job is wider than In-house can print in one piece, so it is planned in joined panels.';
            }
            $fits = $wide;
        }

        $preferred = config('printing.planning.preferred.'.$task->vertical);
        if ($preferred && $fits->contains('machine_key', $preferred)) {
            $fits = $fits->where('machine_key', $preferred);
        }

        return [$fits->values(), $notes];
    }

    /** What has to fit across the machine: the shorter side of the largest piece. */
    private function widthFt(DesignTask $task): ?float
    {
        $rows = collect((array) $task->print_detail_rows)->filter(fn ($r) => is_array($r) && (float) ($r['width'] ?? 0) > 0 && (float) ($r['height'] ?? 0) > 0)
            ->map(fn ($r) => min((float) $r['width'], (float) $r['height']) / 12)->max(); // inches

        return $rows !== null ? round($rows, 2) : $this->catalog->requiredWidthFt($task);
    }

    /**
     * Per suitable machine with a known speed: the hours of this job and the work already waiting there.
     *
     * @return array<int, array{hours: float, queue: array<int, array{int, float}>}>
     */
    private function options(DesignTask $task, Collection $fits): array
    {
        $timed = $fits->filter(fn ($m) => $m->sq_ft_per_hour > 0);
        if ($timed->isEmpty() || ! ($task->print_sq_ft > 0)) {
            return [];
        }
        $queues = $this->queues($task);

        return $timed->map(fn ($m) => ['hours' => (float) $task->print_sq_ft / $m->sq_ft_per_hour, 'queue' => $queues[$m->machine_key] ?? []])->values()->all();
    }

    private function unknown(DesignTask $task): string
    {
        return ($task->print_sq_ft > 0 ? 'The printing time of this job is not known' : 'The print area is not recorded').', so only the working days are checked.';
    }

    /** @return array<string, array<int, array{int, float}>> machine key => [deadline, hours] of the jobs still to be printed */
    private function queues(DesignTask $except): array
    {
        $jobs = DesignTask::query()->whereKeyNot($except->id)->where('operations_status', 'approved')->where('printing_method', 'in_house')
            ->whereNull('head_control') // On Hold or Aborted by the Operations Head
            ->orderByRaw('flex_ready_deadline_at is null')->orderBy('flex_ready_deadline_at')->orderBy('id')->get();
        $allocations = PrintingAllocation::query()->live()->whereIn('design_task_id', $jobs->modelKeys())->orderBy('id')->get()->keyBy('design_task_id');
        $speeds = $this->machines()->filter(fn ($m) => $m->sq_ft_per_hour > 0)->pluck('sq_ft_per_hour', 'machine_key');
        $queues = $hours = [];
        $add = function (string $key, DesignTask $job, float $time) use (&$queues, &$hours) {
            $queues[$key][] = [max($this->now, $job->flex_ready_deadline_at?->getTimestamp() ?? PHP_INT_MAX), $time];
            $hours[$key] = ($hours[$key] ?? 0) + $time;
        };

        foreach ($jobs as $job) { // on their machine
            $a = $allocations->get($job->id);
            if ($a && in_array($a->status, PrintingAllocation::OPEN, true) && isset($speeds[$a->machine])) {
                $time = ($a->planned_sq_ft ?: (float) $job->print_sq_ft) / $speeds[$a->machine];
                if ($a->status === 'printing' && $a->started_at) { // part of it is printed by now
                    $time = max($time * .1, $time - $this->printingHours($this->workingTime(CarbonImmutable::instance($a->started_at)->max(now()->subDays(14)), $this->now), $this->now));
                }
                $add($a->machine, $job, $time);
            }
        }
        foreach ($jobs as $job) { // no machine yet: the suitable one with the least work
            if ($allocations->has($job->id) || ! ($job->print_sq_ft > 0)) {
                continue;
            }
            $key = $this->suitable($job)[0]->pluck('machine_key')->filter(fn ($k) => isset($speeds[$k]))->sortBy(fn ($k) => ($hours[$k] ?? 0) + $job->print_sq_ft / $speeds[$k])->first();
            if ($key) {
                $add($key, $job, (float) $job->print_sq_ft / $speeds[$key]);
            }
        }

        return $queues;
    }

    /** Machines the Printing Manager can allocate (config/printing.php), with the Admin's details. */
    private function machines(): Collection
    {
        return $this->machines ??= PrintingMachine::query()->whereIn('machine_key', array_keys(array_filter(config('printing.machines'), fn ($m) => $m['active'])))->orderBy('id')->get();
    }

    private ?Collection $machines = null;

    // ------------------------------------------------------------------ time

    private function prepare(): void
    {
        $this->machines = null;
        $this->now = now()->getTimestamp();
        $this->segments = $this->workingTime(CarbonImmutable::now(), CarbonImmutable::today()->addDays((int) config('printing.planning.days') + 60)->getTimestamp());
    }

    /** One date: its earliest deadline and the machine for it, or why it has none. */
    private function day(CarbonImmutable $day, array $options, bool $possible): array
    {
        $work = $this->shiftsOf($day);
        if ($work === []) {
            return ['open' => false, 'reason' => 'Printing is closed'];
        }
        $end = min(max(array_column($work, 1)), $day->endOfDay()->getTimestamp() - 1799); // 11:30 PM at the latest
        $start = max(min(array_column($work, 0)), $this->now);
        if (! $possible) {
            return ['open' => false, 'reason' => 'In-house cannot print this job'];
        }
        if ($end <= $this->now) {
            return ['open' => false, 'reason' => 'The working time is over'];
        }
        $time = fn (int $t) => CarbonImmutable::createFromTimestamp($t, config('app.timezone'))->format('H:i');
        $first = (int) (ceil(($start + 1) / self::STEP) * self::STEP);
        if ($options === []) {
            return $first <= $end ? ['open' => true, 'from' => $time($first), 'until' => $time($end)] : ['open' => false, 'reason' => 'The working time is over'];
        }

        $able = array_filter($options, fn ($o) => $this->fits($o, $end));
        if ($able === []) {
            return ['open' => false, 'reason' => 'Printing is full'];
        }
        for ($t = $first; $t < $end; $t += self::STEP) {
            foreach ($able as $o) {
                if ($this->fits($o, $t)) {
                    return ['open' => true, 'from' => $time($t), 'until' => $time($end)];
                }
            }
        }

        return ['open' => true, 'from' => $time($end), 'until' => $time($end)];
    }

    /** The job is ready by then, and every job with a later deadline still is. */
    private function fits(array $option, int $deadline): bool
    {
        $free = fn (int $t) => $this->printingHours($this->segments, $t) - array_sum(array_map(fn ($j) => $j[0] <= $t ? $j[1] : 0, $option['queue']));
        foreach ([$deadline, ...array_filter(array_column($option['queue'], 0), fn ($t) => $t > $deadline && $t < PHP_INT_MAX)] as $t) {
            if ($free($t) + 1e-6 < $option['hours']) {
                return false;
            }
        }

        return true;
    }

    /** Printing hours of these segments up to a moment. */
    private function printingHours(array $segments, int $until): float
    {
        return array_sum(array_map(fn ($s) => max(0, min($s[1], $until) - $s[0]) / 3600 * $s[2], $segments));
    }

    /** @return array<int, array{int, int, float}> */
    private function workingTime(CarbonImmutable $from, int $until): array
    {
        $out = [];
        for ($day = $from->startOfDay()->subDay(); $day->getTimestamp() < $until; $day = $day->addDay()) { // the day before: its overnight shift
            foreach ($this->shiftsOf($day) as [$start, $end, $share]) {
                if ($end > $from->getTimestamp()) {
                    $out[] = [max($start, $from->getTimestamp()), $end, $share];
                }
            }
        }

        return $out;
    }

    /** The shifts that start on a date. Time covered by both operators counts once. @return array<int, array{int, int, float}> */
    private function shiftsOf(CarbonImmutable $day): array
    {
        $shifts = [];
        foreach ([1, 2] as $operator) {
            $s = $this->shifts->forDate($day, $operator);
            if (! $s['closed'] && $s['start'] && $s['end']) {
                $start = $day->setTimeFromTimeString($s['start'])->getTimestamp();
                $end = $day->addDays($s['overnight'] ? 1 : 0)->setTimeFromTimeString($s['end'])->getTimestamp();
                $shifts[] = [$start, $end, max(0, 1 - (float) config('printing.planning.break_hours') * 3600 / ($end - $start))];
            }
        }
        if (count($shifts) < 2) {
            return $shifts;
        }
        [$a, $b] = $shifts;

        return array_values(array_filter([$a, [$b[0], min($b[1], max($a[0], $b[0])), $b[2]], [max($b[0], $a[1]), $b[1], $b[2]]], fn ($s) => $s[1] > $s[0]));
    }
}
