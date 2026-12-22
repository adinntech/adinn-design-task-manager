<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Printing Manager / Printer Operator. Three new tables; no existing table is changed.
 *  - printing_allocations: the machine and production state of an In-house job (one row per job)
 *  - printing_events: append-only audit and production history (also route and schedule changes)
 *  - printing_shifts: Printer 1 / Printer 2 timings, one row per weekday or per special date
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('printing_allocations')) {
            Schema::create('printing_allocations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('design_task_id')->unique()->constrained('design_tasks')->cascadeOnDelete();
                $table->string('machine', 40)->index();
                $table->string('status', 20)->default('ready')->index(); // ready | printing | stopped | completed | cancelled
                $table->decimal('planned_sq_ft', 12, 2)->nullable();
                $table->foreignId('allocated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('allocated_at')->index();
                $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('started_at')->nullable();
                $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('completed_at')->nullable()->index();
                $table->unsignedInteger('printed_quantity')->nullable();
                $table->decimal('printed_sq_ft', 12, 2)->nullable();
                $table->text('completion_remarks')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('printing_events')) {
            Schema::create('printing_events', function (Blueprint $table) {
                $table->id();
                // Empty for schedule changes. The IDs are copied so a record always names its job.
                $table->foreignId('design_task_id')->nullable()->constrained('design_tasks')->nullOnDelete();
                $table->string('print_id', 60)->nullable();
                $table->string('task_ref', 60)->nullable();
                $table->string('action', 40);
                $table->string('machine', 40)->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('user_name')->nullable();
                $table->string('user_role', 30)->nullable();
                $table->text('previous_value')->nullable();
                $table->text('new_value')->nullable();
                $table->text('reason')->nullable();
                $table->dateTime('created_at');
                $table->index(['design_task_id', 'id']);
                $table->index(['action', 'created_at']);
            });
        }

        if (! Schema::hasTable('printing_shifts')) {
            Schema::create('printing_shifts', function (Blueprint $table) {
                $table->id();
                $table->string('day', 10); // mon..sun, or a date (Y-m-d) for a special day
                $table->unsignedTinyInteger('printer_no'); // 1 | 2
                $table->date('effective_from'); // a weekly change applies from this date; past dates keep the earlier row
                $table->boolean('is_closed')->default(false);
                $table->time('start_time')->nullable();
                $table->time('end_time')->nullable(); // earlier than start_time: ends the next day
                $table->string('note', 191)->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['day', 'printer_no', 'effective_from']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('printing_shifts');
        Schema::dropIfExists('printing_events');
        Schema::dropIfExists('printing_allocations');
    }
};
