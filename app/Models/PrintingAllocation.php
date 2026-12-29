<?php

namespace App\Models;

use App\Support\Printing\PrintingSetup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * The machine and production state of one In-house job. Written only by PrintingWorkflowService.
 * 'collected' is shown, not stored: a completed job with a collection entry (see stage()).
 * 'cancelled': allocated, then moved to Outsource before printing started.
 */
class PrintingAllocation extends Model
{
    public const STATUSES = [
        'ready' => ['label' => 'Ready to Print', 'tone' => 'new'],
        'printing' => ['label' => 'Printing', 'tone' => 'review'],
        'stopped' => ['label' => 'Paused', 'tone' => 'rework'], // key kept; shown as Paused
        'completed' => ['label' => 'Printed', 'tone' => 'printed'],
        'collected' => ['label' => 'Collected', 'tone' => 'ok'],
    ];

    /** Still to be printed. */
    public const OPEN = ['ready', 'printing', 'stopped'];

    /** Passes the Printing Manager can choose with the machine: printing passes of this one job on the machine. */
    public const PASSES = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];

    /** "3 Pass", or null for an allocation made before passes were asked. */
    public function passesLabel(): ?string
    {
        return $this->print_passes ? $this->print_passes.' Pass' : null;
    }

    protected $fillable = [
        'design_task_id', 'machine', 'print_passes', 'status', 'planned_sq_ft', 'allocated_by', 'allocated_at', 'started_by', 'started_at',
        'completed_by', 'completed_at', 'printed_quantity', 'printed_sq_ft', 'completion_remarks',
    ];

    protected function casts(): array
    {
        return ['allocated_at' => 'datetime', 'started_at' => 'datetime', 'completed_at' => 'datetime', 'planned_sq_ft' => 'float', 'printed_sq_ft' => 'float', 'printed_quantity' => 'integer', 'print_passes' => 'integer'];
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', '!=', 'cancelled');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(DesignTask::class, 'design_task_id');
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PrintingEvent::class, 'design_task_id', 'design_task_id')->orderBy('id');
    }

    /** The confirmed Fully Collected entry: the job is collected. */
    public function collection(): HasOne
    {
        return $this->hasOne(PrintingCollection::class, 'design_task_id', 'design_task_id')->whereNotNull('confirmed_at')->where('status', 'full');
    }

    /** Every confirmed entry (Partially Collected ones and the Fully Collected one), oldest first. */
    public function collections(): HasMany
    {
        return $this->hasMany(PrintingCollection::class, 'design_task_id', 'design_task_id')->whereNotNull('confirmed_at')->orderBy('collected_at')->orderBy('id');
    }

    /** Relations to load with a list of allocations. */
    public static function shown(): array
    {
        return PrintingSetup::collections() ? ['collection', 'collections'] : [];
    }

    /** Key of STATUSES to show: the stored status, or 'collected' once a Fully Collected entry is confirmed. */
    public function stage(): string
    {
        return $this->status === 'completed' && PrintingSetup::collections() && $this->collection ? 'collected' : $this->status;
    }

    public function machineName(): string
    {
        return config("printing.machines.{$this->machine}.name", $this->machine);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->stage()]['label'] ?? ucfirst($this->status);
    }

    public function tone(): string
    {
        return self::STATUSES[$this->stage()]['tone'] ?? 'hold';
    }
}
