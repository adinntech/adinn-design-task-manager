<?php

namespace Tests\Feature\Operations;

use App\Livewire\Operations\SubmissionReview;
use App\Models\DesignTask;
use App\Models\OperationsActivityLog;
use App\Models\User;
use App\Services\DesignTaskProgressService;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsReworkService;
use App\Services\Operations\SubmissionReviewService;
use App\Services\OperationsHandoverService;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\CompletesHandoverChecklist;
use Tests\TestCase;

/**
 * Operational Team: the stored Print ID (given when the job is received, kept through rework) and the
 * job statuses New / Yet to Review / Rework / Hold / Resubmitted / Verified.
 *
 * Runs inside a transaction on a scratch/test DB that already has the schema (CLAUDE.md -> Testing).
 */
class PrintIdAndJobStatusTest extends TestCase
{
    use CompletesHandoverChecklist;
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
        Mail::fake();
        Storage::fake('spaces');
        $this->partialMock(DesignTaskProgressService::class, fn ($m) => $m->shouldReceive('percentage')->andReturn(100));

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
        $local = strtolower("{$role}{$n}.pi{$this->tag}");

        return User::create($attributes + [
            'name' => ucfirst($role).' '.$n, 'username' => $local, 'email' => "{$local}@adinn-test.com",
            'password' => 'Password@123', 'role' => $role, 'is_active' => true,
        ]);
    }

    /** A signage ticket handed over to Operations through the real handover service. */
    private function received(): DesignTask
    {
        static $n = 0;
        $n++;

        $task = DesignTask::create([
            'task_id' => "DT-PI{$this->tag}-{$n}", 'assigned_at' => now()->subDay(), 'assigned_by' => $this->bd->id,
            'task_name' => 'Shop board', 'vertical' => 'signage', 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => "Client {$this->tag}", 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id,
            'total_creatives' => 1, 'status' => 'prepare_printing_file', 'zoho_project_number' => "ZP{$this->tag}{$n}",
            'requirements' => ['sample_files' => ['uploads/sample/a.pdf']],
            'print_type' => 'solvent_backlit', 'print_material' => 'Backlit Flex', 'print_sq_ft' => 40,
            'printing_attachments' => [['disk' => 'spaces', 'path' => "print/{$n}/board-v1.pdf", 'name' => 'board-v1.pdf', 'size' => 2048]],
            'wetransfer_links' => ['https://we.tl/t-fixture'],
        ]);
        $this->completeHandoverChecklist($task, $this->designer->id);

        return app(OperationsHandoverService::class)->handover($task->fresh(), $this->designer, 'signage');
    }

    private function ticks(string $stage, array $failed = []): array
    {
        return collect(array_keys(ReviewChecklist::items($stage)))->mapWithKeys(fn ($item) => [$item => in_array($item, $failed, true) ? 'failed' : 'passed'])->all();
    }

    private function saveStage(DesignTask $task, string $stage, array $failed = []): void
    {
        $this->review->completeStage($task->fresh(), $this->ops, $stage, $this->ticks($stage, $failed), ReviewChecklist::reasonsForFailed($stage, $failed), $failed === [] ? null : 'Fix it.');
    }

    private function open(DesignTask $task, ?User $as = null)
    {
        return Livewire::actingAs($as ?? $this->ops)->test(SubmissionReview::class, ['taskId' => $task->id]);
    }

    // ---- Print ID ------------------------------------------------------------------------------

    public function test_every_received_job_gets_its_own_print_id_that_rework_never_changes(): void
    {
        $first = $this->received();
        $second = $this->received();

        $this->assertSame('PF-'.substr($first->task_id, 3), $first->print_id);
        $this->assertNotSame($first->print_id, $second->print_id);
        $this->assertSame('received', $first->operations_status);

        // Shown in the list (also found by Print ID) and on the job page.
        $this->actingAs($this->ops)->getJson('/api/v1/operations/submissions?search='.$first->print_id)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.print_id', $first->print_id);
        $this->open($first)->assertSee($first->print_id);

        // Rework and resubmission keep the same Print ID.
        $this->review->startReview($first->fresh(), $this->ops, 'in_house', now()->addDays(4)->format('Y-m-d').'T15:00');
        foreach (array_keys(ReviewChecklist::STAGES) as $stage) {
            $this->saveStage($first, $stage, $stage === ReviewChecklist::FIRST_STAGE ? ['text_spelling'] : []);
        }
        $this->review->sendCorrectionRequest($first->fresh(), $this->ops);
        $first->refresh();
        $first->update(['printing_attachments' => array_merge($first->printing_attachments, [[
            'disk' => 'spaces', 'path' => 'print/board-v2.pdf', 'name' => 'board-v2.pdf', 'size' => 3000, 'version' => 2,
            'uploaded_by' => $this->designer->id, 'uploaded_at' => now()->toIso8601String(),
        ]])]);
        app(OperationsReworkService::class)->resubmit($first->fresh(), $this->designer, 'Fixed.');

        $first->refresh();
        $this->assertSame('resubmitted', $first->operations_status);
        $this->assertSame('PF-'.substr($first->task_id, 3), $first->print_id, 'Resubmission keeps the original Print ID.');

        // The database refuses a duplicate Print ID.
        $this->expectException(QueryException::class);
        $second->update(['print_id' => $first->print_id]);
    }

    public function test_a_job_received_before_the_column_existed_still_shows_its_print_id(): void
    {
        $task = $this->received();
        $task->forceFill(['print_id' => null])->saveQuietly();

        $this->assertSame('PF-'.substr($task->task_id, 3), IncomingSubmissionService::printIdOf($task->fresh()));
    }

    // ---- Statuses ------------------------------------------------------------------------------

    public function test_status_flow_new_yet_to_review_rework_resubmitted_verified(): void
    {
        $task = $this->received();
        $this->assertSame('New', $task->operationsStageBadge()['label']);

        // The Operations Head (read-only) opening it changes nothing; a reviewer opening it makes it Yet to Review.
        $this->open($task, $this->user('operations_head'));
        $this->assertSame('received', $task->fresh()->operations_status);
        $this->open($task)->assertSee('Yet to Review');
        $this->open($task);
        $this->assertSame('Yet to Review', $task->fresh()->operationsStageBadge()['label']);
        $this->assertSame(1, OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'status_yet_to_review')->count());

        $this->review->startReview($task->fresh(), $this->ops, 'in_house', now()->addDays(4)->format('Y-m-d').'T15:00');
        $this->assertSame('Yet to Review', $task->fresh()->operationsStageBadge()['label']);

        foreach (array_keys(ReviewChecklist::STAGES) as $stage) {
            $this->saveStage($task, $stage, $stage === ReviewChecklist::FIRST_STAGE ? ['text_spelling'] : []);
        }
        $this->review->sendCorrectionRequest($task->fresh(), $this->ops);
        $this->assertSame('Rework', $task->fresh()->operationsStageBadge()['label']);

        $task->refresh();
        $task->update(['printing_attachments' => array_merge($task->printing_attachments, [[
            'disk' => 'spaces', 'path' => 'print/board-v2.pdf', 'name' => 'board-v2.pdf', 'size' => 3000, 'version' => 2,
            'uploaded_by' => $this->designer->id, 'uploaded_at' => now()->toIso8601String(),
        ]])]);
        app(OperationsReworkService::class)->resubmit($task->fresh(), $this->designer, 'Fixed.');
        $this->assertSame('Resubmitted', $task->fresh()->operationsStageBadge()['label']);

        $this->review->startReview($task->fresh(), $this->ops, null, null);
        $this->assertSame('Yet to Review', $task->fresh()->operationsStageBadge()['label']);
        foreach (array_keys(ReviewChecklist::STAGES) as $stage) {
            $this->saveStage($task, $stage);
        }
        $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(5)->format('Y-m-d').'T10:00');
        $this->assertSame('Verified', $task->fresh()->operationsStageBadge()['label']);
        $this->assertSame('approved', $task->fresh()->operations_status);
    }

    public function test_hold_pauses_the_review_and_resume_returns_the_previous_status(): void
    {
        $task = $this->received();
        $this->open($task); // Yet to Review
        $this->review->startReview($task->fresh(), $this->ops, 'in_house', now()->addDays(4)->format('Y-m-d').'T15:00');

        // A reason is required.
        $this->open($task)->assertSee('Put on Hold')->set('holdReason', '  ')->call('holdJob')->assertHasErrors(['holdReason' => 'required']);
        $this->assertSame('under_review', $task->fresh()->operations_status);

        $this->open($task)->set('holdReason', 'Client asked to wait for new artwork.')->call('holdJob')->assertHasNoErrors()->assertRedirect();
        $held = $task->fresh();
        $this->assertSame('hold', $held->operations_status);
        $this->assertSame('Hold', $held->operationsStageBadge()['label']);
        $this->assertSame('under_review', $held->operations_status_before_hold);
        $this->assertSame($this->ops->id, (int) $held->operations_held_by);
        $this->assertNotNull($held->operations_held_at);
        $heldLog = OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'job_held')->sole();
        $this->assertSame(['from' => 'under_review', 'to' => 'hold', 'remarks' => 'Client asked to wait for new artwork.'], $heldLog->meta, 'History: previous / new status and the reason as the remark.');

        // While on Hold the review cannot continue.
        try {
            $this->saveStage($task, ReviewChecklist::FIRST_STAGE);
            $this->fail('A stage was saved while the job was on hold.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('on Hold', $e->errors()['review'][0]);
        }
        try {
            $this->review->hold($held, $this->ops, 'Again');
            $this->fail('A job was held twice.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('already on hold', $e->errors()['holdReason'][0]);
        }
        $this->open($task)->assertSee('Job on Hold')->assertSee('Resume')->assertDontSee('Put on Hold');

        // Only reviewers of the vertical can hold or resume; the head sees it read-only.
        $head = $this->user('operations_head');
        $this->open($task, $head)->assertSee('Job on Hold')->assertDontSeeHtml('data-testid="opsr-resume"');
        try {
            $this->review->resume($held, $head);
            $this->fail('The head resumed a job.');
        } catch (AuthorizationException) {
        }

        // The Hold status filter finds it.
        $this->actingAs($this->ops)->getJson('/api/v1/operations/submissions?status=hold&search='.$task->task_id)->assertOk()->assertJsonCount(1, 'data');

        $this->open($task)->call('resumeJob')->assertRedirect();
        $resumed = $task->fresh();
        $this->assertSame('under_review', $resumed->operations_status);
        $this->assertNull($resumed->operations_status_before_hold);
        $this->assertNull($resumed->operations_held_by);
        $this->saveStage($task, ReviewChecklist::FIRST_STAGE); // The review continues.
    }

    public function test_hold_keeps_a_resubmitted_job_resubmitted_and_is_refused_after_rework_or_verification(): void
    {
        $task = $this->received();
        $task->update(['operations_status' => 'resubmitted']);
        $this->review->hold($task->fresh(), $this->ops, 'Waiting for client.');
        $this->review->resume($task->fresh(), $this->ops);
        $this->assertSame('resubmitted', $task->fresh()->operations_status);

        foreach (['correction_required', 'approved', 'outsource_details_pending', 'outsource_pending'] as $status) {
            $task->update(['operations_status' => $status]);
            $this->assertFalse($this->review->canHold($task->fresh()), "{$status} must not be holdable.");
            try {
                $this->review->hold($task->fresh(), $this->ops, 'No.');
                $this->fail("A {$status} job was put on hold.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('holdReason', $e->errors());
            }
        }
    }

    // ---- Reset a Verified job to New (operations:reset-job-to-new) ----------------------------

    public function test_a_verified_job_can_be_reset_to_new_and_reviewed_again_in_full(): void
    {
        $task = $this->received();
        $this->review->startReview($task->fresh(), $this->ops, 'in_house', now()->addDays(4)->format('Y-m-d').'T15:00');
        foreach (array_keys(ReviewChecklist::STAGES) as $stage) {
            $this->saveStage($task, $stage);
        }
        $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(5)->format('Y-m-d').'T10:00');
        $task->refresh();
        $this->assertSame('approved', $task->operations_status);
        $before = collect($task->getAttributes())->except(['operations_status', 'updated_at', 'assigned_at'])->all();
        $firstCycle = $this->review->currentCycle($task);
        $firstStages = \App\Models\OperationsReviewStage::where('review_cycle_id', $firstCycle->id)->orderBy('id')->get(['stage_key', 'result'])->toArray();

        // Dry run changes nothing; a job that is not Verified is refused.
        $this->artisan('operations:reset-job-to-new', ['ref' => $task->print_id])->assertSuccessful();
        $this->assertSame('approved', $task->fresh()->operations_status);
        $this->artisan('operations:reset-job-to-new', ['ref' => $this->received()->print_id, '--force' => true])->assertFailed();

        $this->artisan('operations:reset-job-to-new', ['ref' => $task->print_id, '--force' => true])->assertSuccessful();
        $task->refresh();

        // Only the Operations status changed; Print ID and every other detail are kept. (assigned_at is left out:
        // the existing design_tasks.assigned_at column has ON UPDATE CURRENT_TIMESTAMP in the database, so MariaDB
        // rewrites it on every update of a task. Reported separately; not part of the Operations module.)
        $this->assertSame('received', $task->operations_status);
        $this->assertSame('New', $task->operationsStageBadge()['label']);
        $after = collect($task->getAttributes())->except(['operations_status', 'updated_at', 'assigned_at'])->all();
        $this->assertSame([], array_keys(array_diff_assoc(array_map('strval', $before), array_map('strval', $after))) + array_keys(array_diff_key($after, $before)), 'Only the Operations status changed.');
        $this->actingAs($this->ops)->getJson('/api/v1/operations/submissions?search='.$task->print_id)->assertOk()->assertJsonCount(1, 'data');

        // The verified cycle is kept as it was; the new cycle is pending and nothing is carried over.
        $this->assertSame('verified', $firstCycle->fresh()->status);
        $this->assertSame($firstStages, \App\Models\OperationsReviewStage::where('review_cycle_id', $firstCycle->id)->orderBy('id')->get(['stage_key', 'result'])->toArray());
        $this->assertSame(1, OperationsActivityLog::where('design_task_id', $task->id)->where('event', 'reset_to_new')->count());

        $this->open($task)->assertSee($task->print_id)->assertSee('Yet to Review');
        $this->review->startReview($task->fresh(), $this->ops, null, null);
        $cycle = $this->review->currentCycle($task);
        $this->assertSame($firstCycle->cycle_no + 1, $cycle->cycle_no);
        $this->assertSame(0, \App\Models\OperationsReviewStage::where('review_cycle_id', $cycle->id)->count(), 'All stages are reviewed again.');
        $this->assertFalse($this->review->approvalCheck($cycle)['ok']);

        foreach (array_keys(ReviewChecklist::STAGES) as $stage) {
            $this->saveStage($task, $stage);
        }
        $this->review->completeVerification($task->fresh(), $this->ops, now()->addDays(6)->format('Y-m-d').'T10:00');
        $task->refresh();
        $this->assertSame('approved', $task->operations_status);
        $this->assertSame($before['print_id'], $task->print_id);
    }
}
