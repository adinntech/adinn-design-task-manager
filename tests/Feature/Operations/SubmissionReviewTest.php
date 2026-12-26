<?php

namespace Tests\Feature\Operations;

use App\Events\Operations\SubmissionVerified;
use App\Livewire\Designer\PreparePrintingFile;
use App\Livewire\Operations\SubmissionReview;
use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\OperationsActivityLog;
use App\Models\OperationsCorrectionRemark;
use App\Models\OperationsDeadlineHistory;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReviewStage;
use App\Models\User;
use App\Notifications\TaskStatusChangedNotification;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsReworkService;
use App\Services\Operations\SubmissionReviewService;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

/**
 * Operational Team -> Job Review (Overview, Review, History): production type, seven-stage verification
 * with per-item reasons and text/voice remarks, grouped rework, final approval.
 * Runs inside a transaction on a scratch/test DB that already has the schema (CLAUDE.md -> Testing).
 */
class SubmissionReviewTest extends TestCase
{
    use DatabaseTransactions;

    private string $tag;

    private User $bd;

    private User $designer;

    private User $ops;

    private SubmissionReviewService $review;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        $this->tag = strtoupper(Str::random(6));
        $this->bd = $this->user('bd');
        $this->designer = $this->user('designer', ['name' => 'Designer '.$this->tag]);
        $this->ops = $this->user('operations', ['name' => 'Ops '.$this->tag, 'operation_verticals' => ['signage']]);
        $this->review = app(SubmissionReviewService::class);
        Storage::fake('spaces');
    }

    private function user(string $role, array $attributes = []): User
    {
        static $n = 0;
        $n++;
        $local = strtolower("{$role}{$n}.{$this->tag}");

        return User::create($attributes + [
            'name' => ucfirst($role).' '.$n,
            'username' => $local,
            'email' => "{$local}@adinn-test.com",
            'password' => 'Password@123',
            'role' => $role,
            'is_active' => true,
        ]);
    }

    private function submission(string $vertical = 'signage', array $attributes = []): DesignTask
    {
        static $n = 0;
        $n++;

        return DesignTask::create($attributes + [
            'task_id' => "RV{$this->tag}-{$n}",
            'assigned_at' => now()->subDays(5), 'assigned_by' => $this->bd->id,
            'task_name' => "Shop Board {$n}", 'vertical' => $vertical, 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => "Client {$this->tag}", 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id,
            'total_creatives' => 2, 'status' => 'completed',
            'requirements' => [
                'location' => 'Anna Nagar Store', 'address' => '12 Main Road, Chennai',
                'creative_width' => '10', 'creative_height' => '4', 'size_unit' => 'feet',
                'reference_image' => ['design_task_manager/2026/signage/ref/brand-ref.png'],
            ],
            'zoho_project_number' => "Z{$this->tag}{$n}",
            'operations_status' => 'received', 'operations_team' => 'signage',
            'operations_handed_over_at' => now()->subHour(), 'operations_handed_over_by' => $this->designer->id,
            'print_type' => 'solvent_backlit', 'print_material' => 'Backlit Flex', 'print_sq_ft' => 40,
            'requested_delivery_at' => '2027-01-20 11:00:00',
            'wetransfer_links' => ['https://we.tl/t-abc123'],
            'printing_attachments' => [
                ['disk' => 'spaces', 'path' => 'design_task_manager/2026/signage/print/board-v1.pdf', 'name' => 'board-v1.pdf', 'size' => 2048],
                ['disk' => 'spaces', 'path' => 'design_task_manager/2026/signage/print/board-v1.zip', 'name' => 'board-v1.zip', 'size' => 4096],
            ],
        ]);
    }

    private function deadline(int $days = 4, string $time = '15:30'): string
    {
        return now()->addDays($days)->format('Y-m-d').'T'.$time;
    }

    private function start(DesignTask $task, ?User $user = null): OperationsReviewCycle
    {
        return $this->review->startReview($task, $user ?? $this->ops, 'in_house', $this->deadline());
    }

    /** Every item Passed, except $failed (Failed). */
    private function ticks(string $stage, array $failed = []): array
    {
        $results = [];
        foreach (array_keys(ReviewChecklist::items($stage)) as $item) {
            $results[$item] = in_array($item, $failed, true) ? 'failed' : 'passed';
        }

        return $results;
    }

    /** Completes a stage: the failed items get their own reasons and the stage gets $remark. */
    private function saveStage(DesignTask $task, string $stage, array $failed = [], string $remark = 'Please correct this.'): OperationsReviewStage
    {
        return $this->review->completeStage($task->fresh(), $this->ops, $stage, $this->ticks($stage, $failed), ReviewChecklist::reasonsForFailed($stage, $failed), $failed === [] ? null : $remark);
    }

    /** Saves every stage; $failures = [stage => [item, ...]] are saved unticked with a reason and remark. */
    private function completeAllStages(DesignTask $task, array $failures = []): void
    {
        foreach (array_keys(ReviewChecklist::STAGES) as $stage) {
            $this->saveStage($task, $stage, $failures[$stage] ?? [], "Fix {$stage}.");
        }
    }

    // ---- A. Overview ---------------------------------------------------------------------------

    public function test_overview_shows_job_information_design_details_files_and_the_review_job_button(): void
    {
        $task = $this->submission();

        $this->actingAs($this->ops)->get(route('operations.submissions.show', $task->task_id))->assertOk()
            ->assertSee('Operational Job Review')
            ->assertSeeInOrder(['Operations', 'Submission Job', '<span aria-current="page">Review</span>'], false)
            ->assertSee('Back to Submission Job')->assertSee('Verify the submitted printing file against the BD requirements.')
            ->assertSee('Designer submission')->assertSee('Overview and files from the Designer Module.')
            ->assertSeeInOrder(['Client &amp; project', 'Media, material &amp; dimensions', 'Campaign &amp; creative', 'Attachments &amp; printing files'], false)
            ->assertDontSeeHtml('data-testid="opsr-tab-rework"')
            ->assertSee($task->task_id)->assertSee('PF-RV'.$this->tag)
            ->assertSee($task->zoho_project_number)->assertSee('Designer '.$this->tag)->assertSee('Client '.$this->tag)
            ->assertSee('9898989898')->assertSee('Signage')->assertSee('10 feet')->assertSee('40 sq. ft.')
            ->assertSee('Anna Nagar Store')->assertSee('20 Jan 2027, 11:00 AM')
            ->assertSee('brand-ref.png')->assertSee('board-v1.pdf')->assertSee('board-v1.zip')
            // BD Attachments grouped by field (as on the BD task page), then the Designer files.
            ->assertSeeInOrder(['BD Attachments', 'data-testid="opsr-bd-attachments"', 'Reference Image', 'brand-ref.png', 'Designer files &amp; links', 'board-v1.pdf'], false)
            ->assertSee('https://we.tl/t-abc123', false)
            ->assertSee('data-testid="opsr-start"', false)
            // In-house or Outsource is asked at final approval, not at Start Review.
            ->assertDontSee('Select Production Method')->assertDontSee('Set Flex Ready Deadline')->assertDontSee('data-testid="opsr-method-in_house"', false)
            ->assertDontSee('data-testid="opsr-stage"', false);

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'tab' => 'review'])->assertSet('tab', 'overview');
    }

    public function test_files_download_only_audio_previews_and_access_stays_inside_the_users_verticals(): void
    {
        $task = $this->submission();
        $task->update(['printing_attachments' => array_merge($task->printing_attachments, [
            ['disk' => 'spaces', 'path' => 'design_task_manager/2026/signage/print/call.mp3', 'name' => 'call.mp3', 'size' => 1024],
        ])]);
        Storage::disk('spaces')->put('design_task_manager/2026/signage/print/board-v1.pdf', '%PDF-1.4 test');
        Storage::disk('spaces')->put('design_task_manager/2026/signage/print/board-v1.zip', 'PK zip');
        Storage::disk('spaces')->put('design_task_manager/2026/signage/print/call.mp3', 'ID3 audio');
        Storage::disk('spaces')->put('design_task_manager/2026/signage/ref/brand-ref.png', 'png');

        $this->actingAs($this->ops)->get(route('operations.submissions.files.creative', [$task->task_id, 0, 'download']))->assertOk()->assertDownload('board-v1.pdf');

        // Files are checked by downloading them; only recordings play on the page.
        $this->actingAs($this->ops)->get(route('operations.submissions.files.creative', [$task->task_id, 0, 'preview']))->assertStatus(415);
        $this->actingAs($this->ops)->get(route('operations.submissions.files.creative', [$task->task_id, 1, 'preview']))->assertStatus(415);
        $audio = $this->actingAs($this->ops)->get(route('operations.submissions.files.creative', [$task->task_id, 2, 'preview']))->assertOk();
        $this->assertStringStartsWith('inline', (string) $audio->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $audio->headers->get('X-Content-Type-Options'));

        $this->actingAs($this->ops)->get(route('operations.submissions.files.reference', [$task->task_id, 0, 'download']))->assertOk()->assertDownload('brand-ref.png');
        $this->actingAs($this->ops)->get(route('operations.submissions.files.creative', [$task->task_id, 9, 'download']))->assertNotFound();

        $other = $this->user('operations', ['operation_verticals' => ['outdoor']]);
        $this->actingAs($other)->get(route('operations.submissions.show', $task->task_id))->assertNotFound();
        $this->actingAs($other)->get(route('operations.submissions.files.creative', [$task->task_id, 0, 'download']))->assertNotFound();
        $this->actingAs($other)->get(route('operations.submissions.files.reference', [$task->task_id, 0, 'download']))->assertNotFound();
        $this->actingAs($this->designer)->get(route('operations.submissions.files.creative', [$task->task_id, 0, 'download']))->assertForbidden();
    }

    public function test_start_review_opens_the_review_without_asking_the_production_method(): void
    {
        $task = $this->submission();

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])
            ->call('startReview')->assertHasNoErrors()->assertSet('tab', 'overview')->assertDispatched('ops-open-tab')
            ->assertSet('stage', 'content_verification')
            ->assertSee('Stage 1 of 6')->assertDontSee('data-testid="opsr-method"', false);

        $this->review->startReview($task->fresh(), $this->ops, null, null); // a second click: same cycle
        $task->refresh();
        $this->assertSame(1, OperationsReviewCycle::where('design_task_id', $task->id)->count());
        $this->assertSame(['under_review', null, null], [$task->operations_status, $task->printing_method, $task->flex_ready_deadline_at]);
        $this->assertSame(0, OperationsDeadlineHistory::where('design_task_id', $task->id)->count());
        $this->assertSame(0, OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'printing_method_selected')->count());
        $this->assertSame(1, OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'stage_started')->where('stage_key', 'content_verification')->count());
    }

    public function test_the_api_can_still_send_the_method_at_start_and_it_is_validated(): void
    {
        $task = $this->submission();
        foreach ([['vendor_x', null, 'printingMethod'], ['in_house', null, 'flexDeadline'], ['in_house', now()->subDay()->format('Y-m-d').'T10:00', 'flexDeadline'], ['in_house', 'tomorrow 10am', 'flexDeadline']] as [$method, $deadline, $key]) {
            try {
                $this->review->startReview($task->fresh(), $this->ops, $method, $deadline);
                $this->fail("{$method} {$deadline} was accepted.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }
        $this->assertSame(0, OperationsReviewCycle::where('design_task_id', $task->id)->count());

        $date = now()->addDays(4)->format('Y-m-d');
        $this->review->startReview($task->fresh(), $this->ops, 'in_house', $date.'T15:30');
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])->assertSet('confirmAt', $date.'T15:30');
        $task->refresh();
        $this->assertSame(['in_house', $date.' 15:30'], [$task->printing_method, $task->flex_ready_deadline_at->format('Y-m-d H:i')]);
        $this->assertSame(1, OperationsDeadlineHistory::where('design_task_id', $task->id)->where('kind', 'initial')->count());
        $this->assertSame(1, OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'initial_deadline_recorded')->count());
    }

    public function test_in_house_is_chosen_at_final_approval_with_the_flex_ready_deadline(): void
    {
        Event::fake([SubmissionVerified::class]);
        $task = $this->submission();
        $this->review->startReview($task, $this->ops, null, null);
        $this->completeAllStages($task);
        $date = now()->addDays(5)->format('Y-m-d');

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'stage' => 'final_file_check'])
            ->assertSeeHtml('data-testid="opsr-method-in_house"')->assertSeeHtml('data-testid="opsr-method-outsource"')
            ->assertSee('When the print should be ready for collection by the Operational Team. This is not the campaign date.')
            ->call('finalAction', 'approve')->assertHasNoErrors()->assertDispatched('ops-open-modal', modal: 'approve')
            ->call('completeVerification')->assertHasErrors(['printingMethod'])
            ->set('printingMethod', 'vendor_x')->call('completeVerification')->assertHasErrors(['printingMethod'])
            ->set('printingMethod', 'in_house')->set('confirmAt', '')->call('completeVerification')->assertHasErrors(['flexDeadline'])
            ->set('confirmAt', now()->subDay()->format('Y-m-d\TH:i'))->call('completeVerification')->assertHasErrors(['flexDeadline'])
            ->set('confirmAt', $date.'T18:00')->call('completeVerification')->assertHasNoErrors()->assertRedirect();

        $task->refresh();
        $this->assertSame(['approved', 'in_house', $date.' 18:00', $date.' 18:00'], [$task->operations_status, $task->printing_method, $task->flex_ready_deadline_at->format('Y-m-d H:i'), $task->flex_ready_deadline_initial_at->format('Y-m-d H:i')]);
        $this->assertSame((int) $this->ops->id, (int) $task->printing_method_set_by);
        $this->assertSame('in_house', $this->review->currentCycle($task)->printing_method);
        $this->assertSame(1, OperationsDeadlineHistory::where('design_task_id', $task->id)->where('kind', 'initial')->count());
        foreach (['printing_method_selected', 'deadline_confirmed', 'review_verified', 'moved_to_print_queue'] as $event) {
            $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', $event)->exists(), $event);
        }
        Event::assertDispatched(SubmissionVerified::class, fn ($e) => $e->printingMethod() === 'in_house');
        $this->actingAs($this->ops)->get(route('operations.queue'))->assertOk()->assertSee($task->task_id);
    }

    public function test_outsource_is_chosen_at_final_approval_with_every_outsource_detail(): void
    {
        Storage::fake('local');
        Storage::fake(config('filesystems.default'));
        $task = $this->submission();
        $this->review->startReview($task, $this->ops, null, null);
        $this->completeAllStages($task);
        $page = fn () => Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'stage' => 'final_file_check']);

        // Sq/Ft is filled from the Overview (40) and shown read-only; the PO document is optional; vendor name, phone and address are required text.
        $page()->assertSet('outSqFt', '40')->set('printingMethod', 'outsource')->set('confirmAt', '2040-01-10T17:00')
            ->assertSeeHtml('data-testid="opsr-out-sqft"')->assertSee('from job Overview')->assertSee('Printing Vendor Details')
            ->assertSeeHtml('data-testid="opsr-out-vphone"')->assertSeeHtml('data-testid="opsr-out-vaddr"')->assertDontSeeHtml('wire:model="outVendorFiles"')
            ->call('completeVerification')->assertHasErrors(['outsource_reason', 'media_type', 'zoho_url', 'vendor_name', 'vendor_contact', 'vendor_address'])
            ->assertHasNoErrors(['square_feet', 'zoho_po_document', 'vendor_attachments']);
        $page()->set('printingMethod', 'outsource')->set('confirmAt', '2040-01-10T17:00')->set('outReason', 'flex_size_huge')->set('outMediaType', 'vinyl')->set('outSqFt', '-4')->set('outZohoUrl', 'not a url')
            ->set('outDeadline', now()->addDays(3)->format('Y-m-d\TH:i'))->set('outVendorName', 'ABC Prints')->set('outVendorPhone', 'call me')->set('outVendorAddress', 'Anna Nagar, Chennai')
            ->call('completeVerification')->assertHasErrors(['zoho_url', 'vendor_contact'])->assertHasNoErrors(['square_feet']);
        $this->assertSame(['under_review', null], [$task->fresh()->operations_status, $task->fresh()->printing_method]);

        $page()->set('printingMethod', 'outsource')->set('confirmAt', '2040-01-10T17:00')->set('outReason', 'flex_size_huge')->set('outMediaType', 'vinyl')
            ->set('outSqFt', '120.5')->set('outZohoUrl', 'https://books.zoho.in/po/77')
            ->set('outDeadline', now()->addDays(3)->format('Y-m-d\TH:i'))->set('outVendorName', 'ABC Prints')->set('outVendorPhone', '+91 98765 43210')->set('outVendorAddress', '12 Anna Salai, Chennai 600002')
            ->set('outPrintingFile', UploadedFile::fake()->create('print.pdf', 10))
            ->call('completeVerification')->assertHasNoErrors()->assertRedirect();

        $task->refresh();
        $this->assertSame(['approved', 'outsource'], [$task->operations_status, $task->printing_method]);
        $this->assertSame('2040-01-10 17:00', $task->flex_ready_deadline_at?->format('Y-m-d H:i')); // Outsource also has a Flex Ready Deadline
        $this->assertSame(1, OperationsDeadlineHistory::where('design_task_id', $task->id)->count()); // the Flex Ready Deadline set at approval is recorded
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'printing_method_selected')->where('description', 'like', '%Outsource%')->exists());
        $job = OperationsOutsourceJob::where('design_task_id', $task->id)->sole();
        $this->assertSame(OperationsOutsourceJob::STATUS_PENDING, $job->status);
        $this->assertSame(['flex_size_huge', 'vinyl', '40.00', 'https://books.zoho.in/po/77'], [$job->outsource_reason, $job->media_type, (string) $job->square_feet, $job->zoho_url]);
        $this->assertSame(['ABC Prints', '+91 98765 43210', '12 Anna Salai, Chennai 600002'], [$job->vendor_name, $job->vendor_contact, $job->vendor_address]);
        $this->assertNull($job->zoho_po_document);
        $this->assertEmpty($job->vendor_attachments);
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('description', 'like', '%Vendor Phone No: +91 98765 43210%')->exists());
        $this->assertSame((int) $this->ops->id, (int) $job->approved_by);
        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'outsource']))->assertOk()->assertSee($task->task_id);
    }

    public function test_return_to_correction_asks_only_the_rework_deadline_and_the_designer_sees_it(): void
    {
        Notification::fake();
        $task = $this->submission();
        $this->review->startReview($task, $this->ops, null, null);
        $this->completeAllStages($task, ['content_verification' => ['text_spelling']]);
        $date = now()->addDays(2)->format('Y-m-d');

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'stage' => 'final_file_check'])
            ->assertSee('Return to Correction')->assertDontSee('Mark as Correction')
            ->assertSeeHtml('data-testid="opsr-rework-deadline"')
            ->assertDontSeeHtml('data-testid="opsr-return-method-in_house"')->assertDontSeeHtml('data-testid="opsr-return-at"')
            ->call('finalAction', 'approve')->assertHasErrors(['verification'])->assertNotDispatched('ops-open-modal')
            ->call('finalAction', 'correction')->assertHasNoErrors()->assertDispatched('ops-open-modal', modal: 'return')
            ->call('sendCorrectionRequest')->assertHasErrors(['reworkDeadline'])
            ->set('reworkDeadline', 'tomorrow')->call('sendCorrectionRequest')->assertHasErrors(['reworkDeadline'])
            ->set('reworkDeadline', now()->subHour()->format('Y-m-d\TH:i'))->call('sendCorrectionRequest')->assertHasErrors(['reworkDeadline'])
            ->set('printingMethod', 'in_house') // ignored: In-house or Outsource is chosen at approval
            ->set('reworkDeadline', $date.'T17:45')->call('sendCorrectionRequest')->assertHasNoErrors()->assertRedirect();

        $task->refresh();
        $cycle = OperationsReviewCycle::where('design_task_id', $task->id)->orderByDesc('cycle_no')->first();
        $this->assertSame(['correction_required', 'rework', null, null], [$task->operations_status, $task->status, $task->printing_method, $task->flex_ready_deadline_at]);
        $this->assertSame($date.' 17:45', $cycle->rework_deadline_at->format('Y-m-d H:i'));
        $this->assertSame(0, OperationsDeadlineHistory::where('design_task_id', $task->id)->count());
        $this->assertFalse(OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'printing_method_selected')->exists());
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'correction_requested')->where('description', 'like', '%Rework Deadline:%')->exists());

        // The Designer sees the Rework Deadline with the corrections; the Rework page and Rework Details show it too.
        $shown = \Illuminate\Support\Carbon::parse($date.' 17:45');
        Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task])
            ->assertSee('Operations Correction Request')->assertSeeHtml('data-testid="ppf-rework-deadline"')
            ->assertSee('Rework Deadline')->assertSee($shown->format('d M Y, g:i A'))->assertDontSeeHtml('data-testid="ppf-flex-deadline"');
        $this->actingAs($this->ops)->get(route('operations.rework.index'))->assertOk()->assertSee('Rework Deadline')
            ->assertSeeHtml('data-testid="rw-deadline" title="Rework Deadline">')->assertSee($shown->format('d M Y'))->assertSee($shown->format('h:i A'));
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])->assertSee('Rework Deadline: '.$shown->format('d M Y, g:i a'));
    }

    public function test_after_a_correction_the_production_method_is_chosen_at_approval(): void
    {
        Notification::fake();
        Storage::fake('local');
        Storage::fake(config('filesystems.default'));
        $task = $this->submission();
        $this->review->startReview($task, $this->ops, null, null);
        $this->completeAllStages($task, ['content_verification' => ['text_spelling']]);

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'stage' => 'final_file_check'])
            ->set('reworkDeadline', now()->addDay()->format('Y-m-d\TH:i'))->call('sendCorrectionRequest')->assertHasNoErrors()->assertRedirect();
        $task->refresh();
        $this->assertSame(['correction_required', null, null], [$task->operations_status, $task->printing_method, $task->flex_ready_deadline_at]);
        $this->assertSame(0, OperationsOutsourceJob::where('design_task_id', $task->id)->count());

        // Resubmitted and reviewed again: the approval popup asks In-house or Outsource now.
        $task->update(['printing_attachments' => array_merge($task->printing_attachments, [[
            'disk' => 'spaces', 'path' => 'design_task_manager/2026/signage/print/board-v2.pdf', 'name' => 'board-v2.pdf', 'size' => 3000,
            'version' => 2, 'uploaded_by' => $this->designer->id, 'uploaded_by_name' => $this->designer->name, 'uploaded_at' => now()->toIso8601String(),
        ]])]);
        Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task->fresh()])
            ->set('resubmitNote', 'Fixed.')->call('resubmitToOperations')->assertHasNoErrors()->assertRedirect();
        $this->review->startReview($task->fresh(), $this->ops, null, null);
        $this->completeAllStages($task);
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'stage' => 'final_file_check'])
            ->assertSeeHtml('data-testid="opsr-method-outsource"')
            ->call('completeVerification')->assertHasErrors(['printingMethod'])
            ->set('printingMethod', 'outsource')->set('confirmAt', '2040-01-10T17:00')
            ->set('outReason', 'flex_size_huge')->set('outMediaType', 'vinyl')->set('outSqFt', '60')->set('outZohoUrl', 'https://books.zoho.in/po/9')
            ->set('outPoDocument', UploadedFile::fake()->create('po.pdf', 10))
            ->set('outDeadline', now()->addDays(3)->format('Y-m-d\TH:i'))->set('outVendorName', 'ABC Prints')->set('outVendorPhone', '9876543210')->set('outVendorAddress', 'Anna Nagar, Chennai')
            ->set('outPrintingFile', UploadedFile::fake()->create('print.pdf', 10))
            ->call('completeVerification')->assertHasNoErrors()->assertRedirect();
        $task->refresh();
        $this->assertSame(['approved', 'outsource'], [$task->operations_status, $task->printing_method]);
        $this->assertSame(OperationsOutsourceJob::STATUS_PENDING, OperationsOutsourceJob::where('design_task_id', $task->id)->sole()->status);
    }

    public function test_the_correction_and_approve_buttons_follow_the_marks_and_the_voice_note_is_optional(): void
    {
        $task = $this->submission();
        $this->review->startReview($task, $this->ops, null, null);
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])
            ->assertSeeHtml(':disabled="uploading || !failedCount()"')->assertDontSee('This browser cannot record audio')->assertSee('Add voice note (optional)')->assertSeeHtml('data-testid="opsr-voice-file"');
        $this->saveStage($task, 'content_verification', ['text_spelling'], 'Fix the spelling.'); // a crossed item needs only the written remark
        $this->assertSame('correction_required', OperationsReviewStage::where('stage_key', 'content_verification')->where('review_cycle_id', $this->review->currentCycle($task)->id)->value('result'));

        // Nothing crossed: Return to Correction is refused, Approve Job opens the approval popup.
        $clean = $this->submission();
        $this->review->startReview($clean, $this->ops, null, null);
        $this->completeAllStages($clean);
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $clean->id, 'stage' => 'final_file_check'])
            ->call('finalAction', 'correction')->assertHasErrors(['correction'])->assertNotDispatched('ops-open-modal')
            ->call('finalAction', 'approve')->assertHasNoErrors()->assertDispatched('ops-open-modal', modal: 'approve');
    }

    // ---- B. Review stages ----------------------------------------------------------------------

    public function test_six_stages_with_their_checklists_and_stage_specific_reasons(): void
    {
        $this->assertSame(['content_verification', 'size_dimension_check', 'media_material_check', 'artwork_quality_check', 'reference_matching_check', 'final_file_check'], ReviewChecklist::stageKeys());
        $this->assertSame([5, 4, 3, 5, 3, 3], array_map(fn ($s) => count($s['items']), array_values(ReviewChecklist::STAGES)));
        $this->assertSame('No old client or dealer details remain in the artwork.', ReviewChecklist::itemLabel('content_verification', 'old_details_removed'));
        $this->assertContains('Low-resolution images', ReviewChecklist::reasons('artwork_quality_check'));
        $this->assertNotContains('Low-resolution images', ReviewChecklist::reasons('content_verification'));
        $this->assertSame('Client Details', ReviewChecklist::stageLabel('client_details'), 'Keys outside the six stages show a readable label.');

        $task = $this->submission();
        $this->start($task);

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])
            ->assertSee('Stage 1 of 6')->assertSee('Client Details &amp; Content Verification', false)->assertSee('No old client or dealer details remain in the artwork.')
            ->assertSee('Wrong project number')->assertDontSee('Low-resolution images')
            ->assertSee('0 of 5 checked')
            ->call('openStage', 'reference_matching_check')->assertHasErrors(['stage'])->assertSet('stage', 'content_verification');

        $this->saveStage($task, 'content_verification');
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])
            ->call('openStage', 'size_dimension_check')->assertHasNoErrors()
            ->assertSee('Width is correct.')->assertSee('Incorrect width')->assertDontSee('Wrong project number')
            ->call('openStage', 'artwork_quality_check')->assertHasErrors(['stage']);
    }

    // ---- C. Rework -----------------------------------------------------------------------------

    public function test_failed_items_are_sent_as_one_grouped_rework_notification_only_once(): void
    {
        Notification::fake();
        $task = $this->submission();
        $this->start($task);

        try {
            $this->review->sendCorrectionRequest($task, $this->ops);
            $this->fail('A rework was sent without any failed item.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('No completed stage has an item marked ✗', $e->errors()['correction'][0]);
        }

        $this->saveStage($task, 'content_verification', ['project_number', 'text_spelling'], 'Correct the client name and spelling.');
        $this->saveStage($task, 'size_dimension_check');
        $this->saveStage($task, 'media_material_check');
        $this->saveStage($task, 'artwork_quality_check', ['colours'], 'Use the approved colour code.');

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])
            ->assertSee('Return to Correction &middot; Rework 1', false)->assertSee('Send for rework')
            ->assertSee('Client Details &amp; Content Verification', false)->assertSee('Design &amp; Artwork Quality Verification', false)
            ->set('reworkDeadline', now()->addDay()->format('Y-m-d\TH:i'))->call('sendCorrectionRequest')->assertHasNoErrors()->assertRedirect();

        $task->refresh();
        $remarks = OperationsCorrectionRemark::where('design_task_id', $task->id)->orderBy('sequence')->get();
        $this->assertSame(["{$task->task_id}-R01", "{$task->task_id}-R02", "{$task->task_id}-R03"], $remarks->pluck('remark_code')->all());
        $this->assertSame(['content_verification', 'content_verification', 'artwork_quality_check'], $remarks->pluck('stage_key')->all());
        $this->assertSame('Reason: Wrong project number', $remarks[0]->issue);
        $this->assertSame('wrong_project_number', $remarks[0]->reason_key);
        $this->assertSame('Use the approved colour code.', $remarks[2]->instruction);
        $this->assertSame('rework', $task->status);
        $this->assertSame('correction_required', $task->operations_status);
        // One notification for the whole group.
        Notification::assertSentToTimes($this->designer, TaskStatusChangedNotification::class, 1);
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'correction_requested')->where('description', 'like', 'Job marked for correction: Rework 1%')->exists());
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'designer_notified')->exists());

        try {
            $this->review->sendCorrectionRequest($task, $this->ops);
            $this->fail('A second rework notification was accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('already been sent', $e->errors()['correction'][0]);
        }
        $this->assertSame(3, OperationsCorrectionRemark::where('design_task_id', $task->id)->count());
        Notification::assertSentToTimes($this->designer, TaskStatusChangedNotification::class, 1);

        $this->actingAs($this->ops)->get(route('operations.submissions.show', $task->task_id))->assertOk()
            ->assertSee('Marked for correction &middot; Rework 1', false)->assertSee('Rework Details');
        $this->actingAs($this->ops)->get(route('operations.rework.index'))->assertOk()->assertSee($task->task_id)->assertSee('Rework 1');
    }

    public function test_designer_resubmission_is_verified_again_and_keeps_passed_stages(): void
    {
        Notification::fake();
        $task = $this->submission();
        $this->start($task);
        $this->completeAllStages($task, ['content_verification' => ['text_spelling'], 'artwork_quality_check' => ['colours']]);
        $this->review->sendCorrectionRequest($task, $this->ops);
        $task->refresh();

        // The Designer's existing Operations tab lists the grouped remarks (Designer module unchanged).
        Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task])
            ->assertSee('Operations Correction Request')->assertSee("{$task->task_id}-R01")->assertSee('Reason: Spelling or text error')->assertSee('Fix content_verification.')
            ->assertSee('Resubmit to Operations')->assertSee('Version 2');

        $task->update(['printing_attachments' => array_merge($task->printing_attachments, [[
            'disk' => 'spaces', 'path' => 'design_task_manager/2026/signage/print/board-v2.pdf', 'name' => 'board-v2.pdf', 'size' => 3000,
            'version' => 2, 'uploaded_by' => $this->designer->id, 'uploaded_by_name' => $this->designer->name, 'uploaded_at' => now()->toIso8601String(),
        ]])]);

        Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task->fresh()])
            ->set('resubmitNote', 'Fixed spelling and colour.')
            ->call('resubmitToOperations')->assertHasNoErrors()->assertRedirect();

        $task->refresh();
        $this->assertSame('resubmitted', $task->operations_status);
        $this->assertSame(['board-v1.pdf', 'board-v1.zip', 'board-v2.pdf'], array_column($task->printing_attachments, 'name'), 'Earlier versions are kept.');

        // Not approved automatically: Operations verifies the corrections.
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])
            ->assertSee('Start Review &middot; Rework 1', false)
            ->call('startReview')->assertHasNoErrors()->assertSet('tab', 'overview')->assertSet('stage', 'content_verification');

        $cycle = $this->review->currentCycle($task);
        $this->assertSame(2, $cycle->cycle_no);
        // Every item that passed is kept: fully passed stages stay complete (the final stage too), and in the
        // two stages with ✗ items only those items are left to check.
        $rows = OperationsReviewStage::with('items')->where('review_cycle_id', $cycle->id)->get()->keyBy('stage_key');
        $complete = $rows->filter(fn ($r) => $r->result === OperationsReviewStage::RESULT_VERIFIED)->keys()->sort()->values()->all();
        $this->assertSame(['final_file_check', 'media_material_check', 'reference_matching_check', 'size_dimension_check'], $complete);
        foreach (['content_verification' => 'text_spelling', 'artwork_quality_check' => 'colours'] as $stage => $failedItem) {
            $this->assertSame(OperationsReviewStage::RESULT_INCOMPLETE, $rows[$stage]->result);
            $this->assertEqualsCanonicalizing(array_values(array_diff(array_keys(ReviewChecklist::items($stage)), [$failedItem])), $rows[$stage]->items->pluck('item_key')->all());
            $this->assertNotContains($failedItem, $this->review->carriedItems($cycle)[$stage]);
        }

        // A kept item cannot be changed (web and API go through the same service); the ✗ item can.
        $keptItem = $this->review->carriedItems($cycle)['content_verification'][0];
        try {
            $this->review->setItemStatus($task->fresh(), $this->ops, 'content_verification', $keptItem, 'failed');
            $this->fail('A kept item was changed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('verified in the previous round', $e->errors()['item'][0]);
        }
        $this->review->setItemStatus($task->fresh(), $this->ops, 'content_verification', 'text_spelling', 'passed');
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'stage' => 'content_verification'])
            ->assertSeeHtml('data-testid="opsr-carried-note"')->assertSee('Passed last round');

        $this->saveStage($task, 'content_verification');
        $this->saveStage($task, 'artwork_quality_check');
        $this->review->completeVerification($task->fresh(), $this->ops, $this->deadline(5));

        $task->refresh();
        $this->assertSame('approved', $task->operations_status);
        $this->assertSame(2, $this->review->currentCycle($task)->approved_version, 'The corrected version is the approved file.');
        $this->assertSame('resolved', OperationsCorrectionRemark::where('design_task_id', $task->id)->value('resolution_status'));
        $this->assertSame(['Rework 1', 'Original Submission'], collect($this->review->history($task))->pluck('label')->all());
    }

    // ---- D. Final approval ---------------------------------------------------------------------

    public function test_in_house_final_approval_confirms_an_editable_deadline_and_moves_to_the_print_queue(): void
    {
        Event::fake([SubmissionVerified::class]);
        $task = $this->submission();
        $this->start($task);
        $initial = $task->fresh()->flex_ready_deadline_at;
        $this->completeAllStages($task);
        $date = now()->addDays(6)->format('Y-m-d');

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'stage' => 'final_file_check'])
            ->assertSee('Confirm Operational Approval')->assertSeeHtml('data-testid="opsr-approve-method">In-house<')->assertSeeHtml('data-testid="opsr-approve"')
            ->assertSet('confirmAt', $initial->format('Y-m-d\TH:i'))
            ->set('confirmAt', '')->call('completeVerification')->assertHasErrors(['flexDeadline'])
            ->set('confirmAt', now()->subDay()->format('Y-m-d\TH:i'))->call('completeVerification')->assertHasErrors(['flexDeadline'])
            ->set('confirmAt', $date.'T18:00')->call('completeVerification')->assertHasNoErrors()->assertRedirect();

        $task->refresh();
        $this->assertSame('approved', $task->operations_status);
        $this->assertSame('Verified', $task->operationsStageBadge()['label']);
        $this->assertSame($date.' 18:00', $task->flex_ready_deadline_at->format('Y-m-d H:i'));
        $this->assertTrue($task->flex_ready_deadline_initial_at->equalTo($initial), 'The initial deadline is kept.');
        $this->assertSame('Confirmed at final approval.', OperationsDeadlineHistory::where('design_task_id', $task->id)->where('kind', 'revision')->value('reason'));
        $this->assertSame(1, $this->review->currentCycle($task)->approved_version);
        foreach (['deadline_modified', 'review_verified', 'moved_to_print_queue'] as $event) {
            $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', $event)->exists(), $event);
        }
        Event::assertDispatched(SubmissionVerified::class, fn ($e) => $e->task->is($task) && $e->printingMethod() === 'in_house');

        $this->actingAs($this->ops)->get(route('operations.queue'))->assertOk()
            ->assertSee($task->task_id)->assertSee('Ops '.$this->tag)->assertSee('Ready for Printing');
        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'outsource']))->assertOk()->assertDontSee($task->task_id);
    }

    public function test_confirming_the_same_deadline_adds_no_revision_row(): void
    {
        $task = $this->submission();
        $this->start($task);
        $this->completeAllStages($task);
        $this->review->completeVerification($task, $this->ops, $task->fresh()->flex_ready_deadline_at->format('Y-m-d\TH:i'));

        $this->assertSame('approved', $task->fresh()->operations_status);
        $this->assertSame(0, OperationsDeadlineHistory::where('design_task_id', $task->id)->where('kind', 'revision')->count());
    }

    public function test_approval_needs_every_stage_completed(): void
    {
        $task = $this->submission();
        $this->start($task);
        $this->completeAllStages($task, ['media_material_check' => ['finishing']]);

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'stage' => 'final_file_check'])
            // Stage 6 lists what blocks approval.
            ->assertSeeHtml('data-blocker="media_material_check"')
            ->assertSee('Stage 3 &middot; Media &amp; Material Verification', false)->assertSee('Vinyl, lamination and other finishing requirements are specified')->assertSee('Finishing requirements not specified')
            ->set('confirmAt', now()->addDays(6)->format('Y-m-d').'T10:00')
            ->call('completeVerification')->assertHasErrors(['verification'])
            ->assertSee('Approve is not available')
            ->call('finalAction', 'approve')->assertHasErrors(['verification'])->assertNotDispatched('ops-open-modal');

        $this->assertSame('under_review', $task->fresh()->operations_status);
        $this->assertSame(0, OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'review_verified')->count());
    }

    public function test_outsource_final_approval_keeps_editable_details_and_lists_the_job_under_outsource_printing(): void
    {
        Storage::fake('local');
        $task = $this->submission();
        $this->review->startReview($task, $this->ops, 'outsource', '2040-01-10T17:00',
            ['outsource_deadline' => now()->addDays(3)->format('Y-m-d\TH:i'), 'outsource_reason' => 'location_too_far', 'media_type' => 'vinyl', 'square_feet' => '40', 'zoho_url' => 'https://books.zoho.in/po/1', 'vendor_name' => 'PrintHub '.$this->tag, 'vendor_contact' => '9876543210', 'vendor_address' => 'Plot 4, Guindy, Chennai'],
            ['zoho_po_document' => UploadedFile::fake()->create('po.pdf', 10), 'vendor_attachments' => [UploadedFile::fake()->create('vendor.pdf', 10)], 'printing_file' => UploadedFile::fake()->create('print.pdf', 10)]);
        $this->completeAllStages($task);

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'stage' => 'final_file_check'])
            ->assertSee('Confirm Operational Approval')->assertSeeHtml('data-testid="opsr-approve-method">Outsource<')->assertSet('outReason', 'location_too_far')->assertSet('outZohoUrl', 'https://books.zoho.in/po/1')
            ->set('outSqFt', '55')->set('outReason', 'deadline_was_short')
            ->call('completeVerification')->assertHasNoErrors()->assertRedirect();

        $task->refresh();
        $job = OperationsOutsourceJob::where('design_task_id', $task->id)->sole();
        $this->assertSame('approved', $task->operations_status);
        $this->assertSame('2040-01-10 17:00', $task->flex_ready_deadline_at?->format('Y-m-d H:i'));
        $this->assertSame(OperationsOutsourceJob::STATUS_PENDING, $job->status);
        $this->assertSame(['deadline_was_short', '40.00'], [$job->outsource_reason, (string) $job->square_feet]); // Sq/Ft stays the Overview value
        $this->assertSame((int) $this->ops->id, (int) $job->approved_by);
        $this->assertNotNull($job->confirmed_at);
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'outsource_details_modified')->exists());

        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'outsource']))->assertOk()->assertSee($task->task_id)->assertSee('PrintHub '.$this->tag)->assertSee('vendor.pdf');
        $this->actingAs($this->ops)->get(route('operations.queue'))->assertDontSee($task->task_id);

        // No second approval.
        $this->expectException(ValidationException::class);
        $this->review->completeVerification($task->fresh(), $this->ops, null);
    }

    // ---- E. History ----------------------------------------------------------------------------

    public function test_history_is_latest_first_filterable_and_read_only(): void
    {
        $task = $this->submission();
        DesignTaskStatusHistory::create(['design_task_id' => $task->id, 'from_status' => 'prepare_printing_file', 'to_status' => 'completed', 'changed_by' => $this->designer->id, 'change_source' => 'moved_to_operations', 'note' => 'Moved to Operations (Signage).']);
        $this->start($task);
        $this->completeAllStages($task, ['content_verification' => ['text_spelling']]);
        $this->review->sendCorrectionRequest($task, $this->ops);

        $all = $this->review->history($task->fresh());
        $this->assertSame('Original Submission', $all[0]['label']);
        $entries = $all[0]['entries'];
        $times = array_map(fn ($e) => $e['at']->getTimestamp(), $entries);
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times, 'Latest activity first.');
        $this->assertStringContainsString('Original Designer submission', end($entries)['description']);
        $this->assertTrue(collect($entries)->contains(fn ($e) => $e['remark_code'] === "{$task->task_id}-R01" && str_starts_with((string) $e['stage'], 'Client Details & Content')));
        $this->assertTrue(collect($entries)->contains(fn ($e) => ($e['previous_status'] ?? null) === 'Yet to Review' && ($e['new_status'] ?? null) === 'Rework'), 'Status changes show the previous and new status.');

        $designerOnly = collect($this->review->history($task, 'designer'))->flatMap(fn ($g) => $g['entries']);
        $this->assertTrue($designerOnly->every(fn ($e) => $e['role'] === 'designer'));
        $opsOnly = collect($this->review->history($task, 'operations'))->flatMap(fn ($g) => $g['entries']);
        $this->assertTrue($opsOnly->isNotEmpty() && $opsOnly->every(fn ($e) => $e['role'] === 'operations'));
        $this->assertTrue(collect($this->review->history($task, 'approval'))->flatMap(fn ($g) => $g['entries'])->isEmpty());
        $this->assertSame(['all', 'designer', 'operations', 'files', 'review', 'approval'], array_keys(OperationsActivityLog::FILTERS));

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'tab' => 'history'])
            ->assertSee('Original Submission')->assertSee('cannot be edited or deleted')
            ->call('setHistoryFilter', 'files')->assertSet('historyFilter', 'files')
            ->call('setHistoryFilter', 'bogus')->assertSet('historyFilter', 'all');

        $log = OperationsActivityLog::where('design_task_id', $task->id)->firstOrFail();
        $this->expectException(LogicException::class);
        $log->update(['description' => 'changed']);
    }

    public function test_history_groups_activities_with_filter_chips(): void
    {
        $task = $this->submission();
        DesignTaskStatusHistory::create(['design_task_id' => $task->id, 'from_status' => 'prepare_printing_file', 'to_status' => 'completed', 'changed_by' => $this->designer->id, 'change_source' => 'moved_to_operations', 'note' => 'Moved to Operations (Signage).']);
        $this->start($task);
        $this->completeAllStages($task, ['content_verification' => ['text_spelling']]);
        $this->review->sendCorrectionRequest($task, $this->ops);

        $this->assertSame('submission', OperationsActivityLog::groupOf('files'));
        $this->assertSame('correction', OperationsActivityLog::groupOf('rework', 'rework_resubmitted'));
        $this->assertSame('status', OperationsActivityLog::groupOf('review', 'job_held'));
        $this->assertSame('review', OperationsActivityLog::groupOf('review', 'review_started'));
        $this->assertSame('review', OperationsActivityLog::groupOf(null));

        $entries = collect($this->review->history($task->fresh()))->flatMap(fn ($g) => $g['entries']);
        $this->assertTrue($entries->every(fn ($e) => array_key_exists($e['group'], OperationsActivityLog::GROUPS)));
        $this->assertSame('submission', $entries->firstWhere('title', 'Designer submission received')['group']);
        $this->assertTrue($entries->contains(fn ($e) => $e['group'] === 'correction'));
        $this->assertTrue($entries->contains(fn ($e) => $e['group'] === 'review'));

        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'tab' => 'history'])
            ->assertSeeHtml('data-testid="opsr-history-list"')->assertSeeHtml('data-testid="opsr-hgroup-all"')
            ->assertSeeHtml('data-testid="opsr-hgroup-submission"')->assertSeeHtml('data-testid="opsr-hgroup-review"')->assertSeeHtml('data-testid="opsr-hgroup-correction"')
            ->assertDontSeeHtml('data-testid="opsr-hgroup-approval"') // a chip only for groups the job has
            ->assertSeeHtml('data-testid="opsr-hwho"')->assertSee('Submission & Files')->assertSee('Corrections & Rework')
            ->assertSeeHtml('data-group="submission" data-who="designer"');
    }

    // ---- G. Security / Operations Head ---------------------------------------------------------

    public function test_review_actions_are_denied_outside_the_vertical_and_for_other_roles(): void
    {
        $task = $this->submission();
        $other = $this->user('operations', ['operation_verticals' => ['outdoor']]);

        foreach ([$other, $this->designer, $this->bd] as $user) {
            try {
                $this->start($task, $user);
                $this->fail("{$user->role} started a review outside their access.");
            } catch (AuthorizationException) {
            }
        }

        $this->start($task);
        $this->expectException(AuthorizationException::class);
        $this->review->completeStage($task, $other, 'content_verification', [], [], null);
    }

    public function test_operations_head_is_closed_out_of_the_operations_pages_and_cannot_review(): void
    {
        $head = $this->user('operations_head', ['name' => 'Head '.$this->tag]);
        $signage = $this->submission('signage');
        $outdoor = $this->submission('outdoor');

        $this->assertTrue(in_array('operations_head', User::ROLES, true));

        // The Operations Head has the Calendar only: the Operational Team pages are closed by direct URL.
        foreach ([$signage, $outdoor] as $task) {
            $this->actingAs($head)->get(route('operations.submissions.show', $task->task_id))->assertForbidden();
        }

        $this->actingAs($head)->get(route('operations.submissions.index'))->assertForbidden();

        Livewire::actingAs($head)->test(SubmissionReview::class, ['taskId' => $outdoor->id])
            ->call('startReview')->assertForbidden();

        $this->assertSame(0, OperationsReviewCycle::where('design_task_id', $outdoor->id)->count());
        $this->assertSame([], app(IncomingSubmissionService::class)->recipientsFor($outdoor)->where('id', $head->id)->all());
    }

    public function test_activity_logger_and_remark_codes_are_unique_per_print_job(): void
    {
        $task = $this->submission();
        $cycle = OperationsReviewCycle::create(['design_task_id' => $task->id, 'cycle_no' => 1]);
        OperationsCorrectionRemark::create(['design_task_id' => $task->id, 'review_cycle_id' => $cycle->id, 'sequence' => 1, 'remark_code' => OperationsCorrectionRemark::codeFor($task->task_id, 1), 'stage_key' => 'client_details', 'item_key' => 'spelling', 'item_label' => 'Spelling of all words is correct.', 'issue' => 'x', 'instruction' => 'y']);

        $this->expectException(QueryException::class);
        OperationsCorrectionRemark::create(['design_task_id' => $task->id, 'review_cycle_id' => $cycle->id, 'sequence' => 1, 'remark_code' => $task->task_id.'-R01-dup', 'stage_key' => 'client_details', 'item_key' => 'project_number', 'item_label' => 'Client name is correct.', 'issue' => 'x', 'instruction' => 'y']);
    }

    public function test_upload_version_helper(): void
    {
        $task = $this->submission();
        $this->assertSame(1, OperationsReworkService::uploadVersion($task));
        $task->forceFill(['status' => 'rework', 'operations_status' => 'correction_required', 'operations_rework_count' => 1]);
        $this->assertSame(3, OperationsReworkService::uploadVersion($task));
        $this->assertSame(1, OperationsReworkService::fileVersion(['name' => 'legacy.pdf']));
    }
}
