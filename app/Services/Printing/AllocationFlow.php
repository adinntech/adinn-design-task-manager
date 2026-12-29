<?php

namespace App\Services\Printing;

use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Services\Operations\PrintQueueService;
use App\Support\Printing\Duration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Printing Manager allocation flow: Job Overview popup -> Machine Selection -> (Machine Queue Details)
 * -> Number of Passes -> Allocation Summary -> Confirm. Read side only; the allocation itself is saved
 * by PrintingWorkflowService::allocate (locks, duplicate check, events, Printer notifications).
 *
 * Printing specifications come only from the Print Details the designer module extracted from the final
 * printing file (design_tasks.print_detail_rows). Nothing falls back to the job's own size or media fields.
 * Machines come only from config/printing.php; a value that is not recorded there is shown as such.
 */
class AllocationFlow
{
    public const NOT_IN_FILE = 'Not Available in Printing File';

    public const NOT_RECORDED = 'Not recorded';

    /** Queue order, the same as the operators' Printing Jobs: printing, then paused, then ready. */
    private const ORDER = ['printing' => 0, 'stopped' => 1, 'ready' => 2];

    public function __construct(private readonly PrintQueueService $queue) {}

    /**
     * The printing specifications of the job, one row per print item.
     *
     * @return array{rows: array<int, array<string, mixed>>, total_sq_ft: ?float, complete: bool, error: ?string, widest_ft: ?float}
     */
    public function specs(DesignTask $task): array
    {
        $raw = array_values(array_filter((array) ($task->print_detail_rows ?? []), 'is_array'));
        if ($raw === []) {
            return ['rows' => [], 'total_sq_ft' => null, 'complete' => false, 'widest_ft' => null,
                'error' => 'No print details were extracted from the printing file in the designer module.'];
        }

        $rows = [];
        foreach ($raw as $i => $r) {
            $w = is_numeric($r['width'] ?? null) && (float) $r['width'] > 0 ? (float) $r['width'] : null;
            $h = is_numeric($r['height'] ?? null) && (float) $r['height'] > 0 ? (float) $r['height'] : null;
            $material = trim((string) ($r['print_type'] ?? ''));
            $sno = trim((string) ($r['sno'] ?? ''));
            $name = trim((string) ($r['file_name'] ?? ''));
            // The file name usually starts with its S.No. ("01 - 38 X 12 inch ..."): do not repeat it.
            $item = $sno !== '' && ! str_starts_with($name, $sno) ? trim($sno.' · '.$name, ' ·') : ($name !== '' ? $name : $sno);
            $rows[] = [
                'no' => $i + 1,
                'item' => $item !== '' ? $item : 'Item '.($i + 1),
                'material' => $material !== '' ? $material : null,
                'media' => $material !== '' ? $this->mediaKey($material) : null,
                'width_in' => $w, 'height_in' => $h,
                'width' => $w !== null ? Duration::number($w).' in ('.Duration::number(round($w / 12, 2)).' ft)' : null,
                'height' => $h !== null ? Duration::number($h).' in ('.Duration::number(round($h / 12, 2)).' ft)' : null,
                // The Print Details give one size per artwork row; no piece count is read from the file.
                'quantity' => null,
                'sq_ft' => $w !== null && $h !== null ? PrintDetailsParser::sqFt($w, $h) : null,
            ];
        }

        $complete = collect($rows)->every(fn ($r) => $r['sq_ft'] !== null && $r['material'] !== null);
        $sides = collect($rows)->filter(fn ($r) => $r['width_in'] && $r['height_in'])->map(fn ($r) => min($r['width_in'], $r['height_in']) / 12);

        return [
            'rows' => $rows,
            'total_sq_ft' => $complete ? round(collect($rows)->sum('sq_ft'), 2) : null,
            'complete' => $complete,
            'widest_ft' => $sides->isEmpty() ? null : round($sides->max(), 3),
            'error' => $complete ? null : 'Some print details are missing in the printing file (material, width or height). They must be completed in the designer module before allocation.',
        ];
    }

    /** The approved printing file: the latest version the Operational Team confirmed. @return array<int, array<string, mixed>> */
    public function file(DesignTask $task): array
    {
        $attachments = array_values($task->printing_attachments ?? []);

        return collect($this->queue->approvedFilesOf($task))->map(function (array $f) use ($task, $attachments) {
            $meta = (array) ($attachments[$f['index']] ?? []);
            $uploaded = isset($meta['uploaded_at']) ? rescue(fn () => Carbon::parse($meta['uploaded_at']), null, false) : null;

            return $f + [
                'type' => strtoupper(pathinfo($f['name'], PATHINFO_EXTENSION)) ?: self::NOT_RECORDED,
                'size' => isset($meta['size']) ? (int) $meta['size'] : null,
                'updated' => $uploaded?->format('d M Y, h:i A'),
                'download' => route('printing.job.file', [$task->task_id, 'creative', $f['index']]),
                // Shown inside the popup: a PDF in the browser's PDF viewer, an image in the image viewer; any other type cannot be previewed.
                'preview_kind' => self::previewKind($f['name']),
                'preview' => self::previewKind($f['name']) ? route('printing.job.file.preview', [$task->task_id, $f['index']]) : null,
            ];
        })->all();
    }

    /** File types the popup can show inline, by extension. */
    public const PREVIEW_TYPES = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];

    public static function previewKind(string $name): ?string
    {
        $type = self::PREVIEW_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;

        return $type === null ? null : ($type === 'application/pdf' ? 'pdf' : 'image');
    }

    /**
     * Why the job cannot be allocated now; an empty list means it can.
     *
     * @return array<int, string>
     */
    public function blockers(DesignTask $task, ?array $specs = null): array
    {
        $specs ??= $this->specs($task);
        $out = [];
        if (PrintQueueService::destination($task) !== 'in_house') {
            $out[] = 'The job is not an approved In-house job of the Operational Team.';
        }
        if ($block = $task->headControlBlock()) {
            $out[] = $block;
        }
        if ($this->queue->approvedFilesOf($task) === []) {
            $out[] = 'There is no printing file confirmed by the Operational Team.';
        }
        if ($specs['error']) {
            $out[] = $specs['error'];
        }
        if (PrintingAllocation::query()->live()->where('design_task_id', $task->id)->exists()) {
            $out[] = 'A machine is already allocated to this job.';
        }

        return $out;
    }

    /**
     * Every machine, with its recorded data, availability, queue and fit for the job (never hidden).
     *
     * @return array<string, array<string, mixed>>
     */
    public function machines(DesignTask $task, array $specs): array
    {
        $open = $this->openAllocations();

        return collect(config('printing.machines'))->map(function (array $m, string $key) use ($specs, $open) {
            $jobs = $open->where('machine', $key);
            $availability = match (true) {
                ! ($m['active'] ?? false) => ['key' => 'offline', 'label' => 'Offline'],
                $jobs->contains('status', 'printing') => ['key' => 'busy', 'label' => 'Busy'],
                default => ['key' => 'available', 'label' => 'Available'],
            };

            // Short notes on the machine card. Width and media are only warnings: every machine can be selected.
            // Only a machine switched off in config/printing.php (active: false) is refused, as the allocation workflow refuses it.
            $problems = [];
            $notes = [];
            if ($availability['key'] === 'offline') {
                $problems[] = 'Offline';
            }
            $max = (float) ($m['max_width_ft'] ?? 0);
            if ($specs['widest_ft'] !== null && $max > 0 && $specs['widest_ft'] > $max + 0.01) {
                $notes[] = 'Wider than this machine: '.Duration::number($specs['widest_ft']).' ft needed, max '.Duration::number($max).' ft';
            }
            $unsupported = collect($specs['rows'])->pluck('media')->filter()->unique()
                ->reject(fn ($media) => in_array($media, (array) ($m['media'] ?? []), true))
                ->map(fn ($media) => DesignTask::mediaTypeLabelFor($media) ?: $media)->values();
            if ($unsupported->isNotEmpty()) {
                $notes[] = 'Not a listed media: '.$unsupported->implode(', ');
            }
            // Material text that matches no known media type: it cannot be checked, so it is only noted.
            $unknown = collect($specs['rows'])->whereNull('media')->pluck('material')->filter()->unique();
            if ($unknown->isNotEmpty()) {
                $notes[] = 'Media not recognised: '.$unknown->implode(', ');
            }

            return [
                'key' => $key,
                'name' => $m['name'],
                'model' => $m['model'] ?? null,
                'technology' => $m['technology'] ?? null,
                'rip' => $m['rip'] ?? null,
                'media' => collect((array) ($m['media'] ?? []))->map(fn ($k) => DesignTask::mediaTypeLabelFor($k))->filter()->values()->all(),
                'max_width' => $max > 0 ? Duration::number($max).' ft' : null,
                'max_height' => isset($m['max_height_ft']) ? Duration::number($m['max_height_ft']).' ft' : null,
                'speed' => $m['speed'] ?? ($m['resolution'] ?? null),
                'availability' => $availability,
                'jobs' => $jobs->count(),
                'sq_ft' => round((float) $jobs->sum('planned_sq_ft'), 2),
                'problems' => $problems,
                'notes' => array_values(array_unique($notes)),
                'eligible' => $problems === [],
            ];
        })->all();
    }

    /**
     * Why this machine cannot take the job (only: switched off); empty when it can.
     * Every path that puts a job on a machine checks this, so the rule cannot be skipped by posting directly.
     *
     * @return array<int, string>
     */
    public function machineRefusals(DesignTask $task, ?string $machine): array
    {
        $card = $this->machines($task, $this->specs($task))[(string) $machine] ?? null;

        return $card === null ? ['Select a machine.'] : array_map(fn ($p) => $card['name'].': '.$p, $card['problems']);
    }

    /**
     * A suggestion only (never selected or allocated by itself): among the machines that are not offline,
     * one with no width or media warning first, then an Available one before a Busy one, then the least
     * occupied Sq. Ft., then the fewest jobs, then the order of config/printing.php. Null when all are offline.
     *
     * @param  array<string, array<string, mixed>>  $machines  from machines()
     * @return array{key: string, name: string, availability: array, reason: string, media: string}|null
     */
    public function recommend(array $machines): ?array
    {
        $order = array_flip(array_keys($machines));
        $best = collect($machines)->filter(fn ($m) => $m['eligible'] && $m['availability']['key'] !== 'offline')
            ->sortBy(fn ($m) => [$m['notes'] === [] ? 0 : 1, $m['availability']['key'] === 'available' ? 0 : 1, $m['sq_ft'], $m['jobs'], $order[$m['key']]])
            ->first();
        if (! $best) {
            return null;
        }
        $load = $best['jobs'] === 0 ? 'empty queue' : $best['jobs'].' '.($best['jobs'] === 1 ? 'job' : 'jobs').', '.Duration::number($best['sq_ft']).' sq ft in queue';
        $fits = $best['notes'] === [];

        return [
            'key' => $best['key'],
            'name' => $best['name'],
            'availability' => $best['availability'],
            'reason' => ($fits ? 'Fits this job, lowest load' : 'No machine fits every print detail; lowest load').' ('.$load.').',
            'media' => $fits ? 'Supports every media of this job' : 'Check: '.implode('; ', $best['notes']),
        ];
    }

    /** The machine's active queue, in the operators' order. @return array<int, array<string, mixed>> */
    public function queueOf(string $machine): array
    {
        return $this->openAllocations()->where('machine', $machine)
            ->sortBy(fn (PrintingAllocation $a) => [self::ORDER[$a->status] ?? 9, $a->task?->flex_ready_deadline_at?->getTimestamp() ?? PHP_INT_MAX, $a->id])
            ->values()
            ->map(function (PrintingAllocation $a, int $i) {
                $rows = $a->task ? $this->specs($a->task)['rows'] : [];

                return [
                    'position' => $i + 1,
                    'task_id' => (string) $a->task?->task_id,
                    'task_name' => (string) $a->task?->task_name,
                    'client' => $a->task?->party_name,
                    'media' => collect($rows)->pluck('material')->filter()->unique()->implode(', ') ?: null,
                    'dimensions' => collect($rows)->filter(fn ($r) => $r['width_in'] && $r['height_in'])->map(fn ($r) => Duration::number($r['width_in']).' × '.Duration::number($r['height_in']).' in')->implode(', ') ?: null,
                    'quantity' => null,
                    'sq_ft' => (float) $a->planned_sq_ft,
                    'passes' => $a->passesLabel(),
                    'status' => $a->statusLabel(),
                    'status_key' => $a->status,
                    'url' => $a->task ? route('printing.job.show', $a->task->task_id) : null,
                ];
            })->all();
    }

    /** Media type key of one material text, from the media patterns of DesignTask::MEDIA_TYPES (most specific first). */
    private function mediaKey(string $material): ?string
    {
        $found = null;
        $best = -1;
        foreach (DesignTask::MEDIA_TYPES as $key => $type) {
            foreach ($type['patterns'] as $pattern) {
                if (preg_match('/'.$pattern.'/i', $material, $m) && strlen($m[0]) > $best) {
                    $best = strlen($m[0]);
                    $found = $key;
                }
            }
        }

        return $found;
    }

    /** Active, incomplete allocations, one per job (the queue count and the occupied Sq. Ft. use the same scope). */
    private function openAllocations(): Collection
    {
        return PrintingAllocation::query()->live()->whereIn('status', PrintingAllocation::OPEN)
            ->with('task:id,task_id,task_name,party_name,flex_ready_deadline_at,print_detail_rows')
            ->orderBy('id')->get()->unique('design_task_id')->values();
    }
}
