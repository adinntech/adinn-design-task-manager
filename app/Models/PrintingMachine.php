<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A machine registered on Admin > Printing Module. Machine allocation still reads config/printing.php
 * (MachineCatalog), not this table; machine_key links a machine to its entry there and so to its jobs.
 */
class PrintingMachine extends Model
{
    use SoftDeletes;

    protected $fillable = ['name', 'model_name', 'serial_number', 'max_width_ft', 'media_types', 'sq_ft_per_hour', 'created_by'];

    protected $casts = ['media_types' => 'array', 'max_width_ft' => 'float', 'sq_ft_per_hour' => 'float'];

    /** What the flow chart needs. */
    public function toNode(): array
    {
        return $this->only(['id', 'name', 'model_name', 'serial_number', 'max_width_ft', 'media_types', 'sq_ft_per_hour']);
    }
}
