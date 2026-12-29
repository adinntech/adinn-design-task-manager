<?php

namespace Tests\Feature\Operations;

use App\Livewire\Operations\SubmissionReview;
use App\Models\DesignTask;
use App\Models\OperationsActivityLog;
use App\Models\OperationsCorrectionRemark;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewItem;
use App\Models\OperationsReviewStage;
use App\Models\User;
use App\Services\Operations\SubmissionReviewService;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Job Review > Review tab: Passed / Failed / Not checked items, one failure reason per item selected
 * automatically, a required stage remark when items fail, an optional stage voice recording, stage
 * navigation, and the final approval check made from the database. Service, API and page.
 *
 * Runs inside a transaction on a scratch/test DB that already has the schema (CLAUDE.md -> Testing).
 */
class ReviewTabTest extends TestCase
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

        Notification::fake();
        Storage::fake('local');
        Storage::fake('spaces');
        $this->tag = strtoupper(Str::random(6));
        $this->bd = $this->user('bd');
        $this->designer = $this->user('designer');
        $this->ops = $this->user('operations', ['operation_verticals' => ['signage']]);
        $this->review = app(SubmissionReviewService::class);
    }

    private function user(string $role, array $attributes = []): User
    {
        static $n = 0;
        $n++;
        $local = strtolower("{$role}{$n}.rt{$this->tag}");

        return User::create($attributes + [
            'name' => ucfirst($role).' '.$n, 'username' => $local, 'email' => "{$local}@adinn-test.com",
            'password' => 'Password@123', 'role' => $role, 'is_active' => true,
        ]);
    }

    /** A received signage job with its review started (In-house unless $method says otherwise). */
    private function job(string $method = 'in_house'): DesignTask
    {
        static $n = 0;
        $n++;

        $task = DesignTask::create([
            'task_id' => "DT-RT{$this->tag}-{$n}", 'print_id' => "PF-RT{$this->tag}-{$n}",
            'assigned_at' => now()->subDays(3), 'assigned_by' => $this->bd->id,
            'task_name' => "Board {$n}", 'vertical' => 'signage', 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => "Client {$this->tag}", 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id, 'total_creatives' => 1, 'status' => 'completed',
            'zoho_project_number' => "Z{$this->tag}{$n}", 'requirements' => ['location' => 'Chennai'],
            'operations_status' => 'received', 'operations_team' => 'signage',
            'operations_handed_over_at' => now()->subHour(), 'operations_handed_over_by' => $this->designer->id,
            'print_type' => 'solvent_backlit', 'print_material' => 'Backlit Flex', 'print_sq_ft' => 40,
            'printing_attachments' => [['disk' => 'spaces', 'path' => "print/{$n}/board-v1.pdf", 'name' => 'board-v1.pdf', 'size' => 2048]],
        ]);
        $this->review->startReview($task, $this->ops, $method, now()->addDays(4)->format('Y-m-d').'T15:00',
            $method === 'outsource' ? ['outsource_deadline' => now()->addDays(3)->format('Y-m-d\TH:i'), 'outsource_reason' => 'location_too_far', 'media_type' => 'backlit_flex', 'square_feet' => '40', 'zoho_url' => 'https://books.zoho.in/po/1', 'vendor_name' => 'Vendor', 'vendor_contact' => '9876543210', 'vendor_address' => 'Anna Nagar, Chennai'] : [],
            $method === 'outsource' ? ['zoho_po_document' => UploadedFile::fake()->create('po.pdf', 10), 'vendor_attachments' => [UploadedFile::fake()->create('vendor.pdf', 10)], 'printing_file' => UploadedFile::fake()->create('print.pdf', 10)] : []);

        return $task->fresh();
    }

    private function results(string $stage, array $failed = [], array $notChecked = []): array
    {
        return collect(array_keys(ReviewChecklist::items($stage)))->mapWithKeys(fn ($i) => [
            $i => in_array($i, $notChecked, true) ? 'not_checked' : (in_array($i, $failed, true) ? 'failed' : 'passed'),
        ])->all();
    }

    private function complete(DesignTask $task, string $stage, array $failed = [], ?string $remark = null): OperationsReviewStage
    {
        return $this->review->completeStage($task->fresh(), $this->ops, $stage, $this->results($stage, $failed),
            ReviewChecklist::reasonsForFailed($stage, $failed), $failed === [] ? $remark : ($remark ?? 'Correct these items.'));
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

    private function api(string $method, DesignTask $task, string $path = '', array $data = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->ops)->json($method, '/api/v1/operations/submissions/'.$task->task_id.'/review'.$path, $data);
    }

    // ---- Checklist states and reason mapping (service) -----------------------------------------

    public function test_every_item_maps_to_exactly_one_reason_of_its_own_stage(): void
    {
        foreach (ReviewChecklist::STAGES as $stage => $definition) {
            $reasons = ReviewChecklist::itemReasons($stage);
            $this->assertCount(count($definition['items']), $reasons, "{$stage}: one reason per item");
            $this->assertSame(array_keys($definition['items']), array_column($reasons, 'item'), "{$stage}: reasons follow the item order");
            $this->assertSame(array_keys($reasons), ReviewChecklist::reasonsForFailed($stage, array_keys($definition['items'])), "{$stage}: all failed = all reasons");
        }

        $this->assertSame(['incorrect_width'], ReviewChecklist::reasonsForFailed('size_dimension_check', ['width']));
        $this->assertSame(['incorrect_width', 'incorrect_height'], ReviewChecklist::reasonsForFailed('size_dimension_check', ['height', 'width', 'width']), 'Checklist order, no duplicates.');
        $this->assertSame([], ReviewChecklist::reasonsForFailed('size_dimension_check', ['project_number']), 'Items of another stage select nothing.');
        $this->assertArrayNotHasKey('grammar_issue', ReviewChecklist::itemReasons('content_verification'), 'An extra stage reason is not tied to an item.');
        $this->assertArrayHasKey('grammar_issue', ReviewChecklist::reasons('content_verification'), 'Extra reasons can be picked in the dropdown.');
        $this->assertSame('Client Content', ReviewChecklist::stageLabel('client_content'), 'Old stage definitions are removed; a stored old key still shows a readable label.');
    }

    public function test_items_are_passed_failed_or_not_checked_and_the_reason_follows_the_failed_item(): void
    {
        $task = $this->job();

        $this->review->setItemStatus($task, $this->ops, 'size_dimension_check', 'width', 'failed');
        $this->review->setItemStatus($task, $this->ops, 'size_dimension_check', 'height', 'failed');
        $this->review->setItemStatus($task, $this->ops, 'size_dimension_check', 'measurement_units', 'passed');

        $form = $this->review->stageForm($this->review->currentCycle($task), 'size_dimension_check');
        $this->assertSame(['width' => 'failed', 'height' => 'failed', 'measurement_units' => 'passed', 'artwork_size' => 'not_checked'], $form['results']);
        $this->assertSame(['incorrect_width', 'incorrect_height'], $form['reasons']);

        $row = OperationsReviewStage::where('review_cycle_id', $this->review->currentCycle($task)->id)->where('stage_key', 'size_dimension_check')->firstOrFail();
        $this->assertSame(OperationsReviewStage::RESULT_INCOMPLETE, $row->result);
        $width = $row->items->firstWhere('item_key', 'width');
        $this->assertSame(['failed', 'incorrect_width', 'Incorrect width', $this->ops->id], [$width->result, $width->reason_key, $width->issue, (int) $width->reviewed_by]);
        $this->assertNotNull($width->reviewed_at);

        // Failed -> Passed removes the reason; Not checked is not a failure.
        $this->review->setItemStatus($task, $this->ops, 'size_dimension_check', 'width', 'passed');
        $form = $this->review->stageForm($this->review->currentCycle($task), 'size_dimension_check');
        $this->assertSame(['incorrect_height'], $form['reasons']);
        $this->assertNull($row->items()->where('item_key', 'width')->value('reason_key'));
        $check = $this->review->approvalCheck($this->review->currentCycle($task));
        $size = collect($check['stages'])->firstWhere('key', 'size_dimension_check');
        $this->assertSame(['height'], array_column($size['failed'], 'item'));
        $this->assertSame(['artwork_size'], array_column($size['not_checked'], 'item'));

        // Unknown items, stages and statuses are refused.
        $this->assertArrayHasKey('item', $this->errorsOf(fn () => $this->review->setItemStatus($task, $this->ops, 'size_dimension_check', 'project_number', 'passed')));
        $this->assertArrayHasKey('stage', $this->errorsOf(fn () => $this->review->setItemStatus($task, $this->ops, 'nope', 'width', 'passed')));
        $this->assertArrayHasKey('status', $this->errorsOf(fn () => $this->review->setItemStatus($task, $this->ops, 'size_dimension_check', 'width', 'maybe')));
    }

    public function test_completing_a_stage_needs_every_item_assessed_matching_reasons_and_a_remark_when_items_fail(): void
    {
        $task = $this->job();
        $stage = 'content_verification';

        // Not checked items block completion.
        $errors = $this->errorsOf(fn () => $this->review->completeStage($task, $this->ops, $stage, $this->results($stage, [], ['old_details_removed']), [], null));
        $this->assertStringContainsString('Not marked: No old client or dealer details remain in the artwork', $errors['results'][0]);

        // Failed without remark, or a remark of spaces only.
        foreach ([null, '', "   \n "] as $remark) {
            $errors = $this->errorsOf(fn () => $this->review->completeStage($task, $this->ops, $stage, $this->results($stage, ['text_spelling']), ['spelling_error'], $remark));
            $this->assertSame(['A remark is required because 1 item is marked ✗.'], $errors['remark']);
        }

        // Reasons must belong to the stage, with no duplicates. Removing a crossed item's reason is allowed
        // (checked below), but the written remark stays required.
        $results = $this->results($stage, ['text_spelling', 'logos_brands']);
        $this->assertArrayHasKey('remark', $this->errorsOf(fn () => $this->review->completeStage($task, $this->ops, $stage, $results, [], null)), 'Removing every reason keeps the remark requirement.');
        foreach ([['spelling_error', 'spelling_error', 'incorrect_logo_brand'], ['spelling_error', 'incorrect_logo_brand', 'incorrect_width'], ['spelling_error', 'incorrect_logo_brand', 'nonsense']] as $reasons) {
            $this->assertArrayHasKey('reasons', $this->errorsOf(fn () => $this->review->completeStage($task, $this->ops, $stage, $results, $reasons, 'Fix.')), json_encode($reasons));
        }
        $this->assertSame(0, OperationsReviewStage::where('review_cycle_id', $this->review->currentCycle($task)->id)->count(), 'Nothing is saved when validation fails.');
        // Reasons only when an item is crossed.
        $this->assertArrayHasKey('reasons', $this->errorsOf(fn () => $this->review->completeStage($task, $this->ops, $stage, $this->results($stage), ['grammar_issue'], null)));

        // Failed + remark: completed with failures; remark stored with its author.
        $row = $this->review->completeStage($task, $this->ops, $stage, $results, ['incorrect_logo_brand', 'grammar_issue', 'spelling_error'], '  Fix the spelling and use the new logo.  ');
        $this->assertSame(['spelling_error', 'incorrect_logo_brand', 'grammar_issue'], $row->reasons, 'Selected reasons are stored in the stage order, extras included.');
        $this->assertSame(OperationsReviewStage::RESULT_CORRECTION, $row->result);
        $this->assertSame(['Fix the spelling and use the new logo.', $this->ops->id], [$row->remarks, (int) $row->remarks_by]);
        $this->assertNotNull($row->remarks_at);
        $this->assertSame(['spelling_error', 'incorrect_logo_brand'], $row->items->where('result', 'failed')->sortBy('id')->pluck('reason_key')->values()->all());
        $this->assertSame(1, OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'stage_saved')->where('description', 'like', '%2 items marked ✗%Spelling or text error%Incorrect logo or brand name%')->count());
        $this->assertSame(1, OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'reasons_selected')->where('description', 'like', '%Grammar issue%')->count());
        $this->assertSame('Fix the spelling and use the new logo.', OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'remark_submitted')->sole()->meta['remarks']);

        // All Passed: remark optional.
        $this->assertSame(OperationsReviewStage::RESULT_VERIFIED, $this->complete($task, 'size_dimension_check')->result);

        // Changing an item re-opens the completed stage until it is completed again.
        $this->review->setItemStatus($task, $this->ops, $stage, 'text_spelling', 'passed');
        $this->assertSame(OperationsReviewStage::RESULT_INCOMPLETE, $row->fresh()->result);
    }

    public function test_the_stage_voice_recording_is_optional_validated_stored_privately_and_replaced(): void
    {
        $task = $this->job();
        $stage = 'artwork_quality_check';

        foreach ([UploadedFile::fake()->create('notes.pdf', 20, 'application/pdf'), UploadedFile::fake()->create('long.webm', 10300, 'audio/webm'), null] as $bad) {
            $this->assertArrayHasKey('voice', $this->errorsOf(fn () => $this->review->saveStageVoice($task, $this->ops, $stage, $bad)));
        }

        $row = $this->review->saveStageVoice($task, $this->ops, $stage, UploadedFile::fake()->create('take1.webm', 40, 'audio/webm'));
        $first = $row->voice_path;
        Storage::disk('local')->assertExists($first);
        $this->assertStringStartsWith('operations/voice-remarks/'.$task->task_id.'/artwork_quality_check-', $first);
        $this->assertSame(1, OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'voice_recorded')->count());
        $this->assertSame([$this->ops->id, 'audio/webm'], [(int) $row->voice_by, $row->voice_mime]);

        $this->actingAs($this->ops)->get(route('operations.submissions.stage-voice', [$task->task_id, $row->id]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->user('operations', ['operation_verticals' => ['outdoor']]))->get(route('operations.submissions.stage-voice', [$task->task_id, $row->id]))->assertNotFound();

        // Record again: the new file replaces the old one.
        $second = $this->review->saveStageVoice($task, $this->ops, $stage, UploadedFile::fake()->create('take2.ogg', 40, 'audio/ogg'))->voice_path;
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);

        // Delete.
        $this->review->deleteStageVoice($task, $this->ops, $stage);
        Storage::disk('local')->assertMissing($second);
        $this->assertNull($row->fresh()->voice_path);
        $this->actingAs($this->ops)->get(route('operations.submissions.stage-voice', [$task->task_id, $row->id]))->assertNotFound();

        // A voice alone does not replace the required text remark.
        $this->review->saveStageVoice($task, $this->ops, $stage, UploadedFile::fake()->create('take3.webm', 40, 'audio/webm'));
        $this->assertArrayHasKey('remark', $this->errorsOf(fn () => $this->review->completeStage($task, $this->ops, $stage, $this->results($stage, ['colours']), ['incorrect_colours'], '')));
    }

    // ---- Stage navigation and final approval ---------------------------------------------------

    public function test_failed_stages_do_not_block_the_next_stages_but_block_final_approval_until_fixed(): void
    {
        $task = $this->job();
        $this->complete($task, 'content_verification', ['project_number', 'text_spelling'], 'Wrong client name and spelling.');

        // The next stage opens even though stage 1 failed.
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'tab' => 'review'])
            ->call('openStage', 'size_dimension_check')->assertHasNoErrors()->assertSet('stage', 'size_dimension_check');

        foreach (array_slice(ReviewChecklist::stageKeys(), 1) as $stage) {
            $this->complete($task, $stage);
        }

        $check = $this->review->approvalCheck($this->review->currentCycle($task));
        $this->assertFalse($check['ok']);
        $this->assertCount(1, $check['stages']);
        $this->assertSame([1, 'Client Details & Content Verification', 'failed'], [$check['stages'][0]['number'], $check['stages'][0]['label'], $check['stages'][0]['status']]);
        $this->assertSame([['item' => 'project_number', 'label' => 'Project number is correct', 'reason' => 'Wrong project number'], ['item' => 'text_spelling', 'label' => 'All text and spelling are correct', 'reason' => 'Spelling or text error']], $check['stages'][0]['failed']);

        // The backend refuses approval and names the stage, items and reasons.
        $errors = $this->errorsOf(fn () => $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(5)->format('Y-m-d').'T10:00'));
        $this->assertSame('Stage 1 - Client Details & Content Verification: Marked ✗: Project number is correct (Wrong project number); All text and spelling are correct (Spelling or text error).', $errors['verification'][1]);
        $this->assertSame('under_review', $task->fresh()->operations_status);

        // An item left Not checked also blocks.
        $this->review->setItemStatus($task->fresh(), $this->ops, 'content_verification', 'project_number', 'not_checked');
        $this->assertSame('incomplete', collect($this->review->approvalCheck($this->review->currentCycle($task))['stages'])->first()['status']);

        // Fixed: every item Passed -> the existing approval runs and routes the In-house job.
        $printId = $task->fresh()->print_id;
        $this->complete($task, 'content_verification');
        $this->assertTrue($this->review->approvalCheck($this->review->currentCycle($task))['ok']);
        $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(5)->format('Y-m-d').'T10:00');
        $this->assertSame(['approved', $printId], [$task->fresh()->operations_status, $task->fresh()->print_id]);
        $this->actingAs($this->ops)->get(route('operations.queue', ['tab' => 'in_house']))->assertOk()->assertSee($task->task_id);
    }

    public function test_outsource_jobs_use_the_same_check_and_keep_their_routing(): void
    {
        $task = $this->job('outsource');
        foreach (ReviewChecklist::stageKeys() as $stage) {
            $this->complete($task, $stage, $stage === 'reference_matching_check' ? ['brief_match'] : []);
        }
        $details = ['outsource_deadline' => now()->addDays(3)->format('Y-m-d\TH:i'), 'outsource_reason' => 'flex_size_huge', 'media_type' => 'vinyl', 'square_feet' => '80', 'zoho_url' => 'https://books.zoho.in/po/9', 'vendor_name' => 'Vendor', 'vendor_contact' => '9876543210', 'vendor_address' => 'Anna Nagar, Chennai'];
        $this->assertArrayHasKey('verification', $this->errorsOf(fn () => $this->review->completeVerification($task->fresh(), $this->ops, '2040-01-10T17:00', $details)));

        $this->complete($task, 'reference_matching_check');
        $this->review->completeVerification($task->fresh(), $this->ops, '2040-01-10T17:00', $details);
        $this->assertSame('approved', $task->fresh()->operations_status);
        $this->assertSame(OperationsOutsourceJob::STATUS_PENDING, OperationsOutsourceJob::where('design_task_id', $task->id)->value('status'));
    }

    public function test_rework_request_carries_the_stage_remark_and_voice_to_the_designer(): void
    {
        $task = $this->job();
        $this->review->saveStageVoice($task, $this->ops, 'artwork_quality_check', UploadedFile::fake()->create('v.webm', 30, 'audio/webm'));
        $this->complete($task, 'artwork_quality_check', ['colours', 'fonts_typography'], 'Use Pantone 186 C.');
        // A stage still being assessed is not sent.
        $this->review->setItemStatus($task, $this->ops, 'media_material_check', 'material_communicated', 'failed');

        $remarks = $this->review->sendCorrectionRequest($task->fresh(), $this->ops);
        $this->assertSame(['colours', 'fonts_typography'], $remarks->pluck('item_key')->all());
        $this->assertSame(['Reason: Incorrect colours', 'Use Pantone 186 C.'], [$remarks[0]->issue, $remarks[0]->instruction]);
        $voice = OperationsReviewStage::where('review_cycle_id', $remarks[0]->review_cycle_id)->where('stage_key', 'artwork_quality_check')->value('voice_path');
        $this->assertSame($voice, $remarks[0]->voice_path);
        $this->assertSame('correction_required', $task->fresh()->operations_status);
        $this->assertSame(2, OperationsCorrectionRemark::where('design_task_id', $task->id)->count());
    }

    // ---- API -----------------------------------------------------------------------------------

    public function test_api_saves_and_returns_the_review_and_validates_on_the_server(): void
    {
        $task = $this->job();

        $this->api('GET', $task)->assertOk()
            ->assertJsonPath('data.print_id', $task->print_id)
            ->assertJsonPath('data.can_update', true)
            ->assertJsonCount(6, 'data.stages')
            ->assertJsonPath('data.stages.1.key', 'size_dimension_check')
            ->assertJsonPath('data.stages.1.items.0', ['key' => 'width', 'label' => 'Width is correct.', 'status' => 'not_checked', 'failure_reason' => 'incorrect_width'])
            ->assertJsonPath('data.stages.1.reasons.1', ['key' => 'incorrect_height', 'label' => 'Incorrect height', 'item' => 'height'])
            ->assertJsonPath('data.approval.ok', false);

        // Update checklist items, remark and voice.
        $this->api('PUT', $task, '/stages/size_dimension_check/items/width', ['status' => 'failed'])->assertOk()
            ->assertJsonPath('data.selected_reasons', ['incorrect_width'])->assertJsonPath('data.status', 'in_progress');
        $this->api('PUT', $task, '/stages/size_dimension_check/items/height', ['status' => 'failed'])->assertOk()
            ->assertJsonPath('data.selected_reasons', ['incorrect_width', 'incorrect_height']);
        $this->api('PUT', $task, '/stages/size_dimension_check/remark', ['remark' => 'Width and height are swapped.'])->assertOk()->assertJsonPath('data.remark', 'Width and height are swapped.');
        $this->actingAs($this->ops)->post('/api/v1/operations/submissions/'.$task->task_id.'/review/stages/size_dimension_check/voice', ['voice' => UploadedFile::fake()->create('v.webm', 25, 'audio/webm')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.voice.mime', 'audio/webm');
        $this->api('GET', $task, '/stages/size_dimension_check/voice')->assertOk();

        // Completion is validated on the server.
        $results = ['width' => 'failed', 'height' => 'failed', 'measurement_units' => 'passed', 'artwork_size' => 'not_checked'];
        $this->api('POST', $task, '/stages/size_dimension_check/complete', ['results' => $results, 'reasons' => ['incorrect_width', 'incorrect_height'], 'remark' => 'Swapped.'])
            ->assertStatus(422)->assertJsonValidationErrors('results');
        $results['artwork_size'] = 'passed';
        $this->api('POST', $task, '/stages/size_dimension_check/complete', ['results' => $results, 'reasons' => ['incorrect_width', 'low_resolution'], 'remark' => 'Swapped.'])
            ->assertStatus(422)->assertJsonValidationErrors('reasons');
        $this->api('POST', $task, '/stages/size_dimension_check/complete', ['results' => $results, 'reasons' => [], 'remark' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('remark');
        $this->api('POST', $task, '/stages/size_dimension_check/complete', ['results' => $results, 'reasons' => ['incorrect_width', 'incorrect_height'], 'remark' => '   '])
            ->assertStatus(422)->assertJsonValidationErrors('remark');
        $this->api('POST', $task, '/stages/size_dimension_check/complete', ['results' => $results, 'reasons' => ['incorrect_width', 'incorrect_height'], 'remark' => 'Width and height are swapped.'])
            ->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.counts', ['total' => 4, 'passed' => 2, 'failed' => 2, 'not_checked' => 0]);

        // Persisted: a new request returns the same review.
        $this->api('GET', $task)->assertOk()
            ->assertJsonPath('data.stages.1.status', 'failed')
            ->assertJsonPath('data.stages.1.selected_reasons', ['incorrect_width', 'incorrect_height'])
            ->assertJsonPath('data.stages.1.remark', 'Width and height are swapped.')
            ->assertJsonPath('data.stages.1.voice.mime', 'audio/webm')
            ->assertJsonPath('data.progress.completed_stages', 1);

        // Approval check names the blocking stages; after every item passes it is OK.
        $this->api('GET', $task, '/approval-check')->assertStatus(422)->assertJsonPath('ok', false)
            ->assertJsonPath('stages.1.number', 2)->assertJsonPath('stages.1.failed.0.reason', 'Incorrect width');
        foreach (ReviewChecklist::stageKeys() as $stage) {
            $this->api('POST', $task, "/stages/{$stage}/complete", ['results' => $this->results($stage), 'reasons' => [], 'remark' => null])->assertOk()->assertJsonPath('data.status', 'completed');
        }
        $this->api('GET', $task, '/approval-check')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('stages', []);

        $this->api('DELETE', $task, '/stages/size_dimension_check/voice')->assertOk()->assertJsonPath('data.voice', null);
    }

    public function test_api_rejects_other_verticals_other_roles_unknown_ids_and_closed_reviews(): void
    {
        $task = $this->job();

        $this->api('PUT', $task, '/stages/size_dimension_check/items/width', ['status' => 'passed'], $this->user('operations', ['operation_verticals' => ['outdoor']]))->assertNotFound();
        // Roles outside the Operations app are refused by the existing API middleware (401/403).
        foreach ([$this->user('operations_head'), $this->designer, $this->bd] as $other) {
            $this->assertContains($this->api('PUT', $task, '/stages/size_dimension_check/items/width', ['status' => 'passed'], $other)->status(), [401, 403], $other->role);
        }
        $this->assertSame(0, OperationsReviewItem::whereHas('stage', fn ($q) => $q->where('review_cycle_id', $this->review->currentCycle($task)->id))->count());

        $this->api('PUT', $task, '/stages/size_dimension_check/items/project_number', ['status' => 'passed'])->assertStatus(422)->assertJsonValidationErrors('item');
        $this->api('PUT', $task, '/stages/unknown_stage/items/width', ['status' => 'passed'])->assertStatus(422)->assertJsonValidationErrors('stage');
        $this->api('PUT', $task, '/stages/size_dimension_check/items/width', ['status' => 'ok'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->api('POST', $task, '/stages/size_dimension_check/complete', ['results' => $this->results('size_dimension_check') + ['ghost' => 'passed'], 'reasons' => []])->assertStatus(422)->assertJsonValidationErrors('results');
        $this->api('GET', $task, '/stages/size_dimension_check/voice')->assertNotFound();

        // No open review (not started yet, or on Hold) -> refused.
        $fresh = DesignTask::create(collect($task->getAttributes())->except(['id', 'created_at', 'updated_at'])->merge(['task_id' => $task->task_id.'X', 'print_id' => $task->print_id.'X', 'printing_method' => null])->all());
        $this->api('PUT', $fresh, '/stages/size_dimension_check/items/width', ['status' => 'passed'])->assertStatus(422)->assertJsonValidationErrors('review');
        $this->review->hold($task->fresh(), $this->ops, 'Waiting for the client.');
        $this->api('PUT', $task, '/stages/size_dimension_check/items/width', ['status' => 'passed'])->assertStatus(422)->assertJsonValidationErrors('review');

        $this->expectException(AuthorizationException::class);
        $this->review->setItemStatus($task->fresh(), $this->designer, 'size_dimension_check', 'width', 'passed');
    }

    // ---- Review tab page (Livewire) ------------------------------------------------------------

    public function test_page_saves_each_change_keeps_it_after_reload_and_blocks_next_until_the_stage_is_valid(): void
    {
        $task = $this->job();
        $page = fn () => Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'tab' => 'review']);

        $component = $page()
            ->assertSee('Stage 1 of 6')->assertSee('0 of 5 checked')->assertSee('Next')->assertDontSeeHtml('data-testid="opsr-prev"')
            // Only Pass / Fail per item; the stage-level reasons dropdown and stage remark are not shown.
            ->assertSeeHtml('data-pass="project_number"')->assertSeeHtml('data-fail="project_number"')->assertDontSee('Correction reasons')->assertDontSeeHtml('data-testid="opsr-remark"')
            ->assertSeeHtml('data-testid="opsr-review-split"')->assertSeeHtml('data-testid="opsr-review-side"')
            ->assertDontSee('Not Checked')->assertDontSee('Not checked')->assertDontSee('Mark failed')->assertDontSeeHtml('class="jr-state"')
            ->call('setItem', 'project_number', 'passed')
            ->call('setItem', 'text_spelling', 'failed')
            ->call('setItem', 'logos_brands', 'failed')
            ->assertSet('reasons', ['spelling_error', 'incorrect_logo_brand'])
            ->call('setItem', 'logos_brands', 'passed')
            ->assertSet('reasons', ['spelling_error']);

        // A mark can only be a tick or a cross on the page.
        $component->call('setItem', 'project_number', 'not_checked')->assertHasErrors(['results'])->assertSet('results.project_number', 'passed');

        // Next is refused while items are unmarked or a failed item has no remark of its own.
        $component->call('saveAndNext')->assertHasErrors(['results'])->assertSet('stage', 'content_verification');
        $component->call('setItem', 'old_details_removed', 'passed')->call('setItem', 'contact_details', 'passed')
            ->call('saveAndNext')->assertHasErrors(['itemRemarks.text_spelling'])->assertHasNoErrors(['remark'])->assertSet('stage', 'content_verification');
        // Spaces are not a remark; a passed item takes no remark.
        $component->call('saveItemRemark', 'content_verification', 'text_spelling', '   ')->call('saveAndNext')->assertHasErrors(['itemRemarks.text_spelling']);
        $component->call('saveItemRemark', 'content_verification', 'project_number', 'Not for a passed item.')->assertHasErrors(['itemRemarks.project_number']);

        // The item remark is saved while typing; a reload (or another login) shows everything again.
        $component->call('saveItemRemark', 'content_verification', 'text_spelling', 'Spelling of the dealer name is wrong.')->assertHasNoErrors(['itemRemarks.text_spelling']);
        $page()->assertSet('results.text_spelling', 'failed')->assertSet('results.project_number', 'passed')
            ->assertSet('reasons', ['spelling_error'])->assertSet('itemRemarks', ['text_spelling' => 'Spelling of the dealer name is wrong.'])
            ->assertSeeHtml('data-item-remark="text_spelling"')->assertSee('Spelling of the dealer name is wrong.');

        // A valid stage with a failure moves on to the next stage.
        $component->call('saveAndNext')->assertHasNoErrors()->assertSet('stage', 'size_dimension_check')->assertDispatched('review-saved', ok: false)
            ->assertSee('Stage 2 of 6')->assertSeeHtml('data-testid="opsr-prev"');

        // Voice (optional, per failed item): uploaded from the recorder, stored on the item at once, deleted on request.
        $component->call('setItem', 'width', 'failed')
            ->set('itemVoices.width', UploadedFile::fake()->create('rec.webm', 20, 'audio/webm'))->assertHasNoErrors();
        $item = OperationsReviewItem::whereHas('stage', fn ($q) => $q->where('review_cycle_id', $this->review->currentCycle($task)->id)->where('stage_key', 'size_dimension_check'))->where('item_key', 'width')->firstOrFail();
        Storage::disk('local')->assertExists($item->voice_path);
        $page()->call('openStage', 'size_dimension_check')->assertSeeHtml(str_replace('/', '\/', route('operations.submissions.voice', [$task->task_id, $item->id])));
        $this->actingAs($this->ops)->get(route('operations.submissions.voice', [$task->task_id, $item->id]))->assertOk();
        $component->set('itemVoices.height', UploadedFile::fake()->create('rec.webm', 20, 'audio/webm'))->assertHasErrors(['itemVoice.height']); // not failed
        $component->call('deleteItemVoice', 'width');
        $this->assertNull($item->fresh()->voice_path);

        // Going back keeps the saved stage and its item remark.
        $component->call('openStage', 'content_verification')->assertSet('results.text_spelling', 'failed')->assertSet('itemRemarks.text_spelling', 'Spelling of the dealer name is wrong.')
            ->assertSee('Saved by');
        $saved = OperationsReviewItem::whereHas('stage', fn ($q) => $q->where('review_cycle_id', $this->review->currentCycle($task)->id))->where('item_key', 'text_spelling')->firstOrFail();
        $this->assertSame(OperationsReviewItem::FAILED, $saved->result);
        $this->assertSame('Spelling of the dealer name is wrong.', $saved->instruction, 'Completing the stage keeps the item remark.');

        // The item remark is what the Designer receives for that item.
        $this->assertSame('Spelling of the dealer name is wrong.', collect($this->review->correctionSummary($this->review->currentCycle($task))[0]['issues'])->firstWhere('item', ReviewChecklist::itemLabel('content_verification', 'text_spelling'))['instruction']);
    }

    public function test_read_only_users_see_the_saved_review_without_controls(): void
    {
        $task = $this->job();
        $this->complete($task, 'content_verification', ['project_number'], 'Name mismatch.');

        Livewire::actingAs($this->user('operations_head'))->test(SubmissionReview::class, ['taskId' => $task->id, 'tab' => 'review'])
            ->assertSee('Project number is correct.')->assertSeeHtml('disabled data-fail="project_number"')->assertSeeHtml('disabled data-pass="project_number"')
            ->assertDontSeeHtml('$wire.saveAndNext()')->assertDontSeeHtml('data-testid="opsr-approve"')->assertDontSeeHtml('data-testid="opsr-mic"');
    }
}
