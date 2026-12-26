<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Default collector of a vertical's printed jobs (Employee ID and Name), set by the Operational Team. */
class OperationsVerticalCollector extends Model
{
    protected $fillable = ['vertical', 'employee_id', 'employee_name', 'updated_by'];

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
