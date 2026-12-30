<?php

namespace Tests\Feature\Admin;

use App\Models\DesignTask;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Admin > Printing Calendar: every print job, read only. Scratch DB only. */
class PrintingCalendarTest extends TestCase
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

    private function job(User $bd, array $attributes = []): DesignTask
    {
        return DesignTask::create($attributes + [
            'task_id' => 'DT-AC'.Str::random(8), 'assigned_at' => now(), 'assigned_by' => $bd->id, 'task_name' => 'Board', 'vertical' => 'signage',
            'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => 'Client', 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $bd->id, 'total_creatives' => 1, 'status' => 'completed', 'requirements' => [],
            'operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => now()->startOfMonth()->addDays(10), 'operations_team' => 'signage',
        ]);
    }

    public function test_admin_sees_every_job_read_only_in_full_screen(): void
    {
        $bd = $this->user('bd');
        $jobs = [
            'Machine Not Assigned' => $this->job($bd),
            'On Hold' => $this->job($bd, ['vertical' => 'outdoor', 'head_control' => 'hold', 'head_control_reason' => 'Wait']),
            'Aborted' => $this->job($bd, ['head_control' => 'rejected', 'head_control_reason' => 'Cancelled']),
        ];
        $review = $this->job($bd, ['operations_status' => 'under_review']);

        $this->actingAs($this->user('admin'));
        $page = $this->get(route('admin.printing-calendar'))->assertOk()->assertDontSee('id="workspaceSidebar"', false)
            ->assertSee('data-testid="cal-close"', false)->assertSee(route('admin.printing-module'), false)->assertDontSee('data-testid="cal-ctl"', false)->getContent();
        preg_match('/<script type="application\/json" x-ref="data">(.*?)<\/script>/s', $page, $m);
        $byId = collect(json_decode($m[1], true))->keyBy('task_id');

        foreach ($jobs as $status => $job) {
            $this->assertSame($status, $byId[$job->task_id]['status']);
            $this->assertSame(route('admin.tasks.show', $job), $byId[$job->task_id]['url']);
            $this->assertArrayNotHasKey('ctl', $byId[$job->task_id]);
        }
        $this->assertFalse($byId->has($review->task_id));

        $this->get(route('admin.printing-calendar', ['view' => 'week']))->assertOk();
        $this->getJson(route('admin.printing-calendar.version'))->assertOk()->assertJsonStructure(['v']);
        $this->get(route('admin.tasks.show', $jobs['On Hold']))->assertOk();
    }

    public function test_other_roles_cannot_open_it(): void
    {
        foreach (['bd', 'designer', 'operations', 'operations_head', 'printing_manager', 'printer'] as $role) {
            $this->actingAs($this->user($role))->get(route('admin.printing-calendar'))->assertForbidden();
        }
    }
}
