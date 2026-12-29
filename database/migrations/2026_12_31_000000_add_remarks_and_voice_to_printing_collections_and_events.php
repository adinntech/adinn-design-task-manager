<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Printing Operator handover: one optional remark (text) and one optional voice note per handover entry,
 * and an optional voice note on a pause (the `stopped` printing event, e.g. a shift-over handover).
 * The audio itself is on the private disk; only its reference is stored here.
 *
 * Additive only: nullable columns, no data is changed. down() drops only these columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('printing_collections', function (Blueprint $table) {
            $table->text('remarks')->nullable()->after('collected_items');
            $table->string('voice_path', 500)->nullable()->after('remarks');
            $table->string('voice_mime', 100)->nullable()->after('voice_path');
            $table->unsignedInteger('voice_size')->nullable()->after('voice_mime');
        });
        Schema::table('printing_events', function (Blueprint $table) {
            $table->string('voice_path', 500)->nullable()->after('reason');
            $table->string('voice_mime', 100)->nullable()->after('voice_path');
            $table->unsignedInteger('voice_size')->nullable()->after('voice_mime');
        });
    }

    public function down(): void
    {
        Schema::table('printing_collections', function (Blueprint $table) {
            $table->dropColumn(['remarks', 'voice_path', 'voice_mime', 'voice_size']);
        });
        Schema::table('printing_events', function (Blueprint $table) {
            $table->dropColumn(['voice_path', 'voice_mime', 'voice_size']);
        });
    }
};
