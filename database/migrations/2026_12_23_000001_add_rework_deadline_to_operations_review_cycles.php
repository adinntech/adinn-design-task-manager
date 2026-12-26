<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only. Return to Correction asks the Rework Deadline (by when the Designer must resubmit)
 * instead of In-house / Outsource, and keeps the WeTransfer links Operations reviewed in that round
 * so a resubmission can show them apart from the new links. Existing rows keep null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations_review_cycles', function (Blueprint $table) {
            if (! Schema::hasColumn('operations_review_cycles', 'rework_deadline_at')) {
                $table->dateTime('rework_deadline_at')->nullable()->after('correction_requested_at');
            }
            if (! Schema::hasColumn('operations_review_cycles', 'reviewed_links')) {
                $table->json('reviewed_links')->nullable()->after('rework_deadline_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('operations_review_cycles', function (Blueprint $table) {
            foreach (['reviewed_links', 'rework_deadline_at'] as $column) {
                if (Schema::hasColumn('operations_review_cycles', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
