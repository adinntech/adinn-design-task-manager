<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only. The Printing Manager picks the number of passes (3 or 4) with the machine; the
 * Printer Operators print with it. Existing allocations keep null (shown as "Not set").
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('printing_allocations') && ! Schema::hasColumn('printing_allocations', 'print_passes')) {
            Schema::table('printing_allocations', function (Blueprint $table) {
                $table->unsignedTinyInteger('print_passes')->nullable()->after('machine');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('printing_allocations', 'print_passes')) {
            Schema::table('printing_allocations', function (Blueprint $table) {
                $table->dropColumn('print_passes');
            });
        }
    }
};
