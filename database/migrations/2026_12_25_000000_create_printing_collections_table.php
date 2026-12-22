<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Collection entries of printed jobs, made by the Printer Operators and read by the Printing Manager and
 * the Operational Team. One new table; no existing table is changed.
 *
 * A job can have several entries (Partially Collected, then Fully Collected). An entry is saved when the
 * operator submits it, can be edited once, and is locked for good when confirmed (confirmed_at); only
 * confirmed entries are shown to anyone else. collected_at is the server time of the confirmation.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('printing_collections')) {
            Schema::create('printing_collections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('design_task_id')->constrained('design_tasks')->cascadeOnDelete();
                $table->string('vertical', 40)->nullable()->index(); // the job's vertical when the entry was made
                $table->string('employee_name', 120);
                $table->string('employee_id', 40);
                $table->string('status', 20); // partial | full
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('recorded_by_name', 191);
                $table->unsignedTinyInteger('edit_count')->default(0);
                $table->dateTime('confirmed_at')->nullable()->index();
                $table->dateTime('collected_at')->nullable()->index();
                $table->timestamps();
                $table->index(['recorded_by', 'confirmed_at']);
                $table->index(['design_task_id', 'status', 'confirmed_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('printing_collections');
    }
};
