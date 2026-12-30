<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The outsource details of a Print Job with the Outsource production method. One per job (unique
 * design_task_id). Entered at Start Review (status details_saved), editable until final approval,
 * then confirmed (status outsource_pending, confirmed_at + approved_by) and listed under
 * Approved Jobs > Outsource Printing. Jobs from the earlier flow were created after verification.
 */
class OperationsOutsourceJob extends Model
{
    /** Details entered at Start Review; the job is still being reviewed. */
    public const STATUS_DRAFT = 'details_saved';

    /** Confirmed at final approval: with the outsource printing vendor. */
    public const STATUS_PENDING = 'outsource_pending';

    public const STATUS_LABELS = [self::STATUS_DRAFT => 'Awaiting Approval', self::STATUS_PENDING => 'Outsource Pending'];

    /** Outsource Printing Details > Reason (wording as specified). Never rename a stored key. */
    public const REASONS = [
        'flex_size_huge' => 'The flex size is huge',
        'material_not_available' => 'Certain type of material is not available',
        'location_too_far' => 'The location is too far',
        'colour_code_not_match' => 'The colour code was not match',
        'deadline_was_short' => 'The deadline was short',
    ];

    /** Reasons of the earlier Outsource Details form: read-only labels for saved records. */
    public const LEGACY_REASONS = [
        'large_flex_stitch' => 'Flex was in large size and unable to stitch.',
        'machine_unavailable' => 'Certain machine not available.',
        'location_far' => 'Location too far.',
        'colour_code_mismatch' => 'Not matches the colour code.',
        'deadline_short' => 'Deadline time is short.',
    ];

    /** Reasons of the Printing Manager when an approved In-house job is moved to Outsource. */
    public const PRINTING_REASONS = [
        'machine_failure' => 'Machine Failure',
        'deadline_too_close' => 'Deadline Too Close',
        'machines_busy' => 'Machines Were Busy',
        'media_not_available' => 'Media Is Not Available',
    ];

    protected $fillable = [
        'design_task_id', 'review_cycle_id', 'outsource_reason', 'media_type', 'square_feet',
        'vendor_code', 'vendor_name', 'vendor_contact', 'vendor_address', 'vendor_info', 'vendor_attachments',
        'zoho_url', 'zoho_po_document', 'design_file', 'status', 'created_by', 'approved_by', 'updated_by', 'confirmed_at', 'outsource_deadline_at',
    ];

    protected function casts(): array
    {
        return [
            'square_feet' => 'decimal:2',
            'vendor_attachments' => 'array',
            'zoho_po_document' => 'array',
            'design_file' => 'array',
            'confirmed_at' => 'datetime',
            'outsource_deadline_at' => 'datetime',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(DesignTask::class, 'design_task_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->outsource_reason] ?? self::PRINTING_REASONS[$this->outsource_reason] ?? self::LEGACY_REASONS[$this->outsource_reason] ?? (string) $this->outsource_reason;
    }

    public function mediaTypeLabel(): string
    {
        return DesignTask::mediaTypeLabelFor($this->media_type) ?? '';
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucwords(str_replace('_', ' ', (string) $this->status));
    }
}
