<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operational Team -> Job Review (Overview / Review / History) and Outsource Details. Additive only:
 * new nullable columns and one new table; nothing existing is changed or removed.
 *
 *  operations_review_items        reason_key + voice_* : the reason picked for a failed checklist item
 *                                 and its optional voice remark (the text remark stays in `instruction`,
 *                                 the reason label in `issue`)
 *  operations_correction_remarks  reason_key + voice_* : copied from the failed item when the grouped
 *                                 correction request is sent to the Designer
 *  operations_review_cycles       approved_version : the creative version that was approved, so the
 *                                 print queue and the outsource task always point at the approved file
 *  operations_outsource_jobs      one row per outsourced Print Job (unique design_task_id, so a job
 *                                 can never get two outsource tasks)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations_review_items', function (Blueprint $table) {
            if (! Schema::hasColumn('operations_review_items', 'reason_key')) {
                $table->string('reason_key', 60)->nullable()->after('result');
                $table->string('voice_path', 500)->nullable()->after('instruction');
                $table->string('voice_mime', 100)->nullable()->after('voice_path');
                $table->unsignedInteger('voice_size')->nullable()->after('voice_mime');
            }
        });

        Schema::table('operations_correction_remarks', function (Blueprint $table) {
            if (! Schema::hasColumn('operations_correction_remarks', 'reason_key')) {
                $table->string('reason_key', 60)->nullable()->after('item_label');
                $table->string('voice_path', 500)->nullable()->after('instruction');
                $table->string('voice_mime', 100)->nullable()->after('voice_path');
            }
        });

        Schema::table('operations_review_cycles', function (Blueprint $table) {
            if (! Schema::hasColumn('operations_review_cycles', 'approved_version')) {
                $table->unsignedSmallInteger('approved_version')->nullable()->after('verified_at');
            }
        });

        if (! Schema::hasTable('operations_outsource_jobs')) {
            Schema::create('operations_outsource_jobs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('design_task_id')->unique()->constrained('design_tasks')->cascadeOnDelete();
                $table->foreignId('review_cycle_id')->nullable()->constrained('operations_review_cycles')->nullOnDelete();
                $table->string('outsource_reason', 40);
                $table->string('media_type', 40);
                $table->decimal('square_feet', 12, 2);
                $table->string('vendor_name', 191);
                $table->string('vendor_contact', 191)->nullable();
                $table->text('vendor_address')->nullable();
                $table->text('vendor_info')->nullable();
                $table->json('vendor_attachments')->nullable();
                $table->string('zoho_url', 1000)->nullable();
                $table->json('zoho_po_document')->nullable();
                // {source: creative|upload, index?, name, path, disk, size, version}
                $table->json('design_file');
                // outsource_pending (sent to the Printing Head)
                $table->string('status', 30)->default('outsource_pending');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('confirmed_at');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('operations_outsource_jobs');

        Schema::table('operations_review_cycles', function (Blueprint $table) {
            if (Schema::hasColumn('operations_review_cycles', 'approved_version')) {
                $table->dropColumn('approved_version');
            }
        });

        Schema::table('operations_correction_remarks', function (Blueprint $table) {
            if (Schema::hasColumn('operations_correction_remarks', 'reason_key')) {
                $table->dropColumn(['reason_key', 'voice_path', 'voice_mime']);
            }
        });

        Schema::table('operations_review_items', function (Blueprint $table) {
            if (Schema::hasColumn('operations_review_items', 'reason_key')) {
                $table->dropColumn(['reason_key', 'voice_path', 'voice_mime', 'voice_size']);
            }
        });
    }
};
