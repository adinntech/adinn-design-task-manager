<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Append-only audit and production history of the Printing Team. Never updated or deleted. */
class PrintingEvent extends Model
{
    public const UPDATED_AT = null;

    public const LABELS = [
        'route_confirmed' => 'Production route confirmed',
        'route_changed' => 'Production route changed',
        'outsource_confirmed' => 'Outsource details confirmed',
        'machine_allocated' => 'Machine allocated',
        'machine_reallocated' => 'Machine changed',
        'started' => 'Printing started',
        'stopped' => 'Printing paused',
        'resumed' => 'Printing resumed',
        'completed' => 'Printing completed',
        'collected' => 'Collected',
        'schedule_updated' => 'Weekly schedule updated',
        'special_schedule_saved' => 'Special-day schedule saved',
        'special_schedule_removed' => 'Special-day schedule removed',
    ];

    public const PRODUCTION = ['started', 'stopped', 'resumed', 'completed'];

    public const SCHEDULE = ['schedule_updated', 'special_schedule_saved', 'special_schedule_removed'];

    protected $fillable = [
        'design_task_id', 'print_id', 'task_ref', 'action', 'machine', 'user_id', 'user_name', 'user_role',
        'previous_value', 'new_value', 'reason', 'voice_path', 'voice_mime', 'voice_size', 'created_at',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Printing history records are read-only.'));
        static::deleting(fn () => throw new LogicException('Printing history records cannot be deleted.'));
    }

    /**
     * The printer a paused job was handed over to (Pause reason "Shift time over"). Stored as that
     * printer's user id in new_value of the 'stopped' event; older pauses hold the status label there.
     */
    public function handedOverTo(): ?int
    {
        return $this->action === 'stopped' && ctype_digit((string) $this->new_value) ? (int) $this->new_value : null;
    }

    public function label(): string
    {
        return self::LABELS[$this->action] ?? ucfirst(str_replace('_', ' ', $this->action));
    }
}
