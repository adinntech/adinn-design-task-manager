<?php

namespace Database\Seeders;

use App\Models\DesignTask;
use App\Models\OperationsReviewCycle;
use App\Models\PrintingAllocation;
use App\Models\PrintingCollection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * DEVELOPMENT / TESTING ONLY: approved In-house jobs with a fixed deadline, spread from four weeks back to
 * five weeks ahead of today, so the production calendars have finished, late, running, planned, held and
 * aborted jobs and a few busy days. Adds to MockOperationsPrintingSeeder; touches only its own "MOCK-C..." jobs:
 *   php artisan db:seed --class=MockCalendarSeeder
 *   MOCK_CLEAN=1 php artisan db:seed --class=MockCalendarSeeder   (remove only)
 */
class MockCalendarSeeder extends Seeder
{
    /** [vertical, Operations team, name, client, print type, material, sq ft] */
    private const JOBS = [
        ['outdoor', 'outdoor', 'Highway Hoarding', 'Pothys', 'solvent_backlit', 'Backlit Flex', 480],
        ['signage', 'signage', 'Store Front Sign', 'Lenskart', 'solvent_backlit', 'Backlit Flex', 96],
        ['roadshow', 'roadshow', 'Campaign Van Branding', 'Sakthi Masala', 'solvent_vinyl', 'Vinyl', 180],
        ['media', 'media', 'Metro Pillar Wrap', 'Poorvika Mobiles', 'solvent_nonlit', 'Frontlit Flex', 240],
        ['fixtures', 'fixtures', 'Shelf Header Panel', 'Naturals Salon', 'uv', 'Frontlit Flex', 60],
        ['events_activations', 'events', 'Expo Stall Backdrop', 'Royal Enfield', 'solvent_nonlit', 'Nonlit Blackback Flex', 300],
        ['pop_offsets', 'pop_offsets', 'Festive Offer Danglers', 'Milky Mist', 'uv', 'Matt Finish Vinyl', 45],
        ['outdoor', 'outdoor', 'Bridge Panel', 'GRT Jewellers', 'solvent_backlit', 'Backlit Flex', 400],
        ['signage', 'signage', 'Lobby Name Board', 'Apollo Pharmacy', 'solvent_backlit', 'Backlit Flex', 72],
        ['events_activations', 'events', 'Dealer Meet Arch', 'Ramco Cements', 'solvent_nonlit', 'Nonlit Blackback Flex', 220],
    ];

    /** Days from today => what happened to each job due that day (none = no machine yet). */
    private const PLAN = [
        -27 => ['collected'], -25 => ['collected', 'collected'], -23 => ['collected'], -20 => ['collected', 'collected', 'collected'],
        -18 => ['collected'], -16 => ['collected', 'collected'], -13 => ['collected', 'aborted'], -11 => ['collected'],
        -9 => ['collected', 'printed'], -6 => ['collected'], -4 => ['printed', 'collected'], -2 => ['printed', 'none'], -1 => ['hold', 'collected', 'printed'],
        0 => ['ready', 'printed', 'ready'], 1 => ['printing', 'ready'], 2 => ['ready', 'none', 'ready', 'none', 'hold'], 3 => ['ready'],
        4 => ['none', 'ready'], 5 => ['none'], 8 => ['ready', 'none', 'none'], 10 => ['none', 'none'], 12 => ['none', 'none', 'ready', 'none'],
        15 => ['none'], 17 => ['none', 'hold', 'none'], 19 => ['none', 'none'], 22 => ['none', 'aborted'], 24 => ['none', 'none', 'none'], 29 => ['none', 'none'], 33 => ['none'],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('MockCalendarSeeder is for development/testing only.');
        }

        $n = 0;
        DB::transaction(function () use (&$n) {
            $old = DB::table('design_tasks')->where('task_id', 'like', 'MOCK-C%')->pluck('id');
            foreach (['printing_collections', 'printing_events', 'printing_allocations', 'operations_review_cycles', 'design_task_status_histories'] as $table) {
                DB::table($table)->whereIn('design_task_id', $old)->delete();
            }
            DB::table('design_tasks')->whereIn('id', $old)->delete();
            if (env('MOCK_CLEAN')) {
                return;
            }

            $user = fn (string $role) => User::where('role', $role)->orderBy('id')->first() ?? throw new RuntimeException("Needs a {$role} user.");
            [$bd, $designer, $head, $manager, $printer] = array_map($user, ['bd', 'designer', 'operations_head', 'printing_manager', 'printer']);
            foreach (self::PLAN as $offset => $states) {
                foreach ($states as $slot => $state) {
                    $this->job(++$n, CarbonImmutable::today()->addDays($offset)->setTime([18, 20, 17, 19, 21][$slot], 0), $state, $bd, $designer, $head, $manager, $printer);
                }
            }
        });

        $this->command?->info($n ? "Seeded {$n} mock calendar jobs (MOCK-C001...)." : 'Mock calendar jobs removed.');
    }

    private function job(int $n, CarbonImmutable $deadline, string $state, User $bd, User $designer, User $head, User $manager, User $printer): void
    {
        [$vertical, $team, $name, $client, $printType, $material, $sqFt] = self::JOBS[($n - 1) % count(self::JOBS)];
        $ref = 'MOCK-C'.str_pad((string) $n, 3, '0', STR_PAD_LEFT);
        // Every step lies in the past: counted back from the deadline, or from yesterday for a coming one.
        $base = $deadline->min(CarbonImmutable::yesterday()->setTime(20, 0));
        $handedOver = $base->subDays(5)->setTime(11, 0);
        $control = ['hold' => ['hold', 'Waiting for client PO'], 'aborted' => ['rejected', 'Client cancelled the order']][$state] ?? null;

        $task = DesignTask::query()->create([
            'task_id' => $ref, 'print_id' => 'PF-'.$ref, 'task_name' => '[MOCK] '.$name, 'zoho_project_number' => 'ZP-MOCK-'.(3000 + $n),
            'assigned_at' => $handedOver->subDays(3), 'assigned_by' => $bd->id, 'designer_id' => $designer->id,
            'vertical' => $vertical, 'task_nature' => 'creative_adaptation', 'task_category' => 'client', 'party_type' => 'client', 'party_name' => $client,
            'contact_person' => 'Mock Contact', 'mobile_number' => '9840000000', 'priority' => ['medium', 'high', 'low', 'medium', 'urgent'][$n % 5],
            'due_at' => $handedOver, 'total_creatives' => 1, 'status' => 'completed',
            'requirements' => ['brief' => 'Mock print job. Not real client data.', 'board_type' => $material],
            'operations_status' => 'approved', 'operations_team' => $team, 'operations_handed_over_at' => $handedOver, 'operations_handed_over_by' => $designer->id,
            'print_type' => $printType, 'print_material' => $material, 'print_sq_ft' => $sqFt, 'printing_method' => 'in_house',
            'requested_delivery_at' => $deadline->addDay(), 'flex_ready_deadline_initial_at' => $deadline, 'flex_ready_deadline_at' => $deadline,
            'head_control' => $control[0] ?? null, 'head_control_reason' => $control[1] ?? null,
            'head_control_at' => $control ? $base->subDays(2) : null, 'head_control_by' => $control ? $head->id : null,
        ]);
        DB::table('design_task_status_histories')->insert([
            'design_task_id' => $task->id, 'from_status' => DesignTask::STATUS_PREPARE_PRINTING_FILE, 'to_status' => 'completed', 'changed_by' => $designer->id,
            'change_source' => 'moved_to_operations', 'note' => 'Mock handover.', 'created_at' => $handedOver, 'updated_at' => $handedOver,
        ]);

        $verifier = User::where('email', "ops.{$vertical}@adinn.com")->first() ?? User::where('role', 'operations')->orderBy('id')->firstOrFail();
        OperationsReviewCycle::query()->create([
            'design_task_id' => $task->id, 'cycle_no' => 1, 'status' => OperationsReviewCycle::STATUS_VERIFIED, 'started_by' => $verifier->id, 'started_at' => $handedOver->addHour(),
            'completed_at' => $handedOver->addHours(3), 'verified_by' => $verifier->id, 'verified_at' => $handedOver->addHours(3),
        ]);

        if (! in_array($state, ['ready', 'printing', 'printed', 'collected'], true)) {
            return;
        }

        $machines = array_keys(config('printing.machines'));
        $machine = $state === 'printing' ? end($machines) : $machines[$n % count($machines)];
        $allocated = $base->subDays(2)->setTime(9, 30);
        $done = in_array($state, ['printed', 'collected'], true);
        $started = $state === 'ready' ? null : $allocated->addHours(2);
        $completed = $done ? $allocated->addHours(6) : null;
        PrintingAllocation::query()->create([
            'design_task_id' => $task->id, 'machine' => $machine, 'status' => $done ? 'completed' : $state, 'planned_sq_ft' => $sqFt,
            'allocated_by' => $manager->id, 'allocated_at' => $allocated, 'started_by' => $started ? $printer->id : null, 'started_at' => $started,
            'completed_by' => $done ? $printer->id : null, 'completed_at' => $completed, 'printed_quantity' => $done ? 1 : null, 'printed_sq_ft' => $done ? $sqFt : null,
        ]);
        foreach (array_filter([['allocated', $manager, $allocated], ['started', $printer, $started], ['completed', $printer, $completed]], fn ($e) => $e[2]) as [$action, $by, $at]) {
            DB::table('printing_events')->insert([
                'design_task_id' => $task->id, 'print_id' => $task->print_id, 'task_ref' => $ref, 'action' => $action, 'machine' => $machine,
                'user_id' => $by->id, 'user_name' => $by->name, 'user_role' => $by->role, 'created_at' => $at,
            ]);
        }
        if ($state === 'collected') {
            PrintingCollection::query()->create([
                'design_task_id' => $task->id, 'vertical' => $vertical, 'employee_name' => 'Mock Collector', 'employee_id' => 'MC-'.$n, 'status' => 'full',
                'recorded_by' => $printer->id, 'recorded_by_name' => $printer->name, 'edit_count' => 0, 'confirmed_at' => $completed->addHours(2), 'collected_at' => $completed->addHours(2),
            ]);
        }
    }
}
