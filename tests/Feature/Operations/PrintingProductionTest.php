<?php

namespace Tests\Feature\Operations;

use App\Events\Operations\SubmissionVerified;
use App\Models\DesignTask;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewCycle;
use App\Models\PrintingAllocation;
use App\Models\PrintingEvent;
use App\Models\PrintingShift;
use App\Models\User;
use App\Notifications\PrintingUpdateNotification;
use App\Services\Operations\PrintQueueService;
use App\Services\Printing\MachineCatalog;
use App\Services\Printing\PrintingReportService;
use App\Services\Printing\PrintingWorkflowService;
use App\Services\Printing\ShiftScheduleService;
use App\Services\TaskNotificationUrlResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

/** Printing Manager and Printing Operator: allocation, outsource, production, shifts, performance. Scratch DB only. */
class PrintingProductionTest extends TestCase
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

        Storage::fake('spaces');
        Storage::fake('local');
        Notification::fake();
        $this->tag = strtoupper(Str::random(7));
        $this->bd = $this->user('bd');
        $this->ops = $this->user('operations', ['operation_verticals' => ['signage']]);
        $this->manager = $this->user('printing_manager');
        $this->one = $this->user('printer');
        $this->two = $this->user('printer');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role, array $attributes = []): User
    {
        $name = strtolower($role.Str::random(8));

        return User::create($attributes + ['name' => $name, 'username' => $name, 'email' => "{$name}@adinn-test.com", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    private function job(array $attributes = [], array $requirements = ['creative_width' => '10', 'creative_height' => '4']): DesignTask
    {
        static $n = 0;
        $n++;
        $path = "print/{$this->tag}/{$n}/final.pdf";
        Storage::disk('spaces')->put($path, 'final');
        $task = DesignTask::create($attributes + [
            'task_id' => "DT-PP{$this->tag}-{$n}", 'print_id' => "PF-PP{$this->tag}-{$n}", 'assigned_at' => now()->subDays(3), 'assigned_by' => $this->bd->id,
            'task_name' => "Board {$n}", 'vertical' => 'signage', 'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => "Client {$this->tag}",
            'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->bd->id, 'total_creatives' => 1,
            'status' => 'completed', 'zoho_project_number' => "Z{$this->tag}{$n}", 'requirements' => $requirements,
            'operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => now()->addDays(2), 'operations_team' => 'signage',
            'operations_handed_over_at' => now()->subDay(), 'operations_handed_over_by' => $this->bd->id, 'print_type' => 'solvent_backlit', 'print_material' => 'Star Flex', 'print_sq_ft' => 40,
            'printing_attachments' => [['disk' => 'spaces', 'path' => $path, 'name' => 'final.pdf', 'size' => 5, 'version' => 1]],
        ]);
        OperationsReviewCycle::create(['design_task_id' => $task->id, 'cycle_no' => 1, 'status' => OperationsReviewCycle::STATUS_VERIFIED, 'started_at' => now(), 'completed_at' => now(), 'verified_by' => $this->ops->id, 'verified_at' => now(), 'approved_version' => 1]);

        return $task;
    }

    private function allocate(DesignTask $task, string $machine = 'grando_solvent'): PrintingAllocation
    {
        return app(PrintingWorkflowService::class)->allocate($task, $this->manager, $machine);
    }

    private function lists(DesignTask $task, User $user, string $route, array $query = []): bool
    {
        return str_contains($this->actingAs($user)->get(route($route, $query + ['search' => $task->task_id]))->assertOk()->getContent(), 'data-row="'.$task->task_id.'"');
    }

    private function operate(User $user, DesignTask $task, string $action, array $data = [])
    {
        return $this->actingAs($user)->from(route('printing.job.show', $task->task_id))->post(route('printing.job.operate', [$task->task_id, $action]), $data);
    }

    private function outsourceData(array $changes = []): array
    {
        return $changes + ['outsource_deadline' => now()->addDays(3)->format('Y-m-d\TH:i'), 'outsource_reason' => 'machine_failure', 'vendor_code' => 'V-101', 'vendor_name' => 'Vendor '.$this->tag, 'vendor_contact' => '+91 98765 43210', 'vendor_address' => "12 Main Road\nGuindy, Chennai", 'zoho_url' => 'https://books.zoho.in/po/7'];
    }

    // ------------------------------------------------------------------ allocation

    public function test_allocation_needs_a_machine_and_moves_the_job_to_printing_jobs_for_both_operators(): void
    {
        $task = $this->job();
        $approval = $task->fresh()->only(['operations_status', 'printing_method', 'print_id', 'printing_attachments', 'assigned_at']);
        $this->assertTrue($this->lists($task, $this->manager, 'printing.incoming.index'));
        $this->assertFalse($this->lists($task, $this->manager, 'printing.jobs.index'));
        $this->assertFalse($this->lists($task, $this->one, 'printing.jobs.index'));
        $this->get(route('printing.job.show', $task->task_id))->assertNotFound();

        $this->actingAs($this->manager)->post(route('printing.job.allocate', $task->task_id), [])->assertSessionHasErrors('machine');
        $this->post(route('printing.job.allocate', $task->task_id), ['machine' => 'nope'])->assertSessionHasErrors('machine');
        $this->assertSame(0, PrintingAllocation::where('design_task_id', $task->id)->count());

        // The number of passes is required with the machine: 3 or 4 only.
        $this->post(route('printing.job.allocate', $task->task_id), ['machine' => 'grando_solvent'])->assertSessionHasErrors('passes');
        $this->post(route('printing.job.allocate', $task->task_id), ['machine' => 'grando_solvent', 'passes' => '5'])->assertSessionHasErrors('passes');
        $this->assertSame(0, PrintingAllocation::where('design_task_id', $task->id)->count());

        $this->post(route('printing.job.allocate', $task->task_id), ['machine' => 'grando_solvent', 'passes' => '4'])->assertRedirect(route('printing.jobs.index'));
        $allocation = PrintingAllocation::where('design_task_id', $task->id)->sole();
        $this->assertSame(['ready', null, 40.0, 4], [$allocation->status, $allocation->started_at, $allocation->planned_sq_ft, $allocation->print_passes]);
        $this->assertSame('Grando Solvent · 4 Pass', PrintingEvent::where('design_task_id', $task->id)->where('action', 'machine_allocated')->sole()->new_value);
        $this->assertEquals($approval, $task->fresh()->only(array_keys($approval)));
        $this->post(route('printing.job.allocate', $task->task_id), ['machine' => 'hp_latex_570', 'passes' => '3'])->assertSessionHasErrors('machine');

        $this->assertFalse($this->lists($task, $this->manager, 'printing.incoming.index'));
        $this->assertTrue($this->lists($task, $this->manager, 'printing.jobs.index'));
        foreach ([$this->one, $this->two] as $operator) {
            $this->assertTrue($this->lists($task, $operator, 'printing.jobs.index'));
            $this->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('Ready to Print')->assertSee('Grando Solvent')->assertSeeHtml('data-testid="pt-passes-value">4 Pass<')->assertSee('final.pdf')->assertSee('Start Printing')->assertDontSee('Move to Outsource');
            $this->assertSame('final', $this->get(route('printing.job.file', [$task->task_id, 'creative', 0]))->assertOk()->streamedContent());
            Notification::assertSentToTimes($operator, PrintingUpdateNotification::class, 1);
        }
        $this->assertSame(['route_confirmed', 'machine_allocated'], PrintingEvent::where('design_task_id', $task->id)->orderBy('id')->pluck('action')->all());
        $this->actingAs($this->ops)->get(route('operations.calendar', ['date' => $task->flex_ready_deadline_at->format('Y-m-d')]))->assertOk()->assertSee('Ready to Print');
    }

    public function test_machine_compatibility_is_advice_and_a_too_wide_machine_needs_a_note(): void
    {
        $catalog = app(MachineCatalog::class);
        $wide = $this->job([], ['creative_width' => '20', 'creative_height' => '8']);
        $this->assertSame(['ok', 'bad', 'bad'], array_column($catalog->optionsFor($wide), 'level'));
        $mm = $this->job([], ['creative_width' => '3000', 'creative_height' => '1600', 'size_unit' => 'mm']);
        $this->assertEqualsWithDelta(5.25, $catalog->requiredWidthFt($mm), 0.01);
        $this->assertSame('check', $catalog->optionsFor($this->job([], []))['grando_solvent']['level'], 'No size recorded.');

        $url = route('printing.job.allocate', $wide->task_id);
        $this->actingAs($this->manager)->get(route('printing.job.show', $wide->task_id))->assertOk()->assertSee('Too wide')->assertDontSee('Suggested')
            // Each machine: its specification and job count only, no yellow advice.
            ->assertSee('Up to 10 ft wide')->assertSeeHtml('data-testid="pt-machine-jobs">0 jobs<')->assertDontSee('No other jobs')->assertDontSee('pt-machine-warn', false);
        $this->actingAs($this->manager)->get(route('printing.job.show', $this->job([], [])->task_id))->assertOk()
            ->assertDontSee('Print size is not recorded')->assertDontSee('>Check<', false);
        $this->post($url, ['machine' => 'hp_latex_570', 'passes' => '3'])->assertSessionHasErrors('note');
        $this->post($url, ['machine' => 'hp_latex_570', 'note' => 'Printed in two panels', 'passes' => '3'])->assertSessionHasNoErrors();
        $this->assertSame('Printed in two panels', PrintingEvent::where('design_task_id', $wide->id)->where('action', 'machine_allocated')->sole()->reason);

        config(['printing.machines.xenons_eco_solvent.active' => false]);
        $this->post(route('printing.job.allocate', $mm->task_id), ['machine' => 'xenons_eco_solvent', 'note' => 'x'])->assertSessionHasErrors('machine');
    }

    public function test_machine_change_needs_a_reason_and_is_refused_while_printing(): void
    {
        $task = $this->job();
        $this->allocate($task);
        $url = route('printing.job.reallocate', $task->task_id);
        $this->actingAs($this->manager)->post($url, ['machine' => 'xenons_eco_solvent'])->assertSessionHasErrors('note');
        $this->operate($this->one, $task, 'start')->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post($url, ['machine' => 'xenons_eco_solvent', 'note' => 'Head fault'])->assertSessionHasErrors('machine');
        $this->operate($this->one, $task, 'stop', ['reason' => 'Head fault']);
        $this->actingAs($this->manager)->post($url, ['machine' => 'xenons_eco_solvent', 'note' => 'Head fault'])->assertSessionHasNoErrors();
        $event = PrintingEvent::where('design_task_id', $task->id)->where('action', 'machine_reallocated')->sole();
        $this->assertSame(['Grando Solvent', 'Xenons Eco-Solvent', 'Head fault'], [$event->previous_value, $event->new_value, $event->reason]);
        $this->assertSame('stopped', PrintingAllocation::where('design_task_id', $task->id)->value('status'));
    }

    // ------------------------------------------------------------------ outsource

    public function test_operations_outsource_job_is_in_its_tab_and_confirming_the_route_clears_incoming(): void
    {
        $task = $this->job(['printing_method' => 'outsource']);
        $this->assertTrue($this->lists($task, $this->manager, 'printing.outsource.index'));
        $this->assertFalse($this->lists($task, $this->manager, 'printing.outsource.index', ['tab' => 'printing']));
        $this->assertFalse($this->lists($task, $this->manager, 'printing.incoming.index'), 'Incoming Jobs lists In-house jobs only.');
        $this->get(route('printing.incoming.index'))->assertOk()->assertDontSee('All methods')->assertDontSee('name="method"', false)
            // Incoming Jobs: Media Type and Total Sq. Ft. only, no material or dimensions.
            ->assertSee('<th>Media Type</th><th>Total Sq. Ft.</th>', false)->assertDontSee('Media Type / Material')->assertDontSee('Dimensions /');
        // No list shows the material or dimensions; they are on the job page (View).
        foreach (['printing.jobs.index' => 'Planned Sq. Ft.', 'printing.outsource.index' => 'Sq. Ft.'] as $list => $sqft) {
            $this->get(route($list))->assertOk()->assertSee('<th>Media Type</th><th>'.$sqft.'</th>', false)->assertDontSee('Media Type / Material')->assertDontSee('Dimensions /');
        }
        $this->actingAs($this->one)->get(route('printing.history'))->assertOk()->assertSee('<th>Media Type</th>', false)->assertDontSee('Media Type / Material');
        $this->actingAs($this->manager);
        $this->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('Material');
        $this->post(route('printing.job.allocate', $task->task_id), ['machine' => 'grando_solvent', 'passes' => '3'])->assertSessionHasErrors('route');
        $this->post(route('printing.job.confirm-route', $task->task_id))->assertRedirect(route('printing.outsource.index'));
        $this->post(route('printing.job.confirm-route', $task->task_id))->assertSessionHasErrors('route');
        $this->assertFalse($this->lists($task, $this->manager, 'printing.incoming.index'));
        $this->assertTrue($this->lists($task, $this->manager, 'printing.outsource.index'));
        $this->assertFalse($this->lists($task, $this->manager, 'printing.jobs.index'));
        $this->assertFalse($this->lists($task, $this->one, 'printing.jobs.index'));
    }

    public function test_the_vendor_calendar_of_a_job_moved_to_outsource(): void
    {
        $data = fn (array $c = []) => $this->outsourceData($c + ['outsource_deadline' => now()->addDay()->format('Y-m-d').'T10:00']);
        [$same, $other, $task] = [$this->job(['task_name' => 'Same vendor job']), $this->job(['task_name' => 'Other vendor job']), $this->job(['campaign_start_date' => now()->addDays(5)->format('Y-m-d')])];
        $this->actingAs($this->manager);
        $this->post(route('printing.job.outsource.store', $same->task_id), $data(['vendor_code' => 'v 101', 'vendor_name' => 'Kavi Prints']))->assertSessionHasNoErrors();
        $this->post(route('printing.job.outsource.store', $other->task_id), $data(['vendor_code' => 'X-9']))->assertSessionHasNoErrors();
        $this->assertSame('V101', OperationsOutsourceJob::where('design_task_id', $same->id)->value('vendor_code'));
        $this->get(route('printing.job.outsource', $task->task_id))->assertOk()->assertSee('pt-out-select', false)->assertSee('Kavi Prints');

        $at = now()->addDay()->format('Y-m-d');
        $calendar = fn (string $id, array $q = []) => $this->get(route('printing.calendar', ['deadline' => $id, 'date' => $at] + $q));
        $calendar($task->task_id, ['vendor' => 'v101'])->assertOk()->assertSee('Select Outsource Deadline')->assertSee('Same vendor job')->assertDontSee('Other vendor job');
        $calendar($task->task_id)->assertOk()->assertDontSee('Same vendor job')->assertSee('Enter the vendor code');
        $calendar($same->task_id)->assertNotFound(); // already Outsource

        $url = route('printing.job.outsource.store', $task->task_id);
        $this->post($url, $data(['outsource_deadline' => now()->addDays(5)->format('Y-m-d').'T09:00']))->assertSessionHasErrors('outsource_deadline');
        $this->assertSame('in_house', $task->fresh()->printing_method);
        $this->post($url, $data(['outsource_deadline' => now()->addDays(4)->format('Y-m-d').'T09:00']))->assertSessionHasNoErrors();

        $this->actingAs($this->one)->get(route('printing.calendar', ['deadline' => $other->task_id]))->assertNotFound();
        // Operations of another vertical see that the vendor is busy, not the job.
        $mine = $this->job(['vertical' => 'outdoor', 'operations_team' => 'outdoor', 'operations_status' => 'received', 'printing_method' => null]);
        $this->actingAs($this->user('operations', ['operation_verticals' => ['outdoor']]))->get(route('operations.calendar', ['deadline' => $mine->task_id, 'method' => 'outsource', 'vendor' => 'V101', 'date' => $at]))
            ->assertOk()->assertSee('Job of another vertical')->assertDontSee('Same vendor job');
    }

    public function test_moving_an_in_house_job_to_outsource_validates_and_keeps_the_original_decision(): void
    {
        $task = $this->job();
        $this->allocate($task);
        $url = route('printing.job.outsource.store', $task->task_id);
        $this->actingAs($this->manager)->get(route('printing.job.outsource', $task->task_id))->assertOk()->assertSeeInOrder(['Machine Failure', 'Deadline Too Close', 'Machines Were Busy', 'Media Is Not Available']);
        $this->actingAs($this->manager)->get(route('printing.job.outsource', $task->task_id))->assertOk()
            ->assertSee('Printing Vendor Details')->assertSeeHtml('name="vendor_contact"')->assertSeeHtml('name="vendor_address"')->assertDontSeeHtml('name="vendor_info"');
        $this->post($url, [])->assertSessionHasErrors(['outsource_reason', 'vendor_code', 'vendor_name', 'vendor_contact', 'vendor_address', 'outsource_deadline', 'zoho_url']);
        $this->post($url, $this->outsourceData(['outsource_deadline' => now()->subDay()->format('Y-m-d\TH:i')]))->assertSessionHasErrors(['outsource_deadline' => 'The Outsource Deadline must be a future date and time.']);
        $this->post($url, $this->outsourceData(['vendor_contact' => '12345', 'vendor_address' => 'Chennai']))
            ->assertSessionHasErrors(['vendor_contact' => 'Enter a valid phone number: a 10-digit mobile starting with 6–9, or a landline with STD code.', 'vendor_address' => 'The address must be at least 10 characters.']);
        $this->post($url, $this->outsourceData(['vendor_name' => '42', 'vendor_address' => '12/4, 56-7 #8 10']))->assertSessionHasErrors(['vendor_name', 'vendor_address']);
        $this->post($url, $this->outsourceData(['zoho_url' => 'javascript:alert(1)', 'outsource_reason' => 'flex_size_huge']))->assertSessionHasErrors(['zoho_url', 'outsource_reason']);
        $this->post($url, $this->outsourceData(['zoho_document' => UploadedFile::fake()->create('run.php', 5)]))->assertSessionHasErrors('zoho_document');
        $this->assertSame('in_house', $task->fresh()->printing_method);

        $before = $task->fresh()->only(['task_id', 'print_id', 'operations_status', 'printing_attachments', 'assigned_at', 'flex_ready_deadline_at']);
        $this->post($url, $this->outsourceData(['zoho_document' => UploadedFile::fake()->create('po.pdf', 5)]))->assertRedirect(route('printing.outsource.index', ['tab' => 'printing']));
        $this->assertEquals($before, $task->fresh()->only(array_keys($before)));
        $this->assertSame('outsource', $task->fresh()->printing_method);
        $saved = OperationsOutsourceJob::where('design_task_id', $task->id)->sole();
        $this->assertSame(['Machine Failure', $this->manager->id, 'po.pdf'], [$saved->reasonLabel(), $saved->approved_by, $saved->zoho_po_document['name']]);
        $this->assertNotNull($saved->confirmed_at);
        $this->assertSame(['Vendor '.$this->tag, '+91 98765 43210', "12 Main Road\nGuindy, Chennai", null], [$saved->vendor_name, $saved->vendor_contact, $saved->vendor_address, $saved->vendor_info]);
        $change = PrintingEvent::where('design_task_id', $task->id)->where('action', 'route_changed')->sole();
        $this->assertSame(['In-house', 'Outsource', 'Machine Failure', $this->manager->id], [$change->previous_value, $change->new_value, $change->reason, $change->user_id]);
        $this->assertDatabaseHas('operations_activity_logs', ['design_task_id' => $task->id, 'event' => 'route_changed_by_printing']);
        Notification::assertSentToTimes($this->ops, PrintingUpdateNotification::class, 1);

        $this->assertTrue($this->lists($task, $this->manager, 'printing.outsource.index', ['tab' => 'printing']));
        foreach (['printing.outsource.index', 'printing.incoming.index', 'printing.jobs.index'] as $page) {
            $this->assertFalse($this->lists($task, $this->manager, $page), $page);
        }
        $this->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('Approved by Operations: <b>In-house</b>', false)->assertSee('12 Main Road')->assertSee('po.pdf');
        $this->get(route('printing.job.file', [$task->task_id, 'po', 0]))->assertOk();
        $this->assertFalse($this->lists($task, $this->one, 'printing.jobs.index'));
        $this->get(route('printing.job.show', $task->task_id))->assertNotFound();
        $this->operate($this->one, $task, 'start')->assertNotFound();
        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'outsource', 'search' => $task->task_id]))->assertOk()->assertSee($task->task_id)->assertSee('Vendor '.$this->tag)->assertSee($this->ops->name)->assertDontSee($this->manager->name);
        $this->get(route('operations.submissions.show', $task->task_id))->assertOk()->assertSee('Machine Failure');
        $this->get(route('operations.collection.index'))->assertOk();
    }

    public function test_a_started_job_cannot_move_to_outsource(): void
    {
        $task = $this->job();
        $this->allocate($task);
        $this->operate($this->one, $task, 'start');
        $this->actingAs($this->manager)->post(route('printing.job.outsource.store', $task->task_id), $this->outsourceData())->assertSessionHasErrors('route');
        $this->assertSame('in_house', $task->fresh()->printing_method);
    }

    // ------------------------------------------------------------------ operators

    public function test_operator_flow_records_every_event_and_the_actual_output(): void
    {
        $task = $this->job(['total_creatives' => 4]); // 40 sq. ft. for 4: 10 each
        Carbon::setTestNow('2031-03-03 08:00:00');
        $this->allocate($task);
        $button = fn () => preg_match('/data-testid="pt-complete"\s+disabled/', $this->actingAs($this->one)->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('Printing Complete')->getContent()) === 1 ? 'off' : 'on';
        $this->assertSame('off', $button(), 'Not started yet.');
        $at = fn (string $time) => Carbon::setTestNow('2031-03-03 '.$time);

        $at('09:00:00');
        $this->operate($this->one, $task, 'start')->assertSessionHasNoErrors();
        $this->operate($this->two, $task, 'start')->assertSessionHasErrors('status');
        $this->assertSame('on', $button());
        $at('09:30:00');
        $this->operate($this->one, $task, 'stop', ['reason' => ' '])->assertSessionHasErrors('reason');
        $this->operate($this->one, $task, 'stop', ['reason' => 'Ink refill'])->assertSessionHasNoErrors();
        $this->operate($this->one, $task, 'complete', ['printed_quantity' => 2, 'printed_sq_ft' => 38])->assertSessionHasErrors('status');
        $this->assertSame('off', $button(), 'Paused.');
        // Shown as Paused everywhere: the status card, the job's badge and the button.
        $this->actingAs($this->manager)->get(route('printing.jobs.index'))->assertOk()->assertSeeInOrder(['Printing', 'Paused', 'Printed'])->assertDontSee('Stopped');
        $this->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('Paused')->assertDontSee('Resume Printing'); // the operators resume it
        $this->actingAs($this->one)->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('Paused')->assertSee('Resume Printing')->assertSee('Paused Time')->assertDontSee('Stopped');
        $at('09:45:00');
        $this->operate($this->two, $task, 'resume')->assertSessionHasNoErrors();
        $at('10:00:00');
        $this->operate($this->two, $task, 'stop', ['reason' => 'Media jam']);
        $at('10:10:00');
        $this->operate($this->two, $task, 'resume');
        $at('11:00:00');
        $this->operate($this->two, $task, 'complete', [])->assertSessionHasErrors('printed_quantity');
        $this->operate($this->two, $task, 'complete', ['printed_quantity' => 0])->assertSessionHasErrors('printed_quantity');
        $this->operate($this->two, $task, 'complete', ['printed_quantity' => 3, 'printed_sq_ft' => '999', 'completion_remarks' => 'Fine'])->assertSessionHasNoErrors();
        $this->operate($this->two, $task, 'complete', ['printed_quantity' => 9, 'printed_sq_ft' => 99])->assertSessionHasErrors('status');

        $a = PrintingAllocation::where('design_task_id', $task->id)->sole();
        $this->assertSame(['completed', 3, 30.0, 40.0, $this->one->id, $this->two->id], [$a->status, $a->printed_quantity, $a->printed_sq_ft, $a->planned_sq_ft, $a->started_by, $a->completed_by]);
        $this->assertSame(['active' => '1 h 35 min', 'stopped' => '25 min', 'stops' => 2], app(PrintingReportService::class)->durations($a));
        $events = PrintingEvent::where('design_task_id', $task->id)->orderBy('id')->get();
        $this->assertSame(['route_confirmed', 'machine_allocated', 'started', 'stopped', 'resumed', 'stopped', 'resumed', 'completed'], $events->pluck('action')->all());
        $this->assertSame(['Ink refill', 'Media jam'], $events->where('action', 'stopped')->pluck('reason')->values()->all());
        // One alert each for start, 2 stops, 2 resumes and completion.
        Notification::assertSentToTimes($this->manager, PrintingUpdateNotification::class, 6);

        foreach ([$this->one, $this->two] as $operator) {
            $this->assertTrue($this->lists($task, $operator, 'printing.history'));
            $this->assertFalse($this->lists($task, $operator, 'printing.jobs.index'));
        }
        // The manager's default list is All statuses, printed jobs included; there is no "Still to print" option.
        $this->assertTrue($this->lists($task, $this->manager, 'printing.jobs.index'));
        $this->actingAs($this->manager)->get(route('printing.jobs.index'))->assertSee('All statuses')->assertDontSee('Still to print');
        $this->get(route('printing.history', ['machine' => 'hp_latex_570', 'search' => $task->task_id]))->assertDontSee('data-row="'.$task->task_id, false);
        $this->get(route('printing.history', ['from' => '2031-03-04', 'search' => $task->task_id]))->assertDontSee('data-row="'.$task->task_id, false);
        $this->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('Ink refill')->assertSee('Media jam')->assertSee('Quantity 3, 30 sq. ft.')->assertSee($this->one->name)->assertSee($this->two->name)->assertDontSee('data-testid="pt-operate"', false);
        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'in_house', 'search' => $task->task_id]))->assertOk()->assertSee('Printed');

        try {
            $events->first()->update(['reason' => 'x']);
            $this->fail('A history record was changed.');
        } catch (LogicException) {
        }
    }

    public function test_pause_asks_a_reason_and_shift_over_hands_the_job_to_another_printer_first_in_their_queue(): void
    {
        $other = $this->job();
        $this->allocate($other);
        $task = $this->job(['flex_ready_deadline_at' => now()->addDays(9)]);
        $this->allocate($task);
        $this->operate($this->one, $task, 'start')->assertSessionHasNoErrors();
        $off = $this->user('printer', ['is_active' => false]);

        $this->operate($this->one, $task, 'stop', ['reason_key' => 'nope'])->assertSessionHasErrors('reason_key');
        $this->operate($this->one, $task, 'stop', ['reason_key' => 'other', 'reason' => ' '])->assertSessionHasErrors('reason');
        $this->operate($this->one, $task, 'stop', ['reason_key' => 'shift_over'])->assertSessionHasErrors('hand_over_to');
        $this->operate($this->one, $task, 'stop', ['reason_key' => 'shift_over', 'hand_over_to' => $this->one->id])->assertSessionHasErrors('hand_over_to');
        $this->operate($this->one, $task, 'stop', ['reason_key' => 'shift_over', 'hand_over_to' => $off->id])->assertSessionHasErrors('hand_over_to');
        $this->operate($this->one, $task, 'stop', ['reason_key' => 'shift_over', 'hand_over_to' => $this->manager->id])->assertSessionHasErrors('hand_over_to');
        $this->assertSame('printing', PrintingAllocation::where('design_task_id', $task->id)->sole()->status, 'Refused pauses change nothing.');

        // The pause dialog offers the reasons and only the other active printers.
        $page = $this->actingAs($this->one)->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('Shift time over')->assertSee('data-testid="pt-hand-over"', false)->getContent();
        $this->assertStringContainsString('value="'.$this->two->id.'"', $page);
        $this->assertStringNotContainsString('value="'.$off->id.'"', $page);

        $this->operate($this->one, $task, 'stop', ['reason_key' => 'shift_over', 'hand_over_to' => $this->two->id, 'reason' => 'Night shift'])->assertSessionHasNoErrors();
        $event = PrintingEvent::where('design_task_id', $task->id)->where('action', 'stopped')->sole();
        $this->assertSame(['Shift time over: Night shift', $this->two->id], [$event->reason, $event->handedOverTo()]);
        Notification::assertSentTo($this->two, PrintingUpdateNotification::class, fn ($n) => str_contains(json_encode($n->toArray($this->two)), 'handed over to you'));

        // The printer who takes over sees it first in Printing Jobs, even with an earlier deadline below it.
        $jobs = $this->actingAs($this->two)->get(route('printing.jobs.index'))->assertOk()->assertSee('Handed over to you by '.$this->one->name)->getContent();
        $this->assertLessThan(strpos($jobs, 'data-row="'.$other->task_id.'"'), strpos($jobs, 'data-row="'.$task->task_id.'"'));
        $this->actingAs($this->one)->get(route('printing.jobs.index'))->assertOk()->assertSee('Handed over to '.$this->two->name);

        // The job page shows the info button and, behind it, the reasons; the manager sees them too.
        foreach ([$this->two, $this->manager] as $viewer) {
            $this->actingAs($viewer)->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('data-testid="pt-pause-info"', false)
                ->assertSee('Shift time over: Night shift')->assertSee('Handed over to');
        }

        $this->operate($this->two, $task, 'resume')->assertSessionHasNoErrors();
        $this->operate($this->two, $task, 'complete', ['printed_quantity' => 1])->assertSessionHasNoErrors();
        $a = PrintingAllocation::where('design_task_id', $task->id)->sole();
        $this->assertSame([$this->one->id, $this->two->id], [$a->started_by, $a->completed_by]);
        // Performance goes to the printer who started it.
        $this->assertSame($this->one->id, app(PrintingReportService::class)->operatorOf($a));
        $pauses = app(PrintingReportService::class)->pauses($a->fresh('events'));
        $this->assertSame([$this->one->name, $this->two->name, $this->two->name], [$pauses[0]['by'], $pauses[0]['handed_to'], $pauses[0]['resumed_by']]);
    }

    public function test_printed_sq_ft_comes_from_the_overview_and_is_typed_only_when_it_has_none(): void
    {
        foreach ([[['total_creatives' => 15, 'print_sq_ft' => 240], 15, 240.0], [['total_creatives' => 3, 'print_sq_ft' => 100], 2, 66.67], [['total_creatives' => 1], 2, 80.0]] as [$attributes, $quantity, $expected]) {
            $task = $this->job($attributes);
            $this->allocate($task);
            $this->operate($this->one, $task, 'start');
            $this->operate($this->one, $task, 'complete', ['printed_quantity' => $quantity])->assertSessionHasNoErrors();
            $this->assertSame($expected, PrintingAllocation::where('design_task_id', $task->id)->value('printed_sq_ft'));
        }

        $task = $this->job(['print_sq_ft' => null]);
        $this->allocate($task);
        $this->operate($this->one, $task, 'start');
        $this->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('name="printed_sq_ft"', false);
        $this->operate($this->one, $task, 'complete', ['printed_quantity' => 1])->assertSessionHasErrors('printed_sq_ft');
        $this->operate($this->one, $task, 'complete', ['printed_quantity' => 1, 'printed_sq_ft' => '12.5'])->assertSessionHasNoErrors();
        $this->assertSame(12.5, PrintingAllocation::where('design_task_id', $task->id)->value('printed_sq_ft'));
    }

    public function test_the_second_start_is_refused_even_with_a_stale_copy_of_the_job(): void
    {
        $task = $this->job();
        $this->allocate($task);
        $stale = DesignTask::find($task->id);
        $flow = app(PrintingWorkflowService::class);
        $flow->start($task, $this->one);
        try {
            $flow->start($stale, $this->two);
            $this->fail('Started twice.');
        } catch (ValidationException) {
        }
        $this->assertSame(1, PrintingEvent::where('design_task_id', $task->id)->where('action', 'started')->count());
        $this->assertSame($this->one->id, PrintingAllocation::where('design_task_id', $task->id)->value('started_by'));
    }

    public function test_each_role_can_only_do_its_own_actions(): void
    {
        $task = $this->job();
        $this->allocate($task);
        foreach (['printing.job.allocate', 'printing.job.reallocate', 'printing.job.outsource.store', 'printing.job.confirm-route'] as $route) {
            $this->actingAs($this->one)->post(route($route, $task->task_id))->assertForbidden();
        }
        $this->post(route('printing.shifts.day', 'mon'))->assertForbidden();
        foreach (['printing.incoming.index', 'printing.outsource.index', 'printing.shifts.index'] as $route) {
            $this->get(route($route))->assertForbidden();
        }
        foreach (['start', 'stop', 'resume', 'complete'] as $action) {
            $this->operate($this->manager, $task, $action, ['reason' => 'x', 'printed_quantity' => 1, 'printed_sq_ft' => 1])->assertForbidden();
        }
        $this->get(route('printing.history'))->assertForbidden();
        foreach ([$this->bd, $this->ops] as $user) {
            $this->operate($user, $task, 'start')->assertForbidden();
            $this->get(route('printing.performance'))->assertForbidden();
        }
        $this->assertSame('ready', PrintingAllocation::where('design_task_id', $task->id)->value('status'));
    }

    // ------------------------------------------------------------------ shifts

    private function shift(string $start, string $end, bool $overnight = false): array
    {
        return ['start' => $start, 'end' => $end] + ($overnight ? ['overnight' => '1'] : []);
    }

    private function label(string $date, int $printer): string
    {
        return app()->make(ShiftScheduleService::class)->forDate(CarbonImmutable::parse($date), $printer)['label'];
    }

    public function test_weekly_timings_are_separate_per_day_and_printer_and_past_days_keep_theirs(): void
    {
        Carbon::setTestNow('2031-03-05 10:00:00'); // a Wednesday
        CarbonImmutable::setTestNow('2031-03-05 10:00:00');
        PrintingShift::query()->delete();
        foreach (['2031-03-03', '2031-03-07'] as $date) {
            $this->assertSame(['7:00 AM – 3:00 PM', '3:00 PM – 11:00 PM'], [$this->label($date, 1), $this->label($date, 2)]);
        }
        $this->assertSame('Closed', $this->label('2031-03-08', 1));
        $this->assertSame('Closed', $this->label('2031-03-09', 2));

        $save = fn (string $day, array $p) => $this->actingAs($this->manager)->post(route('printing.shifts.day', $day), ['printers' => $p]);
        $save('wed', [1 => $this->shift('08:00', '16:00'), 2 => $this->shift('15:00', '23:00')])->assertSessionHasNoErrors();
        $this->assertSame(['8:00 AM – 4:00 PM', '3:00 PM – 11:00 PM'], [$this->label('2031-03-05', 1), $this->label('2031-03-05', 2)]);
        $this->assertSame('7:00 AM – 3:00 PM', $this->label('2031-03-06', 1), 'Thursday is untouched.');
        $this->assertSame('7:00 AM – 3:00 PM', $this->label('2031-02-26', 1), 'Last Wednesday keeps its timing.');
        $save('sat', [1 => $this->shift('09:00', '13:00'), 2 => ['closed' => '1']])->assertSessionHasNoErrors();
        $save('sun', [1 => $this->shift('10:00', '14:00'), 2 => $this->shift('14:00', '18:00')])->assertSessionHasNoErrors();
        $this->assertSame(['9:00 AM – 1:00 PM', 'Closed', '2:00 PM – 6:00 PM'], [$this->label('2031-03-08', 1), $this->label('2031-03-08', 2), $this->label('2031-03-09', 2)]);
        $save('sun', [1 => ['closed' => '1'], 2 => ['closed' => '1']]);
        $this->assertSame('Closed', $this->label('2031-03-09', 1));

        $save('mon', [1 => $this->shift('15:00', '07:00'), 2 => $this->shift('10:00', '10:00')])->assertSessionHasErrors(['printers.1', 'printers.2']);
        $save('mon', [1 => ['start' => '', 'end' => ''], 2 => ['closed' => '1']])->assertSessionHasErrors('printers.1');
        $save('mon', [1 => ['closed' => '1'], 2 => $this->shift('22:00', '08:00', true)])->assertSessionHasNoErrors();
        $save('tue', [1 => ['closed' => '1'], 2 => $this->shift('06:00', '12:00')])->assertSessionHasErrors('printers.2');
        $this->assertSame('10:00 PM – 8:00 AM (next day)', $this->label('2031-03-10', 2));

        $log = PrintingEvent::where('action', 'schedule_updated')->where('user_id', $this->manager->id)->orderBy('id')->first();
        $this->assertStringContainsString('7:00 AM', $log->previous_value);
        $this->assertStringContainsString('8:00 AM', $log->new_value);
        $count = PrintingEvent::where('user_id', $this->manager->id)->count();
        $save('wed', [1 => $this->shift('08:00', '16:00'), 2 => $this->shift('15:00', '23:00')]);
        $this->assertSame($count, PrintingEvent::where('user_id', $this->manager->id)->count(), 'Saving the same timing records nothing.');
        $this->get(route('printing.shifts.index'))->assertOk()->assertSee('8:00 AM – 4:00 PM')->assertSee($this->manager->name);
        CarbonImmutable::setTestNow();
    }

    public function test_a_special_day_changes_only_its_date(): void
    {
        Carbon::setTestNow('2031-03-05 10:00:00');
        CarbonImmutable::setTestNow('2031-03-05 10:00:00');
        PrintingShift::query()->delete();
        $url = route('printing.shifts.special');
        $this->actingAs($this->manager)->post($url, ['date' => '2031-03-04', 'printers' => [1 => ['closed' => '1'], 2 => ['closed' => '1']]])->assertSessionHasErrors('date');
        $this->post($url, ['printers' => [1 => ['closed' => '1'], 2 => ['closed' => '1']]])->assertSessionHasErrors('date');
        $this->post($url, ['date' => '2031-03-12', 'note' => 'Festival', 'printers' => [1 => ['closed' => '1'], 2 => $this->shift('10:00', '14:00')]])->assertSessionHasNoErrors();
        $this->assertSame(['Closed', '10:00 AM – 2:00 PM'], [$this->label('2031-03-12', 1), $this->label('2031-03-12', 2)]);
        foreach (['2031-03-05', '2031-03-19', '2031-03-13'] as $date) {
            $this->assertSame('7:00 AM – 3:00 PM', $this->label($date, 1), $date);
        }
        $this->assertSame(0, PrintingShift::where('day', 'wed')->count());
        $this->get(route('printing.shifts.index'))->assertOk()->assertSee('Festival')->assertSee('Wed, 12 Mar 2031');
        $this->delete(route('printing.shifts.special.remove', '2031-03-12'))->assertSessionHasNoErrors();
        $this->assertSame('7:00 AM – 3:00 PM', $this->label('2031-03-12', 1));
        $this->assertSame(['special_schedule_saved', 'special_schedule_removed'], PrintingEvent::where('user_id', $this->manager->id)->orderBy('id')->pluck('action')->all());
        CarbonImmutable::setTestNow();
    }

    // ------------------------------------------------------------------ alerts and shared pages

    public function test_operations_approval_alerts_the_printing_manager_once(): void
    {
        $task = $this->job();
        SubmissionVerified::dispatch($task, OperationsReviewCycle::where('design_task_id', $task->id)->sole(), $this->ops);
        Notification::assertSentToTimes($this->manager, PrintingUpdateNotification::class, 1);
        Notification::assertNothingSentTo($this->one);
        $this->assertSame(route('printing.job.show', $task->id), TaskNotificationUrlResolver::forTask($this->manager, $task->id));
        $this->actingAs($this->manager)->get(route('printing.job.show', $task->id))->assertOk()->assertSee($task->print_id);
    }

    public function test_calendar_shows_a_printed_job_as_printed(): void
    {
        $task = $this->job();
        $this->allocate($task);
        $this->operate($this->one, $task, 'start');
        $date = ['date' => $task->flex_ready_deadline_at->format('Y-m-d')];
        $event = fn () => $this->actingAs($this->one)->get(route('printing.calendar', $date))->assertOk()->viewData('events')->flatten(1)->firstWhere('task_id', $task->task_id);
        $this->assertSame(['In Progress', 'Printing'], [$event()['status'], $event()['progress']]);
        $this->operate($this->one, $task, 'complete', ['printed_quantity' => 1, 'printed_sq_ft' => 40]);
        $this->assertSame(['Printed', 'Printed'], [$event()['status'], $event()['progress']]);
        $this->assertSame('in_house', PrintQueueService::destination($task->fresh()));
    }
}
