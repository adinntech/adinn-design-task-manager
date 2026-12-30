<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Models\User;
use App\Support\Printing\PrintingSetup;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Operational Team -> Incoming Submissions: every read of handed-over tickets by an Operations
 * user goes through here (web page, mobile API, detail page, attachment downloads), so the
 * vertical restriction lives in one place.
 *
 * A "submission" is a ticket the Designer moved to Operations: design_tasks.operations_status is
 * set and the Designer side is completed. An Operations user sees a submission only when its
 * design_tasks.vertical is one of their users.operation_verticals. That scope is applied first,
 * and every filter only narrows it.
 *
 * A ticket sent back for correction (Screen 03) is in the Designer's Rework column (status=rework,
 * operations_status=correction_required) and stays visible here. An Operations Head sees every
 * vertical, read-only: only an Operations Executive of the ticket's vertical may review it (canReview).
 */
class IncomingSubmissionService
{
    public const DEFAULT_PER_PAGE = 4;

    public const MAX_PER_PAGE = 50;

    /**
     * Filter keys accepted from the web page and the API. The web page uses status, zoho, vertical,
     * media_type, designer and search; print_type and the date range stay for the mobile app.
     */
    public const FILTERS = ['status', 'zoho', 'vertical', 'media_type', 'print_type', 'designer', 'date_from', 'date_to', 'search'];

    /** @var array<int, array<int, string|null>> user id => [task id => media type key], for one request. */
    private array $mediaTypeIndex = [];

    /**
     * Verified jobs: they leave Submission Job and are followed on Approved Jobs (In-house Printing /
     * Outsource Printing) and Collection Monitoring.
     */
    public const VERIFIED_STATUSES = ['approved', 'outsource_details_pending', 'outsource_pending'];

    /**
     * Jobs not listed on Submission Job: verified jobs (Approved Jobs) and jobs marked for correction
     * (Rework page). A corrected job comes back to Submission Job as Resubmitted.
     */
    public const NOT_LISTED_STATUSES = [...self::VERIFIED_STATUSES, 'correction_required'];

    /** Statuses not offered by the Submission Job Status filter: the ones listed on other pages. */
    public const FILTER_EXCLUDED_STATUSES = self::NOT_LISTED_STATUSES;

    /** @return array<string, string> status key => label */
    public static function filterStatuses(): array
    {
        return array_map(fn ($s) => $s['label'], array_diff_key(DesignTask::OPERATIONS_WORKFLOW, array_flip(self::FILTER_EXCLUDED_STATUSES)));
    }

    /** Designer-side statuses of a handed-over ticket: completed, or rework while Operations corrections are open. */
    public const VISIBLE_TASK_STATUSES = ['completed', ...DesignTask::OPERATION_REWORK_STATUSES];

    /** Every ticket handed over to Operations or Printing, whoever may see it. */
    public function handedOver(): Builder
    {
        return DesignTask::query()
            ->whereNotNull('operations_status')
            ->where(fn (Builder $q) => $q
                ->where('status', 'completed')
                ->orWhere(fn (Builder $r) => $r->whereIn('status', DesignTask::OPERATION_REWORK_STATUSES)->where('operations_status', 'correction_required')));
    }

    /** Tickets this user may see. A user with no (valid) verticals, or who is not an active Operations user, sees none. */
    public function scopeFor(User $user): Builder
    {
        $query = $this->handedOver();

        // A job the Operations Head rejected leaves every Operations and Printing list and page; only the Head still sees it.
        if (! $user->isOperationsHead()) {
            $query->where(fn (Builder $q) => $q->whereNull('head_control')->orWhere('head_control', '!=', 'rejected'));
        }

        // Printing Operators see an approved In-house job once the Printing Manager allocated a machine to
        // it: both operators see every such job, and never an Outsource job.
        if ($user->role === 'printer') {
            return PrintingSetup::ready()
                ? $query->where('operations_status', 'approved')->where('printing_method', 'in_house')
                    ->whereIn('id', PrintingAllocation::query()->live()->select('design_task_id'))
                : $query->whereRaw('1 = 0');
        }

        // In-house Projects jobs go from BD straight to Printing: never in the Operations Team's or Head's lists.
        if (! $user->isPrintingTeam()) {
            $query->notManagedInhouse();
        }

        // The Head, and the Printing Manager (read only), see every vertical.
        if ($user->isOperationsHead() || $user->isPrintingTeam()) {
            return $query;
        }

        $verticals = $user->assignedOperationVerticals();

        return $query
            ->when($verticals === [], fn (Builder $q) => $q->whereRaw('1 = 0'))
            ->when($verticals !== [], fn (Builder $q) => $q->whereIn('vertical', $verticals));
    }

    public function canView(User $user, DesignTask $task): bool
    {
        $handedOver = $task->operations_status !== null
            && ($task->status === 'completed' || ($task->hasOpenOperationsCorrection() && in_array($task->status, DesignTask::OPERATION_REWORK_STATUSES, true)));

        return $handedOver
            && ($user->isOperationsHead() || (! $task->isRejectedByHead() && in_array($task->vertical, $user->assignedOperationVerticals(), true)));
    }

    /** Review actions (Start Review, save stages, corrections, verification, deadline revision): the vertical's Executives only. */
    public function canReview(User $user, DesignTask $task): bool
    {
        return $user->role === 'operations' && $this->canView($user, $task);
    }

    /**
     * How the Operations pages name and order the verticals. Keys are User::OPERATION_VERTICALS;
     * other modules keep their own labels.
     */
    public const VERTICAL_LABELS = [
        'outdoor' => 'Outdoor',
        'roadshow' => 'RoadShow',
        'fixtures' => 'Fixtures',
        'signage' => 'Signage',
        'pop_offsets' => 'POP and Offsets',
        'media' => 'Media',
        'events_activations' => 'Events and Activations',
    ];

    public static function verticalLabel(?string $vertical): string
    {
        return self::VERTICAL_LABELS[(string) $vertical] ?? User::OPERATION_VERTICALS[(string) $vertical] ?? ucwords(str_replace('_', ' ', (string) $vertical));
    }

    /** Verticals the user may filter by: all of them for an Operations Head. @return array<string, string> */
    public function verticalOptionsFor(User $user): array
    {
        $allowed = $user->isOperationsHead() ? array_keys(User::OPERATION_VERTICALS) : array_keys($user->operationVerticalOptions());

        return array_intersect_key(self::VERTICAL_LABELS, array_flip($allowed));
    }

    /**
     * Finds one submission by Print Job ID (design_tasks.task_id) or database id, only within the
     * user's scope. Returns null when it does not exist or belongs to another vertical — callers
     * answer both the same way, so the response does not reveal that another vertical's ticket exists.
     */
    public function findFor(User $user, string|int $identifier): ?DesignTask
    {
        $query = $this->scopeFor($user)->with(['designer:id,name', 'assigner:id,name']);

        return is_int($identifier) || ctype_digit((string) $identifier)
            ? $query->whereKey((int) $identifier)->first()
            : $query->where('task_id', (string) $identifier)->first();
    }

    /**
     * Validates filter input. Values a user is not allowed to pick (another vertical, an unknown
     * status or print type) are rejected rather than ignored.
     *
     * @return array<string, mixed>
     */
    public function validateFilters(User $user, array $input): array
    {
        $input = array_map(fn ($v) => is_string($v) ? trim($v) : $v, array_intersect_key($input, array_flip(self::FILTERS)));
        $input = array_filter($input, fn ($v) => $v !== null && $v !== '');

        return Validator::make($input, [
            'status' => ['sometimes', 'string', Rule::in(array_keys(self::filterStatuses()))],
            'zoho' => ['sometimes', 'string', 'max:100'],
            'vertical' => ['sometimes', 'string', Rule::in(array_keys($this->verticalOptionsFor($user)))],
            'media_type' => ['sometimes', 'string', Rule::in(array_keys(DesignTask::MEDIA_TYPES))],
            'print_type' => ['sometimes', 'string', Rule::in(array_keys(DesignTask::PRINT_TYPES))],
            'designer' => ['sometimes', 'integer', Rule::exists('users', 'id')->where('role', 'designer')],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            // Compared with the start date only when one is given (an end date alone is allowed).
            'date_to' => array_merge(['sometimes', 'date_format:Y-m-d'], isset($input['date_from']) ? ['after_or_equal:date_from'] : []),
            'search' => ['sometimes', 'string', 'max:100'],
        ], [
            'vertical.in' => 'You can only filter by your own verticals.',
            'date_to.after_or_equal' => 'The end date must be on or after the start date.',
        ])->validate();
    }

    /** Applies already-validated filters on top of the user's scope (AND-combined). */
    public function query(User $user, array $filters): Builder
    {
        $like = fn (string $term) => '%'.addcslashes($term, '%_\\').'%';

        return $this->scopeFor($user)
            ->when($filters['status'] ?? null, function (Builder $q, string $status) {
                $status === 'received'
                    ? $q->whereIn('operations_status', ['received', DesignTask::OPERATIONS_SUBMITTED])
                    : $q->where('operations_status', $status);
            })
            ->when($filters['zoho'] ?? null, fn (Builder $q, string $zoho) => $q->where('zoho_project_number', 'like', $like($zoho)))
            ->when($filters['vertical'] ?? null, fn (Builder $q, string $vertical) => $q->where('vertical', $vertical))
            ->when($filters['media_type'] ?? null, fn (Builder $q, string $type) => $q->whereIn('id',
                array_keys(array_filter($this->mediaTypes($user), fn ($t) => $t === $type)) ?: [0]))
            ->when($filters['print_type'] ?? null, fn (Builder $q, string $type) => $q->where('print_type', $type))
            ->when($filters['designer'] ?? null, fn (Builder $q, $designer) => $q->where('designer_id', (int) $designer))
            ->when($filters['date_from'] ?? null, fn (Builder $q, string $from) => $q->where('operations_handed_over_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['date_to'] ?? null, fn (Builder $q, string $to) => $q->where('operations_handed_over_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when($filters['search'] ?? null, function (Builder $q, string $term) use ($like) {
                $q->where(fn (Builder $w) => $w
                    ->where('task_id', 'like', $like($term))
                    ->orWhere('print_id', 'like', $like($term))
                    ->orWhere('task_id', 'like', $like(preg_replace('/^PF-/i', 'DT-', $term)))
                    ->orWhere('zoho_project_number', 'like', $like($term))
                    ->orWhere('party_name', 'like', $like($term)));
            });
    }

    public function paginate(User $user, array $filters, int $perPage = self::DEFAULT_PER_PAGE, ?int $page = null): LengthAwarePaginator
    {
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        return $this->query($user, $filters)
            // Submission Job lists the jobs still with Operations: verified jobs are on Approved Jobs,
            // jobs marked for correction on Rework.
            ->whereNotIn('operations_status', self::NOT_LISTED_STATUSES)
            ->with('designer:id,name')
            // Newest handover first; id breaks ties so pages never overlap.
            ->orderByDesc('operations_handed_over_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Active Operations users who will see this ticket (its vertical is one of theirs): the people told
     * when it is handed over. Same rule as scopeFor(), applied from the ticket's side.
     *
     * @return Collection<int, User>
     */
    public function recipientsFor(DesignTask $task): Collection
    {
        return User::query()->where('role', 'operations')->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (User $u) => in_array($task->vertical, $u->assignedOperationVerticals(), true))
            ->values();
    }

    /** "New" submissions in the user's verticals — the sidebar badge. */
    public function newCount(User $user): int
    {
        return $this->scopeFor($user)->whereIn('operations_status', ['received', DesignTask::OPERATIONS_SUBMITTED])->count();
    }

    /** Jobs waiting for the Operational Team (New, Yet to Review, Resubmitted): the "N incoming" count on Submission Job. */
    public function incomingCount(User $user): int
    {
        return $this->scopeFor($user)->whereIn('operations_status', ['received', DesignTask::OPERATIONS_SUBMITTED, 'under_review', 'resubmitted'])->count();
    }

    /**
     * Count cards on Submission Job, limited to the user's own verticals: incoming (same as the pill),
     * verified (Approved Jobs), yet to review and sent for correction (Rework).
     *
     * total, yet_to_review, hold and resubmitted are the four cards: total is every job this page lists
     * (the same jobs as the unfiltered table); the others count one listed status each.
     *
     * @return array{total:int, yet_to_review:int, hold:int, resubmitted:int, incoming:int, approved:int, under_review:int, correction_required:int}
     */
    public function statusCounts(User $user): array
    {
        $counts = $this->scopeFor($user)
            ->selectRaw('operations_status, COUNT(*) as aggregate')
            ->groupBy('operations_status')
            ->pluck('aggregate', 'operations_status')
            ->map(fn ($n) => (int) $n);

        $sum = fn (array $keys) => (int) $counts->only($keys)->sum();

        return [
            'total' => (int) $counts->except(self::NOT_LISTED_STATUSES)->sum(),
            'yet_to_review' => $sum(['under_review']),
            'hold' => $sum(['hold']),
            'resubmitted' => $sum(['resubmitted']),
            'incoming' => $sum(['received', DesignTask::OPERATIONS_SUBMITTED, 'under_review', 'resubmitted']),
            'approved' => $sum(self::VERIFIED_STATUSES),
            'under_review' => $sum(['under_review']),
            'correction_required' => $sum(['correction_required']),
        ];
    }

    /**
     * Dropdown options for the filters, limited to what this user may pick.
     *
     * Media types list all fourteen DesignTask::MEDIA_TYPES, in their display order.
     *
     * @return array{statuses: array<string,string>, verticals: array<string,string>, media_types: array<string,string>, print_types: array<string,string>, designers: array<int,array{id:int,name:string}>}
     */
    public function filterOptions(User $user): array
    {
        return [
            'statuses' => self::filterStatuses(),
            'verticals' => $this->verticalOptionsFor($user),
            'media_types' => collect(DesignTask::MEDIA_TYPES)->map(fn ($t) => $t['label'])->all(),
            'print_types' => DesignTask::PRINT_TYPES,
            'designers' => User::query()->where('role', 'designer')->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $d) => ['id' => (int) $d->id, 'name' => $d->name])->all(),
        ];
    }

    /**
     * The Media Type of every submission the user can see (null when the project names none).
     * It is read from the project data rather than stored, so it is worked out in PHP once per request.
     *
     * @return array<int, string|null>
     */
    public function mediaTypes(User $user): array
    {
        return $this->mediaTypeIndex[$user->id] ??= $this->scopeFor($user)
            ->get(['id', 'task_name', 'print_type', 'print_material', 'requirements'])
            ->mapWithKeys(fn (DesignTask $task) => [(int) $task->id => $task->mediaType()])
            ->all();
    }

    /**
     * Print ID format: the identifier of the print file a Designer sends to Operations
     * (DT-2026-00121 -> PF-2026-00121). Unique because the Task ID is. It is stored in
     * design_tasks.print_id when the job is first received (OperationsHandoverService) and never changes.
     */
    public static function printId(string $taskId): string
    {
        return 'PF-'.preg_replace('/^DT-/i', '', $taskId);
    }

    /** The job's stored Print ID (the derived value only for a job received before the column existed). */
    public static function printIdOf(DesignTask $task): string
    {
        return $task->print_id ?: self::printId((string) $task->task_id);
    }

    /** One list row / card, shared by the web table and the API. */
    public function summary(DesignTask $task): array
    {
        $badge = $task->operationsStageBadge();

        return [
            'id' => (int) $task->id,
            'print_job_id' => $task->task_id,
            'print_id' => self::printIdOf($task),
            'zoho_project_number' => $task->zoho_project_number,
            'task_name' => $task->task_name,
            'client' => $task->party_name,
            'vertical' => $task->vertical,
            'vertical_label' => self::verticalLabel($task->vertical),
            'designer' => $task->designer ? ['id' => (int) $task->designer->id, 'name' => $task->designer->name] : null,
            'media_type' => $task->mediaType(),
            'media_type_label' => $task->mediaTypeLabel(),
            'print_type' => $task->print_type,
            'print_type_label' => $task->printTypeLabel(),
            'material' => $task->print_material,
            'sq_ft' => $task->print_sq_ft !== null ? (float) $task->print_sq_ft : null,
            'material_and_area' => $task->printMaterialAndArea(),
            'campaign_date' => ($task->campaign_start_date ?? $task->requested_delivery_at)?->format('Y-m-d'),
            'requested_delivery_at' => $task->requested_delivery_at?->toIso8601String(),
            'requested_delivery_label' => $task->requested_delivery_at?->format('d-M-Y g:i A'),
            'submitted_at' => $task->operations_handed_over_at?->toIso8601String(),
            'status' => $task->operationsStage(),
            'status_label' => $badge['label'],
            'status_tone' => $badge['tone'],
        ];
    }
}
