<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Designer module -> six-stage verification before "Move to Operations". New tables only; nothing
 * existing is changed, and existing tickets simply have no rows (every stage starts grey).
 *
 *  designer_handover_stages  one row per ticket and stage: visited_at (blue), the saved status
 *                            (open | verified | not_verified) and who saved it and when
 *  designer_handover_items   the explicit result of one checklist item (verified | not_verified).
 *                            An item that was never marked has no row, so nothing is ever
 *                            verified by default.
 *
 * This is separate from the seven-stage Operations review (operations_review_* tables).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('designer_handover_stages')) {
            Schema::create('designer_handover_stages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('design_task_id')->constrained('design_tasks')->cascadeOnDelete();
                $table->string('stage_key', 40);
                $table->string('status', 20)->default('open');
                $table->dateTime('visited_at')->nullable();
                $table->dateTime('saved_at')->nullable();
                $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['design_task_id', 'stage_key'], 'dh_stages_task_stage_unique');
            });
        }

        if (! Schema::hasTable('designer_handover_items')) {
            Schema::create('designer_handover_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('design_task_id')->constrained('design_tasks')->cascadeOnDelete();
                $table->string('stage_key', 40);
                $table->string('item_key', 60);
                $table->string('result', 20);
                $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('checked_at')->nullable();
                $table->timestamps();

                $table->unique(['design_task_id', 'item_key'], 'dh_items_task_item_unique');
                $table->index(['design_task_id', 'stage_key'], 'dh_items_task_stage_index');
            });
        }
    }

    public function down(): void
    {
        // Only the tables created above.
        Schema::dropIfExists('designer_handover_items');
        Schema::dropIfExists('designer_handover_stages');
    }
};
