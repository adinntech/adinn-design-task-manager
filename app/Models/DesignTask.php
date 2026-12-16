<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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
    ];

    /**
     * `status` between BD's "Move to Prepare Printing File" and the Designer's "Move to Operations".
     * Like STATUS_OPERATIONS it is NOT in DesignTaskStatusService::STATUSES: no drag / next-status moves.
     */
    public const STATUS_PREPARE_PRINTING_FILE = 'prepare_printing_file';

    /** Display labels for the two post-review stages. */
    public const HANDOVER_STAGE_LABELS = [
        self::STATUS_PREPARE_PRINTING_FILE => 'Prepare Printing File',
        self::STATUS_OPERATIONS => 'Operations',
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

    /** Prepare Printing File or Operations: the stages whose Designer detail page shows all five tabs. */
    public function isInPrintingWorkflowStage(): bool
    {
        return $this->status === self::STATUS_PREPARE_PRINTING_FILE || $this->isInOperationsStage();
    }

    public function operationsHandedOverBy()
    {
        return $this->belongsTo(User::class, 'operations_handed_over_by');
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
