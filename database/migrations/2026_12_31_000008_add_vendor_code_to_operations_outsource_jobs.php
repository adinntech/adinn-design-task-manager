<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Vendor Code of an outsource job: the jobs given to the same vendor are found by it. Null: jobs saved before the field existed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations_outsource_jobs', fn (Blueprint $table) => $table->string('vendor_code', 30)->nullable()->index()->after('square_feet'));
    }

    public function down(): void
    {
        Schema::table('operations_outsource_jobs', function (Blueprint $table) {
            $table->dropIndex(['vendor_code']);
            $table->dropColumn('vendor_code');
        });
    }
};
