<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The key a machine has in config/printing.php and in printing_allocations: it links the machine to its jobs, also after a rename. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('printing_machines', function (Blueprint $table) {
            $table->string('machine_key', 60)->nullable()->unique()->after('id');
        });
        foreach (config('printing.machines') as $key => $machine) {
            $id = DB::table('printing_machines')->where('name', $machine['name'])->whereNull('deleted_at')->min('id');
            if ($id) {
                DB::table('printing_machines')->where('id', $id)->update(['machine_key' => $key]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('printing_machines', fn (Blueprint $table) => $table->dropColumn('machine_key'));
    }
};
