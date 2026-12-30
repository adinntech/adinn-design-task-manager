<?php

namespace Tests\Feature\Operations;

use App\Models\DesignTask;
use App\Models\User;
use App\Services\Printing\PrintingWorkflowService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Printing Team pages (Dashboard, Printing Job, Outsource, Calendar) and the Calendar shared with
 * the Operational Team. Runs inside a transaction on a scratch DB (CLAUDE.md -> Testing).
 */
class PrintingTeamCalendarTest extends TestCase
{
    use DatabaseTransactions;

    private string $tag;

    private User $bd;

    private User $designer;

    private User $ops;

    private User $manager;

    private User $printer;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        $this->tag = strtoupper(Str::random(6));
        $this->bd = $this->user('bd');
        $this->designer = $this->user('designer');
        $this->ops = $this->user('operations', ['operation_verticals' => ['signage']]);
        $this->manager = $this->user('printing_manager');
        $this->printer = $this->user('printer');
    }

    private function user(string $role, array $attributes = []): User
    {
        static $n = 0;
        $n++;
        $local = strtolower("{$role}{$n}.pt{$this->tag}");

        return User::create($attributes + [
            'name' => ucwords(str_replace('_', ' ', $role)).' '.$n, 'username' => $local, 'email' => "{$local}@adinn-test.com",
            'password' => 'Password@123', 'role' => $role, 'is_active' => true,
        ]);
    }

    private function job(string $vertical, array $attributes): DesignTask
    {
        static $n = 0;
        $n++;

        return DesignTask::create($attributes + [
            'task_id' => "DT-PT{$this->tag}-{$n}", 'print_id' => "PF-PT{$this->tag}-{$n}",
            'assigned_at' => now()->subDays(3), 'assigned_by' => $this->bd->id,
            'task_name' => "Board {$n}", 'vertical' => $vertical, 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => "Client {$this->tag} {$n}", 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id, 'total_creatives' => 1, 'status' => 'completed',
            'zoho_project_number' => "Z{$this->tag}{$n}", 'requirements' => ['location' => 'Chennai'],
            'operations_status' => 'received', 'operations_team' => $vertical,
            'operations_handed_over_at' => now()->subHour(), 'operations_handed_over_by' => $this->designer->id,
            'print_type' => 'solvent_backlit', 'print_material' => 'Backlit Flex', 'print_sq_ft' => 40,
            'printing_attachments' => [['disk' => 'spaces', 'path' => "print/{$n}/board-v1.pdf", 'name' => 'board-v1.pdf', 'size' => 2048]],
        ]);
    }

    public function test_printing_logins_land_on_the_printing_dashboard(): void
    {
        foreach ([$this->manager, $this->printer] as $user) {
            $this->post(route('login'), ['login' => $user->email, 'password' => 'Password@123'])->assertRedirect(route('printing.dashboard'));
            $this->post(route('logout'));
        }
    }

    /** Menu labels of the sidebar, in order. */
    private function sidebar(string $html): array
    {
        $aside = Str::between($html, 'id="workspaceSidebar"', 'data-testid="ops-sidebar-logout"');
        preg_match_all('/<a href="[^"]*\/printing\/[^"]+" class="[^>]*>(.*?)<\/a>/s', $aside, $m);

        return array_map(fn ($a) => trim(preg_replace('/\s+/', ' ', strip_tags($a))), $m[1]);
    }

    public function test_printing_manager_and_printer_sidebars(): void
    {
        $this->actingAs($this->manager)->get(route('printing.dashboard'))->assertRedirect(route('printing.incoming.index'));
        $page = $this->get(route('printing.incoming.index'))->assertOk();
        $this->assertSame(['Incoming Jobs', 'Printing Jobs', 'Outsource Jobs', 'Shift Timings', 'Collection Monitoring', 'Printing Performance'], $this->sidebar($page->getContent()));
        $page->assertDontSee('pt-nav-calendar', false)
            ->assertSee('Printing Team')->assertSee('data-testid="ops-sidebar-logout"', false)
            ->assertDontSee(route('operations.submissions.index'), false);

        $this->actingAs($this->printer)->get(route('printing.dashboard'))->assertRedirect(route('printing.jobs.index'));
        $printer = $this->get(route('printing.jobs.index'))->assertOk();
        $this->assertSame(['Printing Jobs', 'Printing History', 'Collection', 'Performance'], $this->sidebar($printer->getContent()));
        $this->actingAs($this->printer)->get(route('printing.outsource.index'))->assertForbidden();
        $this->actingAs($this->printer)->get(route('printing.calendar'))->assertOk();
        $this->actingAs($this->printer)->get(route('profile.show'))->assertOk();
    }

    public function test_printing_team_cannot_open_operations_pages_and_others_cannot_open_printing(): void
    {
        foreach ([$this->manager, $this->printer] as $user) {
            $this->actingAs($user)->get(route('operations.submissions.index'))->assertForbidden();
            $this->actingAs($user)->get(route('operations.calendar'))->assertForbidden();
        }
        foreach ([$this->ops, $this->designer, $this->bd] as $user) {
            $this->actingAs($user)->get(route('printing.dashboard'))->assertForbidden();
            $this->actingAs($user)->get(route('printing.calendar'))->assertForbidden();
        }
    }

    public function test_printing_job_and_outsource_list_approved_jobs_of_every_vertical(): void
    {
        $inHouse = $this->job('signage', ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => now()->addDays(2)]);
        $otherVertical = $this->job('roadshow', ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => now()->addDay()]);
        $outsource = $this->job('signage', ['operations_status' => 'approved', 'printing_method' => 'outsource']);
        $underReview = $this->job('signage', ['operations_status' => 'under_review', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => now()->addDay()]);

        // In-house jobs reach Printing Jobs once a machine is allocated.
        $this->actingAs($this->manager)->get(route('printing.jobs.index', ['search' => $this->tag]))->assertOk()->assertDontSee($inHouse->task_id);
        foreach ([$inHouse, $otherVertical] as $job) {
            app(PrintingWorkflowService::class)->allocate($job, $this->manager, 'grando_solvent', 'Size checked');
        }
        $this->get(route('printing.jobs.index', ['search' => $this->tag]))->assertOk()
            ->assertSee($inHouse->task_id)->assertSee($otherVertical->task_id)
            ->assertDontSee($outsource->task_id)->assertDontSee($underReview->task_id)->assertSee('Grando Solvent');

        $this->actingAs($this->manager)->get(route('printing.outsource.index', ['search' => $this->tag]))->assertOk()
            ->assertSee($outsource->task_id)->assertDontSee($inHouse->task_id);
    }

    public function test_calendar_shows_jobs_on_their_flex_ready_deadline(): void
    {
        $at = Carbon::create(2031, 3, 12, 17, 30);
        $mine = $this->job('signage', ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => $at]);
        $review = $this->job('signage', ['operations_status' => 'under_review', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => $at->copy()->addDay()]);
        $roadshow = $this->job('roadshow', ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => $at]);
        $nextMonth = $this->job('signage', ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => $at->copy()->addMonth()]);

        // Operational Team (signage only): month view, events on their day, Job Review links.
        $page = $this->actingAs($this->ops)->get(route('operations.calendar', ['view' => 'month', 'date' => '2031-03-01']))->assertOk();
        $page->assertSee('March 2031')->assertSee('data-view="month"', false)
            ->assertSee($mine->task_id)->assertDontSee($review->task_id)->assertSee('05:30 PM')
            ->assertDontSee($roadshow->task_id)->assertDontSee($nextMonth->task_id)
            ->assertSee('operations/submissions/'.$mine->task_id, false)
            ->assertDontSee('ops-nav-calendar', false);

        // Printing Team: every vertical; links to the job page.
        $print = $this->actingAs($this->manager)->get(route('printing.calendar', ['view' => 'month', 'date' => '2031-03-20']))->assertOk();
        $print->assertSee($mine->task_id)->assertSee($roadshow->task_id)->assertDontSee($review->task_id)
            ->assertDontSee('operations/submissions/'.$mine->task_id, false)
            ->assertSee('printing/job/'.$mine->task_id, false);

        // Print status colours on top (a legend only, no filter lists); the review statuses are gone.
        $page->assertSeeInOrder(['data-testid="cal-status-machine_not_assigned"', 'Machine Not Assigned', 'data-testid="cal-status-yet_to_print"', 'Yet to Print', 'In Progress', 'Printed', 'Collected'], false)->assertDontSee('Yet to Review')->assertDontSee('Job status')
            ->assertDontSee('data-list-task', false)->assertDontSee('gcal-drop', false);
        // Month cells: one line per job - status dot, Task ID, Task Name.
        $row = Str::betweenFirst($page->getContent(), 'class="gcal-row gcal-t-purple"', '</button>');
        $this->assertStringContainsString('data-task="'.$mine->task_id.'"', $row);
        $this->assertStringContainsString('<i class="gcal-dot" aria-hidden="true"></i><b>'.$mine->task_id.'</b><span>'.$mine->task_name.'</span>', $row);

        // Opened without a view: the month.
        $this->actingAs($this->ops)->get(route('operations.calendar', ['date' => '2031-03-12']))->assertOk()->assertSee('data-view="month"', false)->assertSee('March 2031');
        $this->actingAs($this->manager)->get(route('printing.calendar'))->assertOk()->assertSee('data-view="month"', false)->assertSee(now()->format('F Y'));

        // Week: Monday to Sunday of the chosen date, each job a tag with its Task ID and Task Name only.
        $week = $this->actingAs($this->ops)->get(route('operations.calendar', ['view' => 'week', 'date' => '2031-03-12']))->assertOk()
            ->assertSee('data-view="week"', false)->assertSee('10 – 16 Mar 2031')->assertSeeInOrder(['Monday', 'Tuesday', 'Wednesday', $mine->task_id, 'Thursday', 'Friday', 'Saturday', 'Sunday'])
            ->assertSee('date=2031-03-05', false)->assertSee('date=2031-03-19', false)->assertDontSee($roadshow->task_id);
        $this->assertCount(7, $week->viewData('days'));
        $tag = Str::betweenFirst($week->getContent(), 'data-testid="cal-event" data-task="'.$mine->task_id.'"', '</button>');
        $this->assertSame($mine->task_id.$mine->task_name, strip_tags(Str::after($tag, '>')));

        // The Day view is gone: an old link opens the month.
        $this->actingAs($this->ops)->get(route('operations.calendar', ['view' => 'day', 'date' => '2031-03-13']))->assertOk()
            ->assertSee('data-view="month"', false)->assertDontSee('cal-view-day', false)->assertSee($mine->task_id);

        // Bad parameters fall back to this month.
        $this->actingAs($this->ops)->get(route('operations.calendar', ['view' => 'year', 'date' => '31-99-2031']))->assertOk()
            ->assertSee('data-view="month"', false)->assertSee(now()->format('F Y'));
        $this->actingAs($this->ops)->get(route('operations.calendar').'?view[]=x&date[]=y')->assertOk();
    }

    public function test_calendar_puts_priority_jobs_first_and_counts_the_rest(): void
    {
        $at = Carbon::create(2031, 5, 14, 9, 0);
        $approved = ['operations_status' => 'approved', 'printing_method' => 'in_house'];
        $jobs = [];
        foreach (['low', 'medium', 'high', 'urgent'] as $i => $priority) {
            $jobs[$priority] = $this->job('signage', $approved + ['priority' => $priority, 'flex_ready_deadline_at' => $at->copy()->addHours($i)]);
        }
        for ($i = 0; $i < 9; $i++) {
            $this->job('signage', $approved + ['priority' => 'low', 'flex_ready_deadline_at' => $at->copy()->addHours(5)]);
        }

        $events = $this->actingAs($this->ops)->get(route('operations.calendar', ['view' => 'month', 'date' => '2031-05-01']))->assertOk()
            ->assertSeeInOrder(['data-task="'.$jobs['urgent']->task_id, 'data-task="'.$jobs['high']->task_id, 'data-task="'.$jobs['medium']->task_id, '>+10 more<'], false)
            ->assertDontSee('data-task="'.$jobs['low']->task_id.'"', false)
            ->viewData('events');
        $this->assertCount(13, $events['2031-05-14']);
        $this->assertSame(['urgent', 'high', 'medium', 'low'], $events['2031-05-14']->take(4)->pluck('priority')->all());
    }

    public function test_the_status_follows_the_machine_and_the_printing_of_the_job(): void
    {
        $at = Carbon::create(2031, 7, 9, 15);
        $job = $this->job('signage', ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => $at]);
        $waiting = $this->job('signage', ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => $at]);
        $undated = $this->job('signage', ['operations_status' => 'approved', 'printing_method' => 'in_house']);
        $flow = app(PrintingWorkflowService::class);
        $keys = ['machine_not_assigned', 'yet_to_print', 'in_progress', 'printed', 'collected'];

        // The same status, label and counts for every calendar role; the other job never gets a machine
        // (a Printing Operator only gets jobs that have one).
        $check = function (string $key, string $label, string $progress, string $date = '2031-07-09') use ($job, $waiting, $undated, $keys) {
            foreach ([[$this->ops, 'operations.calendar'], [$this->manager, 'printing.calendar'], [$this->printer, 'printing.calendar']] as [$user, $route]) {
                $page = $this->actingAs($user)->get(route($route, ['view' => 'month', 'date' => '2031-07-01']))->assertOk()->assertDontSee($undated->task_id);
                $events = $page->viewData('events')->flatten(1)->keyBy('task_id');
                $operator = $user->is($this->printer);
                $this->assertSame(! $operator, $events->has($waiting->task_id));
                if ($operator && $key === 'machine_not_assigned') {
                    $this->assertFalse($events->has($job->task_id));

                    continue;
                }
                $event = $events[$job->task_id];
                $this->assertSame([$key, $label, $progress, $date], [$event['key'], $event['status'], $event['progress'], $event['date']]);
                $this->assertSame(array_merge(array_fill_keys($keys, 0), array_count_values($operator ? [$key] : [$key, 'machine_not_assigned'])), array_map(fn ($c) => $c['count'], $page->viewData('headBar')['cards']));
                foreach ($keys as $status) {
                    $shown = $this->get(route($route, ['view' => 'month', 'date' => '2031-07-01', 'status' => $status]))->assertOk()->viewData('events')->flatten(1)->pluck('task_id');
                    $this->assertSame([$status === $key, ! $operator && $status === 'machine_not_assigned'], [$shown->contains($job->task_id), $shown->contains($waiting->task_id)], $status);
                }
            }
        };

        $check('machine_not_assigned', 'Machine Not Assigned', 'Awaiting Machine');
        $flow->allocate($job, $this->manager, 'grando_solvent', 'Size checked');
        $check('yet_to_print', 'Yet to Print', 'Ready to Print');
        $flow->reallocate($job, $this->manager, collect(\App\Services\Printing\MachineCatalog::names())->keys()->first(fn ($m) => $m !== 'grando_solvent'), 'Machine under service');
        $check('yet_to_print', 'Yet to Print', 'Ready to Print');
        $job->update(['flex_ready_deadline_at' => $at->copy()->addDays(5)]); // another deadline: another day, the same status
        $check('yet_to_print', 'Yet to Print', 'Ready to Print', '2031-07-14');
        $flow->start($job, $this->printer);
        $check('in_progress', 'In Progress', 'Printing', '2031-07-14');
        $flow->stop($job, $this->printer, 'Ink refill');
        $check('in_progress', 'In Progress', 'Paused', '2031-07-14');
        $flow->reallocate($job, $this->manager, 'grando_solvent', 'Back in service'); // started already: it stays in progress
        $check('in_progress', 'In Progress', 'Paused', '2031-07-14');
        $flow->resume($job, $this->printer);
        $flow->complete($job, $this->printer, ['printed_quantity' => 1]);
        $check('printed', 'Printed', 'Printed', '2031-07-14');
        $this->assertSame(['machine_allocated', 'machine_reallocated', 'started', 'stopped', 'machine_reallocated', 'resumed', 'completed'],
            \App\Models\PrintingEvent::where('design_task_id', $job->id)->where('action', '!=', 'route_confirmed')->orderBy('id')->pluck('action')->all());
    }

    public function test_a_cancelled_allocation_counts_as_no_machine_and_a_missed_deadline_is_late_in_every_open_status(): void
    {
        $late = fn () => $this->job('signage', ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => now()->subHours(2)]);
        $flow = app(PrintingWorkflowService::class);
        [$none, $cancelled, $ready, $started] = [$late(), $late(), $late(), $late()];
        foreach ([$cancelled, $ready, $started] as $job) {
            $flow->allocate($job, $this->manager, 'grando_solvent', 'Size checked');
        }
        \App\Models\PrintingAllocation::where('design_task_id', $cancelled->id)->update(['status' => 'cancelled']);
        $flow->start($started, $this->printer);

        $events = $this->actingAs($this->manager)->get(route('printing.calendar', ['date' => now()->subHours(2)->format('Y-m-d')]))->assertOk()->viewData('events')->flatten(1)->keyBy('task_id');
        foreach ([[$none, 'machine_not_assigned'], [$cancelled, 'machine_not_assigned'], [$ready, 'yet_to_print'], [$started, 'in_progress']] as [$job, $key]) {
            $this->assertSame([$key, true, true], [$events[$job->task_id]['key'], $events[$job->task_id]['late'], $events[$job->task_id]['overdue']]);
        }
    }

    public function test_a_job_moved_to_outsource_leaves_the_calendar(): void
    {
        $job = $this->job('signage', ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => Carbon::create(2031, 6, 10, 15)]);
        $pages = [[$this->ops, 'operations.calendar'], [$this->manager, 'printing.calendar']];
        foreach ($pages as [$user, $route]) {
            $this->actingAs($user)->get(route($route, ['date' => '2031-06-10']))->assertOk()->assertSee($job->task_id);
        }
        $job->update(['printing_method' => 'outsource']);
        foreach ($pages as [$user, $route]) {
            $this->actingAs($user)->get(route($route, ['date' => '2031-06-10']))->assertOk()->assertDontSee($job->task_id);
        }
    }

    public function test_calendar_button_is_on_printing_pages_only(): void
    {
        foreach ([[$this->manager, 'printing.incoming.index', 'printing.calendar'], [$this->printer, 'printing.jobs.index', 'printing.calendar']] as [$user, $page, $calendar]) {
            $this->actingAs($user)->get(route($page))->assertOk()->assertSee('class="ops-cal-fab" data-cal-go href="'.route($calendar).'"', false);
            $this->actingAs($user)->get(route($calendar))->assertOk()->assertDontSee('class="ops-cal-fab"', false);
        }
        foreach ([[$this->designer, 'profile.show'], [$this->ops, 'operations.submissions.index']] as [$user, $page]) { // Operations open the calendar from the final approval
            $this->actingAs($user)->get(route($page))->assertOk()->assertDontSee('ops-cal-fab', false);
        }
    }
}
