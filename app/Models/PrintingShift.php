<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Timing of Printing Operator 1 or Printing Operator 2 on a weekday (mon..sun) or on one special date. See ShiftScheduleService. */
class PrintingShift extends Model
{
    protected $fillable = ['day', 'printer_no', 'effective_from', 'is_closed', 'start_time', 'end_time', 'note', 'updated_by'];

    protected function casts(): array
    {
        return ['is_closed' => 'boolean', 'printer_no' => 'integer'];
    }
}
