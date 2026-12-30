<?php

namespace Tests\Feature\Admin;

use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Models\PrintingMachine;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Admin > Printing Module: machines and their sq.ft per hour. Scratch DB only. */
class PrintingModuleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");
    }

    private function user(string $role): User
    {
        $name = strtolower(str_replace('_', '', $role).Str::random(8));

        return User::create(['name' => ucfirst($name), 'username' => $name, 'email' => "{$name}@adinn-test.com", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    public function test_admin_adds_edits_and_removes_a_machine(): void
    {
        $this->actingAs($this->user('admin'));
        $serial = 'SN-'.Str::random(8);
        $data = ['name' => 'HP Latex', 'model_name' => '570', 'serial_number' => $serial, 'max_width_ft' => '5.33', 'media_types' => ['Vinyl', ' vinyl ', 'My Own Media']];

        $id = $this->postJson(route('admin.printing-module.machines.store'), $data)->assertCreated()
            ->assertJson(['media_types' => ['Vinyl', 'My Own Media'], 'max_width_ft' => 5.33, 'sq_ft_per_hour' => null])->json('id');
        $this->get(route('admin.printing-module'))->assertOk()->assertSee($serial)->assertSee(route('admin.printing-calendar'), false);

        $this->postJson(route('admin.printing-module.machines.store'), $data)->assertJsonValidationErrors('serial_number');
        $this->postJson(route('admin.printing-module.machines.store'), [])->assertJsonValidationErrors(['name', 'model_name', 'serial_number', 'max_width_ft', 'media_types']);

        foreach ([0, -5, 'abc', null] as $bad) {
            $this->patchJson(route('admin.printing-module.machines.speed', $id), ['sq_ft_per_hour' => $bad])->assertJsonValidationErrors('sq_ft_per_hour');
        }
        $this->patchJson(route('admin.printing-module.machines.speed', $id), ['sq_ft_per_hour' => 450])->assertOk()->assertJson(['sq_ft_per_hour' => 450]);
        $this->putJson(route('admin.printing-module.machines.update', $id), ['name' => 'HP Latex B'] + $data)->assertOk()->assertJson(['name' => 'HP Latex B', 'sq_ft_per_hour' => 450]);

        $this->deleteJson(route('admin.printing-module.machines.destroy', $id))->assertNoContent();
        $this->assertSoftDeleted(PrintingMachine::withTrashed()->find($id));
        $this->postJson(route('admin.printing-module.machines.store'), $data)->assertCreated(); // the serial number is free again
    }

    public function test_a_machine_shows_its_jobs_by_status(): void
    {
        $admin = $this->user('admin');
        $job = fn (string $status, string $machine, int $days, array $more = []) => tap(DesignTask::create($more + [
            'task_id' => 'DT-PM'.Str::random(8), 'assigned_at' => now(), 'assigned_by' => $admin->id, 'task_name' => 'Board', 'vertical' => 'signage',
            'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => 'Client', 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $admin->id, 'total_creatives' => 1, 'status' => 'completed', 'requirements' => [],
            'operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => now()->addDays($days), 'operations_team' => 'signage',
        ]), fn ($task) => PrintingAllocation::create(['design_task_id' => $task->id, 'machine' => $machine, 'status' => $status, 'allocated_by' => $admin->id, 'allocated_at' => now()]));
        $later = $job('ready', 'hp_latex_570', 5);
        $late = $job('ready', 'hp_latex_570', -2);
        $printed = $job('completed', 'hp_latex_570', 1);
        $held = $job('ready', 'hp_latex_570', 1, ['head_control' => 'hold', 'head_control_reason' => 'Wait']);
        $other = $job('ready', 'grando_solvent', 1);

        $this->actingAs($admin);
        $machine = PrintingMachine::where('machine_key', 'hp_latex_570')->firstOrFail();
        $groups = collect($this->getJson(route('admin.printing-module.machines.jobs', $machine))->assertOk()->json())->keyBy('key');
        $ids = fn (string $key) => array_column($groups[$key]['jobs'], 'id');
        $this->assertSame([$late->id, $later->id], array_values(array_intersect($ids('yet_to_print'), [$late->id, $later->id])));
        $this->assertTrue(collect($groups['yet_to_print']['jobs'])->firstWhere('id', $late->id)['late']);
        $this->assertNotEmpty($groups['printed']['jobs'][0]['timeline']); // for the calendar's job popup
        $this->assertContains($printed->id, $ids('printed'));
        $this->assertContains($held->id, $ids('on_hold'));
        $this->assertNotContains($other->id, $groups->flatMap(fn ($g) => array_column($g['jobs'], 'id')));

        $new = PrintingMachine::create(['name' => 'New', 'model_name' => 'N', 'serial_number' => Str::random(8), 'media_types' => ['Vinyl']]);
        $this->getJson(route('admin.printing-module.machines.jobs', $new))->assertOk()->assertExactJson([]);
    }

    public function test_other_roles_cannot_use_it(): void
    {
        $machine = PrintingMachine::firstOrFail();
        foreach (['bd', 'designer', 'operations', 'operations_head', 'printing_manager', 'printer'] as $role) {
            $this->actingAs($this->user($role));
            $this->getJson(route('admin.printing-module'))->assertForbidden();
            $this->getJson(route('admin.printing-module.machines.jobs', $machine))->assertForbidden();
            $this->postJson(route('admin.printing-module.machines.store'), [])->assertForbidden();
        }
    }
}
