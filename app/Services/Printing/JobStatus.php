<?php

namespace App\Services\Printing;

use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Support\Printing\PrintingSetup;

/**
 * The one status of a printing job as the Printing Manager sees it (calendar chips, summary cards,
 * job popup), each with its fixed colour, worked out only from what was recorded:
 *  Machine Not Allocated (no machine) grey, Allocated (machine allocated, waiting or printing) blue,
 *  Printed green, Partially Collected orange, Fully Collected green, On Hold amber, Rejected dark red.
 */
class JobStatus
{
    public const ALL = [
        'yet_to_print' => ['label' => 'Machine Not Allocated', 'tone' => 'pm-grey'],
        'allocated' => ['label' => 'Allocated', 'tone' => 'pm-blue'],
        'printed' => ['label' => 'Printed', 'tone' => 'pm-green'],
        'partial' => ['label' => 'Partially Collected', 'tone' => 'pm-orange'],
        'full' => ['label' => 'Fully Collected', 'tone' => 'pm-green'],
        'on_hold' => ['label' => 'On Hold', 'tone' => 'pm-amber'],
        'rejected' => ['label' => 'Rejected', 'tone' => 'pm-darkred'],
    ];

    /** Tones of the calendar's summary cards (PRINT_STATUSES keys) for the Printing Manager. */
    public const CARD_TONES = ['yet_to_print' => 'pm-grey', 'printed' => 'pm-green', 'collected' => 'pm-green'];

    /** Printing Operator's words: the job is handed over (to the Operational Team's person), not "collected". */
    public const HANDOVER_WORDS = [
        'Partially / Fully Collected' => 'Partially / Fully Handed Over', 'Partially Collected' => 'Partially Handed Over',
        'Fully Collected' => 'Fully Handed Over', 'Print File Collected' => 'Print File Handed Over', 'Not collected yet' => 'Not handed over yet',
    ];

    public static function handover(string $text): string
    {
        return strtr($text, self::HANDOVER_WORDS);
    }

    /** The status with the Printing Operator's label. */
    public static function forOperator(array $status): array
    {
        return ['label' => self::handover($status['label'])] + $status;
    }

    /** @return array{key: string, label: string, tone: string} */
    public static function of(DesignTask $task, ?PrintingAllocation $allocation): array
    {
        $key = match (true) {
            $task->isRejectedByHead() => 'rejected',
            $task->isHeldByHead() => 'on_hold',
            $allocation === null => 'yet_to_print',
            in_array($allocation->status, PrintingAllocation::OPEN, true) => 'allocated',
            $allocation->stage() === 'collected' => 'full',
            PrintingSetup::collections() && $allocation->collections->isNotEmpty() => 'partial',
            default => 'printed',
        };

        return ['key' => $key] + self::ALL[$key];
    }
}
