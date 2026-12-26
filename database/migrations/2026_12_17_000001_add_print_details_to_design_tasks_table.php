<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Print details the Designer gives when moving a ticket to Operations (Prepare Printing File tab),
 * shown on the Operational Team's Incoming Submissions screen:
 *  - print_type            key of DesignTask::PRINT_TYPES
 *  - print_material        free text, e.g. "Backlit Star Flex"
 *  - print_sq_ft           total area in square feet
 *  - requested_delivery_at when the Designer asks for the print to be delivered
 *
 * Additive and nullable: tickets handed over before this change keep null and show "—".
 * The indexes serve the Incoming Submissions filters (vertical scope + status, print type,
 * submission date = operations_handed_over_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            if (! Schema::hasColumn('design_tasks', 'print_type')) {
                $table->string('print_type', 60)->nullable()->after('operations_team');
                $table->string('print_material', 120)->nullable()->after('print_type');
                $table->decimal('print_sq_ft', 10, 2)->nullable()->after('print_material');
                $table->dateTime('requested_delivery_at')->nullable()->after('print_sq_ft');

                $table->index('print_type', 'design_tasks_print_type_index');
                $table->index(['vertical', 'operations_status'], 'design_tasks_vertical_ops_status_index');
                $table->index('operations_handed_over_at', 'design_tasks_ops_handed_over_at_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            if (Schema::hasColumn('design_tasks', 'print_type')) {
                $table->dropIndex('design_tasks_print_type_index');
                $table->dropIndex('design_tasks_vertical_ops_status_index');
                $table->dropIndex('design_tasks_ops_handed_over_at_index');
                $table->dropColumn(['print_type', 'print_material', 'print_sq_ft', 'requested_delivery_at']);
            }
        });
    }
};
