<?php

namespace App\Services\Printing;

use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Services\Operations\SubmissionOverview;
use App\Support\Printing\Duration;

/** The printing machines (config/printing.php), how well a job suits each one, and their present load. */
class MachineCatalog
{
    private const TO_FEET = ['ft' => 1, 'feet' => 1, 'foot' => 1, "'" => 1, 'in' => 1 / 12, 'inch' => 1 / 12, 'inches' => 1 / 12, '"' => 1 / 12, 'mm' => 1 / 304.8, 'cm' => 1 / 30.48, 'm' => 3.28084, 'meter' => 3.28084, 'metre' => 3.28084];

    public function __construct(private readonly SubmissionOverview $overview) {}

    /** @return array<string, string> key => name, every machine */
    public static function names(): array
    {
        return array_map(fn ($m) => $m['name'], config('printing.machines'));
    }

    public static function name(?string $key): ?string
    {
        return $key === null ? null : config("printing.machines.{$key}.name", $key);
    }

    /**
     * Every machine with its fit for the job. level: ok | check (allowed, read the notes) |
     * bad (too wide or unavailable). Nothing is selected automatically.
     *
     * @return array<string, array<string, mixed>>
     */
    public function optionsFor(DesignTask $task): array
    {
        $load = $this->load($task->id);
        $width = $this->requiredWidthFt($task);
        $media = $task->mediaType();

        $options = collect(config('printing.machines'))->map(function (array $machine, string $key) use ($load, $width, $media, $task) {
            $notes = [];
            $problems = []; // the reasons a machine cannot take the job (shown on its card)
            $level = 'ok';
            if ($media === null || ! in_array($media, $machine['media'], true)) {
                $level = 'check';
                $notes[] = $media === null ? 'Media type is not recorded: check that it suits this machine.' : $task->mediaTypeLabel().' is not a usual media for this machine.';
            }
            if ($width === null) {
                $level = 'check';
                $notes[] = 'Print size is not recorded: check the width in the file.';
            } elseif ($width > $machine['max_width_ft'] + 0.01) {
                $level = 'bad';
                $notes[] = $problems[] = 'Too wide: the job needs '.Duration::number($width).' ft, this machine takes '.Duration::number($machine['max_width_ft']).' ft.';
            }
            if (! $machine['active']) {
                $level = 'bad';
                $notes[] = $problems[] = 'This machine is not available.';
            }

            return [
                'key' => $key, 'name' => $machine['name'], 'rip' => $machine['rip'], 'max_width' => Duration::number($machine['max_width_ft']).' ft', 'active' => $machine['active'],
                'level' => $level, 'notes' => $notes, 'problems' => $problems, 'suggested' => false,
                'load' => $load[$key] ?? ['jobs' => 0, 'sq_ft' => 0.0, 'printing' => [], 'next' => null],
            ];
        });

        // Only a suggestion: the least loaded machine among those that fit.
        $best = $options->where('level', 'ok')->sortBy(fn ($o) => $o['load']['sq_ft'])->keys()->first();

        return $options->map(fn ($o) => ['suggested' => $o['key'] === $best] + $o)->all();
    }

    /** Open allocations per machine (one job may be left out): count, Sq. Ft., jobs printing now, next deadline. */
    public function load(?int $exceptTaskId = null): array
    {
        return PrintingAllocation::query()->with('task:id,task_id,print_id,flex_ready_deadline_at')->whereIn('status', PrintingAllocation::OPEN)
            ->when($exceptTaskId, fn ($q) => $q->where('design_task_id', '!=', $exceptTaskId))->get()
            ->groupBy('machine')->map(fn ($rows) => [
                'jobs' => $rows->count(),
                'sq_ft' => (float) $rows->sum('planned_sq_ft'),
                'printing' => $rows->where('status', 'printing')->map(fn ($r) => $r->task?->print_id)->filter()->values()->all(),
                'next' => $rows->map(fn ($r) => $r->task?->flex_ready_deadline_at)->filter()->sort()->first(),
            ])->all();
    }

    /** The narrower side of the largest piece, in feet: what has to fit across the machine. */
    public function requiredWidthFt(DesignTask $task): ?float
    {
        $sides = [];
        $info = $this->overview->jobInformation($task);
        if (isset($info['Width'], $info['Height'])) {
            $sides[] = [$this->toFeet($info['Width']), $this->toFeet($info['Height'])];
        }
        foreach ((array) (($task->requirements ?? [])['board_details'] ?? []) as $row) {
            if (is_array($row) && isset($row['width'], $row['height'])) {
                $unit = $row['unit'] ?? 'ft';
                $sides[] = [$this->toFeet($row['width'].' '.$unit), $this->toFeet($row['height'].' '.$unit)];
            }
        }

        return collect($sides)->filter(fn ($s) => $s[0] && $s[1])->map(fn ($s) => min($s))->max();
    }

    private function toFeet(string $value): ?float
    {
        if (! preg_match('/^\s*([\d.]+)\s*([a-z\'"]*)/i', $value, $m) || ! is_numeric($m[1])) {
            return null;
        }

        return round((float) $m[1] * (self::TO_FEET[strtolower($m[2])] ?? 1), 3);
    }
}
