<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewCycle;
use App\Models\PrintingAllocation;
use App\Models\User;
use App\Support\Printing\PrintingSetup;
use Illuminate\Support\Collection;

/**
 * Read side of the Operational Team pages after verification: the Dashboard counts, Approved Jobs
 * (In-house Printing / Outsource Printing) and Outsource Tasks. Everything is read through
 * IncomingSubmissionService::scopeFor, so an Executive sees only their verticals.
 */
class PrintQueueService
{
    public function __construct(private readonly IncomingSubmissionService $submissions, private readonly SubmissionOverview $overview) {}

    /** operations_status => count, within the user's verticals. @return array<string, int> */
    public function counts(User $user): array
    {
        $rows = $this->submissions->scopeFor($user)->selectRaw('operations_status, count(*) as c')->groupBy('operations_status')->pluck('c', 'operations_status');
        $counts = [];

        foreach (array_keys(DesignTask::OPERATIONS_WORKFLOW) as $status) {
            $counts[$status] = (int) ($rows[$status] ?? 0);
        }
        $counts['received'] += (int) ($rows[DesignTask::OPERATIONS_SUBMITTED] ?? 0);

        return $counts;
    }

    /** Latest submissions for the Dashboard. @return Collection<int, DesignTask> */
    public function recent(User $user, int $limit = 6): Collection
    {
        return $this->submissions->scopeFor($user)->with('designer:id,name')
            ->orderByDesc('updated_at')->orderByDesc('id')->limit($limit)->get();
    }

    /** operations_status values listed under Approved Jobs > Outsource Printing (the last two: earlier flow). */
    public const OUTSOURCE_APPROVED_STATUSES = ['approved', 'outsource_pending', 'outsource_details_pending'];

    /** @return array{total: int, in_house: int, outsource: int} the Approved Jobs summary cards */
    public function approvedCounts(User $user, array $filters = []): array
    {
        $inHouse = $this->submissions->query($user, $filters)->where('operations_status', 'approved')->where('printing_method', 'in_house')->count();
        $outsource = $this->submissions->query($user, $filters)->whereIn('operations_status', self::OUTSOURCE_APPROVED_STATUSES)->where('printing_method', 'outsource')->count();

        return ['total' => $inHouse + $outsource, 'in_house' => $inHouse, 'outsource' => $outsource];
    }

    /**
     * Automatic routing. There is no routing table: a job is where its own row says it is, so approving
     * twice cannot duplicate it and it can only be in one place. Not approved = null (nowhere).
     */
    public static function destination(DesignTask $task): ?string
    {
        return match (true) {
            $task->operations_status === 'approved' && $task->printing_method === 'in_house' => 'in_house',
            $task->printing_method === 'outsource' && in_array($task->operations_status, self::OUTSOURCE_APPROVED_STATUSES, true) => 'outsource',
            default => null,
        };
    }

    /** One approved job the user may see (Design Task ID, or the row id from an alert), or null. */
    public function approvedTask(User $user, string $taskId, bool $unallocated = false): ?DesignTask
    {
        $task = $this->submissions->scopeFor($user, $unallocated)->with(['designer:id,name', 'assigner:id,name'])->where(ctype_digit($taskId) ? 'id' : 'task_id', $taskId)->first();

        return $task && self::destination($task) ? $task : null;
    }

    /** The Incoming Jobs row of one approved job. */
    public function approvedRow(User $user, DesignTask $task, bool $unallocated = false): array
    {
        return collect($this->collection($user, ['search' => $task->task_id, 'include_rejected' => true] + ($unallocated ? ['unallocated' => true] : []))['rows'])->firstOrFail('task_id', $task->task_id);
    }

    /** @return array<int, array{index: int, name: string, version: int, url: string}> */
    public function approvedFilesOf(DesignTask $task): array
    {
        return $this->approvedFiles($task, $this->verifiedCycles(collect([$task]))->get($task->id)?->approved_version);
    }

    /** Operationally approved In-house jobs. @return array<int, array> */
    public function inHouse(User $user, array $filters = []): array
    {
        $tasks = $this->submissions->query($user, $filters)->with('designer:id,name')
            ->where('operations_status', 'approved')->where('printing_method', 'in_house')
            // Rejected by the Operations Head: out of every production queue (the job page still opens, see approvedRow()).
            ->when(empty($filters['include_rejected']), fn ($q) => $q->where(fn ($w) => $w->whereNull('head_control')->orWhere('head_control', '!=', 'rejected')))
            ->orderBy('flex_ready_deadline_at')->orderByDesc('id')->get();
        $cycles = $this->verifiedCycles($tasks);
        $allocations = $this->allocations($tasks);

        return $tasks->map(function (DesignTask $task) use ($cycles, $allocations) {
            $cycle = $cycles->get($task->id);
            $allocation = $allocations->get($task->id);

            return $this->base($task) + [
                'files' => $this->approvedFiles($task, $cycle?->approved_version),
                'deadline_at' => $task->flex_ready_deadline_at,
                'deadline_date' => $task->flex_ready_deadline_at?->format('d M Y'),
                'deadline_time' => $task->flex_ready_deadline_at?->format('h:i A'),
                'reviewer' => $cycle?->verifier?->name,
                'approved_by' => $cycle?->verifier?->name,
                'approved_at' => $cycle?->verified_at?->format('d M Y · h:i A'),
                'approved_ts' => $cycle?->verified_at?->getTimestamp() ?? 0,
                // What the Printing Team recorded; until a machine is allocated, the approval-time status.
                'printing_status' => match ($allocation?->status) {
                    null => 'Ready for Printing',
                    'ready' => 'Machine Allocated',
                    default => $allocation->statusLabel(),
                },
            ];
        })->all();
    }

    /**
     * Outsource jobs. $confirmedOnly: only jobs whose Outsource Details were confirmed (Outsource
     * Print tab); otherwise also the verified jobs still waiting for their details (Outsource Tasks).
     *
     * @return array<int, array>
     */
    public function outsource(User $user, bool $confirmedOnly = true, array $filters = []): array
    {
        $tasks = $this->submissions->query($user, $filters)->with('designer:id,name')
            ->where('printing_method', 'outsource')
            ->whereIn('operations_status', $confirmedOnly ? ['approved', 'outsource_pending'] : self::OUTSOURCE_APPROVED_STATUSES)
            // Rejected by the Operations Head: out of every production queue (the job page still opens, see approvedRow()).
            ->when(empty($filters['include_rejected']), fn ($q) => $q->where(fn ($w) => $w->whereNull('head_control')->orWhere('head_control', '!=', 'rejected')))
            ->orderByDesc('updated_at')->orderByDesc('id')->get();
        $cycles = $this->verifiedCycles($tasks);
        $jobs = OperationsOutsourceJob::query()->with('approver:id,name,role')->whereIn('design_task_id', $tasks->pluck('id'))->get()->keyBy('design_task_id');

        return $tasks->map(function (DesignTask $task) use ($cycles, $jobs) {
            $job = $jobs->get($task->id);
            $cycle = $cycles->get($task->id);

            // Merged, not added: the media type and Sq/Ft Operations approved replace the Designer's values.
            return array_merge($this->base($task), [
                'job' => $job,
                'files' => $this->approvedFiles($task, $cycle?->approved_version),
                'approved_ts' => $cycle?->verified_at?->getTimestamp() ?? 0,
                'media_type_label' => $job?->mediaTypeLabel() ?? $task->mediaTypeLabel(),
                'sq_ft' => $job ? rtrim(rtrim(number_format((float) $job->square_feet, 2, '.', ','), '0'), '.') : $this->sqFt($task),
                'reason' => $job?->reasonLabel(),
                'outsource_deadline' => $job?->outsource_deadline_at?->format('d M Y · h:i A'),
                'deadline_over' => (bool) $job?->outsource_deadline_at?->isPast(),
                'vendor' => $job ? (trim($job->vendor_name.($job->vendor_contact ? ' · '.$job->vendor_contact : '')) ?: null) : null,
                'vendor_files' => collect($job?->vendor_attachments ?? [])->values()->map(fn ($f, $i) => ['name' => (string) ($f['name'] ?? 'Vendor file'), 'url' => route('operations.outsource.files', [$task->task_id, 'vendor', $i])])->all(),
                // A job the Printing Manager moved to Outsource keeps its Operations approver.
                'approved_by' => ($job?->approver?->role === 'printing_manager' ? null : $job?->approver?->name) ?? $cycle?->verifier?->name,
                'zoho_url' => $job?->zoho_url,
                'zoho_po' => $job?->zoho_po_document ? route('operations.outsource.files', [$task->task_id, 'po', 0]) : null,
                'design_file' => $job?->design_file['name'] ?? null,
                'design_file_url' => $job ? route('operations.outsource.files', [$task->task_id, 'design', 0]) : null,
                'approved_at' => $cycle?->verified_at?->format('d M Y · h:i A'),
                'outsource_status' => $job?->statusLabel() ?? 'Outsource Details Pending',
                // Approved Jobs > Outsource: a job the Operational Team approved for a vendor reads Verified.
                'printing_status' => $job ? ($job->status === OperationsOutsourceJob::STATUS_PENDING ? 'Verified' : $job->statusLabel()) : 'Outsource Details Pending',
                // Jobs of the earlier flow keep their Outsource Details page; current jobs open Job Review.
                'details_url' => in_array($task->operationsStage(), ['outsource_details_pending', 'outsource_pending'], true)
                    ? route('operations.outsource.edit', $task->task_id)
                    : route('operations.submissions.show', $task->task_id),
                'needs_details' => $job === null,
            ]);
        })->all();
    }

    /**
     * Every approved job, In-house first by Flex Ready Deadline, then Outsource (Printing Team lists).
     *
     * @return array{rows: array<int, array>, counts: array{total: int, overdue: int, due_today: int, in_house: int, outsource: int}}
     */
    public function collection(User $user, array $filters = []): array
    {
        $now = now();
        $inHouse = collect($this->inHouse($user, $filters))->map(function (array $row) use ($now) {
            $at = $row['deadline_at'];
            $days = $at ? max(1, (int) ceil($now->diffInMinutes($at) / 1440)) : 0;
            $state = match (true) {
                $at === null => ['none', 'No deadline'],
                $at->lt($now) => ['overdue', 'Overdue'],
                $at->isSameDay($now) => ['today', 'Due today'],
                default => ['upcoming', 'Due in '.$days.' '.($days === 1 ? 'day' : 'days')],
            };

            return $row + ['method' => 'In-house', 'deadline_state' => $state[0], 'deadline_label' => $state[1]];
        });
        $outsource = collect($this->outsource($user, false, $filters))->map(fn (array $row) => $row + [
            'method' => 'Outsource', 'deadline_at' => null, 'deadline_date' => null, 'deadline_time' => null,
            'deadline_state' => 'none', 'deadline_label' => 'Vendor printing',
        ]);
        $rows = $inHouse->concat($outsource)->values();

        return [
            'rows' => $rows->all(),
            'counts' => [
                'total' => $rows->count(),
                'overdue' => $rows->where('deadline_state', 'overdue')->count(),
                'due_today' => $rows->where('deadline_state', 'today')->count(),
                'in_house' => $inHouse->count(),
                'outsource' => $outsource->count(),
            ],
        ];
    }

    /** @return Collection<int, PrintingAllocation> design_task_id => machine allocation */
    public function allocations(Collection $tasks): Collection
    {
        return PrintingSetup::ready()
            ? PrintingAllocation::query()->live()->with(PrintingAllocation::shown())->whereIn('design_task_id', $tasks->pluck('id'))->get()->keyBy('design_task_id')
            : collect();
    }

    private function base(DesignTask $task): array
    {
        $badge = $task->operationsStageBadge();

        return [
            'id' => (int) $task->id,
            'task_id' => $task->task_id,
            'print_id' => IncomingSubmissionService::printIdOf($task),
            'client' => $task->party_name,
            'project_number' => $task->zoho_project_number,
            'task_name' => $task->task_name,
            'media_type_label' => $task->mediaTypeLabel(),
            'material' => $task->print_material,
            'dimensions' => $this->overview->printingDimensions($task),
            'sq_ft' => $this->sqFt($task),
            'designer' => $task->designer?->name,
            'status_label' => $badge['label'],
            'status_tone' => $badge['tone'],
            'view_url' => route('operations.submissions.show', $task->task_id),
            // Operations Head control: hold | rejected | null, with the reason.
            'head_control' => $task->head_control,
            'head_reason' => $task->head_control_reason,
        ];
    }

    private function sqFt(DesignTask $task): ?string
    {
        return $task->print_sq_ft !== null ? rtrim(rtrim(number_format((float) $task->print_sq_ft, 2, '.', ','), '0'), '.') : null;
    }

    /** @return Collection<int, OperationsReviewCycle> design_task_id => latest verified cycle */
    /** @return Collection<int, OperationsReviewCycle> design_task_id => the approved review */
    public function verifiedCycles(Collection $tasks): Collection
    {
        return OperationsReviewCycle::query()->with('verifier:id,name')
            ->whereIn('design_task_id', $tasks->pluck('id'))->where('status', OperationsReviewCycle::STATUS_VERIFIED)
            ->orderBy('cycle_no')->get()->keyBy('design_task_id');
    }

    /** The creative files of the approved version, with their download links. */
    private function approvedFiles(DesignTask $task, ?int $version): array
    {
        $files = array_values($task->printing_attachments ?? []);
        $version ??= collect($files)->map(fn ($f) => OperationsReworkService::fileVersion((array) $f))->max();

        return collect($files)
            ->map(fn ($f, $i) => ['index' => $i, 'name' => (string) ($f['name'] ?? basename((string) ($f['path'] ?? ''))), 'version' => OperationsReworkService::fileVersion((array) $f), 'url' => route('operations.submissions.files.creative', [$task->task_id, $i, 'download'])])
            ->filter(fn ($f) => $f['version'] === (int) $version)
            // Taken out of the active set (kept as history): never a printing file.
            ->reject(fn ($f) => ! empty($files[$f['index']]['removed_at']))
            ->values()
            ->all();
    }
}
