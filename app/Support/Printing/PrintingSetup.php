<?php

namespace App\Support\Printing;

use Illuminate\Support\Facades\Schema;

/** Whether the printing tables exist. Until the migration is run, the shared pages work as before. */
final class PrintingSetup
{
    private static ?bool $ready = null;

    private static ?bool $collections = null;

    /** The collection table, added after the others. */
    public static function collections(): bool
    {
        return self::$collections ??= self::ready() && Schema::hasTable('printing_collections');
    }

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('printing_shifts') && Schema::hasTable('printing_events') && Schema::hasTable('printing_allocations');
    }
}
