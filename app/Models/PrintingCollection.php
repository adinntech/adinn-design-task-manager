<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One collection entry of a printed job (see CollectionService). Until it is confirmed it belongs to the
 * operator who made it and can be edited once or discarded; once confirmed it can never be changed.
 */
class PrintingCollection extends Model
{
    public const STATUSES = ['partial' => 'Partially Collected', 'full' => 'Fully Collected'];

    protected $fillable = [
        'design_task_id', 'vertical', 'employee_name', 'employee_id', 'status', 'recorded_by', 'recorded_by_name',
        'edit_count', 'confirmed_at', 'collected_at', 'collected_items', 'remarks', 'voice_path', 'voice_mime', 'voice_size',
    ];

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'collected_at' => 'datetime', 'edit_count' => 'integer', 'collected_items' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $entry) {
            if ($entry->getOriginal('confirmed_at') !== null) {
                throw new LogicException('A confirmed collection entry cannot be changed.');
            }
        });
        static::deleting(function (self $entry) {
            if ($entry->getOriginal('confirmed_at') !== null) {
                throw new LogicException('A confirmed collection entry cannot be deleted.');
            }
        });
    }

    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->whereNotNull('confirmed_at');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(DesignTask::class, 'design_task_id');
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function verticalLabel(): string
    {
        return User::OPERATION_VERTICALS[$this->vertical] ?? ($this->vertical ? ucwords(str_replace('_', ' ', $this->vertical)) : '—');
    }
}
