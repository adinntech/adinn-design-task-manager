<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive and nullable. The Print Details rows (extracted from the Designer's printing file) that one
 * collection entry collected: [{row, file_name, print_type, sq_ft}], the row being its index in
 * design_tasks.print_detail_rows. Null for entries made before the checklist (or jobs without rows).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('printing_collections', 'collected_items')) {
            Schema::table('printing_collections', function (Blueprint $table) {
                $table->json('collected_items')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('printing_collections', 'collected_items')) {
            Schema::table('printing_collections', function (Blueprint $table) {
                $table->dropColumn('collected_items');
            });
        }
    }
};
