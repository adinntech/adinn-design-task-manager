<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /** Every assignable role. printing_manager / printer / store_manager are foundation-only (no workflow yet). */
    public const ROLES = ['admin', 'bd', 'designer', 'designer_head', 'operations', 'operations_head', 'printing_manager', 'printer', 'store_manager'];

    public const ROLE_LABELS = ['admin' => 'Admin', 'bd' => 'BD', 'designer' => 'Designer', 'designer_head' => 'Designer Head', 'operations' => 'Operations', 'operations_head' => 'Operations Head', 'printing_manager' => 'Printing Manager', 'printer' => 'Printing Operator', 'store_manager' => 'Store Manager'];

    protected $fillable = ['name', 'username', 'employee_code', 'email', 'password', 'role', 'role_name', 'phone_number', 'is_active', 'can_approve_requests', 'web_push_enabled', 'last_login_at', 'experienced_verticals', 'skills', 'designer_head_id', 'operation_verticals'];

    /**
     * Verticals an Operation user can be assigned (Admin -> Operation Onboarding), stored in
     * users.operation_verticals. Keys match BD's TaskController::VERTICALS and design_tasks.vertical,
     * which is what the Operational Team module filters submissions by.
     */
    public const OPERATION_VERTICALS = [
        'outdoor' => 'Outdoor',
        'roadshow' => 'Road Show',
        'fixtures' => 'Fixtures',
        'signage' => 'Signage',
        'pop_offsets' => 'Print / POP',
        'events_activations' => 'Events & Activations',
        'media' => 'Media',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'can_approve_requests' => 'boolean',
            'web_push_enabled' => 'boolean',
            'last_login_at' => 'datetime',
            'experienced_verticals' => 'array',
            'skills' => 'array',
            'operation_verticals' => 'array',
        ];
    }

    /**
     * The verticals this user may see in the Operational Team module: only for active
     * `operations` users, and only known keys (anything else stored is ignored).
     *
     * @return array<int, string>
     */
    public function assignedOperationVerticals(): array
    {
        if ($this->role !== 'operations' || ! $this->is_active) {
            return [];
        }

        return array_values(array_intersect(array_keys(self::OPERATION_VERTICALS), (array) ($this->operation_verticals ?? [])));
    }

    /**
     * Operations Head: sees every vertical's submissions, review and history, read-only (Screen 03).
     * Has no assigned verticals of its own and is never a notification recipient for a vertical.
     */
    public function isOperationsHead(): bool
    {
        return $this->role === 'operations_head' && $this->is_active;
    }

    /** Printing Team (Printing Manager or Printing Operator): sees the approved jobs of every vertical, read only. */
    public function isPrintingTeam(): bool
    {
        return in_array($this->role, ['printing_manager', 'printer'], true) && $this->is_active;
    }

    /**
     * Who works the Printing calendar as its manager: the Printing Manager, and the Designer Head (same calendar,
     * job popup and machine allocation; what they do is recorded under their own name and role). Printer-only
     * actions (start, pause, complete, handover) stay with the Printing Operator.
     */
    public function actsAsPrintingManager(): bool
    {
        return in_array($this->role, ['printing_manager', 'designer_head'], true) && $this->is_active;
    }

    /** A role that uses the Operational Team module (Executive or Head). */
    public function usesOperationsModule(): bool
    {
        return in_array($this->role, ['operations', 'operations_head'], true);
    }

    /** @return array<string, string> key => label of assignedOperationVerticals(), in the standard order */
    public function operationVerticalOptions(): array
    {
        return array_intersect_key(self::OPERATION_VERTICALS, array_flip($this->assignedOperationVerticals()));
    }

    /** "Signage, Fixtures" — for display. */
    public function operationVerticalLabels(): ?string
    {
        $labels = $this->operationVerticalOptions();

        return $labels === [] ? null : implode(', ', $labels);
    }

    public function assignedTasks()
    {
        return $this->hasMany(DesignTask::class, 'designer_id');
    }

    public function createdTasks()
    {
        return $this->hasMany(DesignTask::class, 'assigned_by');
    }

    public function designerHead()
    {
        return $this->belongsTo(User::class, 'designer_head_id');
    }

    /**
     * A Designer the Admin has allowed to approve/decline Swap & Split requests
     * raised by teammates (see DesignTaskRequestService::guardApprover()).
     */
    public function isRequestApprover(): bool
    {
        return $this->role === 'designer' && $this->is_active && (bool) $this->can_approve_requests;
    }

    public function managedDesigners()
    {
        return $this->hasMany(User::class, 'designer_head_id');
    }
}
