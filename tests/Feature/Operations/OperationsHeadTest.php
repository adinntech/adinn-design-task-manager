<?php

namespace Tests\Feature\Operations;

use App\Models\DesignTask;
use App\Models\OperationsReviewCycle;
use App\Models\PrintingAllocation;
use App\Models\User;
use App\Notifications\PrintingUpdateNotification;
use App\Services\Printing\PrintingWorkflowService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Operations Head: Calendar only (read only, every vertical). Scratch DB only. */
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

    private function user(string $role, array $attributes = []): User
    {
        $name = strtolower(str_replace('_', '', $role).Str::random(8));

        return User::create($attributes + ['name' => ucfirst($name), 'username' => $name, 'email' => "{$name}@adinn-test.com", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    private function job(array $attributes = []): DesignTask
    {
        static $n = 0;
        $n++;
        $path = "print/{$this->tag}/{$n}/final.pdf";
        Storage::disk('spaces')->put($path, 'final');

        return DesignTask::create($attributes + [
            'task_id' => "DT-OH{$this->tag}-{$n}", 'print_id' => "PF-OH{$this->tag}-{$n}", 'assigned_at' => now()->subDays(3), 'assigned_by' => $this->bd->id,
            'task_name' => "Head board {$n}", 'vertical' => 'signage', 'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => "Client {$this->tag}",
            'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->bd->id, 'total_creatives' => 1,
            'status' => 'completed', 'zoho_project_number' => "Z{$this->tag}{$n}", 'requirements' => ['creative_width' => '10', 'creative_height' => '4'],
            'operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => now()->addDays(2), 'operations_team' => 'signage',
            'operations_handed_over_at' => now()->subDay(), 'operations_handed_over_by' => $this->bd->id, 'print_type' => 'solvent_backlit', 'print_material' => 'Star Flex', 'print_sq_ft' => 40,
            'printing_attachments' => [['disk' => 'spaces', 'path' => $path, 'name' => 'final.pdf', 'size' => 5, 'version' => 1]],
        ]);
    }

    public function test_an_operations_head_logs_in_to_a_full_screen_calendar_without_a_sidebar(): void
    {
        $this->post(route('login'), ['login' => $this->head->email, 'password' => 'Password@123'])->assertRedirect(route('ops-head.calendar'));

        foreach (['month', 'week'] as $view) {
            $page = $this->get(route('ops-head.calendar', ['view' => $view]))->assertOk()->getContent();

            // No sidebar, no workspace card, no sidebar Logout, no menu items of the old pages.
            foreach (['id="workspaceSidebar"', 'ops-workspace-card', 'ops-sidebar-logout', 'data-testid="sidebar-toggle"', 'oh-nav-', 'sidebar-nav'] as $gone) {
                $this->assertStringNotContainsString($gone, $page, "{$gone} is not on the Head calendar ({$view}).");
            }
            $this->assertStringContainsString('ops-head-shell', $page);
            $this->assertStringContainsString('ops-head-calendar.css', $page);
            $this->assertStringNotContainsString(route('operations.dashboard'), $page);

            // Profile name and avatar at the top right open the menu with Profile and the only Logout.
            $this->assertStringContainsString('ops-user-chip', $page);
            $this->assertStringContainsString('role="menuitem">Profile</a>', $page);
            $this->assertSame(1, substr_count($page, 'action="'.route('logout').'"'), 'Exactly one Logout, in the profile menu.');

            // Header: no Today button and no date picker; Month / Week plus the new status cards and filter bar.
            foreach (['data-testid="cal-today"', 'data-testid="cal-date"', 'type="date"'] as $gone) {
                $this->assertStringNotContainsString($gone, $page);
            }
            $this->assertStringContainsString('data-testid="cal-view-month"', $page);
            $this->assertStringContainsString('data-testid="cal-view-week"', $page);
            $this->assertStringContainsString('data-testid="cal-prev"', $page);
            $this->assertStringContainsString('data-testid="cal-grid"', $page);

            // The selected-day panel is a closed drawer until a date is clicked (no day is pre-selected).
            $this->assertStringContainsString('opsCalendar(true)', $page);
            $this->assertStringContainsString('gcal-drawer', $page);
            $this->assertMatchesRegularExpression('/<aside class="gcal-day gcal-drawer" x-show="panel" x-cloak/', $page);
        }

        // A date can be clicked in both views.
        $this->assertStringContainsString("@click=\"pick('", $this->get(route('ops-head.calendar', ['view' => 'month']))->getContent());
        $this->assertStringContainsString('data-testid="cal-pick-day"', $this->get(route('ops-head.calendar', ['view' => 'week']))->getContent());

        $this->get(route('ops-head.home'))->assertRedirect(route('ops-head.calendar'));
    }

    public function test_the_operations_and_printing_calendars_use_the_same_ui_with_a_close_button(): void
    {
        foreach ([[$this->ops, 'operations.calendar', 'operations.dashboard'], [$this->manager, 'printing.calendar', 'printing.dashboard'], [$this->printer, 'printing.calendar', 'printing.dashboard']] as [$user, $route, $home]) {
            $page = $this->actingAs($user)->get(route($route))->assertOk()->getContent();
            foreach (['ops-head-shell', 'ops-head-calendar.css', 'data-testid="cal-cards"', 'data-testid="cal-filters"', 'data-testid="cal-f-search"', 'gcal-drawer', 'data-testid="cal-close"'] as $has) {
                $this->assertStringContainsString($has, $page, "{$has} is on the {$route} page.");
            }
            $this->assertStringContainsString('href="'.route($home).'"', $page);
            $this->assertStringNotContainsString('id="workspaceSidebar"', $page);
            $this->assertStringNotContainsString('data-testid="cal-today"', $page);
        }
        // The close button is only on the calendar of these logins, not on the Head's (which has no other page).
        $this->actingAs($this->head)->get(route('ops-head.calendar'))->assertOk()->assertDontSee('data-testid="cal-close"', false);
    }

    public function test_every_other_page_is_closed_to_the_operations_head_by_direct_url(): void
    {
        $task = $this->job();
        $this->actingAs($this->head);

        // The old Operations Head pages and actions no longer exist.
        foreach (['dashboard', 'jobs', 'printing-jobs', 'outsource-jobs', 'rejected-jobs'] as $path) {
            $this->get('/operations-head/'.$path)->assertNotFound();
        }
        foreach (['release', 'reject'] as $action) {
            $this->post("/operations-head/jobs/{$task->task_id}/{$action}", ['reason' => 'x'])->assertStatus(404);
        }

        // The Operational Team module and the Printing Team module are not available to this role.
        foreach (['operations.dashboard', 'operations.submissions.index', 'operations.rework.index', 'operations.queue', 'operations.outsource.index', 'operations.calendar', 'printing.dashboard', 'printing.jobs.index', 'printing.calendar'] as $name) {
            $this->get(route($name))->assertForbidden();
        }
        $this->get(route('operations.submissions.show', $task->task_id))->assertForbidden();
        $this->get(route('printing.job.show', $task->task_id))->assertForbidden();

        // Files of a job are closed too.
        $this->get(route('tasks.printing-attachments.download', [$task, 0]))->assertForbidden();
        $this->assertNull($task->fresh()->head_control);
    }

    public function test_other_roles_cannot_open_the_operations_head_calendar(): void
    {
        foreach ([$this->ops, $this->manager, $this->printer, $this->bd, $this->user('designer'), $this->user('admin')] as $user) {
            $this->actingAs($user)->get(route('ops-head.calendar'))->assertForbidden();
        }
        auth()->logout();
        $this->get(route('ops-head.calendar'))->assertRedirect();
    }

    public function test_the_calendar_itself_is_unchanged_for_the_head_every_vertical_with_hold_and_without_rejected_jobs(): void
    {
        $at = now()->startOfMonth()->addDays(10)->setTime(15, 0);
        $ready = $this->job(['flex_ready_deadline_at' => $at]);
        $review = $this->job(['flex_ready_deadline_at' => $at, 'operations_status' => 'under_review']);
        $held = $this->job(['flex_ready_deadline_at' => $at, 'head_control' => 'hold', 'head_control_reason' => 'Waiting for client PO']);
        $other = $this->job(['flex_ready_deadline_at' => $at, 'vertical' => 'outdoor', 'operations_team' => 'outdoor']);
        $gone = $this->job(['flex_ready_deadline_at' => $at, 'head_control' => 'rejected', 'head_control_reason' => 'Cancelled']);

        $page = $this->actingAs($this->head)->get(route('ops-head.calendar', ['view' => 'month', 'date' => $at->format('Y-m-d')]))->assertOk()
            ->assertSee('data-testid="cal-status-on_hold"', false)->getContent();
        $json = json_decode(html_entity_decode(preg_replace('/^.*?<script type="application\/json"[^>]*>(.*?)<\/script>.*$/s', '$1', $page)), true);
        $this->assertIsArray($json, 'The calendar data is on the page.');
        $byId = collect($json)->keyBy('task_id');
        $this->assertSame(['Machine Not Assigned', 'On Hold'], [$byId[$ready->task_id]['status'], $byId[$held->task_id]['status']]);
        $this->assertFalse($byId->has($review->task_id), 'The deadline is only fixed at the final approval: a job in review is not on the calendar.');
        $this->assertSame('Waiting for client PO', $byId[$held->task_id]['hold_reason']);
        $this->assertSame($at->format('Y-m-d'), $byId[$ready->task_id]['date']);
        $this->assertTrue($byId->has($other->task_id), 'Every vertical is on the Head calendar.');
        $this->assertSame('Aborted', $byId[$gone->task_id]['status'], 'An aborted job stays on the Head calendar, labelled Aborted.');
        $this->assertFalse($byId[$gone->task_id]['can_control'], 'No control is left on an aborted job.');
        // The Head has no job page, so an event carries no link.
        $this->assertNull($byId[$ready->task_id]['url']);
    }

    public function test_the_head_timeline_names_the_user_and_time_of_every_action_and_other_calendars_do_not_change(): void
    {
        $at = now()->startOfMonth()->addDays(10)->setTime(15, 0);
        $job = $this->job(['flex_ready_deadline_at' => $at, 'operations_handed_over_by' => $this->bd->id, 'operations_handed_over_at' => $at->copy()->subDays(4)]);
        OperationsReviewCycle::create(['design_task_id' => $job->id, 'cycle_no' => 1, 'status' => OperationsReviewCycle::STATUS_VERIFIED, 'started_by' => $this->ops->id, 'started_at' => $at->copy()->subDays(3), 'completed_at' => $at->copy()->subDays(3)->addHours(2), 'verified_by' => $this->ops->id, 'verified_at' => $at->copy()->subDays(3)->addHours(2)]);
        PrintingAllocation::create(['design_task_id' => $job->id, 'machine' => 'grando_solvent', 'status' => 'printing', 'planned_sq_ft' => 40, 'allocated_by' => $this->manager->id, 'allocated_at' => $at->copy()->subDays(2), 'started_by' => $this->printer->id, 'started_at' => $at->copy()->subDay()]);

        $json = function (User $user, string $route) use ($at, $job) {
            $page = $this->actingAs($user)->get(route($route, ['view' => 'month', 'date' => $at->format('Y-m-d')]))->assertOk()->getContent();
            $data = json_decode(html_entity_decode(preg_replace('/^.*?<script type="application\/json"[^>]*>(.*?)<\/script>.*$/s', '$1', $page)), true);

            return collect($data)->keyBy('task_id')[$job->task_id]['timeline'];
        };

        $steps = collect($json($this->head, 'ops-head.calendar'))->keyBy('label');
        $this->assertSame(['Handed to Operations', 'Operations Verified', 'Machine Allocated', 'Printing Started'], $steps->keys()->all());
        $this->assertSame($this->bd->name, $steps['Handed to Operations']['by']);
        $this->assertSame($this->ops->name, $steps['Operations Verified']['by']);
        $this->assertSame($this->manager->name, $steps['Machine Allocated']['by']);
        $this->assertSame($this->printer->name, $steps['Printing Started']['by']);
        $this->assertSame($at->copy()->subDays(3)->addHours(2)->format('d M Y, h:i A'), $steps['Operations Verified']['at']);

        // The Printing Manager's popup keeps its own steps, with no extra names.
        $own = collect($json($this->manager, 'printing.calendar'));
        $this->assertSame(['Operations Verified', 'Awaiting Printing', 'Printing Started'], $own->pluck('label')->all());
        $this->assertTrue($own->every(fn ($s) => ! array_key_exists('by', $s)));
    }

    public function test_status_cards_count_the_jobs_and_the_filters_narrow_the_calendar(): void
    {
        $at = now()->startOfMonth()->addDays(10)->setTime(15, 0);
        $ready = $this->job(['flex_ready_deadline_at' => $at, 'party_name' => 'Zeta Retail']);
        $outdoor = $this->job(['flex_ready_deadline_at' => $at, 'vertical' => 'outdoor', 'operations_team' => 'outdoor']);
        $outsourced = $this->job(['flex_ready_deadline_at' => $at, 'printing_method' => 'outsource']);
        $review = $this->job(['flex_ready_deadline_at' => $at, 'operations_status' => 'under_review']);
        $held = $this->job(['flex_ready_deadline_at' => $at, 'head_control' => 'hold', 'head_control_reason' => 'Wait']);
        PrintingAllocation::create(['design_task_id' => $ready->id, 'machine' => 'grando_solvent', 'status' => 'ready', 'planned_sq_ft' => 40, 'allocated_by' => $this->manager->id, 'allocated_at' => $at->copy()->subDay()]);

        $get = function (array $query = []) use ($at) {
            $page = $this->actingAs($this->head)->get(route('ops-head.calendar', ['view' => 'month', 'date' => $at->format('Y-m-d')] + $query))->assertOk()->getContent();
            $data = json_decode(html_entity_decode(preg_replace('/^.*?<script type="application\/json"[^>]*>(.*?)<\/script>.*$/s', '$1', $page)), true);
            preg_match_all('/data-testid="cal-count-(\w+)">(\d+)</', $page, $m);

            return [$page, collect($data)->pluck('task_id')->sort()->values()->all(), array_combine($m[1], array_map('intval', $m[2]))];
        };
        $ids = fn (...$jobs) => collect($jobs)->pluck('task_id')->sort()->values()->all();

        // Cards: one per status, with the counts of the month; and the filter bar.
        [$page, $all, $counts] = $get();
        $this->assertSame($ids($ready, $outdoor, $held), $all); // not $review: its deadline is not fixed yet
        $this->assertSame(['machine_not_assigned' => 1, 'yet_to_print' => 1, 'in_progress' => 0, 'printed' => 0, 'collected' => 0, 'on_hold' => 1, 'aborted' => 0], $counts);
        foreach (['cal-cards', 'cal-filters', 'cal-f-period', 'cal-f-vertical', 'cal-f-machine', 'cal-f-search'] as $testid) {
            $this->assertStringContainsString('data-testid="'.$testid.'"', $page);
        }

        // Vertical, method, machine and search each narrow the jobs; the cards count what is left.
        $this->assertSame($ids($outdoor), $get(['vertical' => 'outdoor'])[1]);
        // Outsourced jobs are not on the Head calendar at all.
        $this->assertNotContains($outsourced->task_id, $all);
        $this->assertSame($ids($ready), $get(['machine' => 'grando_solvent'])[1]);
        $this->assertSame($ids($ready), $get(['q' => 'zeta retail'])[1]);
        $this->assertSame(['machine_not_assigned' => 1, 'yet_to_print' => 0, 'in_progress' => 0, 'printed' => 0, 'collected' => 0, 'on_hold' => 0, 'aborted' => 0], $get(['vertical' => 'outdoor'])[2]);

        // The status filter narrows the calendar; the cards keep the count of every status.
        foreach (['machine_not_assigned' => $outdoor, 'yet_to_print' => $ready, 'on_hold' => $held] as $status => $job) {
            [, $only, $withStatus] = $get(['status' => $status]);
            $this->assertSame($ids($job), $only, $status);
            $this->assertSame($counts, $withStatus, $status);
        }
        $this->assertSame([], $get(['status' => 'in_progress'])[1]);

        // Anything that is not a real option is ignored.
        $this->assertSame($all, $get(['vertical' => 'nonsense', 'status' => 'x', 'method' => 'y', 'machine' => 'z'])[1]);

        // Filters follow the Head through the arrows and the Month / Week switch.
        $page = $get(['vertical' => 'outdoor'])[0];
        $this->assertMatchesRegularExpression('/href="[^"]*vertical=outdoor[^"]*"[^>]*data-testid="cal-next"/', $page);

        // The Printing Manager gets the same calendar UI, with the print statuses and no On Hold.
        $mgr = $this->actingAs($this->manager)->get(route('printing.calendar', ['vertical' => 'outdoor']))->assertOk()->assertSee('data-testid="cal-filters"', false)->assertSee('data-testid="cal-count-yet_to_print"', false)->assertDontSee('data-testid="cal-count-on_hold"', false)->getContent();
        $this->assertStringContainsString('data-testid="cal-close"', $mgr);
    }
    public function test_the_printing_operator_filter_shows_the_jobs_an_operator_printed_or_took_over(): void
    {
        $at = now()->startOfMonth()->addDays(10)->setTime(15, 0);
        [$mine, $shared, $ready] = [$this->job(['flex_ready_deadline_at' => $at]), $this->job(['flex_ready_deadline_at' => $at]), $this->job(['flex_ready_deadline_at' => $at])];
        $other = $this->user('printer');
        foreach ([$mine, $shared, $ready] as $job) {
            PrintingAllocation::create(['design_task_id' => $job->id, 'machine' => 'grando_solvent', 'status' => 'ready', 'planned_sq_ft' => 40, 'allocated_by' => $this->manager->id, 'allocated_at' => now()->subHour()]);
        }
        $flow = app(PrintingWorkflowService::class);
        $flow->start($mine, $this->printer);
        $flow->start($shared, $other);
        $flow->stop($shared, $other, 'Shift time over', $this->printer->id); // handed over: both are its operators

        $get = function (User $user, string $route, array $query = []) use ($at) {
            $page = $this->actingAs($user)->get(route($route, ['view' => 'month', 'date' => $at->format('Y-m-d')] + $query))->assertOk();

            return [$page->viewData('events')->flatten(1)->whereIn('task_id', DesignTask::where('task_id', 'like', "DT-OH{$this->tag}-%")->pluck('task_id'))->keyBy('task_id'), $page->getContent()];
        };
        $ids = fn (...$jobs) => collect($jobs)->pluck('task_id')->sort()->values()->all();
        $shown = fn ($events) => $events->keys()->sort()->values()->all();

        foreach ([[$this->head, 'ops-head.calendar'], [$this->manager, 'printing.calendar']] as [$user, $route]) {
            [$events, $html] = $get($user, $route);
            $this->assertSame($ids($mine, $shared, $ready), $shown($events));
            $this->assertStringContainsString('data-testid="cal-f-operator"', $html);
            $this->assertSame([$this->printer->name, $other->name.', '.$this->printer->name, null], [$events[$mine->task_id]['operator'], $events[$shared->task_id]['operator'], $events[$ready->task_id]['operator']]);

            $this->assertSame($ids($mine, $shared), $shown($get($user, $route, ['operator' => (string) $this->printer->id])[0]));
            [$events, $html] = $get($user, $route, ['operator' => (string) $other->id]);
            $this->assertSame($ids($shared), $shown($events));
            $this->assertMatchesRegularExpression('/href="[^"]*operator='.$other->id.'[^"]*"[^>]*data-testid="cal-next"/', $html); // kept by the arrows

            // Only a Printing Operator can be chosen; anything else is ignored.
            $this->assertSame($ids($mine, $shared, $ready), $shown($get($user, $route, ['operator' => (string) $this->manager->id])[0]));
        }
    }
    public function test_a_custom_date_range_shows_only_jobs_inside_it_and_a_bad_range_is_ignored(): void
    {
        $base = now()->startOfMonth()->addDays(5)->setTime(10, 0);
        $in = $this->job(['flex_ready_deadline_at' => $base->copy()->addDays(2)]);
        $out = $this->job(['flex_ready_deadline_at' => $base->copy()->addDays(12)]);
        $from = $base->copy()->addDay()->format('Y-m-d');
        $to = $base->copy()->addDays(4)->format('Y-m-d');

        $page = $this->actingAs($this->head)->get(route('ops-head.calendar', ['from' => $from, 'to' => $to]))->assertOk()->assertSee('data-testid="cal-range"', false)->getContent();
        $data = json_decode(html_entity_decode(preg_replace('/^.*?<script type="application\/json"[^>]*>(.*?)<\/script>.*$/s', '$1', $page)), true);
        $ids = collect($data)->pluck('task_id');
        $this->assertTrue($ids->contains($in->task_id));
        $this->assertFalse($ids->contains($out->task_id));

        // Backwards or oversized ranges fall back to the normal month.
        $bad = $this->actingAs($this->head)->get(route('ops-head.calendar', ['from' => $to, 'to' => $from]))->assertOk()->getContent();
        $this->assertStringContainsString($base->format('F Y'), $bad);
        $this->actingAs($this->head)->get(route('ops-head.calendar', ['from' => '2026-01-01', 'to' => '2027-12-31']))->assertOk();
    }

    public function test_the_head_can_hold_continue_and_abort_a_job_from_the_calendar_and_the_printing_team_is_told(): void
    {
        $at = now()->startOfMonth()->addDays(10)->setTime(15, 0);
        $task = $this->job(['flex_ready_deadline_at' => $at]);
        PrintingAllocation::create(['design_task_id' => $task->id, 'machine' => 'grando_solvent', 'status' => 'printing', 'planned_sq_ft' => 40, 'allocated_by' => $this->manager->id, 'allocated_at' => $at->copy()->subDay(), 'started_by' => $this->printer->id, 'started_at' => $at->copy()->subHours(2)]);
        $url = fn (string $a) => route("ops-head.job.{$a}", $task->task_id);
        $event = function () use ($at, $task) {
            $page = $this->actingAs($this->head)->get(route('ops-head.calendar', ['view' => 'month', 'date' => $at->format('Y-m-d')]))->assertOk()->getContent();
            $data = json_decode(html_entity_decode(preg_replace('/^.*?<script type="application\/json"[^>]*>(.*?)<\/script>.*$/s', '$1', $page)), true);

            return collect($data)->keyBy('task_id')[$task->task_id];
        };
        $told = fn (string $title) => [$this->manager, $this->printer];

        // Only the Head may use the controls.
        foreach ([$this->ops, $this->manager, $this->printer, $this->bd] as $other) {
            $this->actingAs($other)->postJson($url('hold'), ['reason' => 'x'])->assertForbidden();
        }

        // Hold: the reason is mandatory.
        $this->actingAs($this->head)->postJson($url('hold'), ['reason' => '  '])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->assertNull($task->fresh()->head_control);
        $this->actingAs($this->head)->postJson($url('hold'), ['reason' => 'Machine service'])->assertOk();
        $this->assertSame('hold', $task->fresh()->head_control);
        $e = $event();
        $this->assertSame(['On Hold', true, 'Machine service'], [$e['status'], $e['held'], $e['hold_reason']]);
        foreach ([$this->manager, $this->printer] as $who) {
            Notification::assertSentTo($who, PrintingUpdateNotification::class, fn ($n) => str_contains(json_encode($n->toArray($who)), 'On Hold'));
        }
        $this->actingAs($this->head)->postJson($url('hold'), ['reason' => 'again'])->assertStatus(422); // already on hold

        // Continue: back to where it was, and told again.
        $this->actingAs($this->head)->postJson($url('resume'))->assertOk();
        $this->assertNull($task->fresh()->head_control);
        $this->assertFalse($event()['held']);
        foreach ([$this->manager, $this->printer] as $who) {
            Notification::assertSentTo($who, PrintingUpdateNotification::class, fn ($n) => str_contains(json_encode($n->toArray($who)), 'continued'));
        }

        // Abort: reason mandatory, permanent, shown on the calendar, nothing is clickable any more.
        $this->actingAs($this->head)->postJson($url('abort'), ['reason' => ''])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->actingAs($this->head)->postJson($url('abort'), ['reason' => 'Client cancelled the order'])->assertOk();
        $this->assertSame('rejected', $task->fresh()->head_control);
        $e = $event();
        $this->assertSame(['Aborted', true, false, 'Client cancelled the order'], [$e['status'], $e['aborted'], $e['can_control'], $e['abort_reason']]);
        $this->assertSame('Aborted', collect($e['timeline'])->last()['label']);
        foreach ([$this->manager, $this->printer] as $who) {
            Notification::assertSentTo($who, PrintingUpdateNotification::class, fn ($n) => str_contains(json_encode($n->toArray($who)), 'aborted'));
        }
        foreach (['hold', 'resume', 'abort'] as $action) {
            $this->actingAs($this->head)->postJson($url($action), ['reason' => 'x'])->assertStatus(422);
        }
        $this->assertSame('rejected', $task->fresh()->head_control);
        $this->assertDatabaseHas('design_tasks', ['id' => $task->id]); // the record stays

        // It no longer shows on the Operations / Printing calendars.
        $page = $this->actingAs($this->manager)->get(route('printing.calendar', ['view' => 'month', 'date' => $at->format('Y-m-d')]))->assertOk()->getContent();
        $this->assertStringNotContainsString($task->task_id, $page);
    }

    public function test_the_calendar_page_asks_for_a_change_marker_that_moves_when_a_job_changes(): void
    {
        $task = $this->job(['flex_ready_deadline_at' => now()->addDay()]);
        foreach ([[$this->head, 'ops-head.calendar.version', 'ops-head.calendar'], [$this->ops, 'operations.calendar.version', 'operations.calendar'], [$this->manager, 'printing.calendar.version', 'printing.calendar'], [$this->printer, 'printing.calendar.version', 'printing.calendar']] as [$user, $version, $page]) {
            $this->actingAs($user)->get(route($page))->assertOk()->assertSee(str_replace('/', '\\/', route($version)), false);
            $first = $this->actingAs($user)->getJson(route($version))->assertOk()->json('v');
            $this->assertSame($first, $this->actingAs($user)->getJson(route($version))->json('v'), 'Nothing changed: the marker is the same.');
        }
        $before = $this->actingAs($this->head)->getJson(route('ops-head.calendar.version'))->json('v');
        $this->travel(2)->seconds(); // the marker has one-second resolution
        $this->actingAs($this->head)->postJson(route('ops-head.job.hold', $task->task_id), ['reason' => 'Check'])->assertOk();
        $this->assertNotSame($before, $this->actingAs($this->head)->getJson(route('ops-head.calendar.version'))->json('v'));
        // Other roles cannot use the Head's marker.
        $this->actingAs($this->ops)->getJson(route('ops-head.calendar.version'))->assertForbidden();
    }

    public function test_a_change_to_a_calendar_job_is_pushed_to_every_open_calendar(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\Operations\OperationsCalendarChanged::class]);
        $task = $this->job(['flex_ready_deadline_at' => now()->addDay()]);
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\Operations\OperationsCalendarChanged::class);

        // The private channel is open to the four calendar roles only.
        $event = new \App\Events\Operations\OperationsCalendarChanged;
        $this->assertSame('private-operations-calendar', $event->broadcastOn()[0]->name);
        $this->assertSame('changed', $event->broadcastAs());
    }

    public function test_the_action_list_has_every_late_job_and_the_next_seven_days_with_what_each_waits_for(): void
    {
        $late = now()->subDays(5);
        $review = $this->job(['flex_ready_deadline_at' => $late, 'operations_status' => 'under_review']);
        $machine = $this->job(['flex_ready_deadline_at' => $late]);
        $held = $this->job(['flex_ready_deadline_at' => $late, 'head_control' => 'hold', 'head_control_reason' => 'Waiting for client PO']);
        $lastMonth = $this->job(['flex_ready_deadline_at' => now()->subDays(45)]);
        $aborted = $this->job(['flex_ready_deadline_at' => $late, 'head_control' => 'rejected', 'head_control_reason' => 'Cancelled']);
        $soon = $this->job(['flex_ready_deadline_at' => now()->addDays(6)->startOfDay()]);
        $later = $this->job(['flex_ready_deadline_at' => now()->addDays(7)->startOfDay()]);
        $tooOld = $this->job(['flex_ready_deadline_at' => now()->subDays(95)]);
        $list = fn (User $user, bool $head) => app(\App\Services\Operations\OperationsCalendarService::class)->actionList($user, false, $head, [])->keyBy('task_id');

        $jobs = $list($this->head, true);
        foreach ([[$machine, 'machine', 'Machine Not Assigned'], [$held, 'hold', 'On hold: Waiting for client PO'], [$lastMonth, 'machine', 'Machine Not Assigned']] as [$task, $waiting, $note]) {
            $this->assertSame([true, $waiting, $note], [$jobs[$task->task_id]['late'], $jobs[$task->task_id]['waiting'], $jobs[$task->task_id]['note']]);
        }
        $this->assertFalse($jobs[$soon->task_id]['late']);
        foreach ([$review, $aborted, $later, $tooOld] as $task) {
            $this->assertFalse($jobs->has($task->task_id), $task->task_id);
        }

        // The Operational Team: approved in-house jobs only, as on its calendar.
        $jobs = $list($this->ops, false);
        $this->assertTrue($jobs->has($machine->task_id));
        $this->assertFalse($jobs->has($review->task_id));
    }
}
