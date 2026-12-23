<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** OCR-extracted Print Details table (one row per artwork), saved from the Designer's Operations tab. Additive, nullable. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('design_tasks', 'print_detail_rows')) {
            Schema::table('design_tasks', function (Blueprint $table) {
                $table->json('print_detail_rows')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('design_tasks', 'print_detail_rows')) {
            Schema::table('design_tasks', function (Blueprint $table) {
                $table->dropColumn('print_detail_rows');
            });
        }
    }
};
