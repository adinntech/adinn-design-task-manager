<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: BD can send an Operation Rework back to the Designer. Each submission of a round is its own row (attempt
 * 1, 2, ...), so what BD returned, and why, is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations_rework_submissions', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempt')->default(1)->after('rework_no');
            $table->foreignId('returned_by')->nullable()->after('verified_at')->constrained('users')->nullOnDelete();
            $table->dateTime('returned_at')->nullable()->after('returned_by');
            $table->text('return_reason')->nullable()->after('returned_at');
            // The new index comes first: the foreign key on review_cycle_id always needs one.
            $table->unique(['review_cycle_id', 'attempt'], 'ops_rework_sub_cycle_attempt_unique');
        });
        Schema::table('operations_rework_submissions', fn (Blueprint $table) => $table->dropUnique(['review_cycle_id']));
    }

    /** Fails while a round has more than one submission: they cannot be kept under the old unique index. */
    public function down(): void
    {
        Schema::table('operations_rework_submissions', fn (Blueprint $table) => $table->unique('review_cycle_id'));
        Schema::table('operations_rework_submissions', function (Blueprint $table) {
            $table->dropUnique('ops_rework_sub_cycle_attempt_unique');
            $table->dropConstrainedForeignId('returned_by');
            $table->dropColumn(['attempt', 'returned_at', 'return_reason']);
        });
    }
};
