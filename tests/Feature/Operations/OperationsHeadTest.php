<?php

namespace Tests\Feature\Operations;

use App\Models\DesignTask;
use App\Models\OperationsActivityLog;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReviewItem;
use App\Models\OperationsReviewStage;
use App\Models\PrintingAllocation;
use App\Models\User;
use App\Notifications\PrintingUpdateNotification;
use App\Services\Operations\OperationsActivityLogger;
use App\Services\Operations\SubmissionReviewService;
use App\Services\Printing\PrintingWorkflowService;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Operations Head: login, monitoring (dashboard, All Jobs, timeline, checklists, calendar), Hold / Release / Reject and the Printing Manager. Scratch DB only. */
class OperationsHeadTest extends TestCase
{
    use DatabaseTransactions;

    private string $tag;

    private User $head;

    private User $bd;

    private User $ops;

    private User $manager;

    private User $printer;

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        Storage::fake('spaces');
        Storage::fake('local');
        Notification::fake();
        $this->tag = strtoupper(Str::random(7));
        $this->head = $this->user('operations_head');
        $this->bd = $this->user('bd');
        $this->ops = $this->user('operations', ['operation_verticals' => ['signage']]);
        $this->manager = $this->user('printing_manager');
        $this->printer = $this->user('printer');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role, array $attributes = []): User
    {
        $name = strtolower(str_replace('_', '', $role).Str::random(8));

        return User::create($attributes + ['name' => ucfirst($name), 'username' => $name, 'email' => "{$name}@adinn-test.com", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    /** An approved In-house job (Ready for Printing) unless $attributes say otherwise. */
    private function job(array $attributes = [], bool $verified = true): DesignTask
    {
        static $n = 0;
        $n++;
        $path = "print/{$this->tag}/{$n}/final.pdf";
        Storage::disk('spaces')->put($path, 'final');
        $task = DesignTask::create($attributes + [
            'task_id' => "DT-OH{$this->tag}-{$n}", 'print_id' => "PF-OH{$this->tag}-{$n}", 'assigned_at' => now()->subDays(3), 'assigned_by' => $this->bd->id,
            'task_name' => "Head board {$n}", 'vertical' => 'signage', 'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => "Client {$this->tag}",
            'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->bd->id, 'total_creatives' => 1,
            'status' => 'completed', 'zoho_project_number' => "Z{$this->tag}{$n}", 'requirements' => ['creative_width' => '10', 'creative_height' => '4'],
            'operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => now()->addDays(2), 'operations_team' => 'signage',
            'operations_handed_over_at' => now()->subDay(), 'operations_handed_over_by' => $this->bd->id, 'print_type' => 'solvent_backlit', 'print_material' => 'Star Flex', 'print_sq_ft' => 40,
            'printing_attachments' => [['disk' => 'spaces', 'path' => $path, 'name' => 'final.pdf', 'size' => 5, 'version' => 1]],
        ]);
        if ($verified) {
            OperationsReviewCycle::create(['design_task_id' => $task->id, 'cycle_no' => 1, 'status' => OperationsReviewCycle::STATUS_VERIFIED, 'started_at' => now(), 'completed_at' => now(), 'verified_by' => $this->ops->id, 'verified_at' => now(), 'approved_version' => 1]);
        }

        return $task;
    }

    private function listed(User $user, string $route, DesignTask $task, array $query = []): bool
    {
        return str_contains($this->actingAs($user)->get(route($route, $query + ['search' => $task->task_id]))->assertOk()->getContent(), 'data-row="'.$task->task_id.'"');
    }

    private function hold(DesignTask $task, string $reason = 'Client asked to wait')
    {
        return $this->actingAs($this->head)->from(route('ops-head.jobs.show', $task->task_id))->post(route('ops-head.jobs.hold', $task->task_id), ['reason' => $reason]);
    }

    // ------------------------------------------------------------------ login and access

    public function test_admin_creates_an_operations_head_who_logs_in_to_their_own_dashboard(): void
    {
        $admin = $this->user('admin');
        $email = "head.{$this->tag}@adinn-test.com";
        $this->actingAs($admin)->get(route('admin.users.create'))->assertOk()->assertSee('Operations Head');
        $this->post(route('admin.users.store'), [
            'name' => 'Head '.$this->tag, 'username' => 'head'.strtolower($this->tag), 'employee_code' => 'EMPH'.$this->tag, 'email' => $email,
            'role_name' => 'Operations Head', 'phone_number' => '9876501234', 'role' => 'operations_head', 'is_active' => '1',
            'password' => 'Secret@123', 'password_confirmation' => 'Secret@123',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.users.index'));
        $head = User::where('email', $email)->sole();
        $this->assertSame(['operations_head', true], [$head->role, (bool) $head->is_active]);

        $this->post(route('logout'));
        $this->post(route('login'), ['login' => $email, 'password' => 'Secret@123'])->assertRedirect(route('ops-head.dashboard'));
        $this->get(route('ops-head.dashboard'))->assertOk()->assertSee('data-testid="oh-nav-jobs"', false)->assertSee('data-testid="oh-nav-calendar"', false)
            ->assertDontSee('Submission Job')->assertDontSee('Approved Jobs');
        // Profile: opens from the sidebar with their own details.
        $this->get(route('profile.show'))->assertOk()->assertSee('Head '.$this->tag)->assertSee('Operations Head')->assertSee('All verticals');

        // Deactivated: the login is refused.
        $this->post(route('logout'));
        $head->update(['is_active' => false]);
        $this->post(route('login'), ['login' => $email, 'password' => 'Secret@123']);
        $this->assertGuest();
    }

    public function test_other_roles_cannot_open_or_use_the_operations_head_pages(): void
    {
        $task = $this->job();
        foreach ([$this->ops, $this->manager, $this->printer, $this->bd, $this->user('designer'), $this->user('admin')] as $user) {
            $this->actingAs($user)->get(route('ops-head.dashboard'))->assertForbidden();
            $this->get(route('ops-head.jobs.show', $task->task_id))->assertForbidden();
            $this->post(route('ops-head.jobs.hold', $task->task_id), ['reason' => 'x'])->assertForbidden();
            $this->post(route('ops-head.jobs.reject', $task->task_id), ['reject_reason' => 'x', 'reject_confirm' => 1])->assertForbidden();
        }
        $this->assertNull($task->fresh()->head_control);
    }

    // ------------------------------------------------------------------ monitoring

    public function test_dashboard_and_all_jobs_show_every_vertical_with_counts_and_filters(): void
    {
        $ready = $this->job();
        $outdoor = $this->job(['vertical' => 'outdoor', 'operations_status' => 'received', 'printing_method' => null, 'flex_ready_deadline_at' => null], false);
        $rework = $this->job(['operations_status' => 'correction_required', 'status' => 'rework', 'printing_method' => 'outsource'], false);
        $printing = $this->job();
        app(PrintingWorkflowService::class)->allocate($printing, $this->manager, 'grando_solvent');
        app(PrintingWorkflowService::class)->start($printing, $this->printer);

        $resub = $this->job(['operations_status' => 'resubmitted', 'printing_method' => 'in_house'], false);
        $review = $this->job(['operations_status' => 'under_review'], false);
        $page = $this->actingAs($this->head)->get(route('ops-head.dashboard'))->assertOk()->assertDontSee('Ready for Printing')->getContent();
        foreach (['new', 'yet_to_review', 'hold', 'rework', 'resubmitted', 'yet_to_print', 'printed', 'partially_collected', 'collected'] as $key) {
            $this->assertMatchesRegularExpression('/data-testid="oh-count-'.$key.'">\d+</', $page);
        }
        $this->assertStringNotContainsString('oh-count-rejected', $page);
        $this->assertTrue($this->listed($this->head, 'ops-head.jobs.index', $resub, ['status' => 'resubmitted']));
        $this->assertTrue($this->listed($this->head, 'ops-head.jobs.index', $review, ['status' => 'yet_to_review']));

        foreach ([$ready, $outdoor, $rework, $printing] as $task) {
            $this->assertTrue($this->listed($this->head, 'ops-head.jobs.index', $task));
        }
        $this->get(route('ops-head.jobs.index', ['search' => $outdoor->task_id]))->assertSee('Outdoor')->assertSee('New')->assertSee('Awaiting Operations review');
        $this->get(route('ops-head.jobs.index', ['search' => $printing->task_id]))->assertSee('Printing · Grando Solvent');

        $this->assertTrue($this->listed($this->head, 'ops-head.jobs.index', $ready, ['status' => 'yet_to_print']));
        $this->assertFalse($this->listed($this->head, 'ops-head.jobs.index', $ready, ['status' => 'printed']));
        $this->assertTrue($this->listed($this->head, 'ops-head.jobs.index', $printing, ['status' => 'yet_to_print', 'stage' => 'printing']));
        $this->assertTrue($this->listed($this->head, 'ops-head.jobs.index', $rework, ['status' => 'rework', 'stage' => 'designer_rework', 'method' => 'outsource']));
        // Printing Jobs: the In-house jobs with the Printing Team only.
        $this->assertTrue($this->listed($this->head, 'ops-head.printing.index', $printing));
        $this->assertTrue($this->listed($this->head, 'ops-head.printing.index', $ready));
        $this->assertFalse($this->listed($this->head, 'ops-head.printing.index', $outdoor));
        $this->get(route('ops-head.printing.index', ['search' => $printing->task_id]))->assertSee('Grando Solvent')->assertSee('Yet to Print');
        $this->assertFalse($this->listed($this->head, 'ops-head.jobs.index', $rework, ['method' => 'in_house']));
        $this->assertTrue($this->listed($this->head, 'ops-head.jobs.index', $outdoor, ['vertical' => 'outdoor']));
        $this->assertFalse($this->listed($this->head, 'ops-head.jobs.index', $outdoor, ['vertical' => 'signage']));
        $this->assertTrue(str_contains($this->get(route('ops-head.jobs.index', ['search' => 'Head board']))->getContent(), 'data-row="'.$ready->task_id.'"'), 'Search by task name.');
        // The executive still sees only their own vertical.
        $this->actingAs($this->ops)->get(route('operations.submissions.show', $outdoor->task_id))->assertNotFound();
    }

    public function test_job_page_shows_the_timeline_and_every_review_cycle_and_stage_read_only(): void
    {
        $task = $this->job([], false);
        $logger = app(OperationsActivityLogger::class);
        $first = OperationsReviewCycle::create(['design_task_id' => $task->id, 'cycle_no' => 1, 'rework_no' => 0, 'status' => OperationsReviewCycle::STATUS_CORRECTION_REQUESTED, 'started_at' => now()->subHours(5), 'started_by' => $this->ops->id, 'correction_requested_at' => now()->subHours(4), 'correction_requested_by' => $this->ops->id]);
        $stage = OperationsReviewStage::create(['review_cycle_id' => $first->id, 'stage_key' => 'content_verification', 'result' => OperationsReviewStage::RESULT_CORRECTION, 'reasons' => ['wrong_project_number'], 'remarks' => 'Fix the project number '.$this->tag, 'reviewed_by' => $this->ops->id, 'saved_at' => now()->subHours(4)]);
        OperationsReviewItem::create(['review_stage_id' => $stage->id, 'item_key' => 'project_number', 'result' => OperationsReviewItem::FAILED, 'reason_key' => 'wrong_project_number', 'reviewed_by' => $this->ops->id, 'reviewed_at' => now()->subHours(4)]);
        OperationsReviewItem::create(['review_stage_id' => $stage->id, 'item_key' => 'text_spelling', 'result' => OperationsReviewItem::PASSED, 'reviewed_by' => $this->ops->id, 'reviewed_at' => now()->subHours(4)]);
        $logger->log($task, 'correction', 'correction_requested', 'Correction sent to the Designer.', $this->ops, $first, ['from' => 'under_review', 'to' => 'correction_required']);
        $second = OperationsReviewCycle::create(['design_task_id' => $task->id, 'cycle_no' => 2, 'rework_no' => 1, 'status' => OperationsReviewCycle::STATUS_VERIFIED, 'started_at' => now()->subHour(), 'verified_at' => now(), 'verified_by' => $this->ops->id, 'approved_version' => 2]);
        OperationsReviewStage::create(['review_cycle_id' => $second->id, 'stage_key' => 'content_verification', 'result' => OperationsReviewStage::RESULT_VERIFIED, 'reviewed_by' => $this->ops->id, 'saved_at' => now()]);
        $logger->log($task, 'approval', 'job_approved', 'Job approved for In-house printing.', $this->ops, $second, ['from' => 'under_review', 'to' => 'approved']);
        app(PrintingWorkflowService::class)->allocate($task, $this->manager, 'grando_solvent');

        $page = $this->actingAs($this->head)->get(route('ops-head.jobs.show', $task->task_id))->assertOk()
            ->assertSeeInOrder(['Designer Submitted', 'Operational Team Verified', 'Rework', 'Resubmitted', 'Approved', 'Machine Allocation', 'Printed', 'Collected'])
            ->assertSee('data-testid="oh-step-rework" data-state="done"', false)->assertSee('data-testid="oh-step-approved" data-state="done"', false)
            ->assertSee('data-testid="oh-step-machine" data-state="current"', false)->assertSee('data-testid="oh-step-printed" data-state="pending"', false)
            ->assertSee('Machine allocated')
            ->assertSee('Sent back to the Designer for rework')->assertDontSee('Correction sent to the Designer.')->assertSee('Fix the project number '.$this->tag)->assertSee('Reason: Wrong project number')
            ->assertSee('Reviewed by '.$this->ops->name)->assertSee('Machine allocated · Grando Solvent')->getContent();
        // All seven stages in each of the two cycles.
        $this->assertSame(2 * ReviewChecklist::count(), substr_count($page, 'data-testid="oh-stage-card"'));
        foreach (ReviewChecklist::stageKeys() as $key) {
            $this->assertStringContainsString(e(ReviewChecklist::stageLabel($key)), $page);
        }
        // Monitoring only: no review controls, and the review service refuses the Head.
        $content = (string) strstr($page, 'data-testid="oh-job"'); // the page, without the shared layout
        $this->assertStringNotContainsString('wire:click', $content);
        $this->assertStringNotContainsString('data-testid="opsr-', $content);
        $this->assertStringNotContainsString(route('operations.submissions.show', $task->task_id), $page);
        $this->expectException(AuthorizationException::class);
        app(SubmissionReviewService::class)->saveRemark($task, $this->head, 'content_verification', 'changed');
    }

    public function test_calendar_shows_flex_ready_deadlines_with_hold_and_without_rejected_jobs(): void
    {
        $at = now()->startOfMonth()->addDays(10)->setTime(15, 0);
        $ready = $this->job(['flex_ready_deadline_at' => $at]);
        $review = $this->job(['flex_ready_deadline_at' => $at, 'operations_status' => 'under_review'], false);
        $held = $this->job(['flex_ready_deadline_at' => $at]);
        $gone = $this->job(['flex_ready_deadline_at' => $at]);
        $this->hold($held, 'Waiting for client PO');
        $this->post(route('ops-head.jobs.reject', $gone->task_id), ['reject_reason' => 'Cancelled', 'reject_confirm' => 1]);

        $page = $this->actingAs($this->head)->get(route('ops-head.calendar', ['view' => 'month', 'date' => $at->format('Y-m-d')]))->assertOk()
            ->assertSee('data-testid="cal-status-on_hold"', false)->assertDontSee('Open Job Review')->getContent();
        $json = json_decode(html_entity_decode(preg_replace('/^.*?<script type="application\/json"[^>]*>(.*?)<\/script>.*$/s', '$1', $page)), true);
        $this->assertIsArray($json, 'The calendar data is on the page.');
        $byId = collect($json)->keyBy('task_id');
        $this->assertSame(['Yet to Print', 'In Review', 'On Hold'], [$byId[$ready->task_id]['status'], $byId[$review->task_id]['status'], $byId[$held->task_id]['status']]);
        $this->assertSame('Waiting for client PO', $byId[$held->task_id]['hold_reason']);
        $this->assertSame($at->format('Y-m-d'), $byId[$ready->task_id]['date']);
        $this->assertSame(route('ops-head.jobs.show', $ready->task_id), $byId[$ready->task_id]['url']);
        $this->assertFalse($byId->has($gone->task_id), 'A rejected job is not on the calendar.');
        // The calendar has no deadline controls.
        $this->assertStringNotContainsString('method="POST"', (string) strstr($page, 'data-testid="cal-statuses"'));
    }

    // ------------------------------------------------------------------ hold / release

    public function test_hold_blocks_machine_allocation_until_the_head_releases_it(): void
    {
        $task = $this->job();
        $this->hold($task, ' ')->assertSessionHasErrors('reason');
        $this->assertNull($task->fresh()->head_control);

        $before = $task->fresh()->only(['status', 'operations_status', 'printing_method']);
        $this->hold($task)->assertSessionHasNoErrors()->assertRedirect(route('ops-head.jobs.show', $task->task_id));
        $fresh = $task->fresh();
        $this->assertSame(['hold', 'Client asked to wait', $this->head->id], [$fresh->head_control, $fresh->head_control_reason, $fresh->head_control_by]);
        $this->assertNotNull($fresh->head_control_at);
        $this->assertSame($before, $fresh->only(array_keys($before)), 'The job status is kept.');
        $log = OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'head_hold')->sole();
        $this->assertSame([$this->head->id, 'operations_head', 'Yet to Print', 'On Hold', 'Client asked to wait'], [$log->user_id, $log->user_role, $log->meta['from'], $log->meta['to'], $log->meta['remarks']]);
        $this->hold($task)->assertSessionHasErrors('reason');
        Notification::assertSentTo($this->manager, PrintingUpdateNotification::class, fn ($n) => str_contains(json_encode($n->toArray($this->manager)), 'On Hold'));
        Notification::assertSentTo($this->ops, PrintingUpdateNotification::class);

        $this->get(route('ops-head.jobs.show', $task->task_id))->assertSee('data-testid="oh-release"', false)->assertDontSee('data-testid="oh-hold"', false)->assertSee('On Hold')->assertSee('Job put On Hold by the Operations Head')->assertSee('Nobody can move this job until it is released.');

        // Printing Manager: still listed, marked On Hold with the reason; allocation is disabled and refused.
        $this->assertTrue($this->listed($this->manager, 'printing.incoming.index', $task));
        $this->get(route('printing.incoming.index', ['search' => $task->task_id]))->assertSee('data-testid="pt-head-hold"', false);
        $this->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('data-testid="pt-head-banner"', false)->assertSee('Client asked to wait')
            ->assertDontSee('data-testid="pt-machines"', false)->assertDontSee('data-testid="pt-to-outsource"', false);
        $this->post(route('printing.job.allocate', $task->task_id), ['machine' => 'grando_solvent'])->assertSessionHasErrors('head_control');
        $this->assertSame(0, PrintingAllocation::where('design_task_id', $task->id)->count());
        // The Operations Executive cannot move it either (their own Hold / Resume included).
        try {
            app(SubmissionReviewService::class)->resume($task->fresh(), $this->ops);
            $this->fail('An executive action went through a Head hold.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('On Hold by the Operations Head', json_encode($e->errors()));
        }

        // Release: confirmed, recorded, and allocation works again.
        $this->actingAs($this->head)->post(route('ops-head.jobs.release', $task->task_id))->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], [$task->fresh()->head_control, $task->fresh()->head_control_reason, $task->fresh()->head_control_by]);
        $release = OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'head_released')->sole();
        $this->assertSame(['On Hold', 'Yet to Print', 'Client asked to wait'], [$release->meta['from'], $release->meta['to'], $release->meta['hold_reason']]);
        $this->post(route('ops-head.jobs.release', $task->task_id))->assertSessionHasErrors('release');
        $this->actingAs($this->manager)->post(route('printing.job.allocate', $task->task_id), ['machine' => 'grando_solvent'])->assertSessionHasNoErrors();
        $this->assertSame('ready', PrintingAllocation::where('design_task_id', $task->id)->sole()->status);
    }

    public function test_a_job_can_be_held_until_it_is_fully_collected_and_a_held_job_cannot_be_finished_or_collected(): void
    {
        $task = $this->job();
        $flow = app(PrintingWorkflowService::class);
        $flow->allocate($task, $this->manager, 'grando_solvent');
        $flow->start($task, $this->printer);
        $this->hold($task)->assertSessionHasNoErrors();

        $page = $this->actingAs($this->printer)->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('data-testid="pt-head-banner"', false)->getContent();
        $this->assertMatchesRegularExpression('/data-testid="pt-complete"\s+disabled/', $page);
        $operate = fn (string $action, array $data = []) => $this->actingAs($this->printer)->from(route('printing.job.show', $task->task_id))->post(route('printing.job.operate', [$task->task_id, $action]), $data);
        $operate('complete', ['printed_quantity' => 1])->assertSessionHasErrors('head_control');
        $operate('stop', ['reason' => 'Held by head'])->assertSessionHasNoErrors();
        $operate('resume')->assertSessionHasErrors('head_control');
        $this->actingAs($this->manager)->post(route('printing.job.reallocate', $task->task_id), ['machine' => 'hp_latex_570', 'note' => 'x'])->assertSessionHasErrors('head_control');

        $this->actingAs($this->head)->post(route('ops-head.jobs.release', $task->task_id))->assertSessionHasNoErrors();
        $operate('resume')->assertSessionHasNoErrors();
        $operate('complete', ['printed_quantity' => 1])->assertSessionHasNoErrors();

        // Printed but not collected: the Head can still hold it, and then nobody can record a collection.
        $collect = fn (string $status) => $this->actingAs($this->printer)->post(route('printing.collection.store'), ['task_id' => $task->task_id, 'employee_name' => 'Ravi Kumar', 'employee_id' => 'EMP-101', 'status' => $status]);
        $this->hold($task, 'Wrong colour, check first')->assertSessionHasNoErrors();
        $collect('partial')->assertSessionHasErrors('task_id');
        $this->assertSame(0, \App\Models\PrintingCollection::where('design_task_id', $task->id)->count());
        $this->actingAs($this->head)->get(route('ops-head.jobs.show', $task->task_id))->assertSee('Job put On Hold by the Operations Head')->assertSee('Wrong colour, check first');
        $this->actingAs($this->head)->post(route('ops-head.jobs.release', $task->task_id))->assertSessionHasNoErrors();

        // Partly collected: still possible; fully collected: no more Hold or Reject.
        $confirm = fn () => $this->actingAs($this->printer)->post(route('printing.collection.confirm', \App\Models\PrintingCollection::where('design_task_id', $task->id)->whereNull('confirmed_at')->sole()));
        $collect('partial')->assertSessionHasNoErrors();
        $confirm()->assertSessionHasNoErrors();
        $this->actingAs($this->head)->get(route('ops-head.jobs.show', $task->task_id))->assertSee('data-testid="oh-hold"', false)->assertSee('data-testid="oh-reject"', false);
        $collect('full')->assertSessionHasNoErrors();
        $confirm()->assertSessionHasNoErrors();
        $this->hold($task)->assertSessionHasErrors('reason');
        $this->actingAs($this->head)->get(route('ops-head.jobs.show', $task->task_id))->assertSee('Collected')->assertDontSee('data-testid="oh-hold"', false)->assertDontSee('data-testid="oh-reject"', false);
    }

    public function test_outsource_jobs_are_split_into_operations_and_printing_team_tabs_and_the_manager_sees_the_timeline(): void
    {
        $byOps = $this->job(['printing_method' => 'outsource']);
        $byPrinting = $this->job(['printing_method' => 'outsource']);
        \App\Models\PrintingEvent::create(['design_task_id' => $byPrinting->id, 'print_id' => $byPrinting->print_id, 'task_ref' => $byPrinting->task_id, 'action' => 'route_changed', 'user_id' => $this->manager->id, 'user_name' => $this->manager->name, 'user_role' => 'printing_manager', 'previous_value' => 'in_house', 'new_value' => 'outsource', 'reason' => 'Machine down']);
        $inHouse = $this->job();

        $this->assertTrue($this->listed($this->head, 'ops-head.outsource.index', $byOps));
        $this->assertFalse($this->listed($this->head, 'ops-head.outsource.index', $byPrinting));
        $this->assertTrue($this->listed($this->head, 'ops-head.outsource.index', $byPrinting, ['tab' => 'printing']));
        $this->assertFalse($this->listed($this->head, 'ops-head.outsource.index', $byOps, ['tab' => 'printing']));
        $this->assertTrue($this->listed($this->head, 'ops-head.printing.index', $inHouse));
        $this->assertFalse($this->listed($this->head, 'ops-head.printing.index', $byOps));

        // The Printing Manager's job page shows the same timeline, read only; the printer's does not.
        $this->actingAs($this->manager)->get(route('printing.job.show', $inHouse->task_id))->assertOk()
            ->assertSee('data-testid="oh-flow"', false)->assertSeeInOrder(['Designer Submitted', 'Operational Team Verified', 'Machine Allocation', 'Printed', 'Collected']);
        app(PrintingWorkflowService::class)->allocate($inHouse, $this->manager, 'grando_solvent');
        $this->actingAs($this->printer)->get(route('printing.job.show', $inHouse->task_id))->assertOk()->assertDontSee('data-testid="oh-flow"', false);
    }

    // ------------------------------------------------------------------ reject

    public function test_reject_is_permanent_and_keeps_the_job_out_of_printing(): void
    {
        $task = $this->job();
        $reject = fn (array $data) => $this->actingAs($this->head)->from(route('ops-head.jobs.show', $task->task_id))->post(route('ops-head.jobs.reject', $task->task_id), $data);
        $reject(['reject_reason' => '', 'reject_confirm' => 1])->assertSessionHasErrors('reject_reason');
        $reject(['reject_reason' => 'Client cancelled'])->assertSessionHasErrors('reject_confirm');
        $this->assertNull($task->fresh()->head_control);

        $this->hold($task); // a held job can still be rejected
        $reject(['reject_reason' => 'Client cancelled', 'reject_confirm' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['rejected', 'Client cancelled', 'approved'], [$task->fresh()->head_control, $task->fresh()->head_control_reason, $task->fresh()->operations_status]);
        $log = OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'head_rejected')->sole();
        $this->assertSame(['On Hold', 'Rejected', 'Client cancelled'], [$log->meta['from'], $log->meta['to'], $log->meta['remarks']]);
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'head_hold')->exists(), 'Earlier history is kept.');

        // No Release, no Hold, no second Reject.
        $this->get(route('ops-head.jobs.show', $task->task_id))->assertOk()->assertSee('Rejected permanently')->assertSee('Client cancelled')
            ->assertDontSee('data-testid="oh-release"', false)->assertDontSee('data-testid="oh-hold"', false)->assertDontSee('data-testid="oh-reject"', false);
        $this->post(route('ops-head.jobs.release', $task->task_id))->assertSessionHasErrors('release');
        $this->hold($task)->assertSessionHasErrors('reason');
        $reject(['reject_reason' => 'Again', 'reject_confirm' => 1])->assertSessionHasErrors('reject_reason');
        $this->assertFalse($this->listed($this->head, 'ops-head.jobs.index', $task), 'Rejected jobs leave All Jobs.');
        $this->get(route('ops-head.rejected.index'))->assertOk()->assertSee($task->task_id)->assertSee('Client cancelled');

        // Printing Manager: out of the queues, refused, the page shows why.
        $this->assertFalse($this->listed($this->manager, 'printing.incoming.index', $task));
        $this->get(route('printing.job.show', $task->task_id))->assertNotFound();
        $this->post(route('printing.job.allocate', $task->task_id), ['machine' => 'grando_solvent'])->assertNotFound();
        // The Operations Executive no longer sees it either.
        $this->actingAs($this->ops)->get(route('operations.submissions.show', $task->task_id))->assertNotFound();
        $this->assertSame(0, PrintingAllocation::where('design_task_id', $task->id)->count());
        $this->assertTrue(DesignTask::whereKey($task->id)->exists(), 'Nothing is deleted.');
    }
}
