<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: how far each Operational Team / Operational Head / Printing Manager / Printer user has read a job's chat
 * (the task chat), for the unread count on the chat button. BD and Designer keep their existing unread count
 * (CommentReadStateService). One row per user and job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_task_chat_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('design_task_id')->constrained('design_tasks')->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_comment_id')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'design_task_id'], 'design_task_chat_reads_user_task_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('design_task_chat_reads');
    }
};
