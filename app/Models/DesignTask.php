<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class DesignTask extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'task_id', 'assigned_at', 'assigned_by', 'task_name', 'vertical', 'task_nature', 'party_type', 'party_name',
        'contact_person', 'mobile_number', 'priority', 'due_at', 'designer_id', 'total_creatives', 'status', 'requirements',
        'zoho_project_number', 'bd_approval_status', 'bd_approval_comment', 'bd_decided_by', 'bd_decided_at',
        'cloned_from_task_id', 'task_category',
        'operations_status', 'operations_handed_over_at', 'operations_handed_over_by', 'wetransfer_links',
        'operations_team', 'printing_attachments',
        'print_type', 'print_material', 'print_sq_ft', 'requested_delivery_at', 'print_detail_rows',
        'printing_method', 'printing_method_set_by', 'printing_method_set_at',
        'flex_ready_deadline_initial_at', 'flex_ready_deadline_at', 'operations_rework_count',
        'print_id', 'operations_status_before_hold', 'operations_held_at', 'operations_held_by',
        'head_control', 'head_control_reason', 'head_control_at', 'head_control_by',
        'inhouse_sq_ft', 'dh_approval_status', 'dh_decided_by', 'dh_decided_at', 'dh_reason',
    ];

    /**
     * `status` between BD's "Move to Prepare Printing File" and the Designer's "Move to Operations".
     * Like STATUS_OPERATIONS it is NOT in DesignTaskStatusService::STATUSES: no drag / next-status moves.
     */
    public const STATUS_PREPARE_PRINTING_FILE = 'prepare_printing_file';

    /**
     * In-house Projects (InhouseProjectService): an In-house task waits here for the Designer Head before
     * it reaches the designer's Kanban; Reject and Abort close it. None of the three is in
     * DesignTaskStatusService::STATUSES, so no Kanban shows them.
     */
    public const STATUS_PENDING_HEAD_APPROVAL = 'pending_head_approval';

    public const STATUS_HEAD_REJECTED = 'head_rejected';

    public const STATUS_HEAD_ABORTED = 'head_aborted';

    /** In-house: the Designer sent the printing files to BD (Send to BD); BD checks them and moves the job to Print File. */
    public const STATUS_INHOUSE_PRINT_REVIEW = 'inhouse_print_review';

    /** In-house: BD returned the printing files with remarks; the Designer fixes them and moves the job to BD again. */
    public const STATUS_INHOUSE_PRINT_REWORK = 'inhouse_print_rework';

    /**
     * Operation Rework: the Designer sent the corrected work of an Operations rework to BD, who verifies it and moves the
     * ticket to Prepare Printing File. operations_status stays correction_required until the new handover.
     */
    public const STATUS_OPERATION_REWORK_REVIEW = 'operation_rework_review';

    /** Where a ticket can be while an Operations rework is open: with the Designer, with BD, or being prepared again. */
    public const OPERATION_REWORK_STATUSES = ['rework', self::STATUS_OPERATION_REWORK_REVIEW, self::STATUS_PREPARE_PRINTING_FILE];

    /** Display labels of the three In-house Projects statuses (merged into the task pages' label maps). */
    public const INHOUSE_STATUS_LABELS = [
        self::STATUS_PENDING_HEAD_APPROVAL => 'Awaiting Designer Head Approval',
        self::STATUS_HEAD_REJECTED => 'Rejected by Designer Head',
        self::STATUS_HEAD_ABORTED => 'Aborted by Designer Head',
        self::STATUS_INHOUSE_PRINT_REVIEW => 'Review by BD',
        self::STATUS_INHOUSE_PRINT_REWORK => 'Print File Rework (BD)',
    ];

    /** Display labels for the stages after BD's first review. */
    public const HANDOVER_STAGE_LABELS = [
        self::STATUS_PREPARE_PRINTING_FILE => 'Prepare Printing File',
        self::STATUS_OPERATIONS => 'Operations',
        self::STATUS_OPERATION_REWORK_REVIEW => 'Operation Rework Review',
    ];

    /** Display only: teams that are no longer selectable but may be stored on older tickets. */
    public const LEGACY_OPERATIONS_TEAMS = [
        'roadshow_signage' => 'Roadshow and Signage',
    ];

    /** Selectable on the Printing File tab; stored in `operations_team`. */
    public const OPERATIONS_TEAMS = [
        'roadshow' => 'Roadshow',
        'signage' => 'Signage',
        'outdoor' => 'Outdoor',
        'fixtures' => 'Fixtures',
        'events' => 'Events',
        'pop_offsets' => 'POP and Offsets',
        'media' => 'Media',
    ];

    /**
     * `status` while the ticket is with Operations. Deliberately NOT in DesignTaskStatusService::STATUSES,
     * so it never becomes a column on the Designer My Tasks / BD boards — it lives on the Operations board.
     * The Designer's link submission moves it to `completed`.
     */
    public const STATUS_OPERATIONS = 'operations';

    /** Operations board stage (operations_status). 'submitted' is only a record that the link was submitted — not a board stage. */
    public const OPERATIONS_STATUSES = [
        'received' => 'Operations',
    ];

    public const OPERATIONS_SUBMITTED = 'submitted';

    /**
     * The Operational Team's job statuses, stored in `operations_status` (label, badge tone).
     * New (received from the Designer) -> Yet to Review (an Operations reviewer opened it; the review
     * runs in this status) -> Rework (sent back to the Designer) -> Resubmitted -> Yet to Review ->
     * Verified. Hold pauses a job and Resume returns it to the status it had. 'submitted' from the
     * older flow is shown as New (see operationsStage()). Outsource jobs continue after verification
     * with the two outsource statuses.
     */
    public const OPERATIONS_WORKFLOW = [
        // Just handed over, not opened yet. Shown as Yet to Review: the Operational Team has no separate "New" status.
        'received' => ['label' => 'Yet to Review', 'tone' => 'orange'],
        'under_review' => ['label' => 'Yet to Review', 'tone' => 'orange'],
        'correction_required' => ['label' => 'Rework', 'tone' => 'red'],
        'hold' => ['label' => 'Hold', 'tone' => 'grey'],
        'resubmitted' => ['label' => 'Resubmitted', 'tone' => 'purple'],
        // In-house job that passed all seven stages: in Approved Job > In-house Print.
        'approved' => ['label' => 'Verified', 'tone' => 'green'],
        // Outsource job that passed all seven stages; Operations still has to fill the Outsource Details.
        'outsource_details_pending' => ['label' => 'Outsource Details Pending', 'tone' => 'purple'],
        // Outsource Details confirmed: an outsource task was created for the Printing Head.
        'outsource_pending' => ['label' => 'Outsource Pending', 'tone' => 'green'],
    ];

    /** Statuses a job can be put on Hold from (Operations still has it; the Designer is not working on it). */
    public const OPERATIONS_HOLDABLE = ['received', 'under_review', 'resubmitted'];

    /**
     * Media Types the Operations list recognises, in display order, with the spellings that count
     * as a mention. Nobody enters a Media Type: it is read from what the project already says
     * (see mediaType()). Rename or extend the types here.
     */
    public const MEDIA_TYPES = [
        'frontlit_flex' => ['label' => 'Frontlit Flex', 'patterns' => ['front[\s-]?lit(?:[\s-]?flex)?']],
        'backlit_flex' => ['label' => 'Backlit Flex', 'patterns' => ['back[\s-]?lit(?:[\s-]?flex)?']],
        'nonlit_blackback_flex' => ['label' => 'Nonlit Blackback Flex', 'patterns' => ['(?:non[\s-]?lit[\s-]?)?black[\s-]?back(?:[\s-]?flex)?']],
        'nonlit_whiteback_flex' => ['label' => 'Nonlit Whiteback Flex', 'patterns' => ['(?:non[\s-]?lit[\s-]?)?white[\s-]?back(?:[\s-]?flex)?']],
        'reflective_flex' => ['label' => 'Reflective Flex', 'patterns' => ['reflective(?:[\s-]?flex)?']],
        'vinyl' => ['label' => 'Vinyl', 'patterns' => ['vinyl']],
        'one_way_vision' => ['label' => 'One Way Vision', 'patterns' => ['one[\s-]?way(?:[\s-]?vision)?']],
        'fabric_nonlit' => ['label' => 'Fabric Nonlit', 'patterns' => ['fabric[\s-]?non[\s-]?lit', 'non[\s-]?lit[\s-]?fabric']],
        'fabric_frontlit' => ['label' => 'Fabric Frontlit', 'patterns' => ['fabric[\s-]?front[\s-]?lit', 'front[\s-]?lit[\s-]?fabric']],
        'reflective_vinyl' => ['label' => 'Reflective Vinyl', 'patterns' => ['reflective[\s-]?vinyl']],
        'plotter_vinyl' => ['label' => 'Plotter Vinyl', 'patterns' => ['plotter(?:[\s-]?cut(?:ting)?)?[\s-]?vinyl']],
        'lamination_film' => ['label' => 'Lamination Film', 'patterns' => ['lamination[\s-]?film']],
        'matt_finish_vinyl' => ['label' => 'Matt Finish Vinyl', 'patterns' => ['matte?[\s-]?(?:finish[\s-]?)?vinyl']],
        'glossy_finish_vinyl' => ['label' => 'Glossy Finish Vinyl', 'patterns' => ['gloss(?:y)?[\s-]?(?:finish[\s-]?)?vinyl']],
    ];

    /** Media type keys used before the 14-type list (kept so older outsource records still show a label). */
    public const LEGACY_MEDIA_TYPES = [
        'backlit' => 'Backlit', 'nonlit' => 'Nonlit', 'frontlit' => 'Frontlit',
        'acrylic' => 'Acrylic', 'sunboard' => 'Sunboard',
    ];

    public static function mediaTypeLabelFor(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        return self::MEDIA_TYPES[$key]['label'] ?? self::LEGACY_MEDIA_TYPES[$key] ?? $key;
    }

    /** Project fields read for the Media Type, most specific first. */
    private const MEDIA_TYPE_REQUIREMENT_KEYS = [
        'board_type', 'illumination', 'material', 'material_details', 'media', 'media_other', 'media_type',
        'sign_type', 'signage_subtype', 'fixture_type', 'product_type', 'product_type_other', 'design_type',
    ];

    /**
     * The Media Type key of this job, or null when the project never mentions one. Sources in order:
     * the Designer's Material and Print Type from handover, the BD's requirement fields, the task
     * name, then the BD description. Within one source the earliest mention wins; at the same
     * position the longer match wins ("Reflective Vinyl" over "Reflective", "Fabric Frontlit" over "Frontlit").
     */
    public function mediaType(): ?string
    {
        $requirements = is_array($this->requirements) ? $this->requirements : [];
        $sources = [$this->print_material, $this->printTypeLabel()];
        foreach (self::MEDIA_TYPE_REQUIREMENT_KEYS as $key) {
            $sources[] = $requirements[$key] ?? null;
        }
        $sources[] = $this->task_name;
        $sources[] = $requirements['description'] ?? null;

        foreach ($sources as $source) {
            if (! is_scalar($source) || trim((string) $source) === '') {
                continue;
            }
            $best = null;
            $bestAt = PHP_INT_MAX;
            $bestLength = 0;
            foreach (self::MEDIA_TYPES as $key => $type) {
                foreach ($type['patterns'] as $pattern) {
                    if (! preg_match('/(?<![a-z])'.$pattern.'(?![a-z])/i', (string) $source, $m, PREG_OFFSET_CAPTURE)) {
                        continue;
                    }
                    [$at, $length] = [$m[0][1], strlen($m[0][0])];
                    if ($at < $bestAt || ($at === $bestAt && $length > $bestLength)) {
                        [$best, $bestAt, $bestLength] = [$key, $at, $length];
                    }
                }
            }
            if ($best !== null) {
                return $best;
            }
        }

        return null;
    }

    public function mediaTypeLabel(): ?string
    {
        return self::mediaTypeLabelFor($this->mediaType());
    }

    /**
     * Every media type the job's Print Details name, in order, without repeats: the section of each row (else the
     * part of its print type before " - ", so "Nonlit - Left Wall" gives "Nonlit"). A name that is one of the
     * MEDIA_TYPES gets its label ("backlit" gives "Backlit Flex"); any other name is kept as written. Without Print
     * Details: the single mediaType() label, if any. For the Operational Team's Overview and outsource details
     * only; mediaType() (one key, used for machine matching) is unchanged.
     *
     * @return array<int, string>
     */
    public function jobMediaTypes(): array
    {
        $names = [];
        foreach ((array) ($this->print_detail_rows ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $raw = trim((string) ($row['section'] ?? ''));
            if ($raw === '') {
                $raw = trim(explode(' - ', (string) ($row['print_type'] ?? ''))[0]);
            }
            if ($raw === '') {
                continue;
            }
            $key = self::matchMediaTypeKey($raw);
            $name = $key !== null ? self::MEDIA_TYPES[$key]['label'] : ucfirst($raw);
            $names[strtolower($name)] ??= $name;
        }
        if ($names === [] && ($label = $this->mediaTypeLabel())) {
            $names[] = $label;
        }

        return array_values($names);
    }

    /** jobMediaTypes() as one line, e.g. "Backlit Flex, Nonlit"; null when the job names none. */
    public function jobMediaTypeText(): ?string
    {
        $names = $this->jobMediaTypes();

        return $names === [] ? null : implode(', ', $names);
    }

    /**
     * The Media Type stored with the outsource details: the MEDIA_TYPES key when the job names exactly one listed
     * type (as before), otherwise the job's own wording (jobMediaTypeText()). Null when the job names none.
     */
    public function outsourceMediaValue(): ?string
    {
        $names = $this->jobMediaTypes();
        if (count($names) === 1) {
            foreach (self::MEDIA_TYPES as $key => $type) {
                if ($type['label'] === $names[0]) {
                    return $key;
                }
            }
        }

        return $this->jobMediaTypeText();
    }

    /** The MEDIA_TYPES key a text names first (the same matching as mediaType()), or null. */
    private static function matchMediaTypeKey(string $text): ?string
    {
        $best = null;
        $bestAt = PHP_INT_MAX;
        $bestLength = 0;
        foreach (self::MEDIA_TYPES as $key => $type) {
            foreach ($type['patterns'] as $pattern) {
                if (! preg_match('/(?<![a-z])'.$pattern.'(?![a-z])/i', $text, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                [$at, $length] = [$m[0][1], strlen($m[0][0])];
                if ($at < $bestAt || ($at === $bestAt && $length > $bestLength)) {
                    [$best, $bestAt, $bestLength] = [$key, $at, $length];
                }
            }
        }

        return $best;
    }

    /** Print types the Designer picks at handover (stored in `print_type`), in display order. */
    public const PRINT_TYPES = [
        'solvent_backlit' => 'SOLVENT - BACKLIT',
        'solvent_nonlit' => 'SOLVENT - NONLIT',
        'solvent_vinyl' => 'SOLVENT - VINYL',
        'eco_solvent' => 'ECO-SOLVENT PRINT',
        'eco_solvent_lamination' => 'ECO-SOLVENT WITH LAMINATION',
        'eco_solvent_reverse' => 'ECO-SOLVENT REVERSE PRINT',
        'uv' => 'UV PRINTING',
        'uv_vinyl' => 'UV VINYL PRINTING',
        'hp_latex' => 'HP LATEX PRINTING',
        'hp_latex_lamination' => 'HP LATEX WITH LAMINATION',
        'latex_reverse' => 'LATEX REVERSE PRINTING',
        'fabric' => 'FABRIC PRINTING',
        'one_way_vision' => 'ONE WAY VISION PRINTING',
        'reflective_vinyl' => 'REFLECTIVE VINYL PRINTING',
        'vinyl_sticker' => 'VINYL STICKER PRINTING',
        'clear_vinyl_reverse' => 'CLEAR VINYL REVERSE PRINTING',
        'other' => 'OTHER',
    ];

    /** The Operations workflow stage key of this ticket ('submitted' from the older flow counts as 'received'). */
    public function operationsStage(): ?string
    {
        if ($this->operations_status === null) {
            return null;
        }

        return $this->operations_status === self::OPERATIONS_SUBMITTED ? 'received' : $this->operations_status;
    }

    /** Operations Head put the job On Hold: no next stage (review, machine allocation, printing) until the Head releases it. */
    public function isHeldByHead(): bool
    {
        return $this->head_control === 'hold';
    }

    /** Operations Head aborted the job (stored as 'rejected'): permanent, it never continues. */
    public function isRejectedByHead(): bool
    {
        return $this->head_control === 'rejected';
    }

    /** Message for a refused action while the Operations Head holds or rejected the job, or null. */
    public function headControlBlock(): ?string
    {
        return match ($this->head_control) {
            'hold' => 'This job is On Hold by the Operations Head'.($this->head_control_reason ? ' ('.$this->head_control_reason.')' : '').'. It cannot continue until the Operations Head continues it.',
            'rejected' => 'This job was aborted by the Operations Head'.($this->head_control_reason ? ' ('.$this->head_control_reason.')' : '').'. It cannot continue.',
            default => null,
        };
    }

    public function headController(): BelongsTo
    {
        return $this->belongsTo(User::class, 'head_control_by');
    }

    /** @return array{label: string, tone: string} */
    /** Under review again after a rework: shown and counted as Resubmitted (Submission Jobs, Job Review). */
    public function isRereview(): bool
    {
        return $this->operations_status === 'under_review' && (int) $this->operations_rework_count > 0;
    }

    public function operationsStageBadge(): array
    {
        $stage = $this->operationsStage();
        // A job resubmitted after a rework stays Resubmitted while it is reviewed again (stored as under_review).
        if ($this->isRereview()) {
            $stage = 'resubmitted';
        }

        return self::OPERATIONS_WORKFLOW[$stage] ?? ['label' => ucwords(str_replace('_', ' ', (string) $stage)), 'tone' => 'grey'];
    }

    /** Printing Method chosen by Operations on Screen 03 before the review starts. */
    public const PRINTING_METHODS = ['in_house' => 'In-house', 'outsource' => 'Outsource'];

    /** Ticket vertical -> its Operations Team. Verticals without a team of their own get none (the Designer picks). */
    public const VERTICAL_OPERATIONS_TEAMS = [
        'roadshow' => 'roadshow',
        'signage' => 'signage',
        'outdoor' => 'outdoor',
        'fixtures' => 'fixtures',
        'events_activations' => 'events',
        'pop_offsets' => 'pop_offsets',
        'media' => 'media',
    ];

    public static function defaultOperationsTeamFor(?string $vertical): ?string
    {
        return self::VERTICAL_OPERATIONS_TEAMS[(string) $vertical] ?? null;
    }

    public function printTypeLabel(): ?string
    {
        return $this->print_type ? (self::PRINT_TYPES[$this->print_type] ?? $this->print_type) : null;
    }

    /** "Backlit Flex / 240 Sq. Ft." — whichever parts are known. */
    public function printMaterialAndArea(): ?string
    {
        $area = $this->print_sq_ft !== null ? rtrim(rtrim(number_format((float) $this->print_sq_ft, 2, '.', ','), '0'), '.').' Sq. Ft.' : null;
        $parts = array_filter([$this->print_material, $area], fn ($p) => filled($p));

        return $parts === [] ? null : implode(' / ', $parts);
    }

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'due_at' => 'datetime',
            'requirements' => 'array',
            'deleted_at' => 'datetime',
            'bd_decided_at' => 'datetime',
            'operations_handed_over_at' => 'datetime',
            'wetransfer_links' => 'array',
            'printing_attachments' => 'array',
            'print_sq_ft' => 'decimal:2',
            'inhouse_sq_ft' => 'decimal:2',
            'dh_decided_at' => 'datetime',
            'requested_delivery_at' => 'datetime',
            'print_detail_rows' => 'array',
            'printing_method_set_at' => 'datetime',
            'flex_ready_deadline_initial_at' => 'datetime',
            'flex_ready_deadline_at' => 'datetime',
            'operations_rework_count' => 'integer',
            'operations_held_at' => 'datetime',
            'head_control_at' => 'datetime',
        ];
    }

    public function designer()
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    public function assigner()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /** Screen 03 review rounds, oldest first. */
    public function reviewCycles()
    {
        return $this->hasMany(OperationsReviewCycle::class, 'design_task_id')->orderBy('cycle_no');
    }

    public function correctionRemarks()
    {
        return $this->hasMany(OperationsCorrectionRemark::class, 'design_task_id')->orderBy('sequence');
    }

    public function operationsActivityLogs()
    {
        return $this->hasMany(OperationsActivityLog::class, 'design_task_id');
    }

    public function deadlineHistories()
    {
        return $this->hasMany(OperationsDeadlineHistory::class, 'design_task_id')->orderBy('id');
    }

    /** Operations sent corrections and the ticket is back in the Designer's Rework column. */
    public function awaitsOperationsRework(): bool
    {
        return $this->status === 'rework' && $this->operations_status === 'correction_required';
    }

    /** Operations sent corrections and has not received the corrected job yet (it is with the Designer or BD). */
    public function hasOpenOperationsCorrection(): bool
    {
        return $this->operations_status === 'correction_required';
    }

    /** Shows the "Operation Rework" label: Operations returned this job at least once. */
    public function isOperationRework(): bool
    {
        return $this->hasOpenOperationsCorrection() || (int) $this->operations_rework_count > 0;
    }

    public function printingMethodLabel(): ?string
    {
        return $this->printing_method ? (self::PRINTING_METHODS[$this->printing_method] ?? $this->printing_method) : null;
    }

    public function bdDecider()
    {
        return $this->belongsTo(User::class, 'bd_decided_by');
    }

    public function requests()
    {
        return $this->hasMany(DesignTaskRequest::class, 'design_task_id');
    }

    public function eodRecords()
    {
        return $this->hasMany(DesignTaskEodRecord::class, 'design_task_id');
    }

    /** Tickets currently on the Operations board (handed over by BD, link not yet submitted). */
    /**
     * In-house Projects jobs: In-house tasks that went through the Designer Head (dh_approval_status set).
     * They live on the BD / Designer In-house Projects Kanbans and go from BD straight to Printing,
     * never to the Operations Team. Older In-house tasks (created before the Head approval) are not included.
     */
    public function scopeManagedInhouse($query)
    {
        return $query->where('task_category', 'in_house')->whereNotNull('dh_approval_status');
    }

    public function scopeNotManagedInhouse($query)
    {
        return $query->where(fn ($q) => $q->whereNull('task_category')->orWhere('task_category', '!=', 'in_house')->orWhereNull('dh_approval_status'));
    }

    public function isManagedInhouse(): bool
    {
        return $this->task_category === 'in_house' && $this->dh_approval_status !== null;
    }

    public function scopeInOperations($query)
    {
        return $query->where('status', self::STATUS_OPERATIONS)->where('operations_status', 'received');
    }

    public function getOperationsTeamLabelAttribute(): ?string
    {
        return $this->operations_team ? ((self::OPERATIONS_TEAMS + self::LEGACY_OPERATIONS_TEAMS)[$this->operations_team] ?? $this->operations_team) : null;
    }

    /** Who may fill in the Printing File tab and hand the ticket over (the stage is checked separately). */
    public function canBePreparedForPrintingBy(?User $user): bool
    {
        return $user !== null
            && $user->role === 'designer'
            && (int) $this->designer_id === (int) $user->id
            && ! data_get($this->requirements, '_swap_shadow', false);
    }

    /** Single-ticket counterpart of scopeInOperations(): handed over, link not yet submitted. */
    public function isInOperationsStage(): bool
    {
        return $this->status === self::STATUS_OPERATIONS && $this->operations_status === 'received';
    }

    /**
     * Stages after BD's review and rating (Prepare Printing File, Operation Rework Review, Operations, In-house
     * Review and its rework): the task still has its Progress Updates and its Rating, so both pages keep those tabs.
     */
    public function isPastBdReview(): bool
    {
        return in_array($this->status, [self::STATUS_PREPARE_PRINTING_FILE, self::STATUS_OPERATIONS, self::STATUS_INHOUSE_PRINT_REVIEW, self::STATUS_INHOUSE_PRINT_REWORK, self::STATUS_OPERATION_REWORK_REVIEW], true);
    }

    /** Prepare Printing File, Operation Rework Review or Operations: the stages whose Designer detail page shows all five tabs. */
    public function isInPrintingWorkflowStage(): bool
    {
        return in_array($this->status, [self::STATUS_PREPARE_PRINTING_FILE, self::STATUS_OPERATION_REWORK_REVIEW], true) || $this->isInOperationsStage();
    }

    public function operationsHandedOverBy()
    {
        return $this->belongsTo(User::class, 'operations_handed_over_by');
    }

    /** Machine allocations of the job (one live at a time; cancelled ones are kept). */
    public function printingAllocations()
    {
        return $this->hasMany(PrintingAllocation::class, 'design_task_id');
    }

    /** Collection entries of the printed job. */
    public function printingCollections()
    {
        return $this->hasMany(PrintingCollection::class, 'design_task_id');
    }

    /** Historical (read-only) — the Printing File mail workflow was removed. */
    public function printingFileMails()
    {
        return $this->hasMany(DesignTaskPrintingFileMail::class, 'design_task_id');
    }

    public function getDisplayTaskNameAttribute(): string
    {
        return trim((string) preg_replace('/\s*\((?:split|swap|swapped)\)\s*$/i', '', (string) $this->task_name));
    }

    public function getDeclineOutcomeLabelAttribute(): ?string
    {
        $latest = $this->requests
            ->where('request_type', 'decline')
            ->sortByDesc('id')
            ->first();

        if (! $latest || ! in_array($latest->overall_status, ['approved', 'rejected'], true)) {
            return null;
        }

        return 'Decline - '.ucfirst($latest->overall_status);
    }

    public function getOperationPillsAttribute(): array
    {
        $pills = [];
        $requirements = $this->requirements ?? [];

        // A child created by an approved split always carries Split Approved context.
        if (! empty($requirements['_split_request_id']) || ! empty($requirements['_split_from_task_id'])) {
            $pills['split'] = [
                'label' => 'Split Approved',
                'class' => 'task-operation-pill task-operation-pill-split task-operation-pill-approved',
            ];
        }

        $requests = $this->relationLoaded('requests')
            ? $this->requests
            : $this->requests()->whereIn('request_type', ['split', 'swap'])->latest('created_at')->get();

        foreach (['split', 'swap'] as $type) {
            $approved = $requests->first(fn ($request) => $request->request_type === $type && $request->overall_status === 'approved');
            if ($approved) {
                $pills[$type] = [
                    'label' => $type === 'split' ? 'Split Approved' : 'Swap Approved',
                    'class' => 'task-operation-pill task-operation-pill-'.$type.' task-operation-pill-approved',
                ];

                continue;
            }

            $latest = $requests->first(fn ($request) => $request->request_type === $type);
            if (! $latest) {
                continue;
            }

            $pending = in_array($latest->overall_status, ['pending_approval', 'pending_designer_head', 'pending_admin'], true);
            $rejected = $latest->overall_status === 'rejected';

            if ($pending) {
                $pills[$type] = [
                    'label' => ucfirst($type).' Pending',
                    'class' => 'task-operation-pill task-operation-pill-pending',
                ];
            } elseif ($rejected) {
                $pills[$type] = [
                    'label' => ucfirst($type).' Declined',
                    'class' => 'task-operation-pill task-operation-pill-declined',
                ];
            }
        }

        return array_values($pills);
    }

    public function bdReview()
    {
        return $this->hasOne(DesignTaskBdReview::class, 'design_task_id')->latestOfMany();
    }
}
