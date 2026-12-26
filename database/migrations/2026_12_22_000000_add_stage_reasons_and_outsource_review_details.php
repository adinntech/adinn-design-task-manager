<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operational Team -> six-stage Job Review with the Production Method chosen at Start Review.
 * Additive only: no table or column is dropped and no existing value is changed.
 *
 *  operations_review_stages   reasons : the reasons selected for the stage (the failed items' reasons
 *                             plus any extra stage reason the reviewer added)
 *  operations_outsource_jobs  the outsource details are now entered at Start Review and confirmed at
 *                             final approval, so the row exists before approval:
 *                             - vendor_name and confirmed_at become nullable (Vendor Name is optional;
 *                               confirmed_at is set at final approval)
 *                             - approved_by: the Operations user who approved the job
 *                             - updated_by: the last user who changed the details
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations_review_stages', function (Blueprint $table) {
            if (! Schema::hasColumn('operations_review_stages', 'reasons')) {
                $table->json('reasons')->nullable()->after('result');
            }
        });

        Schema::table('operations_outsource_jobs', function (Blueprint $table) {
            $table->string('vendor_name', 191)->nullable()->change();
            $table->dateTime('confirmed_at')->nullable()->change();

            if (! Schema::hasColumn('operations_outsource_jobs', 'approved_by')) {
                $table->foreignId('approved_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->after('approved_by')->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('operations_outsource_jobs', function (Blueprint $table) {
            if (Schema::hasColumn('operations_outsource_jobs', 'approved_by')) {
                $table->dropConstrainedForeignId('updated_by');
                $table->dropConstrainedForeignId('approved_by');
            }
        });

        Schema::table('operations_review_stages', function (Blueprint $table) {
            if (Schema::hasColumn('operations_review_stages', 'reasons')) {
                $table->dropColumn('reasons');
            }
        });
    }
};
