<?php

namespace Tests\Feature\Operations;

use App\Models\DesignTask;
use App\Models\OperationsReviewCycle;
use App\Models\PrintingAllocation;
use App\Models\PrintingCollection;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Notifications\PrintingUpdateNotification;
use App\Services\Printing\PrintingReportService;
use App\Services\Printing\PrintingWorkflowService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use App\Services\Operations\OperationsCalendarService;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * Collection entries: Submit, Edit once, Confirm (locked); each operator sees only their own entries, the
 * Printing Manager all, the Operational Team those of its verticals. Also the calendar and performance.
 */
class PrintingCollectionTest extends TestCase
{
    use DatabaseTransactions;

    private string $tag;

    private User $bd;

    private User $ops;

    private User $manager;

    private User $one;

    private User $two;

    protected function setUp(): void
    {
        parent::setUp();
        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        Notification::fake();
        // Start without a saved Collection Person for the test vertical (rolled back with the test).
        \App\Models\OperationsVerticalCollector::query()->where('vertical', 'signage')->delete();
        $this->tag = strtoupper(Str::random(7));
        $this->bd = $this->user('bd');
        $this->ops = $this->user('operations', ['operation_verticals' => ['signage']]);
        $this->manager = $this->user('printing_manager');
        $this->one = $this->user('printer');
        $this->two = $this->user('printer');
        $this->employees(['EMP-101' => 'Ravi Kumar', 'E/0103' => 'Anitha S', '0103' => 'Anitha S', 'E1' => 'X']);
    }

    protected function tearDown(): void
    {
        $this->at(null);
        parent::tearDown();
    }

    private function at(?string $time): void
    {
        Carbon::setTestNow($time);
        CarbonImmutable::setTestNow($time);
    }

    /**
     * Admin employee records (users.employee_code + name) for the Handover form, which only accepts an existing
     * employee. A scratch user already holding one of these codes gives it up for the test (rolled back).
     */
    private function employees(array $people): void
    {
        foreach ($people as $code => $name) {
            User::query()->where('employee_code', (string) $code)->update(['employee_code' => null]);
            $this->user('designer', ['name' => $name])->forceFill(['employee_code' => (string) $code])->save();
        }
    }

    private function user(string $role, array $attributes = []): User
    {
        $name = strtolower($role.Str::random(8));

        return User::create($attributes + ['name' => $name, 'username' => $name, 'email' => "{$name}@adinn-test.com", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    private function job(array $attributes = []): DesignTask
    {
        static $n = 0;
        $n++;
        $task = DesignTask::create($attributes + [
            'task_id' => "DT-PC{$this->tag}-{$n}", 'print_id' => "PF-PC{$this->tag}-{$n}", 'assigned_at' => now(), 'assigned_by' => $this->bd->id,
            'task_name' => "Banner {$this->tag} {$n}", 'vertical' => 'signage', 'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => 'Kumar Motors',
            'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->bd->id, 'total_creatives' => 1,
            'status' => 'completed', 'zoho_project_number' => "Z{$this->tag}{$n}", 'requirements' => ['creative_width' => '10', 'creative_height' => '4'],
            'operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => '2031-03-05 17:00:00', 'operations_team' => 'signage',
            'operations_handed_over_at' => now(), 'operations_handed_over_by' => $this->bd->id, 'print_type' => 'solvent_backlit', 'print_material' => 'Star Flex', 'print_sq_ft' => 40, 'printing_attachments' => [],
        ]);
        OperationsReviewCycle::create(['design_task_id' => $task->id, 'cycle_no' => 1, 'status' => OperationsReviewCycle::STATUS_VERIFIED, 'started_at' => now(), 'completed_at' => now(), 'verified_by' => $this->ops->id, 'verified_at' => now(), 'approved_version' => 1]);

        return $task;
    }

    private function printed(array $attributes = [], string $machine = 'grando_solvent'): DesignTask
    {
        $task = $this->job($attributes);
        $flow = app(PrintingWorkflowService::class);
        $flow->allocate($task, $this->manager, $machine, 'Checked');
        $flow->start($task, $this->one);
        $flow->complete($task, $this->one, ['printed_quantity' => 1]);

        return $task;
    }

    private function entry(DesignTask $task, string $status = 'full', ?User $by = null, array $extra = [])
    {
        return $this->actingAs($by ?? $this->one)->from(route('printing.collection.index'))
            ->post(route('printing.collection.store'), $extra + ['task_id' => $task->task_id, 'employee_name' => 'Ravi Kumar', 'employee_id' => 'EMP-101', 'status' => $status]);
    }

    private function draft(?User $by = null): PrintingCollection
    {
        return PrintingCollection::where('recorded_by', ($by ?? $this->one)->id)->whereNull('confirmed_at')->sole();
    }

    /** Submit and Confirm. */
    private function collect(DesignTask $task, string $status = 'full', ?User $by = null, array $extra = []): PrintingCollection
    {
        $this->entry($task, $status, $by, $extra)->assertSessionHasNoErrors();
        $draft = $this->draft($by);
        $this->post(route('printing.collection.confirm', $draft))->assertRedirect(route('printing.collection.index'))->assertSessionHasNoErrors();

        return $draft->fresh();
    }

    /** The table rows of a page, cell by cell. */
    private function rows(User $user, string $route, array $filters = []): array
    {
        $html = $this->actingAs($user)->get(route($route, $filters + ['search' => $this->tag]))->assertOk()->getContent();
        preg_match_all('/<tr data-row="[^"]+" data-entry="\d+">(.*?)<\/tr>/s', $html, $m);

        return array_map(fn ($r) => array_map(fn ($c) => html_entity_decode(trim(strip_tags($c))), array_slice(preg_split('/<td[^>]*>/', $r), 1)), $m[1]);
    }

    // ------------------------------------------------------------------ Task ID lookup

    public function test_task_id_fills_the_task_name_and_vertical_and_a_wrong_one_is_refused(): void
    {
        $task = $this->printed();
        $url = fn (string $id) => route('printing.collection.task', ['task_id' => $id]);
        $this->actingAs($this->one)->getJson($url($task->task_id))->assertOk()->assertExactJson(['task_id' => $task->task_id, 'task_name' => $task->task_name, 'vertical' => 'Signage', 'collector' => null,
            'checklist' => ['items' => [], 'total' => 0, 'collected' => 0, 'stage' => 'printed', 'stage_label' => 'Not collected yet']]);
        $this->getJson($url($task->print_id))->assertOk()->assertJson(['task_id' => $task->task_id]);

        $this->getJson($url('DT-NOPE'))->assertStatus(422)->assertJsonValidationErrors(['task_id' => 'No printing job has this Task ID or Task Name. Check it and try again.']);
        $this->getJson($url((string) $task->id))->assertStatus(422); // a database id is not a Task ID
        $this->getJson($url(''))->assertStatus(422)->assertJsonValidationErrors(['task_id' => 'Enter the Task ID.']);
        $waiting = $this->job();
        app(PrintingWorkflowService::class)->allocate($waiting, $this->manager, 'grando_solvent');
        $this->getJson($url($waiting->task_id))->assertStatus(422)->assertJsonValidationErrors(['task_id' => 'is not printed yet. Its status is Ready to Print']);
        $this->entry($waiting)->assertSessionHasErrors('task_id');
        $this->entry($this->job(['printing_method' => 'outsource']))->assertSessionHasErrors('task_id');
        $this->assertSame(0, PrintingCollection::where('recorded_by', $this->one->id)->count());
    }

    // ------------------------------------------------------------------ Submit, Edit once, Confirm

    public function test_submit_shows_the_confirmation_screen_and_confirm_saves_with_the_server_time(): void
    {
        $task = $this->printed(['vertical' => 'roadshow']);
        $before = $task->fresh()->getAttributes();
        $allocation = PrintingAllocation::where('design_task_id', $task->id)->sole()->getAttributes();
        $this->at('2031-03-06 10:15:30');
        // Browser values for the time, the vertical and the operator are ignored.
        $this->entry($task, 'partial', $this->two, ['collected_at' => '2020-01-01 00:00:00', 'confirmed_at' => '2020-01-01', 'vertical' => 'media', 'recorded_by' => $this->one->id, 'recorded_by_name' => 'Fake'])
            ->assertRedirect(route('printing.collection.index'))->assertSessionHasNoErrors();
        $draft = $this->draft($this->two);
        $this->assertSame(['roadshow', $this->two->id, $this->two->name, null, null, 0, 'partial'], [$draft->vertical, $draft->recorded_by, $draft->recorded_by_name, $draft->confirmed_at, $draft->collected_at, $draft->edit_count, $draft->status]);

        $page = $this->get(route('printing.collection.index'))->assertOk()->assertSee('data-testid="pc-confirm-dialog"', false)->assertSee('data-testid="pc-edit"', false)
            ->assertSee('data-testid="pc-pending"', false)->assertSee($task->task_name)->assertSee('Partially Collected')->assertSee('EMP-101');
        $this->assertSame([], $this->rows($this->two, 'printing.collection.index'), 'Not in the table before Confirm.');
        $this->assertSame([], $this->rows($this->manager, 'printing.collection.monitoring'));
        Notification::assertNotSentTo($this->manager, PrintingUpdateNotification::class, fn ($n) => str_contains(json_encode($n->toArray($this->manager)), 'collected by'));

        $this->at('2031-03-06 10:20:45');
        $this->actingAs($this->two)->post(route('printing.collection.confirm', $draft))->assertRedirect(route('printing.collection.index'))
            ->assertSessionHas('printing_status', $task->task_id.' is saved as Partially Collected by Ravi Kumar (EMP-101).');
        $entry = $draft->fresh();
        $this->assertSame(['2031-03-06 10:20:45', '2031-03-06 10:20:45'], [$entry->confirmed_at->toDateTimeString(), $entry->collected_at->toDateTimeString()]);
        $this->assertSame($before, $task->fresh()->getAttributes());
        $this->assertSame($allocation, PrintingAllocation::where('design_task_id', $task->id)->sole()->getAttributes());
        $event = PrintingEvent::where('design_task_id', $task->id)->latest('id')->first();
        $this->assertSame(['collected', 'Printed', 'Partially Collected by Ravi Kumar (EMP-101)', $this->two->id], [$event->action, $event->previous_value, $event->new_value, $event->user_id]);
        Notification::assertSentTo($this->manager, PrintingUpdateNotification::class, fn ($n) => str_contains(json_encode($n->toArray($this->manager)), 'partially collected by Ravi Kumar (EMP-101)'));
        $this->get(route('printing.collection.index'))->assertDontSee('data-testid="pc-confirm-dialog"', false)->assertDontSee('data-testid="pc-add"', false)->assertDontSee('data-testid="pc-table"', false);
        // The Printing Operator has no entries list (no Add Entry either: Collect from the job list); the Printing Manager sees the entry.
        $this->assertSame([], $this->rows($this->two, 'printing.collection.index'));
        $this->assertSame([[$task->task_name, $task->task_id, 'Ravi Kumar', 'EMP-101', 'Road Show', '06 Mar 2031, 10:20 AM', 'Partially Collected', $this->two->name]], $this->rows($this->manager, 'printing.collection.monitoring'));
    }

    public function test_the_entry_can_be_edited_once_and_is_locked_after_confirm(): void
    {
        $task = $this->printed();
        $other = $this->printed(['vertical' => 'fixtures']);
        $this->entry($task, 'partial')->assertSessionHasNoErrors();
        $draft = $this->draft();
        // Only one entry waits at a time.
        $this->entry($other)->assertSessionHasErrors(['task_id' => 'Confirm or discard the entry you already submitted before adding another one.']);

        // A wrong edit is refused and does not use up the edit.
        $this->put(route('printing.collection.update', $draft), ['task_id' => 'DT-NOPE', 'employee_name' => 'X', 'employee_id' => 'E1', 'status' => 'full'])->assertSessionHasErrors('task_id');
        $this->put(route('printing.collection.update', $draft), ['task_id' => $other->task_id, 'employee_name' => '  Anitha   S ', 'employee_id' => 'E/0103', 'status' => 'full'])->assertSessionHasNoErrors();
        $draft->refresh();
        $this->assertSame([$other->id, 'fixtures', 'Anitha S', 'E/0103', 'full', 1], [$draft->design_task_id, $draft->vertical, $draft->employee_name, $draft->employee_id, $draft->status, $draft->edit_count]);
        $this->get(route('printing.collection.index'))->assertSee('data-testid="pc-confirm-dialog"', false)->assertDontSee('data-testid="pc-edit"', false)->assertSee('cannot be edited again');
        $this->put(route('printing.collection.update', $draft), ['task_id' => $task->task_id, 'employee_name' => 'X', 'employee_id' => 'E1', 'status' => 'partial'])
            ->assertSessionHasErrors(['entry' => 'This entry was already edited once. Confirm it, or discard it and add a new entry.']);
        $this->assertSame([$other->id, 'Anitha S', 'full'], [$draft->fresh()->design_task_id, $draft->fresh()->employee_name, $draft->fresh()->status]);

        $this->post(route('printing.collection.confirm', $draft))->assertSessionHasNoErrors();
        $entry = $draft->fresh();
        foreach ([
            fn () => $this->put(route('printing.collection.update', $entry), ['task_id' => $other->task_id, 'employee_name' => 'X', 'employee_id' => 'E1', 'status' => 'partial']),
            fn () => $this->post(route('printing.collection.confirm', $entry)),
            fn () => $this->delete(route('printing.collection.destroy', $entry)),
        ] as $call) {
            $call()->assertSessionHasErrors(['entry' => 'This entry is confirmed and cannot be changed.']);
        }
        $this->assertSame($entry->getAttributes(), $entry->fresh()->getAttributes());
        foreach ([fn () => $entry->update(['status' => 'partial']), fn () => $entry->delete()] as $change) {
            try {
                $change();
                $this->fail('A confirmed entry was changed.');
            } catch (LogicException) {
            }
        }
        $this->assertSame(1, PrintingEvent::where('design_task_id', $other->id)->where('action', 'collected')->count());
    }

    public function test_discard_removes_only_an_unconfirmed_entry(): void
    {
        $task = $this->printed();
        $this->entry($task)->assertSessionHasNoErrors();
        $draft = $this->draft();
        $this->delete(route('printing.collection.destroy', $draft))->assertRedirect(route('printing.collection.index'))->assertSessionHas('printing_status', 'The entry was discarded. Nothing was saved.');
        $this->assertNull($draft->fresh());
        $this->assertSame(0, PrintingEvent::where('design_task_id', $task->id)->where('action', 'collected')->count());
        $this->collect($task); // a new entry can be made
    }

    public function test_both_statuses_partial_entries_then_full_and_nothing_after_full(): void
    {
        $task = $this->printed();
        $this->collect($task, 'partial');
        $this->collect($task, 'partial', $this->two);
        $this->assertSame('completed', PrintingAllocation::where('design_task_id', $task->id)->sole()->stage(), 'Partly collected is still Printed.');
        $this->collect($task, 'full');
        $this->assertSame('collected', PrintingAllocation::where('design_task_id', $task->id)->sole()->stage());
        $this->entry($task)->assertSessionHasErrors('task_id');
        $this->assertStringContainsString($task->task_id.' is already Fully Collected (Ravi Kumar, ', session('errors')->first('task_id'));
        $this->getJson(route('printing.collection.task', ['task_id' => $task->task_id]))->assertStatus(422);
        $this->assertSame(['partial', 'partial', 'full'], PrintingCollection::where('design_task_id', $task->id)->orderBy('id')->pluck('status')->all());

        // A job fully collected while another operator's entry waits: that entry cannot be confirmed.
        $race = $this->printed();
        $this->entry($race, 'partial', $this->two)->assertSessionHasNoErrors();
        $this->collect($race, 'full');
        $this->actingAs($this->two)->post(route('printing.collection.confirm', $this->draft($this->two)))->assertSessionHasErrors('task_id');
        $this->assertNull($this->draft($this->two)->confirmed_at);

        foreach (['', 'collected', 'FULL'] as $status) {
            $this->entry($this->printed(), $status)->assertSessionHasErrors('status');
        }
        $this->entry($this->printed(), 'full', null, ['employee_name' => ''])->assertSessionHasErrors(['employee_name' => 'Enter the Employee Name.']);
        $this->entry($this->printed(), 'full', null, ['employee_id' => ''])->assertSessionHasErrors(['employee_id' => 'Enter the Employee ID.']);
        $this->entry($this->printed(), 'full', null, ['employee_id' => '<b>1'])->assertSessionHasErrors('employee_id');
        $this->entry($this->printed(), 'full', null, ['employee_name' => str_repeat('a', 121)])->assertSessionHasErrors('employee_name');
    }

    // ------------------------------------------------------------------ who sees what

    public function test_each_operator_sees_only_their_own_entries_and_cannot_touch_the_other_ones(): void
    {
        $this->at('2031-03-06 10:15:00');
        $first = $this->printed();
        $this->collect($first, 'full', $this->one);
        $this->at('2031-03-07 16:40:00');
        $second = $this->printed(['vertical' => 'roadshow']);
        $this->collect($second, 'partial', $this->two, ['employee_name' => 'Anitha S', 'employee_id' => '0103']);
        $this->entry($this->printed(), 'full', $this->two)->assertSessionHasNoErrors(); // not confirmed: nobody else sees it
        $draft = $this->draft($this->two);

        $one = [$first->task_name, $first->task_id, 'Ravi Kumar', 'EMP-101', 'Signage', '06 Mar 2031, 10:15 AM', 'Fully Collected'];
        $two = [$second->task_name, $second->task_id, 'Anitha S', '0103', 'Road Show', '07 Mar 2031, 04:40 PM', 'Partially Collected'];
        // Printing Operators have no entries list; the Printing Manager sees both entries with who submitted them.
        $this->assertSame([], $this->rows($this->one, 'printing.collection.index'));
        $this->assertEqualsCanonicalizing([[...$one, $this->one->name], [...$two, $this->two->name]], $this->rows($this->manager, 'printing.collection.monitoring'));
        // Both operators see every printed job in the job list.
        $this->actingAs($this->one)->get(route('printing.collection.index'))->assertDontSee('data-row="'.$second->task_id.'"', false)->assertDontSee('Submitted By')->assertDontSee('data-testid="pc-confirm-dialog"', false);

        // The other operator's entry, by its URL: refused, and nothing changes.
        foreach ([
            fn () => $this->actingAs($this->one)->put(route('printing.collection.update', $draft), ['task_id' => $first->task_id, 'employee_name' => 'X', 'employee_id' => 'E1', 'status' => 'partial']),
            fn () => $this->actingAs($this->one)->post(route('printing.collection.confirm', $draft)),
            fn () => $this->actingAs($this->one)->delete(route('printing.collection.destroy', $draft)),
        ] as $call) {
            $call()->assertForbidden();
        }
        $this->assertSame($draft->getAttributes(), $draft->fresh()->getAttributes());
    }

    public function test_manager_sees_all_entries_and_operations_only_its_verticals_read_only(): void
    {
        $this->at('2031-03-06 10:15:00');
        $first = $this->printed();
        $this->collect($first, 'full', $this->one);
        $this->at('2031-03-07 16:40:00');
        $second = $this->printed(['vertical' => 'roadshow']);
        $this->collect($second, 'partial', $this->two, ['employee_name' => 'Anitha S', 'employee_id' => '0103']);
        $this->printed(); // printed, not collected: not listed

        $one = [$first->task_name, $first->task_id, 'Ravi Kumar', 'EMP-101', 'Signage', '06 Mar 2031, 10:15 AM', 'Fully Collected', $this->one->name];
        $two = [$second->task_name, $second->task_id, 'Anitha S', '0103', 'Road Show', '07 Mar 2031, 04:40 PM', 'Partially Collected', $this->two->name];
        $route = 'printing.collection.monitoring';
        $this->assertSame([$two, $one], $this->rows($this->manager, $route));
        $this->assertSame([$one], $this->rows($this->manager, $route, ['date' => '2031-03-06']));
        $this->assertSame([$two], $this->rows($this->manager, $route, ['status' => 'partial']));
        $this->assertSame([$two], $this->rows($this->manager, $route, ['vertical' => 'roadshow']));
        $this->assertSame([$one], $this->rows($this->manager, $route, ['printer' => (string) $this->one->id]));
        $this->assertSame([$two], $this->rows($this->manager, $route, ['search' => 'Anitha']));
        $this->assertSame([$one], $this->rows($this->manager, $route, ['search' => $first->task_id]));
        $this->assertSame([], $this->rows($this->manager, $route, ['date' => '2031-03-08']));
        $this->assertSame([$two, $one], $this->rows($this->manager, $route, ['status' => 'x', 'vertical' => 'x', 'date' => '2031-02-30']), 'Unknown filters are ignored.');

        $this->assertSame([$one], $this->rows($this->ops, 'operations.collection.index'), 'Signage only.');
        $this->assertSame([$one], $this->rows($this->ops, 'operations.collection.index', ['vertical' => 'roadshow']), 'Not their vertical: ignored.');
        $both = $this->user('operations', ['operation_verticals' => ['signage', 'roadshow']]);
        $this->assertSame([$two, $one], $this->rows($both, 'operations.collection.index'));
        $this->assertSame([], $this->rows($this->user('operations', ['operation_verticals' => ['media']]), 'operations.collection.index'));
        $this->actingAs($this->user('operations_head'))->get(route('operations.collection.index'))->assertForbidden(); // the Operations Head has the Calendar only

        foreach ([[$this->manager, $route], [$this->ops, 'operations.collection.index']] as [$user, $page]) {
            $html = $this->actingAs($user)->get(route($page))->assertOk()->assertSee('read only')->assertSee('Submitted By')
                ->assertDontSee('data-testid="pc-add"', false)->assertDontSee('data-testid="pc-dialog"', false)->getContent();
            // View only, except the Operational Team's Collection Person forms (one per own vertical).
            $collectorForms = substr_count($html, 'method="POST" action="'.url('/operations/collection-monitoring/collector/'));
            $this->assertSame($user === $this->ops ? 1 : 0, $collectorForms);
            $this->assertSame(substr_count($html, 'method="POST"'), $collectorForms + substr_count($html, 'method="POST" action="'.route('logout').'"'), 'View only.');
        }
    }

    public function test_nobody_but_an_operator_can_create_edit_confirm_or_delete(): void
    {
        $task = $this->printed();
        $this->entry($task)->assertSessionHasNoErrors();
        $draft = $this->draft();
        $confirmed = $this->collect($this->printed(), 'full', $this->two);
        foreach ([$this->manager, $this->ops, $this->user('operations_head'), $this->bd, $this->user('designer'), $this->user('admin')] as $user) {
            $this->actingAs($user);
            $this->post(route('printing.collection.store'), ['task_id' => $task->task_id, 'employee_name' => 'X', 'employee_id' => 'E1', 'status' => 'full'])->assertForbidden();
            $this->getJson(route('printing.collection.task', ['task_id' => $task->task_id]))->assertForbidden();
            $this->get(route('printing.collection.index'))->assertForbidden();
            foreach ([$draft, $confirmed] as $entry) {
                $this->put(route('printing.collection.update', $entry), ['task_id' => $task->task_id, 'employee_name' => 'X', 'employee_id' => 'E1', 'status' => 'partial'])->assertForbidden();
                $this->post(route('printing.collection.confirm', $entry))->assertForbidden();
                $this->delete(route('printing.collection.destroy', $entry))->assertForbidden();
            }
        }
        $this->actingAs($this->one)->get(route('printing.collection.monitoring'))->assertForbidden();
        $this->get(route('operations.collection.index'))->assertForbidden();
        $this->actingAs($this->bd)->get(route('operations.collection.index'))->assertForbidden();
        $this->actingAs($this->bd)->get(route('printing.collection.monitoring'))->assertForbidden();
        $this->assertSame($draft->getAttributes(), $draft->fresh()->getAttributes());
        $this->assertSame($confirmed->getAttributes(), $confirmed->fresh()->getAttributes());
        $this->assertSame(1, PrintingCollection::where('design_task_id', $task->id)->count());

        $inactive = $this->user('printer', ['is_active' => false]);
        $this->actingAs($inactive)->post(route('printing.collection.store'), ['task_id' => $this->printed()->task_id, 'employee_name' => 'X', 'employee_id' => 'E1', 'status' => 'full']);
        $this->assertSame(0, PrintingCollection::where('recorded_by', $inactive->id)->count());
    }

    // ------------------------------------------------------------------ status movement on the calendar

    public function test_a_job_moves_through_the_calendar_statuses_on_its_planned_date(): void
    {
        $this->at('2031-03-03 09:00:00');
        $task = $this->job();
        $flow = app(PrintingWorkflowService::class);

        // $pm: the Printing Manager's own status (PM_STATUSES: Allocated once a machine is allocated, Collected from the first collection).
        // $op: the Printing Operator's (OP_STATUSES: Allocated, Printed, Partially Collected, Fully Collected).
        $check = function (string $status, array $timeline, ?string $pm = null, ?string $op = null) use ($task) {
            foreach ([[$this->ops, 'operations.calendar'], [$this->manager, 'printing.calendar'], [$this->one, 'printing.calendar']] as [$user, $route]) {
                $page = $this->actingAs($user)->get(route($route, ['date' => '2031-03-05']))->assertOk();
                $html = $page->getContent();
                $key = match (true) { $user->is($this->manager) => $pm ?? $status, $user->is($this->one) => $op ?? $status, default => $status };
                // The job shows in its status colour (the legend has no lists).
                $tone = (match (true) { $user->is($this->manager) => OperationsCalendarService::PM_STATUSES, $user->is($this->one) => OperationsCalendarService::OP_STATUSES, default => OperationsCalendarService::PRINT_STATUSES })[$key]['tone'];
                $this->assertMatchesRegularExpression('/class="gcal-row gcal-t-'.$tone.'"[^>]*data-task="'.preg_quote($task->task_id, '/').'"/', $html, "{$route}: {$key}");
                $event = $page->viewData('events')['2031-03-05']->firstWhere('task_id', $task->task_id);
                $this->assertSame([$key, $timeline], [$event['key'], array_column($event['timeline'], 'label')]);
            }

            return $event;
        };
        $steps = ['Operations Verified', 'Awaiting Printing'];
        $check('machine_not_assigned', $steps, 'yet_to_print', 'machine_not_allocated'); // no machine yet: Machine Not Allocated for the Printing Manager and (read only) the Printing Operator
        $flow->allocate($task, $this->manager, 'grando_solvent');
        $check('yet_to_print', $steps, 'allocated', 'allocated');
        $this->at('2031-03-04 10:00:00');
        $flow->start($task, $this->one);
        $this->assertSame('Printing', $check('in_progress', [...$steps, 'Printing Started'], 'allocated', 'allocated')['progress']);
        $this->at('2031-03-04 12:00:00');
        $flow->complete($task, $this->one, ['printed_quantity' => 1]);
        $check('printed', [...$steps, 'Printing Started', 'Printing Completed']);
        $this->at('2031-03-07 11:00:00');
        $this->collect($task, 'partial');
        $event = $check('printed', [...$steps, 'Printing Started', 'Printing Completed', 'Partially Collected'], 'collected', 'partially_collected');
        $this->assertSame('Partially Collected', $event['progress']);
        $this->at('2031-03-08 15:30:00');
        $this->collect($task, 'full', $this->two, ['employee_name' => 'Anitha S', 'employee_id' => '0103']);
        $event = $check('collected', [...$steps, 'Printing Started', 'Printing Completed', 'Partially Collected', 'Collection Confirmed'], null, 'fully_collected');
        $this->assertSame(['04 Mar 2031, 12:00 PM', '08 Mar 2031, 03:30 PM', 'Anitha S (0103)'], [$event['timeline'][3]['at'], $event['timeline'][5]['at'], $event['timeline'][5]['note'] ?? null]);
        $this->assertSame('green', $event['tone']);
        $this->assertSame('2031-03-05 17:00:00', $task->fresh()->flex_ready_deadline_at->toDateTimeString());
        // (The Printing Jobs page is gone: the Printing Team works from the calendar.)
    }

    // ------------------------------------------------------------------ performance

    public function test_performance_counts_each_completed_job_once_for_its_machine_and_operator(): void
    {
        PrintingCollection::query()->delete(); // rolled back: what other runs left in the scratch DB
        PrintingAllocation::query()->delete();
        $flow = app(PrintingWorkflowService::class);
        $run = function (string $machine, array $steps, int $sqFt) use ($flow) {
            $this->at('2032-05-04 07:00:00');
            $task = $this->job(['print_sq_ft' => $sqFt]);
            $flow->allocate($task, $this->manager, $machine, 'Checked');
            foreach ($steps as [$time, $action, $user]) {
                $this->at('2032-05-04 '.$time);
                $flow->{$action}($task, $user, ...($action === 'stop' ? ['Shift change'] : ($action === 'complete' ? [['printed_quantity' => 1]] : [])));
            }

            return $task;
        };
        // One printed for two hours, Two finished the last ten minutes: the job is One's.
        $shared = $run('grando_solvent', [['08:00:00', 'start', $this->one], ['10:00:00', 'stop', $this->one], ['10:30:00', 'resume', $this->two], ['10:40:00', 'complete', $this->two]], 50);
        // One started it, Two only pressed Complete.
        $run('grando_solvent', [['11:00:00', 'start', $this->one], ['12:00:00', 'complete', $this->two]], 30);
        $run('hp_latex_570', [['13:00:00', 'start', $this->two], ['14:00:00', 'complete', $this->two]], 20);
        $run('grando_solvent', [['15:00:00', 'start', $this->two]], 99); // still printing
        $run('xenons_eco_solvent', [], 99); // only allocated
        $this->at('2032-05-04 23:00:00');
        $this->collect($shared); // collected is still one completed job

        $get = fn (string $by, string $period, string $date) => app(PrintingReportService::class)->performance($by, ...PrintingReportService::range($period, CarbonImmutable::parse($date)));
        $rows = fn (array $report) => collect($report['rows'])->mapWithKeys(fn ($r) => [$r['key'] => [$r['completed'], $r['sq_ft']]]);

        $this->assertSame(['grando_solvent' => [2, 80.0], 'xenons_eco_solvent' => [0, 0.0], 'hp_latex_570' => [1, 20.0]], $rows($get('machine', 'daily', '2032-05-04'))->all());
        $printers = $rows($get('printer', 'daily', '2032-05-04'));
        $this->assertSame([[2, 80.0], [1, 20.0]], [$printers[$this->one->id], $printers[$this->two->id]]);
        $this->assertSame([3, 100.0, 3], [$get('printer', 'weekly', '2032-05-08')['completed'], $get('printer', 'weekly', '2032-05-08')['sq_ft'], $printers->sum(fn ($r) => $r[0])]);
        $this->assertSame(0, $get('machine', 'daily', '2032-05-03')['completed']);
        $this->assertSame(0, $get('machine', 'weekly', '2032-05-10')['completed']);
        $month = $get('machine', 'monthly', '2032-05-20');
        $this->assertSame([31, 2, 0, null], [count($month['buckets']), $month['rows'][0]['trend'][3], $month['rows'][0]['trend'][2], $month['rows'][0]['trend'][4]]);
        $this->assertSame([24, 1], [count($get('machine', 'daily', '2032-05-04')['buckets']), $get('machine', 'daily', '2032-05-04')['rows'][0]['trend'][10]]);

        $page = fn (array $q) => $this->actingAs($this->manager)->get(route('printing.performance', $q))->assertOk();
        $page(['period' => 'daily', 'date' => '2032-05-04'])->assertSee('data-testid="pp-tab-machine"', false)->assertDontSee('Jobs completed over time')->assertDontSee('data-testid="pp-trend"', false)->assertSee('data-testid="pp-jobs"', false)->assertSee('data-testid="pp-sqft"', false)->assertSee('Grando Solvent')->assertSee('data-name="Grando Solvent" data-value="2"', false)->assertDontSee($this->one->name)->assertDontSee($shared->task_id);
        // Individual Printing Operator performance: the jobs, and the different machines each operator printed on.
        $printers = $page(['tab' => 'printer', 'period' => 'custom', 'from' => '2032-05-01', 'to' => '2032-05-04'])->assertSee('data-name="'.$this->one->name.'" data-value="80"', false)
            ->assertSeeHtml('data-testid="pp-printers"')->assertDontSee('data-name="Grando Solvent"', false);
        $this->assertSame([['Grando Solvent'], ['Grando Solvent', 'HP Latex 570']], [collect($printers->viewData('report')['rows'])->firstWhere('key', (string) $this->one->id)['machines'], collect($printers->viewData('report')['rows'])->firstWhere('key', (string) $this->two->id)['machines']]);
        // An operator sees the same count for their own jobs, and nothing of the other operator: Operator-wise by default, Machine-wise too.
        $mine = $this->actingAs($this->one)->get(route('printing.performance', ['period' => 'daily', 'date' => '2032-05-04']))->assertOk()
            ->assertSee('Jobs completed: 2')->assertSee('Printed Sq. Ft.: 80')->assertDontSee($this->two->name)->assertSeeHtml('data-testid="pp-tab-machine"')->assertSeeHtml('data-testid="pp-machines-count">1<');
        $this->actingAs($this->one)->get(route('printing.performance', ['tab' => 'machine', 'period' => 'daily', 'date' => '2032-05-04']))->assertOk()
            ->assertSee('data-name="Grando Solvent" data-value="2"', false)->assertSee('data-name="HP Latex 570" data-value="0"', false)->assertDontSee($this->two->name)->assertDontSeeHtml('data-testid="pp-printers"');
        $this->assertSame([[$this->one->id, 50.0, 30.0]], array_map(fn ($r) => [(int) $r['key'], $r['sq_ft_trend'][10], $r['sq_ft_trend'][12]], $mine->viewData('report')['rows']));
        $this->actingAs($this->two)->get(route('printing.performance', ['period' => 'monthly', 'date' => '2032-05-04']))->assertSee('Jobs completed: 1')->assertSee('Printed Sq. Ft.: 20');
        $this->actingAs($this->ops)->get(route('printing.performance'))->assertForbidden();
        $this->actingAs($this->manager)->get(route('printing.performance').'?tab[]=x&period[]=x&date[]=y')->assertOk();
    }

    public function test_the_operational_team_sets_the_default_collector_of_its_vertical_and_the_printer_form_uses_it(): void
    {
        $url = route('operations.collection.collector', 'signage');
        $this->actingAs($this->ops)->get(route('operations.collection.index'))->assertOk()
            ->assertSeeHtml('data-testid="pc-collectors"')->assertSee('Collection Person')->assertSee('Not set yet');

        // Validated; only the user's own verticals; other roles are refused.
        $this->from(route('operations.collection.index'))->put($url, ['employee_id' => '', 'employee_name' => ''])->assertSessionHasErrorsIn('collector', ['employee_id', 'employee_name']);
        $this->put(route('operations.collection.collector', 'outdoor'), ['employee_id' => 'E1', 'employee_name' => 'X'])->assertForbidden();
        $this->actingAs($this->one)->put($url, ['employee_id' => 'E1', 'employee_name' => 'X'])->assertForbidden();
        $this->actingAs($this->manager)->put($url, ['employee_id' => 'E1', 'employee_name' => 'X'])->assertForbidden();
        $this->assertSame(0, \App\Models\OperationsVerticalCollector::where('vertical', 'signage')->count());

        $this->actingAs($this->ops)->put($url, ['employee_id' => 'EMP-501', 'employee_name' => '  Suresh   Babu '])->assertRedirect(route('operations.collection.index'));
        $this->get(route('operations.collection.index'))->assertOk()
            ->assertSeeHtml('data-testid="pc-collector-name">Suresh Babu<')->assertSeeHtml('data-testid="pc-collector-id">EMP-501<');

        // Editable: one person per vertical, changed in place.
        $this->put($url, ['employee_id' => 'EMP-777', 'employee_name' => 'Anitha'])->assertRedirect();
        $row = \App\Models\OperationsVerticalCollector::where('vertical', 'signage')->sole();
        $this->assertSame(['EMP-777', 'Anitha', $this->ops->id], [$row->employee_id, $row->employee_name, (int) $row->updated_by]);

        // The Printing Operator's Task ID check returns the vertical's collector to fill the form.
        $task = $this->printed();
        $this->actingAs($this->one)->getJson(route('printing.collection.task', ['task_id' => $task->task_id]))->assertOk()
            ->assertJsonPath('collector.employee_id', 'EMP-777')->assertJsonPath('collector.employee_name', 'Anitha');
        $this->actingAs($this->manager)->get(route('printing.collection.monitoring'))->assertOk()->assertDontSeeHtml('data-testid="pc-collectors"');
    }
}
