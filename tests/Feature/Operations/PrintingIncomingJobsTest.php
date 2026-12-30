<?php

namespace Tests\Feature\Operations;

use App\Models\DesignTask;
use App\Models\OperationsActivityLog;
use App\Models\OperationsOutsourceJob;
use App\Models\PrintingAllocation;
use App\Models\User;
use App\Notifications\PrintingUpdateNotification;
use App\Services\Operations\PrintQueueService;
use App\Services\Operations\SubmissionReviewService;
use App\Services\Printing\PrintingWorkflowService;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Printing Manager: approved jobs arrive in Incoming Jobs; Printing Jobs lists them once a machine is
 * allocated, Outsource Jobs at once. Jobs are approved through the real Operations review. Scratch DB only.
 */
class PrintingIncomingJobsTest extends TestCase
{
    use DatabaseTransactions;

    private string $tag;

    private User $bd;

    private User $designer;

    private User $ops;

    private User $manager;

    private SubmissionReviewService $review;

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
        $this->designer = $this->user('designer');
        $this->ops = $this->user('operations', ['operation_verticals' => ['signage']]);
        $this->manager = $this->user('printing_manager');
        $this->review = app(SubmissionReviewService::class);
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
        $files = [];
        foreach (['old.pdf' => 1, 'final.pdf' => 2] as $name => $version) {
            Storage::disk('spaces')->put("print/{$this->tag}/{$n}/{$name}", "content of {$name}");
            $files[] = ['disk' => 'spaces', 'path' => "print/{$this->tag}/{$n}/{$name}", 'name' => $name, 'size' => 100, 'version' => $version];
        }
        Storage::disk('spaces')->put("bd/{$this->tag}/{$n}/brief.pdf", 'content of brief.pdf');

        return DesignTask::create($attributes + [
            'task_id' => "DT-IJ{$this->tag}-{$n}", 'print_id' => "PF-IJ{$this->tag}-{$n}", 'assigned_at' => now()->subDays(3), 'assigned_by' => $this->bd->id,
            'task_name' => "Board {$n}", 'vertical' => 'signage', 'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => "Client {$this->tag}",
            'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id, 'total_creatives' => 1,
            'status' => 'completed', 'zoho_project_number' => "Z{$this->tag}{$n}",
            'requirements' => ['location' => 'Chennai', 'creative_width' => '10', 'creative_height' => '4', 'sample_files' => ["bd/{$this->tag}/{$n}/brief.pdf"]],
            'operations_status' => 'received', 'operations_team' => 'signage', 'operations_handed_over_at' => now()->subHour(), 'operations_handed_over_by' => $this->designer->id,
            'print_type' => 'solvent_backlit', 'print_material' => 'Star Flex', 'print_sq_ft' => 40, 'printing_attachments' => $files,
        ]);
    }

    /** Starts the review and passes all six stages; the job is not approved yet. */
    private function reviewed(string $method): DesignTask
    {
        $task = $this->job();
        $method === 'in_house'
            ? $this->review->startReview($task, $this->ops, 'in_house', now()->addDays(4)->format('Y-m-d').'T15:00')
            : $this->review->startReview($task, $this->ops, 'outsource', '2040-01-10T17:00', $this->details(), [
                'zoho_po_document' => UploadedFile::fake()->create('po.pdf', 10), 'vendor_attachments' => [UploadedFile::fake()->create('vendor.pdf', 10)], 'printing_file' => UploadedFile::fake()->create('print.pdf', 10),
            ]);
        foreach (ReviewChecklist::STAGES as $stage => $def) {
            $this->review->completeStage($task->fresh(), $this->ops, $stage, array_map(fn () => 'passed', $def['items']), [], null);
        }

        return $task->fresh();
    }

    private function details(): array
    {
        return ['outsource_deadline' => now()->addDays(3)->format('Y-m-d\TH:i'), 'outsource_reason' => 'flex_size_huge', 'vendor_code' => 'V-101', 'media_type' => 'vinyl', 'square_feet' => '80', 'zoho_url' => 'https://books.zoho.in/po/9', 'vendor_name' => 'Vendor '.$this->tag, 'vendor_contact' => '+91 98765 43210', 'vendor_address' => '12 Anna Salai, Chennai'];
    }

    private function approve(DesignTask $task): void
    {
        $task->printing_method === 'in_house'
            ? $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(4)->format('Y-m-d').'T15:00')
            : $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(4)->format('Y-m-d').'T15:00', $this->details());
    }

    /** Pages (incoming, jobs, outsource) that list the job for the Printing Manager. */
    private function pagesOf(DesignTask $task, ?User $user = null): array
    {
        return collect(['incoming', 'jobs', 'outsource'])->filter(function ($page) use ($task, $user) {
            $html = $this->actingAs($user ?? $this->manager)->get(route("printing.{$page}.index", ['search' => $task->task_id]))->assertOk()->getContent();
            $this->assertLessThanOrEqual(1, substr_count($html, 'data-row="'.$task->task_id.'"'), 'Listed once at most.');

            return str_contains($html, 'data-row="'.$task->task_id.'"');
        })->values()->all();
    }

    public function test_approval_brings_an_in_house_job_to_incoming_then_allocation_to_printing_jobs(): void
    {
        $task = $this->reviewed('in_house');
        $this->assertSame([], $this->pagesOf($task), 'Not approved yet.');
        $this->actingAs($this->manager)->get(route('printing.job.show', $task->task_id))->assertNotFound();
        $this->get(route('printing.job.file', [$task->task_id, 'creative', 1]))->assertNotFound();

        $ids = [$task->id, $task->task_id, $task->print_id];
        $count = DesignTask::count();
        $this->approve($task);
        $this->assertSame(['incoming'], $this->pagesOf($task));
        $this->assertSame($count, DesignTask::count());
        $fresh = $task->fresh();
        $this->assertSame($ids, [$fresh->id, $fresh->task_id, $fresh->print_id]);

        $this->get(route('printing.incoming.index', ['search' => $task->task_id]))->assertSeeInOrder([
            $task->print_id, $task->task_id, $task->zoho_project_number, "Client {$this->tag}", $task->task_name, '40 sq. ft.', now()->addDays(4)->format('d M Y'), 'In-house', now()->format('d M Y'), 'View',
        ])->assertDontSee('old.pdf')->assertDontSee('Star Flex')->assertDontSee('10 ft x 4 ft'); // no material or dimensions in Incoming Jobs

        app(PrintingWorkflowService::class)->allocate($task->fresh(), $this->manager, 'grando_solvent');
        $this->assertSame(['jobs'], $this->pagesOf($task));
    }

    public function test_approval_routes_an_outsource_job_to_outsource_jobs_only(): void
    {
        $task = $this->reviewed('outsource');
        $this->assertSame([], $this->pagesOf($task));
        $this->approve($task);
        $this->assertSame(['outsource'], $this->pagesOf($task)); // Incoming Jobs lists In-house jobs only
        $this->assertSame(1, OperationsOutsourceJob::where('design_task_id', $task->id)->count());
        // The media type approved by Operations, not the Designer's (Backlit Flex); Sq. Ft. comes from the job Overview (40).
        $this->get(route('printing.outsource.index', ['search' => $task->task_id]))->assertSee('Vinyl')->assertSee('40 sq. ft.')->assertDontSee('80 sq. ft.');

        $this->get(route('printing.job.show', $task->task_id))->assertOk()
            ->assertSee('Outsource Jobs')->assertSee('Confirm Outsource Route')->assertDontSee('Confirm In-house and Allocate')
            ->assertSee('Vendor '.$this->tag)->assertSee('The flex size is huge')->assertSee('print.pdf')->assertDontSee('po.pdf')->assertDontSee('vendor.pdf');
        $this->get(route('printing.job.file', [$task->task_id, 'design', 0]))->assertOk();
        foreach (['po', 'vendor'] as $kind) {
            $this->get("/printing/job/{$task->task_id}/files/{$kind}/0")->assertNotFound();
        }
    }

    public function test_jobs_in_every_other_status_enter_neither_page(): void
    {
        foreach (['received', 'under_review', 'hold', 'resubmitted'] as $status) {
            foreach (['in_house', 'outsource'] as $method) {
                $this->assertSame([], $this->pagesOf($this->job(['operations_status' => $status, 'printing_method' => $method])), "{$status} / {$method}");
            }
        }
        $this->assertSame([], $this->pagesOf($this->job(['status' => 'rework', 'operations_status' => 'correction_required', 'printing_method' => 'in_house'])));
        $this->assertSame([], $this->pagesOf($this->job(['operations_status' => 'approved', 'printing_method' => null])), 'No production method: no destination.');
    }

    public function test_repeated_approvals_change_nothing(): void
    {
        foreach (['in_house', 'outsource'] as $method) {
            $task = $this->reviewed($method);
            $this->approve($task);
            $logs = OperationsActivityLog::where('design_task_id', $task->id)->count();
            $row = $task->fresh()->getAttributes();

            for ($i = 0; $i < 2; $i++) {
                try {
                    $this->approve($task->fresh());
                    $this->fail('A second approval was accepted.');
                } catch (ValidationException) {
                }
            }

            $this->assertSame($row, $task->fresh()->getAttributes());
            $this->assertSame($logs, OperationsActivityLog::where('design_task_id', $task->id)->count());
            $this->assertSame($method === 'in_house' ? ['incoming'] : ['outsource'], $this->pagesOf($task));
        }
        // One alert for each approved job, none for the refused repeats.
        Notification::assertSentToTimes($this->manager, PrintingUpdateNotification::class, 2);
    }

    public function test_a_later_change_of_method_moves_the_job_and_keeps_its_history(): void
    {
        $task = $this->reviewed('in_house');
        $this->approve($task);
        $logs = OperationsActivityLog::where('design_task_id', $task->id)->count();

        $task->fresh()->update(['printing_method' => 'outsource']);
        $this->assertSame(['outsource'], $this->pagesOf($task)); // Incoming Jobs lists In-house jobs only
        $this->assertSame($logs, OperationsActivityLog::where('design_task_id', $task->id)->count());
        $this->get(route('printing.job.show', $task->task_id))->assertOk()->assertSee('Outsource Jobs');
    }

    public function test_job_page_shows_the_overview_the_approved_design_file_and_the_bd_attachments(): void
    {
        $task = $this->reviewed('in_house');
        $this->approve($task);

        $this->actingAs($this->manager)->get(route('printing.job.show', $task->task_id))->assertOk()
            ->assertSee($task->print_id)->assertSee($task->task_id)->assertSee('Confirm In-house and Allocate')
            ->assertSee('final.pdf')->assertDontSee('old.pdf')->assertSee($this->ops->name)
            // BD Attachments are listed inside the Overview card, grouped by the ticket field (as on the BD task page).
            ->assertSee('data-testid="pt-bd-attachments"', false)->assertSeeInOrder(['<h2>Overview</h2>', 'data-testid="pt-bd-card"', 'Attachments', 'Sample Files', 'brief.pdf', 'Printing File'], false)
            ->assertDontSee('checklist')->assertDontSee('Job history')
            // The review timeline (short activity list) is shown, read only; the checklists are not.
            ->assertSee('data-testid="oh-flow"', false)->assertDontSee('data-testid="oh-checklists"', false)->assertDontSee('data-testid="opsr-stage', false);

        $this->assertSame('content of final.pdf', $this->get(route('printing.job.file', [$task->task_id, 'creative', 1]))->assertOk()->streamedContent());
        $this->get(route('printing.job.file', [$task->task_id, 'creative', 0]))->assertNotFound(); // an earlier version
        $this->assertSame('content of brief.pdf', $this->get(route('printing.job.file', [$task->task_id, 'reference', 0]))->assertOk()->streamedContent());
        $this->get(route('printing.job.file', [$task->task_id, 'reference', 9]))->assertNotFound(); // no such BD file
        $this->get(route('printing.job.file', [$task->task_id, 'reference', 0, 'mode' => 'preview']))->assertStatus(415); // only audio opens in the browser
        $this->get("/printing/job/{$task->task_id}/files/po/0")->assertNotFound();
    }

    public function test_operators_see_no_job_before_machine_allocation_and_other_roles_are_refused(): void
    {
        PrintingAllocation::query()->delete(); // rolled back: jobs other runs left in the scratch DB
        $task = $this->reviewed('in_house');
        $this->approve($task);
        $outsource = $this->job(['operations_status' => 'approved', 'printing_method' => 'outsource', 'flex_ready_deadline_at' => now()->addDay()]);

        foreach ([$this->user('printer'), $this->user('printer')] as $operator) {
            $this->actingAs($operator)->get(route('printing.jobs.index'))->assertOk()->assertSee('Jobs appear here once')->assertDontSee($task->task_id);
            $this->get(route('printing.dashboard'))->assertRedirect(route('printing.jobs.index'));
            $this->get(route('printing.calendar'))->assertOk()->assertDontSee($task->task_id)->assertDontSee($outsource->task_id);
            $this->get(route('printing.incoming.index'))->assertForbidden();
            $this->get(route('printing.outsource.index'))->assertForbidden();
            $this->get(route('printing.job.show', $task->task_id))->assertNotFound();
            $this->get(route('printing.job.file', [$task->task_id, 'reference', 0]))->assertNotFound(); // BD files only once allocated
        }
        foreach ([$this->bd, $this->designer, $this->ops] as $user) {
            $this->actingAs($user)->get(route('printing.incoming.index'))->assertForbidden();
            $this->get(route('printing.job.file', [$task->task_id, 'creative', 1]))->assertForbidden();
            $this->get(route('printing.job.file', [$task->task_id, 'reference', 0]))->assertForbidden();
        }
    }

    public function test_api_approval_routes_the_job_and_operations_pages_agree(): void
    {
        $task = $this->reviewed('in_house');
        $payload = ['deadline_date' => now()->addDays(3)->format('Y-m-d'), 'deadline_time' => '11:00'];
        $url = '/api/v1/operations/submissions/'.$task->task_id.'/review';
        $this->actingAs($this->ops)->postJson($url.'/approve', $payload)->assertOk();
        $this->actingAs($this->ops)->postJson($url.'/approve', $payload)->assertStatus(422);
        $this->assertSame(['incoming'], $this->pagesOf($task));

        $this->assertSame('in_house', PrintQueueService::destination($task->fresh()));
        $this->actingAs($this->ops)->getJson('/api/v1/operations/approved?tab=in_house&search='.$task->task_id)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/operations/approved?tab=outsource&search='.$task->task_id)->assertOk()->assertJsonCount(0, 'data');
        $this->get(route('operations.queue', ['tab' => 'in_house', 'search' => $task->task_id]))->assertOk()->assertSee($task->task_id);
    }
}
