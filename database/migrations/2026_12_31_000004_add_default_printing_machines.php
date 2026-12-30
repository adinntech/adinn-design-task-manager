<?php

use App\Models\DesignTask;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The machines already in use (config/printing.php) on Admin > Printing Module. The serial number is left empty for the admin to fill in. */
return new class extends Migration
{
    private const MODELS = ['grando_solvent' => 'CDK 512i-A', 'xenons_eco_solvent' => 'X3E-7703D', 'hp_latex_570' => 'HP Latex 570'];

    public function up(): void
    {
        foreach (config('printing.machines') as $key => $machine) {
            if (DB::table('printing_machines')->where('name', $machine['name'])->exists()) {
                continue;
            }
            DB::table('printing_machines')->insert([
                'name' => $machine['name'], 'model_name' => self::MODELS[$key] ?? '', 'serial_number' => '',
                'media_types' => json_encode(array_map(fn ($media) => DesignTask::mediaTypeLabelFor($media), $machine['media'])),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('printing_machines')->whereIn('name', array_column(config('printing.machines'), 'name'))->where('serial_number', '')->delete();
    }
};
