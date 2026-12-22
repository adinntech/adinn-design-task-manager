<?php

namespace Database\Seeders;

use App\Models\DesignTask;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * DEVELOPMENT / TESTING ONLY: four sample Incoming Submissions (DP-2026-0101 .. 0104) for the
 * Operational Team screen. Not registered in DatabaseSeeder; run it explicitly on a local or
 * scratch database:
 *
 *     php artisan db:seed --class=OperationsSampleSubmissionsSeeder
 *
 * It refuses to run in production. It creates no user accounts: the samples use the existing
 * BD and Designer users (Designers A-D in the reference map to the first designers by id).
 * Re-running updates the same four rows instead of adding more.
 */
class OperationsSampleSubmissionsSeeder extends Seeder
{
    private const SAMPLES = [
        ['DP-2026-0101', '22067841', 'Mall Front Signage', 'Client Alpha', 'signage', 'creative_adaptation', 'uv', 'Backlit Star Flex', 120, '2026-12-16 14:00', 'received'],
        ['DP-2026-0102', '22067842', 'Outdoor Hoarding', 'Client Beta', 'outdoor', 'creative_adaptation', 'solvent_backlit', 'Backlit Flex', 240, '2026-12-16 17:00', 'under_review'],
        ['DP-2026-0103', '22067843', 'Event Backdrop', 'Client Gamma', 'events_activations', 'element_design_with_creative', 'solvent_vinyl', 'Vinyl', 180, '2026-12-17 13:00', 'correction_required'],
        ['DP-2026-0104', '22067844', 'Storefront Branding', 'Client Delta', 'signage', 'creative_adaptation', 'solvent_nonlit', 'Frontlit Flex', 500, '2026-12-17 17:00', 'approved'],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('OperationsSampleSubmissionsSeeder is for development/testing only.');
        }

        $bd = User::query()->where('role', 'bd')->orderBy('id')->first();
        $designers = User::query()->where('role', 'designer')->orderBy('id')->limit(4)->get();

        if (! $bd || $designers->isEmpty()) {
            throw new RuntimeException('Needs at least one BD and one Designer user (none are created here).');
        }

        foreach (self::SAMPLES as $i => [$printJobId, $zoho, $name, $client, $vertical, $nature, $printType, $material, $sqFt, $delivery, $stage]) {
            $designer = $designers[$i % $designers->count()];
            $handedOver = Carbon::parse('2026-12-15 10:00')->addHours($i);

            DesignTask::query()->updateOrCreate(['task_id' => $printJobId], [
                'assigned_at' => $handedOver->copy()->subDays(3),
                'assigned_by' => $bd->id,
                'task_name' => $name,
                'vertical' => $vertical,
                'task_nature' => $nature,
                'party_type' => 'client',
                'party_name' => $client,
                'contact_person' => 'Sample Contact',
                'mobile_number' => '9000000000',
                'zoho_project_number' => $zoho,
                'priority' => 'medium',
                'due_at' => $handedOver->copy()->addDays(2),
                'designer_id' => $designer->id,
                'total_creatives' => 1,
                'status' => 'completed',
                'requirements' => ['sample' => true],
                'operations_status' => $stage,
                'operations_team' => match ($vertical) {
                    'signage' => 'signage',
                    'events_activations' => 'events',
                    default => 'outdoor',
                },
                'operations_handed_over_at' => $handedOver,
                'operations_handed_over_by' => $designer->id,
                'print_type' => $printType,
                'print_material' => $material,
                'print_sq_ft' => $sqFt,
                'requested_delivery_at' => Carbon::parse($delivery),
            ]);
        }

        $this->command?->info('Seeded '.count(self::SAMPLES).' sample Incoming Submissions (DP-2026-0101..0104).');
    }
}
