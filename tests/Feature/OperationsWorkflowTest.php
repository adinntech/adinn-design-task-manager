<?php

namespace Tests\Feature;

use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\User;
use App\Services\DesignTaskProgressService;
use App\Services\DesignTaskStatusService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * BD "Move to Operations" handover, Operations visibility, WeTransfer links and
 * the four new foundation roles. Runs against a scratch DB that already has the schema
 * (see CLAUDE.md "Testing").
 */
class OperationsWorkflowTest extends TestCase
{
    use \Tests\Concerns\CompletesHandoverChecklist;
    use DatabaseTransactions;

    private User $bd;

    private User $designer;

    private User $operations;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        Notification::fake();

        $this->bd = $this->makeUser('bd');
        $this->designer = $this->makeUser('designer');
        $this->operations = $this->makeUser('operations');

        // Creative progress is computed from EOD rows; pretend the task is 100% done.
        $this->partialMock(DesignTaskProgressService::class, fn ($m) => $m->shouldReceive('percentage')->andReturn(100));
    }

    private function makeUser(string $role): User
    {
        static $n = 0;
        $n++;

        return User::create(['name' => ucfirst($role).' '.$n, 'email' => "ops{$role}{$n}@example.test", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    private function makeTask(string $status = 'waiting_confirmation'): DesignTask
    {
        $task = DesignTask::create([
            'task_id' => 'DT-TEST-'.uniqid(), 'assigned_at' => now()->subDay(), 'assigned_by' => $this->bd->id,
            'zoho_project_number' => 'ZP-TEST-001', 'task_name' => 'Ops task', 'vertical' => 'roadshow', 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => 'Acme', 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id,
            'total_creatives' => 5, 'status' => $status, 'requirements' => ['sample_files' => ['uploads/sample/a.pdf']],
        ]);
        $this->completeHandoverChecklist($task, $this->designer->id);

        return $task;
    }

    private function rate(DesignTask $task, string $type)
    {
        $stars = ['designer_attitude' => 5, 'design_satisfaction' => 5, 'rework_iteration' => 5, 'meeting_deadline' => 5, 'client_satisfaction' => 5];

        return $this->actingAs($this->bd)->post(route('bd.tasks.complete-with-rating', $task), $stars + ['completion_type' => $type]);
    }

    /** BD -> Prepare Printing File, then the Designer's handover -> Operations. */
    private function handOver(DesignTask $task): void
    {
        $this->rate($task, 'prepare_printing_file')->assertSessionHasNoErrors();
        app(\App\Services\OperationsHandoverService::class)->handover($this->addHandoverFiles($task->fresh()), $this->designer, 'roadshow');
    }

    /** A ticket handed over under the old flow: parked in `operations` until the Designer submits the link. */
    private function legacyOperationsTask(): DesignTask
    {
        $task = $this->makeTask('operations');
        $task->update(['operations_status' => 'received', 'operations_handed_over_at' => now()]);

        return $task->fresh();
    }

    public function test_bd_move_to_completed_does_not_enter_operations(): void
    {
        $task = $this->makeTask();
        $this->rate($task, 'completed')->assertSessionHasNoErrors();

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertNull($task->operations_status);
    }

    public function test_handover_completes_the_ticket_and_records_the_handover(): void
    {
        $task = $this->makeTask();
        $this->handOver($task);
        $task->refresh();

        $this->assertSame(['completed', 'received'], [$task->status, $task->operations_status]);
        $this->assertNotNull($task->operations_handed_over_at);
        $this->assertSame($this->designer->id, (int) $task->operations_handed_over_by);

        $last = DesignTaskStatusHistory::where('design_task_id', $task->id)->latest('id')->first();
        $this->assertSame(['prepare_printing_file', 'completed', 'moved_to_operations'], [$last->from_status, $last->to_status, $last->change_source]);
    }

    public function test_designer_cannot_move_a_task_into_operations_or_printing(): void
    {
        $task = $this->makeTask('in_progress');

        $this->assertArrayNotHasKey('prepare_printing_file', DesignTaskStatusService::STATUSES);
        $this->assertFalse(app(DesignTaskStatusService::class)->designerCanMove('completed', 'prepare_printing_file'));
        $this->assertNull($task->operations_status);
    }

    public function test_wetransfer_link_is_saved_displayed_and_validated(): void
    {
        $task = $this->makeTask();
        $this->handOver($task);

        $this->actingAs($this->designer)->post(route('tasks.wetransfer-links.store', $task), ['link' => 'https://we.tl/t-abc123'])->assertSessionHasNoErrors();
        $this->actingAs($this->designer)->post(route('tasks.wetransfer-links.store', $task), ['link' => 'not a url'])->assertSessionHasErrors('link');

        $this->assertSame(['https://we.tl/t-fixture', 'https://we.tl/t-abc123'], $task->fresh()->wetransfer_links); // the first link was added before the handover
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))->assertSee('https://we.tl/t-abc123');

        $stranger = $this->makeUser('designer');
        $this->actingAs($stranger)->post(route('tasks.wetransfer-links.store', $task), ['link' => 'https://we.tl/x'])->assertForbidden();
    }

    private function kanban(User $designer)
    {
        return \Livewire\Livewire::actingAs($designer)->test(\App\Livewire\Designer\TaskKanban::class);
    }

    public function test_handed_over_ticket_leaves_active_tasks_and_is_completed_on_both_boards(): void
    {
        $task = $this->makeTask();
        $this->rate($task, 'prepare_printing_file')->assertSessionHasNoErrors();

        $before = $this->kanban($this->designer);
        $this->assertSame('prepare_printing_file', $before->viewData('tasks')->firstWhere('id', $task->id)?->status);

        app(\App\Services\OperationsHandoverService::class)->handover($this->addHandoverFiles($task->fresh()), $this->designer, 'roadshow');

        $designerBoard = $this->kanban($this->designer);
        $bdBoard = \Livewire\Livewire::actingAs($this->bd)->test(\App\Livewire\Bd\TaskKanban::class);

        foreach ([$designerBoard, $bdBoard] as $board) {
            $cards = $board->viewData('tasks')->where('id', $task->id);
            $this->assertSame(['completed'], $cards->pluck('status')->values()->all());
            $this->assertSame(0, $board->viewData('stats')['active']);
            $this->assertSame(1, $board->viewData('stats')['completed']);
        }
    }

    public function test_ticket_created_in_an_earlier_month_still_appears_in_this_months_completed(): void
    {
        $task = $this->makeTask();
        $task->forceFill(['created_at' => now()->subMonthsNoOverflow(2)])->save();
        $this->handOver($task);

        $bdBoard = \Livewire\Livewire::actingAs($this->bd)->test(\App\Livewire\Bd\TaskKanban::class);

        foreach ([$this->kanban($this->designer), $bdBoard] as $board) {
            $this->assertSame('completed', $board->viewData('tasks')->firstWhere('id', $task->id)?->status);
        }
    }

    public function test_operations_column_only_appears_while_an_older_ticket_is_waiting_in_it(): void
    {
        $this->kanban($this->designer)->assertDontSeeHtml('kanban-column status-operations');

        $task = $this->legacyOperationsTask();

        $component = $this->kanban($this->designer)->assertSeeHtml('kanban-column status-operations');
        $this->assertSame('operations', $component->viewData('tasks')->firstWhere('id', $task->id)?->status);
    }

    public function test_older_operations_ticket_can_still_be_finished_with_submit_link(): void
    {
        $task = $this->legacyOperationsTask();

        $fresh = DesignTask::query()->find($task->id);
        $this->assertSame(['operations', 'received'], [$fresh->status, $fresh->operations_status]);

        // Designer My Tasks: the ticket is in the Operations column and in no normal column.
        $component = $this->kanban($this->designer)->assertSee($task->task_id);
        $card = $component->viewData('tasks')->firstWhere('id', $task->id);
        $this->assertSame('operations', $card->status);
        $this->assertSame(1, $component->viewData('tasks')->where('id', $task->id)->count(), 'No duplicate card');
        foreach (['waiting_confirmation', 'rework', 'in_progress', 'completed'] as $normal) {
            $this->assertFalse($component->viewData('tasks')->where('status', $normal)->contains('id', $task->id));
        }
        $this->assertStringContainsString('data-task-status="operations"', $component->html());

        // Opening the ticket shows details, existing attachment and the Submit Link section.
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))
            ->assertOk()->assertSee('Submit Link')->assertSee('Ops task')->assertSee('a.pdf');

        // Invalid link: nothing changes.
        $this->actingAs($this->designer)->post(route('designer.tasks.operations.submit', $task), ['link' => 'nope'])->assertSessionHasErrors('link');
        $this->assertSame('operations', $task->fresh()->status);

        // Valid submit -> Completed, link + history preserved.
        $this->actingAs($this->designer)->post(route('designer.tasks.operations.submit', $task), ['link' => 'https://we.tl/t-final'])
            ->assertRedirect(route('designer.tasks.index'));
        $done = $task->fresh();
        $this->assertSame(['completed', 'submitted'], [$done->status, $done->operations_status]);
        $this->assertSame(['https://we.tl/t-final'], $done->wetransfer_links);
        $last = DesignTaskStatusHistory::where('design_task_id', $task->id)->latest('id')->first();
        $this->assertSame(['operations', 'completed', 'designer_operations_submit'], [$last->from_status, $last->to_status, $last->change_source]);

        // Leaves the Operations column (now Completed) and cannot be submitted twice.
        $after = $this->kanban($this->designer)->viewData('tasks');
        $this->assertSame('completed', $after->firstWhere('id', $task->id)?->status ?? 'completed');
        $this->assertFalse($after->where('status', 'operations')->contains('id', $task->id));
        $this->actingAs($this->designer)->post(route('designer.tasks.operations.submit', $task), ['link' => 'https://we.tl/second'])->assertSessionHasErrors('link');
        $this->assertSame(['https://we.tl/t-final'], $task->fresh()->wetransfer_links);
        $this->assertSame(1, DesignTaskStatusHistory::where('design_task_id', $task->id)->where('change_source', 'designer_operations_submit')->count());
    }

    public function test_designer_only_sees_and_submits_own_operations_tickets(): void
    {
        $task = $this->legacyOperationsTask();
        $other = $this->makeUser('designer');

        $this->assertFalse($this->kanban($other)->viewData('tasks')->contains('id', $task->id));
        $this->actingAs($other)->post(route('designer.tasks.operations.submit', $task), ['link' => 'https://we.tl/x'])->assertForbidden();
        $this->assertSame('operations', $task->fresh()->status);

        $this->actingAs($this->bd)->post(route('designer.tasks.operations.submit', $task), ['link' => 'https://we.tl/x'])->assertForbidden();
    }

    public function test_api_service_enters_prepare_printing_file_not_operations(): void
    {
        $task = $this->makeTask('waiting_confirmation');
        $stars = ['designer_attitude' => 5, 'design_satisfaction' => 5, 'rework_iteration' => 5, 'meeting_deadline' => 5, 'client_satisfaction' => 5];

        app(\App\Services\BdTaskReviewService::class)->completeWithRating($this->bd, $task, $stars, null, 'operations');

        $fresh = $task->fresh();
        $this->assertSame(['prepare_printing_file', null], [$fresh->status, $fresh->operations_status]);
    }

    public function test_printing_file_mail_ui_is_gone(): void
    {
        $this->assertFileDoesNotExist(app_path('Livewire/Designer/PrintingFileTab.php'));
        $this->assertFileDoesNotExist(app_path('Mail/PrintingFileMail.php'));
    }

    public function test_admin_can_create_users_with_every_new_role(): void
    {
        $admin = $this->makeUser('admin');

        foreach (['operations', 'printing_manager', 'printer', 'store_manager'] as $i => $role) {
            $this->actingAs($admin)->post(route('admin.users.store'), [
                'name' => "New {$role}", 'username' => "new_{$role}", 'employee_code' => "EMP{$i}".uniqid(), 'email' => "new_{$role}@example.test",
                'role' => $role, 'role_name' => ucfirst($role), 'phone_number' => '9'.random_int(100000000, 999999999),
                'password' => 'Password@123', 'password_confirmation' => 'Password@123',
                'operation_vertical' => 'signage', // required for Operations, ignored for the other roles
            ])->assertSessionHasNoErrors();

            $this->assertDatabaseHas('users', ['email' => "new_{$role}@example.test", 'role' => $role]);
        }
    }

    public function test_new_roles_can_load_their_landing_page_and_no_admin_pages(): void
    {
        foreach (['operations', 'printing_manager', 'printer', 'store_manager'] as $role) {
            $user = $this->makeUser($role);
            $this->actingAs($user)->get(route('profile.show'))->assertOk();
            $this->actingAs($user)->get('/admin')->assertForbidden();
            $this->actingAs($user)->get('/bd/tasks')->assertForbidden();
        }
    }
}
