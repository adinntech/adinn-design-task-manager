<?php

namespace Tests\Feature\Operations;

use App\Models\DesignTask;
use App\Models\OperationsActivityLog;
use App\Models\OperationsCorrectionRemark;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewStage;
use App\Models\User;
use App\Services\Operations\ReworkQueueService;
use App\Services\Operations\SubmissionReviewService;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CompletesOperationRework;
use Tests\TestCase;

/**
 * Operational Team -> Review, Rework & Approved Jobs: outsource details at Start Review, the stage
 * Reason dropdown, the Rework page and API, the Approved Jobs cards/tabs and API, and the new
 * Start/Correction/Approve API endpoints. Runs inside a transaction on a scratch DB (CLAUDE.md -> Testing).
 */
class JobReviewWorkflowTest extends TestCase
{
    use CompletesOperationRework, DatabaseTransactions;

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
        Storage::fake('local');
        Notification::fake();
    }

    private function user(string $role, array $attributes = []): User
    {
        static $n = 0;
        $n++;
        $local = strtolower("{$role}{$n}.jw{$this->tag}");

        return User::create($attributes + [
            'name' => ucfirst($role).' '.$n, 'username' => $local, 'email' => "{$local}@adinn-test.com",
            'password' => 'Password@123', 'role' => $role, 'is_active' => true,
        ]);
    }

    private function job(string $vertical = 'signage', array $attributes = []): DesignTask
    {
        static $n = 0;
        $n++;

        return DesignTask::create($attributes + [
            'task_id' => "DT-JW{$this->tag}-{$n}", 'print_id' => "PF-JW{$this->tag}-{$n}",
            'assigned_at' => now()->subDays(3), 'assigned_by' => $this->bd->id,
            'task_name' => "Board {$n}", 'vertical' => $vertical, 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => "Client {$this->tag}", 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id, 'total_creatives' => 1, 'status' => 'completed',
            'zoho_project_number' => "Z{$this->tag}{$n}", 'requirements' => ['location' => 'Chennai'],
            'operations_status' => 'received', 'operations_team' => $vertical,
            'operations_handed_over_at' => now()->subHour(), 'operations_handed_over_by' => $this->designer->id,
            'print_type' => 'solvent_backlit', 'print_material' => 'Backlit Flex', 'print_sq_ft' => 40,
            'printing_attachments' => [['disk' => 'spaces', 'path' => "print/{$n}/board-v1.pdf", 'name' => 'board-v1.pdf', 'size' => 2048]],
        ]);
    }

    private function outsourceDetails(array $override = []): array
    {
        return $override + ['outsource_deadline' => now()->addDays(3)->format('Y-m-d\TH:i'), 'outsource_reason' => 'flex_size_huge', 'media_type' => 'vinyl', 'square_feet' => '80', 'zoho_url' => 'https://books.zoho.in/po/9', 'vendor_name' => 'Vendor '.$this->tag, 'vendor_contact' => '+91 98765 43210', 'vendor_address' => '12 Anna Salai, Chennai'];
    }

    private function outsourceFiles(): array
    {
        return ['zoho_po_document' => UploadedFile::fake()->create('po.pdf', 10), 'vendor_attachments' => [UploadedFile::fake()->create('vendor.pdf', 10)], 'printing_file' => UploadedFile::fake()->create('print.pdf', 10)];
    }

    private function startInHouse(DesignTask $task): DesignTask
    {
        $this->review->startReview($task, $this->ops, 'in_house', now()->addDays(4)->format('Y-m-d').'T15:00');

        return $task->fresh();
    }

    private function startOutsource(DesignTask $task): DesignTask
    {
        $this->review->startReview($task, $this->ops, 'outsource', '2040-01-10T17:00', $this->outsourceDetails(), $this->outsourceFiles());

        return $task->fresh();
    }

    private function results(string $stage, array $failed = []): array
    {
        return collect(array_keys(ReviewChecklist::items($stage)))->mapWithKeys(fn ($i) => [$i => in_array($i, $failed, true) ? 'failed' : 'passed'])->all();
    }

    /** $failures = [stage => [item, ...]] */
    private function completeAll(DesignTask $task, array $failures = []): void
    {
        foreach (array_keys(ReviewChecklist::STAGES) as $stage) {
            $failed = $failures[$stage] ?? [];
            $this->review->completeStage($task->fresh(), $this->ops, $stage, $this->results($stage, $failed),
                ReviewChecklist::reasonsForFailed($stage, $failed), $failed === [] ? null : "Fix {$stage}.");
        }
    }

    private function errorsOf(callable $fn): array
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('A validation error was expected.');
    }

    // ---- Start Review: outsource details ---------------------------------------------------------

    public function test_outsource_reasons_are_exactly_the_five_required_options(): void
    {
        $this->assertSame([
            'The flex size is too large', 'Required material is unavailable', 'The location is too far away',
            'The colour code does not match', 'The deadline is too tight',
        ], array_values(OperationsOutsourceJob::REASONS));
    }

    public function test_outsource_start_validates_every_field_and_file_server_side(): void
    {
        $task = $this->job();

        $errors = $this->errorsOf(fn () => $this->review->startReview($task, $this->ops, 'outsource', '2040-01-10T17:00', [], []));
        // Zoho PO: the URL or the document is needed, so with neither both are reported.
        foreach (['outsource_reason', 'zoho_url', 'zoho_po_document', 'vendor_name', 'vendor_contact', 'vendor_address', 'printing_file'] as $key) {
            $this->assertArrayHasKey($key, $errors, $key);
        }
        // Sq/Ft and Media Type come from the Overview; vendor attachments are optional.
        foreach (['square_feet', 'media_type', 'vendor_attachments'] as $key) {
            $this->assertArrayNotHasKey($key, $errors, $key);
        }

        $errors = $this->errorsOf(fn () => $this->review->startReview($task, $this->ops, 'outsource', '2040-01-10T17:00',
            $this->outsourceDetails(['outsource_reason' => 'bogus', 'media_type' => 'no_such_media', 'square_feet' => '0', 'zoho_url' => 'javascript:alert(1)', 'vendor_contact' => 'call me']), $this->outsourceFiles()));
        foreach (['outsource_reason', 'zoho_url', 'vendor_contact'] as $key) {
            $this->assertArrayHasKey($key, $errors, $key);
        }
        $this->assertArrayNotHasKey('media_type', $errors); // a posted Media Type is replaced by the Overview's

        $bad = $this->outsourceFiles();
        $bad['printing_file'] = UploadedFile::fake()->create('run.exe', 5);
        $this->assertArrayHasKey('printing_file', $this->errorsOf(fn () => $this->review->startReview($task, $this->ops, 'outsource', '2040-01-10T17:00', $this->outsourceDetails(), $bad)));
        // Outsource also needs the Flex Ready Deadline, in the future.
        $this->assertSame(['Select the Printing File Deadline date and time.'], $this->errorsOf(fn () => $this->review->startReview($task, $this->ops, 'outsource', null, $this->outsourceDetails(), $this->outsourceFiles()))['flexDeadline'] ?? null);
        $this->assertArrayHasKey('flexDeadline', $this->errorsOf(fn () => $this->review->startReview($task, $this->ops, 'outsource', '2020-01-10T17:00', $this->outsourceDetails(), $this->outsourceFiles())));

        $task->refresh();
        $this->assertNull($task->printing_method);
        $this->assertSame(0, OperationsOutsourceJob::where('design_task_id', $task->id)->count());
        $this->assertSame([], Storage::disk('local')->allFiles('operations/outsource/'.$task->task_id), 'Files of a rejected start are not kept.');
    }

    public function test_outsource_sq_ft_comes_from_the_overview_or_is_entered_when_the_overview_has_none(): void
    {
        $details = app(\App\Services\Operations\OutsourceDetailsService::class);
        $files = ['printing_file' => UploadedFile::fake()->create('print.pdf', 10)];

        $withOverview = $this->job();
        $this->assertSame(40.0, $details->validateDetails($this->outsourceDetails(['square_feet' => '999']), $files, null, $withOverview)['square_feet']);

        $noOverview = $this->job('signage', ['print_sq_ft' => null]);
        $this->assertNull(\App\Services\Operations\SubmissionOverview::squareFeet($noOverview));
        $this->assertArrayHasKey('square_feet', $this->errorsOf(fn () => $details->validateDetails($this->outsourceDetails(['square_feet' => '']), $files, null, $noOverview)));
        $this->assertSame(75.5, $details->validateDetails($this->outsourceDetails(['square_feet' => '75.5']), $files, null, $noOverview)['square_feet']);
    }

    public function test_vendor_phone_and_address_follow_the_validation_rules(): void
    {
        $phone = \App\Services\Operations\OutsourceDetailsService::class;
        foreach (['9876543210', '98765 43210', '+91 98765 43210', '+919876543210', '919876543210', '09876543210', '044 2345 6789', '044-23456789', '080 2345 6789', '+91 44 2345 6789'] as $ok) {
            $this->assertTrue($phone::validPhone($ok), $ok);
        }
        foreach (['12345', '1234567890', '5876543210', '98765432101', '9999999999', '0000000000', '+1 202 555 0143', '98765-4321a', 'call me', '98765  43210', '+91', '987654321'] as $bad) {
            $this->assertFalse($phone::validPhone($bad), $bad);
        }

        $details = app(\App\Services\Operations\OutsourceDetailsService::class);
        $files = ['printing_file' => UploadedFile::fake()->create('print.pdf', 10)];
        $task = $this->job();
        $errors = fn (array $over) => $this->errorsOf(fn () => $details->validateDetails($this->outsourceDetails($over), $files, null, $task));

        foreach (['Chennai', '1234567890', '12/4, 56-7 #8', 'No <b>12</b> Anna Salai, Chennai', str_repeat('Anna Salai ', 60)] as $bad) {
            $this->assertArrayHasKey('vendor_address', $errors(['vendor_address' => $bad]), $bad);
        }
        foreach (['ab12345678', '9999999999', '+1 202 555 0143'] as $bad) {
            $this->assertArrayHasKey('vendor_contact', $errors(['vendor_contact' => $bad]), $bad);
        }
        $this->assertArrayHasKey('vendor_name', $errors(['vendor_name' => '12']));

        $saved = $details->validateDetails($this->outsourceDetails(['vendor_contact' => ' 98765 43210 ', 'vendor_address' => "No. 12/4, Anna Salai,\nTeynampet, Chennai - 600018"]), $files, null, $task);
        $this->assertArrayHasKey('vendor_contact', $errors(['vendor_contact' => '98765   43210'])); // repeated spaces are refused
        $this->assertSame(['98765 43210', "No. 12/4, Anna Salai,\nTeynampet, Chennai - 600018"], [$saved['vendor_contact'], $saved['vendor_address']]);
    }

    public function test_outsource_start_saves_a_draft_job_and_logs_the_details(): void
    {
        $task = $this->startOutsource($this->job());

        $job = OperationsOutsourceJob::where('design_task_id', $task->id)->sole();
        $this->assertSame(OperationsOutsourceJob::STATUS_DRAFT, $job->status);
        $this->assertSame('under_review', $task->operations_status);
        $this->assertNull($job->confirmed_at);
        Storage::disk('local')->assertExists($job->zoho_po_document['path']);
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'outsource_details_entered')->exists());
        $started = OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'review_started')->firstOrFail();
        $this->assertSame('under_review', $started->meta['to'] ?? null);
    }

    // ---- Stage reasons ---------------------------------------------------------------------------

    public function test_reasons_are_added_by_a_cross_can_be_removed_and_kept_only_while_an_item_is_crossed(): void
    {
        $task = $this->startInHouse($this->job());
        $stage = 'content_verification';

        // Nothing crossed: extras are dropped.
        $this->review->saveReasons($task, $this->ops, $stage, ['grammar_issue']);
        $this->assertSame([], (array) $this->review->stageForm($this->review->currentCycle($task), $stage)['reasons']);

        $this->review->setItemStatus($task, $this->ops, $stage, 'text_spelling', 'failed');
        $this->assertSame(['spelling_error'], $this->review->stageForm($this->review->currentCycle($task), $stage)['reasons'], '✗ adds the item reason.');

        // An extra stage reason can be added, no duplicates.
        $this->review->saveReasons($task, $this->ops, $stage, ['spelling_error', 'grammar_issue', 'grammar_issue']);
        $this->assertSame(['spelling_error', 'grammar_issue'], $this->review->stageForm($this->review->currentCycle($task), $stage)['reasons']);

        // The reason added by the cross can be removed: the item stays ✗ and the remark stays required.
        $this->review->saveReasons($task, $this->ops, $stage, ['grammar_issue']);
        $form = $this->review->stageForm($this->review->currentCycle($task), $stage);
        $this->assertSame(['grammar_issue'], $form['reasons']);
        $this->assertSame('failed', $form['results']['text_spelling']);
        $this->review->saveReasons($task, $this->ops, $stage, []);
        $this->assertSame([], $this->review->stageForm($this->review->currentCycle($task), $stage)['reasons'], 'An emptied selection stays empty.');
        $results = collect(array_keys(ReviewChecklist::items($stage)))->mapWithKeys(fn ($i) => [$i => $i === 'text_spelling' ? 'failed' : 'passed'])->all();
        $this->assertArrayHasKey('remark', $this->errorsOf(fn () => $this->review->completeStage($task->fresh(), $this->ops, $stage, $results, [], '')));
        $row = $this->review->completeStage($task->fresh(), $this->ops, $stage, $results, [], 'Fix the heading spelling.');
        $this->assertSame('correction_required', $row->result);
        $this->assertSame('failed', $row->items->firstWhere('item_key', 'text_spelling')->result, 'Removing a reason never changes the result.');
        $this->assertSame('No reason selected', collect($this->review->correctionSummary($this->review->currentCycle($task)))->firstWhere('key', $stage)['issues'][0]['reason']);

        // Crossing again adds the reason back.
        $this->review->setItemStatus($task, $this->ops, $stage, 'text_spelling', 'passed');
        $this->review->setItemStatus($task, $this->ops, $stage, 'text_spelling', 'failed');
        $this->review->saveReasons($task, $this->ops, $stage, ['spelling_error', 'grammar_issue']);

        // Another stage's reason is refused.
        $this->assertArrayHasKey('reasons', $this->errorsOf(fn () => $this->review->saveReasons($task, $this->ops, $stage, ['low_resolution'])));

        // ✓ removes the item reason (and the extras, as nothing is crossed any more).
        $this->review->setItemStatus($task, $this->ops, $stage, 'text_spelling', 'passed');
        $this->assertSame([], (array) $this->review->stageForm($this->review->currentCycle($task), $stage)['reasons']);
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'item_marked')->where('description', 'like', '%✗ marked%')->exists());
    }

    public function test_completed_stage_stores_reasons_and_needs_a_remark_when_crossed(): void
    {
        $task = $this->startInHouse($this->job());
        $stage = 'size_dimension_check';

        $this->assertArrayHasKey('remark', $this->errorsOf(fn () => $this->review->completeStage($task, $this->ops, $stage, $this->results($stage, ['width']), ['incorrect_width'], '')));
        $this->assertArrayHasKey('results', $this->errorsOf(fn () => $this->review->completeStage($task, $this->ops, $stage, ['width' => 'passed'], [], null)));

        $saved = $this->review->completeStage($task->fresh(), $this->ops, $stage, $this->results($stage, ['width']), ['incorrect_width', 'incorrect_square_feet'], 'Width is 10 ft, not 12.');
        $this->assertSame(OperationsReviewStage::RESULT_CORRECTION, $saved->result);
        $this->assertSame(['incorrect_width', 'incorrect_square_feet'], $saved->reasons);
        foreach (['reasons_selected', 'remark_submitted', 'stage_saved'] as $event) {
            $this->assertTrue(OperationsActivityLog::where('design_task_id', $task->id)->where('event', $event)->exists(), $event);
        }
    }

    // ---- Rework page -----------------------------------------------------------------------------

    public function test_rework_page_groups_corrections_per_job_and_round_inside_the_users_verticals(): void
    {
        $task = $this->startInHouse($this->job());
        $this->completeAll($task, ['content_verification' => ['text_spelling', 'logos_brands'], 'final_file_check' => ['file_naming']]);
        $this->review->sendCorrectionRequest($task->fresh(), $this->ops);

        $outdoor = $this->job('outdoor');
        $outdoor->update(['operations_status' => 'correction_required']);

        $rows = collect(app(ReworkQueueService::class)->paginate($this->ops, [], 50, 1)->items())->map(fn ($c) => app(ReworkQueueService::class)->row($c));
        $row = $rows->firstWhere('task_id', $task->task_id);
        $this->assertNotNull($row);
        $this->assertNull($rows->firstWhere('task_id', $outdoor->task_id), 'Other verticals are not listed.');
        $this->assertSame(1, $row['round']);
        $this->assertSame('In-house', $row['method']);
        $this->assertCount(3, $row['corrections']);
        $this->assertSame([1, 1, 6], array_map('intval', array_column($row['corrections'], 'stage_no')));

        $this->actingAs($this->ops)->get(route('operations.rework.index'))->assertOk()
            ->assertSee('Rework Jobs')->assertSee($task->task_id)->assertSee($task->print_id)->assertSee('Rework 1')
            ->assertSee('Spelling or text error')->assertSee('Incorrect file name')->assertSee('With Designer')
            // Short note: count and one line per stage.
            ->assertSee('3 issues &middot; 2 stages', false)->assertSeeInOrder(['Stage 1', 'Stage 6'])
            ->assertSeeInOrder(['Task ID', 'Print ID', 'Zoho', 'Client', 'Production Method', 'Rework Round', 'Correction Details', 'Stage', 'Assigned Designer', 'Rework Deadline', 'Rework Status', 'Action'])
            ->assertDontSee($outdoor->task_id);

        // Filters from Submission Job, but not Status.
        $this->actingAs($this->ops)->get(route('operations.rework.index', ['search' => 'no-such-job-'.$this->tag]))->assertOk()->assertDontSee($task->task_id);
        $this->actingAs($this->ops)->get(route('operations.rework.index'))->assertDontSee('data-filter="status"', false);

        // Other roles cannot open it.
        $this->actingAs($this->designer)->get(route('operations.rework.index'))->assertForbidden();
    }

    public function test_a_second_rework_round_keeps_the_first_round(): void
    {
        $task = $this->startInHouse($this->job());
        $this->completeAll($task, ['content_verification' => ['text_spelling']]);
        $this->review->sendCorrectionRequest($task->fresh(), $this->ops);

        // Designer resubmits (existing flow), Operations reviews again and marks another correction.
        $task->refresh()->update(['printing_attachments' => array_merge($task->printing_attachments, [['disk' => 'spaces', 'path' => 'print/v2/board-v2.pdf', 'name' => 'board-v2.pdf', 'size' => 10, 'version' => 2]])]);
        $this->finishRework($task->fresh(), 'Fixed.');
        $this->review->startReview($task->fresh(), $this->ops, null, null);
        // Only the item marked ✗ last round is checked again; it is still wrong, so a second round is sent.
        $this->completeAll($task, ['content_verification' => ['text_spelling']]);
        $this->review->sendCorrectionRequest($task->fresh(), $this->ops);

        $rows = collect(app(ReworkQueueService::class)->paginate($this->ops, [], 50, 1)->items())
            ->map(fn ($c) => app(ReworkQueueService::class)->row($c))->where('task_id', $task->task_id)->values();
        $this->assertSame([2, 1], $rows->pluck('round')->all());
        $this->assertSame(2, OperationsCorrectionRemark::where('design_task_id', $task->id)->count(), 'Earlier corrections are not overwritten.');
        $this->assertSame($task->task_id, $task->fresh()->task_id);
        $this->assertSame("PF-JW{$this->tag}", substr((string) $task->fresh()->print_id, 0, strlen("PF-JW{$this->tag}")), 'The Print ID stays.');

        // Rework Progress (Progress tab; the old ?tab=rework link opens History): both rounds, latest first, with flagged item, reason and remark.
        $this->actingAs($this->ops)->get(route('operations.submissions.show', [$task->task_id, 'tab' => 'rework']))->assertOk()
            ->assertSeeHtml('data-testid="opsr-tab-progress"')->assertDontSeeHtml('data-testid="opsr-tab-rework"')->assertSeeHtml('data-testid="opsr-rework-details"')
            ->assertSeeInOrder(['Rework Progress', 'Total Corrections', 'Rework 2', 'All text and spelling are correct', 'Spelling or text error', 'Rework 1', 'All text and spelling are correct', 'Spelling or text error', 'board-v2.pdf'])
            ->assertDontSeeHtml('wire:click="deleteRemark');
    }

    public function test_a_verified_job_leaves_submission_job_and_is_listed_on_approved_jobs(): void
    {
        $task = $this->startInHouse($this->job());
        $list = fn () => \Livewire\Livewire::actingAs($this->ops)->test(\App\Livewire\Operations\IncomingSubmissions::class)->set('search', $task->task_id);
        $list()->assertSee($task->task_id);
        $this->actingAs($this->ops)->getJson('/api/v1/operations/submissions?search='.$task->task_id)->assertOk()->assertJsonPath('meta.total', 1);

        $this->completeAll($task);
        $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(4)->format('Y-m-d').'T15:00');

        $list()->assertDontSee($task->task_id);
        $this->actingAs($this->ops)->getJson('/api/v1/operations/submissions?search='.$task->task_id)->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'in_house', 'search' => $task->task_id]))->assertOk()->assertSee($task->task_id);
        // The job page itself stays reachable (from Approved Jobs and Collection Monitoring).
        $this->actingAs($this->ops)->get(route('operations.submissions.show', $task->task_id))->assertOk()->assertDontSeeHtml('data-testid="opsr-approved"')->assertDontSee('Return to Submission Job'); // no "Job approved" box
    }

    public function test_a_job_marked_for_correction_moves_from_submission_job_to_rework_and_back_when_resubmitted(): void
    {
        $task = $this->startInHouse($this->job());
        $list = fn () => \Livewire\Livewire::actingAs($this->ops)->test(\App\Livewire\Operations\IncomingSubmissions::class)->set('search', $task->task_id);
        $list()->assertSee($task->task_id);

        $this->completeAll($task, ['content_verification' => ['text_spelling']]);
        $this->review->sendCorrectionRequest($task->fresh(), $this->ops);
        $this->assertSame('correction_required', $task->fresh()->operations_status);

        $list()->assertDontSee($task->task_id);
        $this->actingAs($this->ops)->getJson('/api/v1/operations/submissions?search='.$task->task_id)->assertOk()->assertJsonPath('meta.total', 0);
        \Livewire\Livewire::actingAs($this->ops)->test(\App\Livewire\Operations\ReworkJobs::class)->assertSee($task->task_id);

        // The Designer resubmits: the job is back on Submission Job as Resubmitted.
        $task->refresh()->update(['printing_attachments' => array_merge($task->printing_attachments, [['disk' => 'spaces', 'path' => 'print/v2/fix.pdf', 'name' => 'fix.pdf', 'size' => 10, 'version' => 2]])]);
        $this->finishRework($task->fresh(), 'Fixed.');
        $list()->assertSee($task->task_id)->assertSeeHtml('sj-status sj-st-resub');
    }

    public function test_a_resolved_rework_job_leaves_rework_and_is_listed_on_approved_jobs(): void
    {
        $task = $this->startInHouse($this->job());
        $other = $this->startInHouse($this->job());
        foreach ([$task, $other] as $job) {
            $this->completeAll($job, ['content_verification' => ['text_spelling']]);
            $this->review->sendCorrectionRequest($job->fresh(), $this->ops);
        }
        $rework = fn () => \Livewire\Livewire::actingAs($this->ops)->test(\App\Livewire\Operations\ReworkJobs::class)->set('search', $this->tag);
        $rework()->assertSee($task->task_id)->assertSee($other->task_id)->assertSee('Once a job is resolved and approved, it moves to Approved Jobs.');

        // The Designer resubmits: still on Rework (Resubmitted) until Operations approves it.
        $task->refresh()->update(['printing_attachments' => array_merge($task->printing_attachments, [['disk' => 'spaces', 'path' => 'print/v2/fix.pdf', 'name' => 'fix.pdf', 'size' => 10, 'version' => 2]])]);
        $this->finishRework($task->fresh(), 'Fixed.');
        $rework()->assertSee($task->task_id)->assertSee('Resubmitted');

        // Approved after the corrections: resolved, so it moves to Approved Jobs and leaves Rework.
        $this->review->startReview($task->fresh(), $this->ops, null, null);
        $this->completeAll($task);
        $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(4)->format('Y-m-d').'T15:00');
        $this->assertSame('approved', $task->fresh()->operations_status);
        $this->assertSame(0, OperationsCorrectionRemark::where('design_task_id', $task->id)->where('resolution_status', '!=', 'resolved')->count(), 'Its corrections are resolved.');

        $rework()->assertDontSee($task->task_id)->assertSee($other->task_id);
        $this->actingAs($this->ops)->getJson('/api/v1/operations/rework?search='.$task->task_id)->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'in_house', 'search' => $task->task_id]))->assertOk()->assertSee($task->task_id);
        // The correction history stays on the job (Rework Details tab).
        $this->actingAs($this->ops)->get(route('operations.submissions.show', [$task->task_id, 'tab' => 'rework']))->assertOk()
            ->assertSeeHtml('data-testid="opsr-rework-details"')->assertSee('Spelling or text error');
    }

    public function test_a_deadline_after_the_campaign_date_warns_takes_optional_remarks_and_still_approves(): void
    {
        $campaign = now()->addDays(3)->setTime(18, 0);
        $late = $this->startInHouse($this->job('signage', ['requested_delivery_at' => $campaign]));
        $this->completeAll($late);
        // The approval popup has the warning and the optional remarks (shown live by the page when the date is after the Campaign Date).
        $html = $this->actingAs($this->ops)->get(route('operations.submissions.show', $late->task_id))->assertOk()->getContent();
        $this->assertStringContainsString('Warning: The selected printing deadline extends beyond the campaign date. Please review the deadline before proceeding.', $html);
        $this->assertStringContainsString('data-testid="opsr-campaign-remark"', $html);
        $this->assertStringContainsString("camp: '".$campaign->format('Y-m-d\TH:i')."'", $html);

        // Not blocked: approved, the Campaign Date unchanged, the remarks recorded.
        $this->review->completeVerification($late->fresh(), $this->ops, now()->addDays(5)->format('Y-m-d').'T15:00', [], [], null, '  Client  moved the  event ');
        $late->refresh();
        $this->assertSame('approved', $late->operations_status);
        $this->assertTrue($late->requested_delivery_at->equalTo($campaign));
        $log = \App\Models\OperationsActivityLog::query()->where('design_task_id', $late->id)->where('event', 'deadline_after_campaign')->sole();
        $this->assertStringContainsString('Remarks: Client moved the event', $log->description);
        $this->assertStringContainsString('after the Campaign Date', (string) \App\Models\OperationsDeadlineHistory::query()->where('design_task_id', $late->id)->latest('id')->value('reason'));

        // On or before the Campaign Date: no warning recorded; remarks longer than 1000 characters are refused.
        $ok = $this->startInHouse($this->job('signage', ['requested_delivery_at' => now()->addDays(10)]));
        $this->completeAll($ok);
        try {
            $this->review->completeVerification($ok->fresh(), $this->ops, now()->addDays(5)->format('Y-m-d').'T15:00', [], [], null, str_repeat('a', 1001));
            $this->fail('Long remarks were accepted.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('campaignRemark', $e->errors());
        }
        $this->review->completeVerification($ok->fresh(), $this->ops, now()->addDays(5)->format('Y-m-d').'T15:00');
        $this->assertSame('approved', $ok->fresh()->operations_status);
        $this->assertSame(0, \App\Models\OperationsActivityLog::query()->where('design_task_id', $ok->id)->where('event', 'deadline_after_campaign')->count());
    }

    public function test_review_clicks_are_saved_without_rendering_the_page_again(): void
    {
        $task = $this->startInHouse($this->job());
        $page = \Livewire\Livewire::actingAs($this->ops)->test(\App\Livewire\Operations\SubmissionReview::class, ['taskId' => $task->id]);

        $page->call('setItem', 'project_number', 'passed');
        $this->assertSame('passed', $this->review->stageForm($this->review->currentCycle($task), 'content_verification')['results']['project_number'], 'The mark is saved.');
        $this->assertArrayNotHasKey('html', $page->effects, 'No new HTML is sent back for a mark.');
        foreach ([fn () => $page->call('setItem', 'text_spelling', 'failed'), fn () => $page->call('setReasons', ['spelling_error', 'grammar_issue']), fn () => $page->set('remark', 'Fix the heading.')] as $step) {
            $step();
            $this->assertArrayNotHasKey('html', $page->effects);
        }
        $form = $this->review->stageForm($this->review->currentCycle($task), 'content_verification');
        $this->assertSame([['spelling_error', 'grammar_issue'], 'Fix the heading.'], [$form['reasons'], $form['remark']]);

        // An error is still shown.
        $page->call('setItem', 'logos_brands', 'maybe')->assertHasErrors('results');
        $this->assertArrayHasKey('html', $page->effects, 'An error is rendered.');
        // History is built only when its tab is open.
        $this->assertStringContainsString('data-testid="opsr-history-loading"', $page->html());
        $page->set('tab', 'history')->assertSee('Pipeline History')->assertSee('Edit History')->assertSee('Review started')->assertSee('Checklist item passed')->assertDontSeeHtml('data-testid="opsr-history-loading"');
    }

    public function test_approved_jobs_are_listed_by_deadline_and_monitoring_shows_only_collections(): void
    {
        $due = $this->startInHouse($this->job());
        $this->completeAll($due);
        $this->review->completeVerification($due->fresh(), $this->ops, now()->addDays(2)->format('Y-m-d').'T15:00');
        $overdue = $this->startInHouse($this->job());
        $this->completeAll($overdue);
        $this->review->completeVerification($overdue->fresh(), $this->ops, now()->addDays(1)->format('Y-m-d').'T15:00');
        $overdue->refresh();
        \App\Support\Operations\OperationsTaskWriter::update($overdue, ['flex_ready_deadline_at' => now()->subHours(3)]);
        $out = $this->startOutsource($this->job());
        $this->completeAll($out);
        $this->review->completeVerification($out->fresh(), $this->ops, '2040-01-10T17:00', $this->outsourceDetails());
        $open = $this->startInHouse($this->job());               // under review: not on the page
        $other = $this->job('roadshow', ['operations_status' => 'approved', 'printing_method' => 'in_house', 'flex_ready_deadline_at' => now()->addDay()]);

        $data = app(\App\Services\Operations\PrintQueueService::class)->collection($this->ops, ['search' => $this->tag]);
        $byId = collect($data['rows'])->keyBy('task_id');
        $this->assertSame([$overdue->task_id, $due->task_id, $out->task_id], array_keys($byId->all()), 'In-house by deadline first, then Outsource; only approved jobs of my verticals.');
        $this->assertSame(['overdue', 'Overdue'], [$byId[$overdue->task_id]['deadline_state'], $byId[$overdue->task_id]['deadline_label']]);
        $this->assertSame('upcoming', $byId[$due->task_id]['deadline_state']);
        $this->assertSame(['Outsource', 'Vendor printing'], [$byId[$out->task_id]['method'], $byId[$out->task_id]['deadline_label']]);
        $this->assertSame(['total' => 3, 'overdue' => 1, 'due_today' => 0, 'in_house' => 2, 'outsource' => 1], $data['counts']);

        // Nothing is collected yet, so Collection Monitoring lists none of them.
        $this->actingAs($this->ops)->get(route('operations.collection.index', ['search' => $this->tag]))->assertOk()
            ->assertSee('Collection Monitoring')->assertDontSee($due->task_id)->assertDontSee($out->task_id)
            ->assertSeeHtml('aria-current="page">Collection Monitoring</span>');
        $html = $this->actingAs($this->ops)->get(route('operations.collection.index'))->getContent();
        $collectorForms = substr_count($html, 'method="POST" action="'.url('/operations/collection-monitoring/collector/'));
        $this->assertSame(count($this->ops->assignedOperationVerticals()), $collectorForms, 'One Collection Person form per own vertical.');
        $this->assertSame(substr_count($html, 'method="POST"'), $collectorForms + substr_count($html, 'method="POST" action="'.route('logout').'"'), 'Display only apart from the Collection Person: the other forms that post are Logout (sidebar and user menu).');

        foreach (['designer' => $this->designer, 'bd' => $this->bd] as $who) {
            $this->actingAs($who)->get(route('operations.collection.index'))->assertForbidden();
        }
        $this->assertSame($overdue->fresh()->assigned_at->toDateTimeString(), $overdue->assigned_at->toDateTimeString());
    }

    public function test_history_tab_is_a_timeline_with_activity_titles(): void
    {
        $task = $this->startInHouse($this->job());
        $this->completeAll($task);
        $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(4)->format('Y-m-d').'T17:30');

        $entries = collect($this->review->history($task->fresh()))->flatMap(fn ($g) => $g['entries']);
        $this->assertTrue($entries->contains(fn ($e) => $e['title'] === 'Operational approval completed'));
        $this->assertTrue($entries->contains(fn ($e) => $e['title'] === 'Stage completed'));
        $this->assertTrue($entries->contains(fn ($e) => $e['title'] === 'Production method selected'));

        $this->actingAs($this->ops)->get(route('operations.submissions.show', [$task->task_id, 'tab' => 'history']))->assertOk()
            ->assertSee('Pipeline History')->assertSeeHtml('data-testid="opsr-history-event"')->assertSee('Operational approval completed')->assertSee('Stage completed')
            ->assertSee('Operational Review Completed')->assertSee('Approved by: ')->assertSee('Operational Team')->assertDontSeeHtml('data-testid="opsr-approved"')->assertDontSee('Return to Submission Job')
            ->assertDontSeeHtml('data-testid="opsr-tab-rework"');
    }

    // ---- Approved Jobs ---------------------------------------------------------------------------

    public function test_approved_jobs_cards_tabs_and_columns(): void
    {
        $before = app(\App\Services\Operations\PrintQueueService::class)->approvedCounts($this->ops);
        $inHouse = $this->startInHouse($this->job());
        $this->completeAll($inHouse);
        $this->review->completeVerification($inHouse->fresh(), $this->ops, now()->addDays(5)->format('Y-m-d').'T10:00');

        $outsource = $this->startOutsource($this->job());
        $this->completeAll($outsource);
        $this->review->completeVerification($outsource->fresh(), $this->ops, '2040-01-10T17:00', $this->outsourceDetails());

        $this->actingAs($this->ops)->get(route('operations.queue'))->assertOk()
            ->assertSee('Total Approved Printing')->assertSee('In-house Printing')->assertSee('Outsource Printing')
            ->assertSeeInOrder(['data-testid="aj-total"', (string) ($before['total'] + 2)], false)
            ->assertSee($inHouse->task_id)->assertDontSee($outsource->task_id)
            ->assertSee('Flex Ready Deadline')->assertSee('Approved By')->assertSee('Ops '.$this->tag)->assertSee('Ready for Printing');

        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'outsource']))->assertOk()
            ->assertSee($outsource->task_id)->assertDontSee($inHouse->task_id)
            ->assertSee('Vendor Details')->assertSee('Vendor '.$this->tag)->assertSee('vendor.pdf');

        // API: the same lists and counts.
        $api = $this->actingAs($this->ops)->getJson('/api/v1/operations/approved?tab=outsource')->assertOk();
        $this->assertSame(['total' => $before['total'] + 2, 'in_house' => $before['in_house'] + 1, 'outsource' => $before['outsource'] + 1], $api->json('counts'));
        $this->assertContains($outsource->task_id, array_column($api->json('data'), 'task_id'));
        $this->actingAs($this->ops)->getJson('/api/v1/operations/approved?tab=bogus')->assertStatus(422);
        $this->actingAs($this->designer)->getJson('/api/v1/operations/approved')->assertForbidden();
    }

    // ---- History ---------------------------------------------------------------------------------

    public function test_operations_actions_never_change_the_task_assignment_time(): void
    {
        $task = $this->job();
        // assigned_at is ON UPDATE CURRENT_TIMESTAMP in the database: any plain UPDATE would reset it.
        \DB::table('design_tasks')->where('id', $task->id)->update(['assigned_at' => '2026-01-05 10:30:00']);
        $assigned = fn () => (string) \DB::table('design_tasks')->where('id', $task->id)->value('assigned_at');

        $this->review->markYetToReview($task->fresh(), $this->ops);
        $task = $this->startInHouse($task->fresh());
        $this->review->hold($task->fresh(), $this->ops, 'Waiting for the client.');
        $this->review->resume($task->fresh(), $this->ops);
        $this->completeAll($task, ['content_verification' => ['text_spelling']]);
        $this->review->sendCorrectionRequest($task->fresh(), $this->ops);
        $this->assertSame('2026-01-05 10:30:00', $assigned(), 'Correction request');

        $task->refresh()->update(['printing_attachments' => array_merge($task->printing_attachments, [['disk' => 'spaces', 'path' => 'print/v2/b.pdf', 'name' => 'b.pdf', 'size' => 10, 'version' => 2]])]);
        \DB::table('design_tasks')->where('id', $task->id)->update(['assigned_at' => '2026-01-05 10:30:00']); // the Designer's own upload is outside Operations
        $this->finishRework($task->fresh(), 'Fixed.');
        $this->review->startReview($task->fresh(), $this->ops, null, null);
        $this->completeAll($task);
        $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(6)->format('Y-m-d').'T17:30');

        $fresh = $task->fresh();
        $this->assertSame('approved', $fresh->operations_status);
        $this->assertSame('2026-01-05 10:30:00', $assigned(), 'The whole Operations lifecycle keeps the assignment time.');
        $this->assertSame('2026-01-05 10:30', $fresh->assigned_at->format('Y-m-d H:i'));
        $this->assertTrue($fresh->updated_at->greaterThan($fresh->assigned_at), 'updated_at still records the change.');
    }

    public function test_migration_removes_reviews_saved_with_the_earlier_checklist_and_resets_the_job_to_new(): void
    {
        // A job sent back as Rework, whose review holds a stage stored under an old key.
        $old = $this->startInHouse($this->job());
        $this->completeAll($old, ['content_verification' => ['text_spelling']]);
        $this->review->sendCorrectionRequest($old->fresh(), $this->ops);
        $cycleIds = \DB::table('operations_review_cycles')->where('design_task_id', $old->id)->pluck('id');
        \DB::table('operations_review_stages')->whereIn('review_cycle_id', $cycleIds)->where('stage_key', 'size_dimension_check')->update(['stage_key' => 'size_sqft']);
        $assignedAt = \DB::table('design_tasks')->where('id', $old->id)->value('assigned_at');
        [$taskId, $printId] = [$old->task_id, $old->print_id];

        // An approved job with an old key (finished: kept) and a six-stage review (not touched).
        $approved = $this->startInHouse($this->job());
        $this->completeAll($approved);
        $this->review->completeVerification($approved->fresh(), $this->ops, now()->addDays(5)->format('Y-m-d').'T10:00');
        \DB::table('operations_review_stages')->whereIn('review_cycle_id', \DB::table('operations_review_cycles')->where('design_task_id', $approved->id)->pluck('id'))
            ->where('stage_key', 'size_dimension_check')->update(['stage_key' => 'size_sqft']);
        $current = $this->startInHouse($this->job());
        $this->completeAll($current, ['media_material_check' => ['material_communicated']]);

        $this->travel(5)->seconds();
        (require base_path('database/migrations/2026_12_23_000000_remove_seven_stage_operations_reviews.php'))->up();

        $old->refresh();
        $this->assertSame(['completed', 'received', null, null, 0], [$old->status, $old->operations_status, $old->printing_method, $old->flex_ready_deadline_at, (int) $old->operations_rework_count]);
        $this->assertSame([$taskId, $printId], [$old->task_id, $old->print_id], 'Task and Print IDs stay.');
        foreach (['operations_review_cycles', 'operations_correction_remarks', 'operations_deadline_histories'] as $table) {
            $this->assertSame(0, \DB::table($table)->where('design_task_id', $old->id)->count(), $table);
        }
        $this->assertSame(0, \DB::table('operations_review_stages')->whereIn('review_cycle_id', $cycleIds)->count());
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $old->id)->where('event', 'old_review_removed')->exists());
        $this->assertTrue(OperationsActivityLog::where('design_task_id', $old->id)->where('event', 'correction_requested')->exists(), 'Job History is kept.');
        $this->assertTrue(\DB::table('design_task_status_histories')->where('design_task_id', $old->id)->where('change_source', 'operations_review_reset')->where('from_status', 'rework')->where('to_status', 'completed')->exists());
        $this->assertSame((string) $assignedAt, (string) \DB::table('design_tasks')->where('id', $old->id)->value('assigned_at'), 'assigned_at is not overwritten.');

        $this->assertSame('approved', $approved->fresh()->operations_status);
        $this->assertSame(1, \DB::table('operations_review_cycles')->where('design_task_id', $approved->id)->count());
        $this->assertSame('under_review', $current->fresh()->operations_status);
        $this->assertSame(1, \DB::table('operations_review_cycles')->where('design_task_id', $current->id)->count());

        // The reset job opens as New and can be reviewed again with the six stages.
        $this->review->startReview($old->fresh(), $this->ops, 'in_house', now()->addDays(3)->format('Y-m-d').'T12:00');
        $this->assertSame(1, $this->review->currentCycle($old->fresh())->cycle_no);
        $this->actingAs($this->ops)->get(route('operations.submissions.show', [$old->task_id, 'tab' => 'history']))->assertOk()->assertSee('Review saved with the earlier checklist removed');
    }

    public function test_history_page_renders_list_remarks_saved_by_earlier_versions(): void
    {
        $task = $this->startInHouse($this->job());
        // An activity row whose meta keeps the remarks as a list (as rows saved earlier do).
        OperationsActivityLog::create([
            'design_task_id' => $task->id, 'cycle_no' => 1, 'category' => 'correction', 'event' => 'correction_requested',
            'description' => 'Job marked for correction: Rework 1.', 'user_id' => $this->ops->id,
            'meta' => ['remarks' => [$task->task_id.'-R01', $task->task_id.'-R02'], 'from' => 'under_review', 'to' => 'correction_required'],
        ]);

        $this->actingAs($this->ops)->get(route('operations.submissions.show', [$task->task_id, 'tab' => 'history']))->assertOk()
            ->assertSee($task->task_id.'-R01, '.$task->task_id.'-R02');
        $this->assertNull(SubmissionReviewService::remarksText(['', null]));
        $this->assertSame('Late file', SubmissionReviewService::remarksText('Late file'));
    }

    // ---- API: start, reasons, correction, approve, rework ---------------------------------------

    public function test_api_review_lifecycle_with_authorization_and_duplicate_guards(): void
    {
        $task = $this->job();
        $base = '/api/v1/operations/submissions/'.$task->task_id.'/review';

        $this->postJson($base.'/start', ['printing_method' => 'in_house'])->assertUnauthorized();
        $this->actingAs($this->designer)->postJson($base.'/start', ['printing_method' => 'in_house'])->assertForbidden();
        $other = $this->user('operations', ['operation_verticals' => ['outdoor']]);
        $this->actingAs($other)->postJson($base.'/start', ['printing_method' => 'in_house'])->assertNotFound();

        $this->actingAs($this->ops)->postJson($base.'/start', ['printing_method' => 'in_house'])->assertStatus(422);
        $this->actingAs($this->ops)->postJson($base.'/start', ['printing_method' => 'in_house', 'deadline_date' => now()->addDays(3)->format('Y-m-d'), 'deadline_time' => '11:00'])
            ->assertCreated()->assertJsonPath('data.stages.0.key', 'content_verification');

        $this->actingAs($this->ops)->putJson($base.'/stages/content_verification/items/text_spelling', ['status' => 'failed'])->assertOk();
        $this->actingAs($this->ops)->putJson($base.'/stages/content_verification/reasons', ['reasons' => ['grammar_issue', 'spelling_error']])->assertOk()
            ->assertJsonPath('data.selected_reasons', ['spelling_error', 'grammar_issue']);
        $this->actingAs($this->ops)->putJson($base.'/stages/content_verification/reasons', ['reasons' => ['grammar_issue']])->assertOk()
            ->assertJsonPath('data.selected_reasons', ['grammar_issue'])->assertJsonPath('data.items.1.status', 'failed');
        $this->actingAs($this->ops)->putJson($base.'/stages/content_verification/reasons', ['reasons' => ['spelling_error', 'grammar_issue']])->assertOk();
        $this->actingAs($this->ops)->putJson($base.'/stages/content_verification/reasons', ['reasons' => ['low_resolution']])->assertStatus(422);

        // Approval refused while an item is crossed.
        $this->completeAll($task, ['content_verification' => ['text_spelling']]);
        $this->actingAs($this->ops)->postJson($base.'/approve', ['deadline_date' => now()->addDays(3)->format('Y-m-d'), 'deadline_time' => '11:00'])->assertStatus(422);

        $this->actingAs($this->ops)->postJson($base.'/correction')->assertCreated()->assertJsonPath('rework_round', 1)->assertJsonCount(1, 'corrections');
        $this->actingAs($this->ops)->postJson($base.'/correction')->assertStatus(422);
        $this->assertSame('correction_required', $task->fresh()->operations_status);

        $rework = $this->actingAs($this->ops)->getJson('/api/v1/operations/rework?per_page=50')->assertOk();
        $this->assertContains($task->task_id, array_column($rework->json('data'), 'task_id'));
        $this->actingAs($this->ops)->getJson('/api/v1/operations/rework?per_page=500')->assertStatus(422);
    }

    public function test_api_approval_is_recorded_once(): void
    {
        $task = $this->startInHouse($this->job());
        $base = '/api/v1/operations/submissions/'.$task->task_id.'/review';
        $this->completeAll($task);
        $payload = ['deadline_date' => now()->addDays(6)->format('Y-m-d'), 'deadline_time' => '17:30'];

        $this->actingAs($this->ops)->postJson($base.'/approve', $payload)->assertOk()->assertJsonPath('job_status', 'approved');
        $this->actingAs($this->ops)->postJson($base.'/approve', $payload)->assertStatus(422);

        $this->assertSame(1, OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'review_verified')->count());
        $verified = OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'review_verified')->firstOrFail();
        $this->assertSame(['under_review', 'approved'], [$verified->meta['from'] ?? null, $verified->meta['to'] ?? null]);
        $this->assertTrue(collect($this->review->history($task->fresh()))->flatMap(fn ($g) => $g['entries'])->contains(fn ($e) => ($e['previous_status'] ?? null) === 'Yet to Review' && ($e['new_status'] ?? null) === 'Verified'));
        $this->assertSame(now()->addDays(6)->format('Y-m-d').' 17:30', $task->fresh()->flex_ready_deadline_at->format('Y-m-d H:i'));
    }
}
