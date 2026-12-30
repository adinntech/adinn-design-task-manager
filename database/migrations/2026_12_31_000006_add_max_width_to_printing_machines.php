<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The widest print a machine takes, in feet. The machines already in use get theirs from config/printing.php. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('printing_machines', function (Blueprint $table) {
            $table->decimal('max_width_ft', 6, 2)->nullable()->after('serial_number');
        });
        foreach (config('printing.machines') as $key => $machine) {
            DB::table('printing_machines')->where('machine_key', $key)->update(['max_width_ft' => $machine['max_width_ft']]);
        }
    }

    public function down(): void
    {
        Schema::table('printing_machines', fn (Blueprint $table) => $table->dropColumn('max_width_ft'));
    }
};
