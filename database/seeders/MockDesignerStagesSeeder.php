<?php

namespace Database\Seeders;

use App\Models\DesignTask;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * DEVELOPMENT / TESTING ONLY: for every Operations vertical, tasks from Demo BD (bd@adinn.com) to the
 * designer srbedev@adinn.co.in in two stages: Waiting for BD confirmation and Prepare Printing File.
 *
 * Tagged task_id "SRB-MOCK-xxx", apart from the other mock seeders. Tasks that exist are left as they are,
 * so it can be run again without losing what was done with them:
 *   php artisan db:seed --class=MockDesignerStagesSeeder
 */
class MockDesignerStagesSeeder extends Seeder
{
    /** vertical => [nature, client, waiting for BD (2), prepare printing file (2)] */
    private const JOBS = [
        'outdoor' => ['new_creative_design', 'Kalyan Jewellers', ['Highway Unipole Creative', 'Metro Pillar Wrap'], ['Bus Shelter Backlit', 'Flyover Hoarding Print']],
        'roadshow' => ['new_creative_design', 'TVS Motors', ['Van Side Panel Design', 'LED Truck Creative'], ['Roadshow Van Wrap Print', 'Mini Truck Branding']],
        'fixtures' => ['design_with_creative', 'Reliance Trends', ['Gondola Header Design', 'Endcap Display Design'], ['Wall Bay Panel Print', 'Counter Fixture Wrap']],
        'signage' => ['creative_adaptation', 'Saravana Stores', ['Glow Sign Face Design', 'Pylon Sign Resize'], ['Fascia Board Print', 'Wayfinding Sign Set']],
        'pop_offsets' => ['creative_design', 'Aachi Masala', ['Dangler Set Design', 'Shelf Strip Design'], ['Counter Standee Print', 'Floor Graphic Print']],
        'events_activations' => ['element_design_with_creative', 'Hyundai', ['Launch Backdrop Design', 'Photo Booth Design'], ['Stage Backdrop Print', 'Entrance Arch Print']],
        'media' => ['own_creative', 'Bata', ['Theatre Slide Creative', 'Bus Panel Creative'], ['Bus Back Panel Print', 'Mall Media Print']],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('MockDesignerStagesSeeder is for development/testing only.');
        }

        $bd = User::where('email', 'bd@adinn.com')->where('role', 'bd')->first();
        $designer = User::where('email', 'srbedev@adinn.co.in')->where('role', 'designer')->first();
        if (! $bd || ! $designer) {
            throw new RuntimeException('Needs the users bd@adinn.com (BD) and srbedev@adinn.co.in (designer).');
        }

        $n = $created = 0;
        DB::transaction(function () use ($bd, $designer, &$n, &$created) {
            foreach (self::JOBS as $vertical => [$nature, $client, $waiting, $prepare]) {
                foreach ([...$waiting, ...$prepare] as $k => $name) {
                    $created += (int) $this->task(++$n, $bd, $designer, $vertical, $nature, $client, $name, $k >= count($waiting));
                }
            }
        });

        $this->command?->info("{$created} of {$n} mock tasks created for {$designer->email}.");
    }

    private function task(int $n, User $bd, User $designer, string $vertical, string $nature, string $client, string $name, bool $printing): bool
    {
        $ref = 'SRB-MOCK-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT);
        if (DB::table('design_tasks')->where('task_id', $ref)->exists()) {
            return false;
        }

        $assigned = now()->subDays(4 + $n % 3)->setTime(10, $n);
        $submitted = $assigned->copy()->addDays(2)->setTime(16, $n);
        $rated = $submitted->copy()->addDay()->setTime(11, $n);
        $total = 2 + $n % 4;

        // Model::create runs the casts (JSON columns) that DB::table() would skip.
        $id = DesignTask::query()->create([
            'task_id' => $ref,
            'assigned_at' => $assigned,
            'assigned_by' => $bd->id,
            'task_name' => '[MOCK] '.$name,
            'zoho_project_number' => 'ZP-SRB-'.(3000 + $n),
            'vertical' => $vertical,
            'task_nature' => $nature,
            'task_category' => 'client',
            'party_type' => 'client',
            'party_name' => $client,
            'contact_person' => 'Mock Contact '.$n,
            'mobile_number' => '9840100'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'priority' => ['low', 'medium', 'high', 'urgent'][$n % 4],
            'due_at' => now()->addDays(1 + $n % 5)->setTime(18, 0),
            'designer_id' => $designer->id,
            'total_creatives' => $total,
            'status' => $printing ? DesignTask::STATUS_PREPARE_PRINTING_FILE : 'waiting_confirmation',
            'requirements' => ['brief' => 'Mock job. Not real client data.'],
        ])->id;
        DB::table('design_tasks')->where('id', $id)->update(['created_at' => $assigned, 'updated_at' => $printing ? $rated : $submitted]);

        $steps = [
            [null, 'assigned_tasks', $bd, 'task_assigned', $assigned],
            ['assigned_tasks', 'review_analysis', $designer, 'kanban_drag', $assigned->copy()->addHour()],
            ['review_analysis', 'yet_to_start', $designer, 'kanban_drag', $assigned->copy()->addHours(3)],
            ['yet_to_start', 'in_progress', $designer, 'kanban_drag', $assigned->copy()->addDay()],
            ['in_progress', 'waiting_confirmation', $designer, 'progress_completed', $submitted],
        ];
        if ($printing) {
            $steps[] = ['waiting_confirmation', DesignTask::STATUS_PREPARE_PRINTING_FILE, $bd, 'bd_move_to_prepare_printing_file', $rated];
        }
        foreach ($steps as [$from, $to, $by, $source, $at]) {
            $this->insert('design_task_status_histories', $id, $at, ['from_status' => $from, 'to_status' => $to, 'changed_by' => $by->id, 'change_source' => $source, 'note' => 'Mock data.']);
        }

        // All creatives submitted: BD can only complete a task that stands at 100%.
        $this->insert('design_task_eod_records', $id, $submitted, [
            'designer_id' => $designer->id, 'update_type' => 'progress', 'completed_count' => $total, 'total_creatives_snapshot' => $total,
            'cumulative_completed' => $total, 'remaining_creatives' => 0, 'rework_count_snapshot' => 0, 'submitted_at' => $submitted,
        ]);

        if ($printing) {
            $this->insert('design_task_bd_reviews', $id, $rated, [
                'submitted_by' => $bd->id, 'action' => 'completed', 'number_of_creatives' => $total, 'comment' => 'Mock: approved, prepare the printing file.',
                'designer_attitude' => 4.5, 'design_satisfaction' => 4.5, 'rework_iteration' => 4.5, 'meeting_deadline' => 4.5, 'client_satisfaction' => 4.5, 'overall_rating' => 4.5,
            ]);
        }

        return true;
    }

    private function insert(string $table, int $taskId, Carbon $at, array $row): void
    {
        DB::table($table)->insert($row + ['design_task_id' => $taskId, 'created_at' => $at, 'updated_at' => $at]);
    }
}
