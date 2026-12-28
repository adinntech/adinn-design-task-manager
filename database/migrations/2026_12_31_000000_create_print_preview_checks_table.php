<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: a new table only. Prepare Printing File compares the picture of every artwork in the printing files with
 * the task's Progress Update pictures. One row per artwork: the automatic result and what the Designer decided.
 * item_key is made from the stored file and the artwork's place in it, so a replaced file is always checked anew.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('print_preview_checks')) {
            return;
        }

        Schema::create('print_preview_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('design_task_id')->constrained('design_tasks')->cascadeOnDelete();
            $table->char('item_key', 40);
            $table->char('candidates_key', 40)->nullable(); // the Progress Update files it was compared with
            $table->string('status', 20); // matched, mismatch, missing, review
            $table->unsignedTinyInteger('likeness')->nullable(); // percent, of the shown candidate
            $table->string('candidate_key', 40)->nullable();
            $table->string('candidate_name')->nullable();
            $table->string('candidate_reference')->nullable();
            $table->string('reason', 500)->default('');
            $table->string('decision', 20)->nullable(); // confirmed, acknowledged
            $table->string('decision_reason', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['design_task_id', 'item_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_preview_checks');
    }
};
