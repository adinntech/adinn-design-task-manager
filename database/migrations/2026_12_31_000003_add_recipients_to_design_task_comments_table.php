<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: the Job Chat of the Operational Team, Operational Head, Printing Manager and Printers is kept in the
 * existing task chat (design_task_comments, context "operations_group"). Each of its messages stores who it was
 * sent to: a snapshot of each recipient's id, name and role at the time of sending. Existing rows keep NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_task_comments', function (Blueprint $table) {
            $table->json('recipients')->nullable()->after('context');
        });
    }

    public function down(): void
    {
        Schema::table('design_task_comments', function (Blueprint $table) {
            $table->dropColumn('recipients');
        });
    }
};
