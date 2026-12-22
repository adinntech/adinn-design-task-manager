<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Job Review tab: one remark and one optional voice recording per review stage.
 *
 * The existing tables already hold the rest: operations_review_cycles (the review), operations_review_stages
 * (stage status and the remark text in `remarks`), operations_review_items (Passed / Failed / Not checked per
 * checklist item, with its failure reason in `reason_key`). This adds who wrote the remark and when, and the
 * stage's voice file reference (the audio itself is on the private disk, never in the database).
 *
 * Additive only: nullable columns, no data is changed. down() drops only these columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations_review_stages', function (Blueprint $table) {
            $table->foreignId('remarks_by')->nullable()->after('remarks')->constrained('users')->nullOnDelete();
            $table->dateTime('remarks_at')->nullable()->after('remarks_by');
            $table->string('voice_path', 500)->nullable()->after('remarks_at');
            $table->string('voice_mime', 100)->nullable()->after('voice_path');
            $table->unsignedInteger('voice_size')->nullable()->after('voice_mime');
            $table->foreignId('voice_by')->nullable()->after('voice_size')->constrained('users')->nullOnDelete();
            $table->dateTime('voice_at')->nullable()->after('voice_by');
            $table->index(['review_cycle_id', 'result'], 'ops_review_stages_cycle_result_index');
        });
    }

    public function down(): void
    {
        Schema::table('operations_review_stages', function (Blueprint $table) {
            $table->dropIndex('ops_review_stages_cycle_result_index');
            $table->dropConstrainedForeignId('remarks_by');
            $table->dropConstrainedForeignId('voice_by');
            $table->dropColumn(['remarks_at', 'voice_path', 'voice_mime', 'voice_size', 'voice_at']);
        });
    }
};
