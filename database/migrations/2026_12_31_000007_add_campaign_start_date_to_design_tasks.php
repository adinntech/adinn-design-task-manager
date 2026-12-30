<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The day the client's campaign starts, entered by the BD with the task. Null: tasks created before the field existed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_tasks', fn (Blueprint $table) => $table->date('campaign_start_date')->nullable()->after('due_at'));
    }

    public function down(): void
    {
        Schema::table('design_tasks', fn (Blueprint $table) => $table->dropColumn('campaign_start_date'));
    }
};
