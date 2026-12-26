<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: a new table only. In-house Projects: when BD checks the printing files a Designer sent (Review) and
 * returns the job for rework, every failed checklist item is saved here with its Issue and Correction (as in the
 * Operations review). Rows are never changed or deleted; resolved_at is set when the Designer moves the job to BD
 * again. review_no counts BD's reviews of the job (1, 2, ...).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inhouse_review_remarks')) {
            return;
        }

        Schema::create('inhouse_review_remarks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('design_task_id')->constrained('design_tasks');
            $table->unsignedInteger('review_no');
            $table->string('stage_key', 50);
            $table->string('item_key', 80);
            $table->string('item_label', 255);
            $table->text('issue');
            $table->text('instruction');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->index(['design_task_id', 'review_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inhouse_review_remarks');
    }
};
