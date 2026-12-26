<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fields filled in on the Prepare Printing File stage, before the Operations handover.
 * Additive only: existing tickets (including ones already with Operations) keep null.
 * WeTransfer links reuse the existing `wetransfer_links` column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            $table->string('operations_team', 40)->nullable();
            $table->json('printing_attachments')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            $table->dropColumn(['operations_team', 'printing_attachments']);
        });
    }
};
