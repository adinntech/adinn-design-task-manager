<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operational Team -> Screen 03 (Submission Details & Creative Review), fields kept on the Print Job
 * (design_tasks) itself:
 *  - printing_method                   in_house | outsource, chosen by Operations before review starts
 *  - printing_method_set_by / _set_at  who chose it and when
 *  - flex_ready_deadline_initial_at    the Initial Flex Ready Deadline; written once, never changed
 *  - flex_ready_deadline_at            the current (final) deadline; revisions go through
 *                                      operations_deadline_histories with a reason
 *  - operations_rework_count           how many times the Designer resubmitted after a correction
 *
 * Additive and nullable (the count defaults to 0), so existing tickets are unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            if (! Schema::hasColumn('design_tasks', 'printing_method')) {
                $table->string('printing_method', 20)->nullable()->after('requested_delivery_at');
                $table->foreignId('printing_method_set_by')->nullable()->after('printing_method')->constrained('users')->nullOnDelete();
                $table->dateTime('printing_method_set_at')->nullable()->after('printing_method_set_by');
                $table->dateTime('flex_ready_deadline_initial_at')->nullable()->after('printing_method_set_at');
                $table->dateTime('flex_ready_deadline_at')->nullable()->after('flex_ready_deadline_initial_at');
                $table->unsignedSmallInteger('operations_rework_count')->default(0)->after('flex_ready_deadline_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            if (Schema::hasColumn('design_tasks', 'printing_method')) {
                $table->dropConstrainedForeignId('printing_method_set_by');
                $table->dropColumn(['printing_method', 'printing_method_set_at', 'flex_ready_deadline_initial_at', 'flex_ready_deadline_at', 'operations_rework_count']);
            }
        });
    }
};
