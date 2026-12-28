<?php

namespace Database\Seeders;

use App\Models\OperationsReviewCycle;
use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Models\PrintingCollection;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * DEVELOPMENT / TESTING ONLY: mock jobs for the post-design flows, so every screen has something to show.
 *
 *  - Prepare Printing File (BD moved it, the Designer has not handed over yet)
 *  - Operations: every job status (New, Yet to Review, Rework, Hold, Resubmitted, Verified,
 *    Outsource Details Pending, Outsource Pending) for every vertical
 *  - Printing: In-house jobs allocated to a machine (ready, printing, stopped, completed) with
 *    Printer collection entries, and Outsource jobs
 *
 * Everything is tagged task_id "MOCK-xxx" / print_id "PF-MOCK-xxx" / task_name "[MOCK] ...", so it is
 * idempotent (re-running replaces the old set) and removable:
 *   php artisan db:seed --class=MockOperationsPrintingSeeder
 *   MOCK_CLEAN=1 php artisan db:seed --class=MockOperationsPrintingSeeder   (remove only)
 *
 * Needs the BD and Designer users (DatabaseSeeder) and, for the Printing screens, the
 * printing_manager / printer users. Refuses to run in production.
 */
class MockOperationsPrintingSeeder extends Seeder
{
    /** vertical => [Operations team, [name, client, print type, material, sq ft]] */
    private const VERTICALS = [
        'outdoor' => ['outdoor', 'Unipole Hoarding', 'Kalyan Jewellers', 'solvent_backlit', 'Backlit Flex', 320],
        'roadshow' => ['roadshow', 'Roadshow Van Wrap', 'TVS Motors', 'solvent_vinyl', 'Vinyl', 150],
        'fixtures' => ['fixtures', 'Gondola Fixture Panel', 'Reliance Trends', 'uv', 'Frontlit Flex', 90],
        'signage' => ['signage', 'Glow Sign Face', 'Saravana Stores', 'solvent_backlit', 'Backlit Flex', 120],
        'pop_offsets' => ['pop_offsets', 'Counter Standee Set', 'Aachi Masala', 'uv', 'Matt Finish Vinyl', 40],
        'events_activations' => ['events', 'Launch Stage Backdrop', 'Hyundai', 'solvent_nonlit', 'Nonlit Blackback Flex', 260],
        'media' => ['media', 'Bus Shelter Panel', 'Bata', 'solvent_nonlit', 'Frontlit Flex', 200],
    ];

    /** Operations job statuses seeded for every vertical: [operations_status, printing_method|null, held-from|null] */
    private const JOB_STATUSES = [
        ['received', null, null],
        ['under_review', 'in_house', null],
        ['correction_required', 'in_house', null],
        ['resubmitted', 'in_house', null],
        ['hold', 'in_house', 'under_review'],
        ['approved', 'in_house', null],
        ['approved', 'outsource', null],
        ['approved', 'in_house', null],
        ['approved', 'in_house', null],
    ];

    /** Extra outsource steps seeded once, on the first verticals. */
    private const OUTSOURCE_STEPS = ['outsource_details_pending', 'outsource_pending'];

    /** In-house printing states seeded on approved In-house jobs, in order, by (vertical index). */
    private const PRINT_STATES = ['ready', 'printing', 'stopped', 'completed', 'completed', 'ready', 'printing'];

    private int $seq = 0;

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('MockOperationsPrintingSeeder is for development/testing only.');
        }

        $this->clean();

        if (env('MOCK_CLEAN')) {
            $this->command?->info('Mock operations/printing jobs removed.');

            return;
        }

        $bd = User::where('role', 'bd')->orderBy('id')->first();
        $designers = User::where('role', 'designer')->where('is_active', true)->orderBy('id')->get();
        if (! $bd || $designers->isEmpty()) {
            throw new RuntimeException('Needs a BD user and at least one active Designer.');
        }

        $manager = User::where('role', 'printing_manager')->orderBy('id')->first();
        $printers = User::where('role', 'printer')->orderBy('id')->get();
        $machines = array_keys(config('printing.machines'));
        $now = now();

        // 1) Prepare Printing File: BD has moved them, the Designer has not handed over yet.
        $i = 0;
        foreach (self::VERTICALS as $vertical => [$team, $name, $client, $printType, $material, $sqFt]) {
            if ($i++ >= 3) {
                break;
            }
            $this->task($bd, $designers, $vertical, "{$name} (Prepare)", $client, [
                'status' => DesignTask::STATUS_PREPARE_PRINTING_FILE,
                'operations_status' => null,
                'operations_team' => null,
            ], $now->copy()->subDays(2));
        }

        // 2) Operations jobs: every status for every vertical.
        $verticalIndex = 0;
        foreach (self::VERTICALS as $vertical => [$team, $name, $client, $printType, $material, $sqFt]) {
            foreach (self::JOB_STATUSES as $k => [$stage, $method, $heldFrom]) {
                $handedOver = $now->copy()->subDays(8 - $k)->setTime(10 + $k, 0);
                $deadline = $now->copy()->addDays(($verticalIndex * 3 + $k * 2) % 24 - 8)->setTime(11 + $k, 0);
                $attrs = [
                    'status' => 'completed',
                    'operations_status' => $stage,
                    'operations_status_before_hold' => $heldFrom,
                    'operations_held_at' => $stage === 'hold' ? $handedOver->copy()->addHours(5) : null,
                    'operations_team' => $team,
                    'print_type' => $printType,
                    'print_material' => $material,
                    'print_sq_ft' => $sqFt,
                    'printing_method' => $method,
                    'requested_delivery_at' => $now->copy()->addDays(3 + $k)->setTime(17, 0),
                    'operations_handed_over_at' => $handedOver,
                    // The calendars place a job on its Flex Ready Deadline, spread around today so every view has jobs.
                    'flex_ready_deadline_initial_at' => $deadline,
                    'flex_ready_deadline_at' => $deadline,
                    'wetransfer_links' => ['https://we.tl/t-mock'.strtolower(substr(md5($vertical.$k), 0, 8))],
                    'requirements' => [
                        'brief' => 'Mock print job. Not real client data.',
                        'board_type' => $material,
                        'size' => ['width' => 20, 'height' => max(1, (int) round($sqFt / 20)), 'unit' => 'ft'],
                    ],
                ];
                $task = $this->task($bd, $designers, $vertical, "{$name} #".($k + 1), $client, $attrs, $handedOver->copy()->subDays(3));

                // Approved In-house jobs flow on to the Printing machines.
                // Jobs past review carry the verification record the timelines read (who verified, and when).
                if (in_array($stage, ['approved', 'outsource_details_pending', 'outsource_pending'], true)) {
                    $this->verify($task, $vertical, $handedOver);
                }

                if ($stage === 'approved' && $method === 'in_house' && $manager && $machines && $k < 7) {
                    $this->allocate($task, $manager, $printers, $machines[$verticalIndex % count($machines)], self::PRINT_STATES[$verticalIndex % count(self::PRINT_STATES)], $sqFt, $now);
                }
            }

            // The two outsource steps, spread over the first verticals.
            if ($verticalIndex < count(self::OUTSOURCE_STEPS)) {
                $stage = self::OUTSOURCE_STEPS[$verticalIndex];
                $handedOver = $now->copy()->subDays(5)->setTime(15, 0);
                $outsourceDeadline = $now->copy()->addDays(4 + $verticalIndex * 2)->setTime(16, 0);
                $this->task($bd, $designers, $vertical, "{$name} (Outsource)", $client, [
                    'status' => 'completed',
                    'operations_status' => $stage,
                    'operations_team' => $team,
                    'print_type' => $printType,
                    'print_material' => $material,
                    'print_sq_ft' => $sqFt,
                    'printing_method' => 'outsource',
                    'requested_delivery_at' => $now->copy()->addDays(6)->setTime(17, 0),
                    'operations_handed_over_at' => $handedOver,
                    'flex_ready_deadline_initial_at' => $outsourceDeadline,
                    'flex_ready_deadline_at' => $outsourceDeadline,
                    'requirements' => ['brief' => 'Mock outsource job. Not real client data.', 'board_type' => $material],
                ], $handedOver->copy()->subDays(3));
            }

            $verticalIndex++;
        }

        $this->command?->info("Seeded {$this->seq} mock jobs (MOCK-001..".str_pad((string) $this->seq, 3, '0', STR_PAD_LEFT).').');
    }

    private function task(User $bd, $designers, string $vertical, string $name, string $client, array $attrs, $assignedAt): DesignTask
    {
        $n = ++$this->seq;
        $designer = $designers[$n % $designers->count()];
        $ref = 'MOCK-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT);

        $row = $attrs + [
            'task_id' => $ref,
            'print_id' => $attrs['status'] === DesignTask::STATUS_PREPARE_PRINTING_FILE ? null : 'PF-MOCK-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'assigned_at' => $assignedAt,
            'assigned_by' => $bd->id,
            'task_name' => '[MOCK] '.$name,
            'zoho_project_number' => 'ZP-MOCK-'.(2000 + $n),
            'vertical' => $vertical,
            'task_nature' => 'creative_adaptation',
            'task_category' => 'client',
            'party_type' => 'client',
            'party_name' => $client,
            'contact_person' => 'Mock Contact '.$n,
            'mobile_number' => '9840000'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'priority' => ['low', 'medium', 'high', 'urgent'][$n % 4],
            'due_at' => $assignedAt->copy()->addDays(5),
            'designer_id' => $designer->id,
            'total_creatives' => 1,
            'requirements' => ['brief' => 'Mock job. Not real client data.'],
        ];
        $row['operations_handed_over_by'] = $row['operations_handed_over_at'] ?? null ? $designer->id : null;

        // Model::create runs the casts (JSON columns) that DB::table() would skip.
        $task = DesignTask::query()->create($row);
        DB::table('design_tasks')->where('id', $task->id)->update(['created_at' => $assignedAt, 'updated_at' => $row['operations_handed_over_at'] ?? $assignedAt]);

        if ($row['status'] === 'completed') {
            DB::table('design_task_status_histories')->insert([
                'design_task_id' => $task->id, 'from_status' => DesignTask::STATUS_PREPARE_PRINTING_FILE, 'to_status' => 'completed',
                'changed_by' => $designer->id, 'change_source' => 'moved_to_operations', 'note' => 'Mock handover.',
                'created_at' => $row['operations_handed_over_at'] ?? $assignedAt, 'updated_at' => $row['operations_handed_over_at'] ?? $assignedAt,
            ]);
        }

        return $task;
    }

    /** A verified review cycle, signed by the Operations user of the job's vertical (or any Operations user). */
    private function verify(DesignTask $task, string $vertical, $handedOver): void
    {
        $verifier = User::where('email', "ops.{$vertical}@adinn.com")->first()
            ?? User::where('role', 'operations')->orderBy('id')->first();
        if (! $verifier) {
            return;
        }

        OperationsReviewCycle::query()->create([
            'design_task_id' => $task->id, 'cycle_no' => 1, 'status' => OperationsReviewCycle::STATUS_VERIFIED,
            'started_by' => $verifier->id, 'started_at' => $handedOver->copy()->addHour(),
            'completed_at' => $handedOver->copy()->addHours(3), 'verified_by' => $verifier->id, 'verified_at' => $handedOver->copy()->addHours(3),
        ]);
    }

    private function allocate(DesignTask $task, User $manager, $printers, string $machine, string $state, int|float $sqFt, $now): void
    {
        $allocatedAt = $now->copy()->subDays(2)->setTime(9, 30);
        $printer = $printers->isNotEmpty() ? $printers[$task->id % $printers->count()] : null;

        $allocation = PrintingAllocation::query()->create([
            'design_task_id' => $task->id,
            'machine' => $machine,
            'status' => $state,
            'planned_sq_ft' => $sqFt,
            'allocated_by' => $manager->id,
            'allocated_at' => $allocatedAt,
            'started_by' => in_array($state, ['printing', 'stopped', 'completed'], true) ? $printer?->id : null,
            'started_at' => in_array($state, ['printing', 'stopped', 'completed'], true) ? $allocatedAt->copy()->addHours(2) : null,
            'completed_by' => $state === 'completed' ? $printer?->id : null,
            'completed_at' => $state === 'completed' ? $allocatedAt->copy()->addHours(6) : null,
            'printed_quantity' => $state === 'completed' ? 2 : null,
            'printed_sq_ft' => $state === 'completed' ? $sqFt : null,
            'completion_remarks' => $state === 'completed' ? 'Mock print completed.' : null,
        ]);

        $events = [['allocated', $manager, $allocatedAt]];
        if (in_array($state, ['printing', 'stopped', 'completed'], true)) {
            $events[] = ['started', $printer ?? $manager, $allocatedAt->copy()->addHours(2)];
        }
        if ($state === 'stopped') {
            $events[] = ['stopped', $printer ?? $manager, $allocatedAt->copy()->addHours(3)];
        }
        if ($state === 'completed') {
            $events[] = ['completed', $printer ?? $manager, $allocatedAt->copy()->addHours(6)];
        }
        foreach ($events as [$action, $by, $at]) {
            DB::table('printing_events')->insert([
                'design_task_id' => $task->id, 'print_id' => $task->print_id, 'task_ref' => $task->task_id, 'action' => $action,
                'machine' => $machine, 'user_id' => $by->id, 'user_name' => $by->name, 'user_role' => $by->role,
                'reason' => $action === 'stopped' ? 'Mock: media change.' : null, 'created_at' => $at,
            ]);
        }

        // Completed jobs get a confirmed Printer collection entry (one partial, one full).
        if ($state === 'completed' && $printer) {
            $full = $task->id % 2 === 0;
            PrintingCollection::query()->create([
                'design_task_id' => $task->id, 'vertical' => $task->vertical,
                'employee_name' => 'Mock Collector', 'employee_id' => 'MC-'.(100 + $task->id),
                'status' => $full ? 'full' : 'partial', 'recorded_by' => $printer->id, 'recorded_by_name' => $printer->name,
                'edit_count' => 0, 'confirmed_at' => $allocatedAt->copy()->addHours(8), 'collected_at' => $allocatedAt->copy()->addHours(8),
            ]);
        }
    }

    private function clean(): void
    {
        $ids = DB::table('design_tasks')->where('task_id', 'like', 'MOCK-___')->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        foreach (['printing_collections', 'printing_events', 'printing_allocations'] as $t) {
            DB::table($t)->whereIn('design_task_id', $ids)->delete();
        }
        DB::table('design_tasks')->whereIn('id', $ids)->delete();
    }
}
