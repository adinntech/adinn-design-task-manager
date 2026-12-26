<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Outsource deadline: required for every new outsource job (older rows keep it empty). */
    public function up(): void
    {
        Schema::table('operations_outsource_jobs', function (Blueprint $table) {
            $table->timestamp('outsource_deadline_at')->nullable()->after('confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('operations_outsource_jobs', function (Blueprint $table) {
            $table->dropColumn('outsource_deadline_at');
        });
    }
};
