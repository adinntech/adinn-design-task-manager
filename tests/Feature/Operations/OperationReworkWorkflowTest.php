<?php

namespace Tests\Feature\Operations;

use App\Livewire\Bd\TaskKanban as BdKanban;
use App\Livewire\Designer\OperationRework;
use App\Livewire\Designer\PreparePrintingFile;
use App\Livewire\Designer\TaskKanban as DesignerKanban;
use App\Models\DesignerHandoverStage;
use App\Models\DesignTask;
use App\Models\DesignTaskEodRecord;
use App\Models\DesignTaskStatusHistory;
use App\Models\FileUpload;
use App\Models\OperationsCorrectionRemark;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReviewItem;
use App\Models\OperationsReworkSubmission;
use App\Models\User;
use App\Notifications\TaskStatusChangedNotification;
use App\Services\DesignTaskProgressService;
use App\Services\Operations\OperationsReworkRecord;
use App\Services\Operations\OperationsReworkService;
use App\Services\Operations\ReworkQueueService;
use App\Services\Operations\SubmissionOverview;
use App\Services\Operations\SubmissionReviewService;
use App\Services\OperationsHandoverService;
use App\Services\Printing\PreviewMatchService;
use App\Services\TaskNotificationUrlResolver;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\CompletesOperationRework;
use Tests\TestCase;

/** Operations -> Designer (Operation Rework) -> BD (Operation Rework Review) -> Prepare Printing File -> Operations. Scratch DB only. */
class OperationReworkWorkflowTest extends TestCase
{
    use CompletesOperationRework, DatabaseTransactions;

    private User $bd;

    private User $designer;

    private User $ops;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        Notification::fake();
        Storage::fake('spaces');
        Storage::fake('local');
        $this->bd = $this->user('bd');
        $this->designer = $this->user('designer');
        $this->ops = $this->user('operations', ['signage']);
    }

    private function user(string $role, ?array $verticals = null): User
    {
        $name = $role.strtolower(Str::random(8));

        return User::create(['name' => $name, 'username' => $name, 'email' => "{$name}@adinn-test.com", 'password' => 'Password@123', 'role' => $role, 'is_active' => true] + ($verticals ? ['operation_verticals' => $verticals] : []));
    }

    /** A ticket handed over to Operations. */
    private function submitted(): DesignTask
    {
        $task = DesignTask::create([
            'task_id' => 'DT-OR-'.Str::random(8), 'assigned_at' => now()->subDay(), 'assigned_by' => $this->bd->id, 'zoho_project_number' => 'ZP-TEST-001', 'task_name' => 'Rework board',
            'vertical' => 'signage', 'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => 'Acme',
            'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium', 'due_at' => now()->addDays(3),
            'designer_id' => $this->designer->id, 'total_creatives' => 1, 'status' => DesignTask::STATUS_PREPARE_PRINTING_FILE, 'requirements' => ['location' => 'Chennai', 'board_details' => [['name' => 'Main Board', 'width' => 8, 'height' => 5, 'unit' => 'feet', 'area' => 40]]],
        ]);
        $this->addHandoverFiles($task);
        $this->completeHandoverChecklist($task, $this->designer->id);

        return app(OperationsHandoverService::class)->handover($task->fresh(), $this->designer, 'signage', ['print_type' => 'uv', 'print_material' => 'Vinyl', 'print_sq_ft' => 40]);
    }

    /** Operations fails these items (stage => item keys) and returns the ticket. */
    private function reject(DesignTask $task, array $failed): DesignTask
    {
        $review = app(SubmissionReviewService::class);
        $review->startReview($task->fresh(), $this->ops, null, null);
        foreach (ReviewChecklist::STAGES as $stage => $def) {
            $bad = $failed[$stage] ?? [];
            $review->completeStage($task->fresh(), $this->ops, $stage, collect($def['items'])->map(fn ($l, $k) => in_array($k, $bad, true) ? 'failed' : 'passed')->all(),
                ReviewChecklist::reasonsForFailed($stage, $bad), $bad === [] ? null : "Fix the {$stage}.");
        }
        $review->sendCorrectionRequest($task->fresh(), $this->ops);

        return $task->fresh();
    }

    private function upload(DesignTask $task, string $name): void
    {
        $content = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=')."%{$name}\n";
        $key = '_uploads-staging/printing_file/'.Str::uuid().'.png';
        Storage::disk('spaces')->put($key, $content);
        $id = FileUpload::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->designer->id, 'design_task_id' => $task->id, 'purpose' => 'printing_file',
            'original_filename' => $name, 'size_bytes' => strlen($content), 'cloud_disk' => 'spaces', 'cloud_key' => $key,
            'multipart_upload_id' => 'x', 'part_size_bytes' => 5, 'status' => 'completed',
        ])->id;
        $this->tab($task)->set('uploadIds', (string) $id)->call('saveAttachments')->assertHasNoErrors();
    }

    private function tab(DesignTask $task)
    {
        return Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task->fresh()]);
    }

    /** The Operation Rework form on Progress Updates. */
    private function form(DesignTask $task)
    {
        return Livewire::actingAs($this->designer)->test(OperationRework::class, ['task' => $task->fresh()]);
    }

    /** The column of a Kanban a ticket is in; fails when it is in none or in more than one. */
    private function column(User $user, string $component, DesignTask $task): string
    {
        $html = Livewire::actingAs($user)->test($component)->html();
        $found = [];
        foreach (preg_split('/<section class="kanban-column status-/', $html) as $i => $part) {
            if ($i > 0 && str_contains($part, 'data-task-id="'.$task->id.'"')) {
                $found[] = preg_split('/[\s"]/', $part)[0];
            }
        }
        $this->assertCount(1, $found, 'The ticket must be in exactly one column.');
        $this->assertSame(1, substr_count($html, 'data-task-id="'.$task->id.'"'));

        return $found[0];
    }

    public function test_one_failed_item_goes_through_the_designer_bd_and_the_normal_handover(): void
    {
        $task = $this->reject($this->submitted(), ['content_verification' => ['text_spelling']]);
        $original = OperationsReviewItem::query()->whereHas('stage.cycle', fn ($q) => $q->where('design_task_id', $task->id))->orderBy('id')->get()->toArray();

        // Designer: its own column, the complete checklist, the failed item with the Operations remark.
        $this->assertSame('operational_rework', $this->column($this->designer, DesignerKanban::class, $task));
        $this->assertSame('operational_rework', $this->column($this->bd, BdKanban::class, $task));
        $html = $this->form($task)->assertSee('Operations Checklist')->assertSee('1 of 20 failed')->assertSee('Fix the content_verification.')->html();
        $this->assertSame(1, substr_count($html, 'data-status="failed"'));
        $this->assertSame(19, substr_count($html, 'data-status="passed"'));
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))->assertOk()->assertSee('operation-rework-label')->assertSee('Workflow Type')->assertSee('operation-rework-form')->assertDontSee('ppfUploadInput');
        $this->assertStringContainsString('tab=eod', TaskNotificationUrlResolver::forNotificationData($this->designer, ['category' => 'status', 'to_status' => 'operations_correction_requested', 'task_id' => $task->id]));

        // Nothing is sent without the new creatives and the answer.
        $remark = OperationsCorrectionRemark::where('design_task_id', $task->id)->sole();
        $this->form($task)->call('submit')->assertHasErrors(['uploadIds', 'creatives', 'rework.'.$remark->id]);
        $ids = $this->newCreatives($task, ['fixed.png', 'fixed-side.cdr']);
        $this->form($task)->set('uploadIds', $ids)->set('creatives', 2)->call('submit')->assertHasErrors(['creatives', 'rework.'.$remark->id])->assertHasNoErrors('uploadIds');
        $this->assertSame(0, DesignTaskEodRecord::where('design_task_id', $task->id)->count());
        $this->assertSame('rework', $task->fresh()->status);

        $progress = app(DesignTaskProgressService::class)->completed($task);
        $this->form($task)->set('uploadIds', $ids)->set('creatives', 1)->set("rework.{$remark->id}.corrected", true)->set("rework.{$remark->id}.remark", 'Spelling corrected to Chennai.')
            ->set('note', 'New file attached.')->call('submit')->assertHasNoErrors()->assertRedirect();
        $task->refresh();

        // The new creatives are a Progress Update; overall progress and the printing files are untouched.
        $update = DesignTaskEodRecord::where('design_task_id', $task->id)->sole();
        $this->assertSame(['operation_rework', 1, 1, ['fixed.png', 'fixed-side.cdr']], [$update->update_type, (int) $update->completed_count, (int) $update->rework_count_snapshot, array_column($update->attachment_links, 'name')]);
        $this->assertSame($progress, app(DesignTaskProgressService::class)->completed($task));
        $this->assertSame(['print-v1.pdf'], array_column($task->printing_attachments, 'name'));
        $this->assertSame(['operation_rework_review', 'correction_required', 0], [$task->status, $task->operations_status, $task->operations_rework_count]);
        Notification::assertSentTo($this->bd, TaskStatusChangedNotification::class, fn ($n) => $n->toArray($this->bd)['to_status'] === 'operation_rework_submitted');
        $this->assertStringContainsString('tab=operation-rework', TaskNotificationUrlResolver::forNotificationData($this->bd, ['category' => 'status', 'to_status' => 'operation_rework_submitted', 'task_id' => $task->id]));

        // BD: its own column, both checklists; Operations still sees the job, with BD.
        $this->assertSame('operation_rework_review', $this->column($this->bd, BdKanban::class, $task));
        $this->assertSame('operation_rework_review', $this->column($this->designer, DesignerKanban::class, $task));
        $this->actingAs($this->bd)->get(route('bd.tasks.show', $task))->assertOk()
            ->assertSeeInOrder(['Operations Checklist', 'Fix the content_verification.', 'Designer Rework Checklist', 'Spelling corrected to Chennai.', 'New file attached.', 'fixed.png'])
            ->assertSee('bd-prepare-printing-file')->assertSee('Operation Rework #1')->assertSee('fixed-side.cdr');
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))->assertOk()->assertSee('designer-rework-with-bd');
        $this->actingAs($this->ops)->get(route('operations.submissions.show', $task->task_id))->assertOk();
        $row = collect(app(ReworkQueueService::class)->paginate($this->ops, [], 50, 1)->items())->map(fn ($c) => app(ReworkQueueService::class)->row($c))->firstWhere('task_id', $task->task_id);
        $this->assertSame('With BD', $row['status']['label']);

        // BD approves: Prepare Printing File with the label, and the verification starts again.
        $this->actingAs($this->bd)->post(route('bd.tasks.operation-rework.verify', $task))->assertRedirect();
        $task->refresh();
        $this->assertSame(['prepare_printing_file', 'correction_required'], [$task->status, $task->operations_status]);
        $this->assertSame('prepare_printing_file', $this->column($this->designer, DesignerKanban::class, $task));
        $this->assertStringContainsString('operation-rework-label', Livewire::actingAs($this->designer)->test(DesignerKanban::class)->html());
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))->assertOk()->assertSee('operation-rework-label')->assertSee('designer-rework-history')->assertSee('Verified by BD')->assertSee('Move to Operations');
        $this->actingAs($this->bd)->get(route('bd.tasks.show', $task))->assertOk()->assertSee('operation-rework-label')->assertDontSee('bd-prepare-printing-file');
        $this->assertSame(0, DesignerHandoverStage::where('design_task_id', $task->id)->count());

        // The final printing file, then the existing handover.
        $this->upload($task, 'final.png');
        try {
            app(OperationsHandoverService::class)->handover($task->fresh(), $this->designer, 'signage');
            $this->fail('Handed over without the new verification.');
        } catch (ValidationException) {
        }
        $this->completeHandoverChecklist($task, $this->designer->id);
        $this->tab($task)->call('ingestOcr', 'sheet.png', [['text' => '01 - 96 X 60 inch - Vinyl - Shop', 'conf' => 95]]);
        $this->settlePreviews($task);
        $this->tab($task)->call('moveToOperations')->assertHasNoErrors()->assertRedirect();
        $task->refresh();
        $this->assertSame(['completed', 'resubmitted', 1], [$task->status, $task->operations_status, $task->operations_rework_count]);
        $this->assertTrue($task->isOperationRework());
        $this->assertSame('completed', $this->column($this->designer, DesignerKanban::class, $task));
        $this->assertSame(['final.png'], collect(app(SubmissionOverview::class)->resubmission($task)['latest'])->pluck('name')->sort()->values()->all());
        $next = OperationsReviewCycle::where('design_task_id', $task->id)->orderByDesc('cycle_no')->first();
        $this->assertSame([2, 1, 'pending', 'New file attached.'], [$next->cycle_no, $next->rework_no, $next->status, $next->resubmission_note]);

        // Kept as they were: the Operations checklist, and the handover before the rework.
        $this->assertSame($original, OperationsReviewItem::query()->whereHas('stage.cycle', fn ($q) => $q->where('design_task_id', $task->id)->where('cycle_no', 1))->orderBy('id')->get()->toArray());
        $kept = OperationsReworkSubmission::where('design_task_id', $task->id)->sole();
        $this->assertSame([6, 20], [count($kept->previous_handover['stages']), $kept->previous_handover['ticked']]);
        $this->assertSame([$this->designer->id, $this->bd->id], [$kept->submitted_by, $kept->verified_by]);
        $this->assertSame(['operations_correction_requested', 'operation_rework_submitted', 'operation_rework_verified', 'operations_rework_resubmitted'],
            DesignTaskStatusHistory::where('design_task_id', $task->id)->whereColumn('from_status', '!=', 'to_status')->where('change_source', '!=', 'moved_to_operations')->orderBy('id')->pluck('change_source')->all());
        foreach ([[$this->designer, 'designer.tasks.show'], [$this->bd, 'bd.tasks.show'], [$this->user('admin'), 'admin.tasks.show']] as [$who, $route]) {
            $this->actingAs($who)->get(route($route, $task))->assertOk()->assertSee('operation-rework-label')->assertSee('Spelling corrected to Chennai.');
        }
    }

    public function test_every_failed_item_is_shown_and_must_be_answered(): void
    {
        $task = $this->reject($this->submitted(), ['content_verification' => ['text_spelling', 'logos_brands'], 'artwork_quality_check' => ['colours']]);
        $ids = OperationsCorrectionRemark::where('design_task_id', $task->id)->orderBy('sequence')->pluck('id');
        $this->assertCount(3, $ids);

        $tab = $this->form($task)->set('uploadIds', $this->newCreatives($task))->set('creatives', 1)->assertSee('3 of 20 failed')->assertSee('Fix the content_verification.')->assertSee('Fix the artwork_quality_check.');
        $this->assertSame(3, substr_count($tab->html(), 'data-testid="orw-corrected"'));
        $tab->set("rework.{$ids[0]}.corrected", true)->set("rework.{$ids[1]}.corrected", true)->call('submit')
            ->assertHasErrors('rework.'.$ids[2])->assertHasNoErrors('rework.'.$ids[0]);
        $this->assertSame(0, OperationsReworkSubmission::where('design_task_id', $task->id)->count());

        $tab->set("rework.{$ids[2]}.corrected", true)->call('submit')->assertHasNoErrors();
        $html = $this->actingAs($this->bd)->get(route('bd.tasks.show', $task))->assertOk()->getContent();
        $this->assertSame([3, 3], [substr_count($html, 'data-status="failed"'), substr_count($html, 'data-answer="corrected"')]);
    }

    public function test_every_rework_round_is_kept(): void
    {
        $task = $this->submitted();
        foreach ([1 => 'text_spelling', 2 => 'text_spelling'] as $round => $item) {
            $this->reject($task, ['content_verification' => [$item]]);
            $this->finishRework($task->fresh(), "Note {$round}", fn ($t) => $this->upload($t, "round-{$round}.png"));
        }

        $task->refresh();
        $rounds = app(OperationsReworkRecord::class)->rounds($task);
        $this->assertSame(['Rework 2', 'Rework 1'], array_column($rounds, 'label'));
        $this->assertSame(['Note 2', 'Note 1'], array_map(fn ($r) => $r['submission']['remarks'], $rounds));
        $this->assertSame([['new-creative.png'], ['new-creative.png']], array_map(fn ($r) => array_column($r['submission']['files'], 'name'), $rounds));
        $this->assertSame(['resubmitted', 2, 3], [$task->operations_status, $task->operations_rework_count, OperationsReviewCycle::where('design_task_id', $task->id)->count()]);
        $this->assertSame(['print-v1.pdf', 'round-1.png', 'round-2.png'], array_column($task->printing_attachments, 'name'));
        $this->actingAs($this->bd)->get(route('bd.tasks.show', $task))->assertOk()->assertSeeInOrder(['Operation Rework #1', 'Operation Rework #2'])->assertSeeInOrder(['Note 2', 'Note 1']);
    }

    public function test_bd_can_send_the_rework_back_and_every_submission_is_kept(): void
    {
        $task = $this->reject($this->submitted(), ['content_verification' => ['text_spelling']]);
        $return = route('bd.tasks.operation-rework.return', $task);
        $this->actingAs($this->bd)->post($return, ['return_reason' => 'Too early'])->assertSessionHasErrors('rework_review');

        $this->submitRework($task->fresh(), 'First note', ['first-try.png']);
        foreach ([$this->designer, $this->ops, $this->user('bd')] as $other) {
            $this->actingAs($other)->post($return, ['return_reason' => 'No'])->assertForbidden();
        }
        $this->actingAs($this->bd)->post($return, ['return_reason' => '  '])->assertSessionHasErrors('return_reason');
        $this->assertSame('operation_rework_review', $task->fresh()->status);
        $this->actingAs($this->bd)->get(route('bd.tasks.show', $task))->assertOk()->assertSee('Send back to Designer');

        $this->actingAs($this->bd)->post($return, ['return_reason' => 'Phone number is still wrong.'])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($this->bd)->post($return, ['return_reason' => 'Again'])->assertSessionHasErrors('rework_review');
        $task->refresh();
        $this->assertSame(['rework', 'correction_required', 0], [$task->status, $task->operations_status, $task->operations_rework_count]);
        $this->assertSame('operational_rework', $this->column($this->designer, DesignerKanban::class, $task));
        $this->assertSame('operational_rework', $this->column($this->bd, BdKanban::class, $task));
        Notification::assertSentTo($this->designer, TaskStatusChangedNotification::class, fn ($n) => $n->toArray($this->designer)['to_status'] === 'operation_rework_returned' && str_contains($n->toArray($this->designer)['message'], 'Phone number is still wrong.'));
        $this->assertStringContainsString('tab=eod', TaskNotificationUrlResolver::forNotificationData($this->designer, ['category' => 'status', 'to_status' => 'operation_rework_returned', 'task_id' => $task->id]));
        $this->actingAs($this->bd)->get(route('bd.tasks.show', $task))->assertOk()->assertSee('Sent back to Designer')->assertDontSee('bd-prepare-printing-file');

        // The Designer sees why, keeps the remarks, and needs new creatives and a new tick.
        $remark = OperationsCorrectionRemark::where('design_task_id', $task->id)->sole();
        $this->form($task)->assertSee('Phone number is still wrong.')->assertSet("rework.{$remark->id}.remark", 'Corrected.')->assertSet('note', 'First note')
            ->call('submit')->assertHasErrors(['uploadIds', 'rework.'.$remark->id]);
        $this->submitRework($task->fresh(), 'Second note', ['second-try.png']);

        $this->actingAs($this->bd)->get(route('bd.tasks.show', $task))->assertOk()
            ->assertSeeInOrder(['Second note', 'second-try.png', 'Sent back by BD', 'Phone number is still wrong.', 'First note', 'first-try.png']);
        $this->actingAs($this->bd)->post(route('bd.tasks.operation-rework.verify', $task))->assertSessionHasNoErrors();
        $this->upload($task, 'print-v2.png');
        $task = $this->handOverAgain($task->fresh());

        $this->assertSame(['resubmitted', 1], [$task->operations_status, $task->operations_rework_count]);
        $round = app(OperationsReworkRecord::class)->rounds($task)[0];
        $this->assertSame(['Second note', ['First note'], ['first-try.png']], [$round['submission']['remarks'], array_column($round['returned'], 'remarks'), array_column($round['returned'][0]['files'], 'name')]);
        $this->assertSame([1, 2], OperationsReworkSubmission::where('design_task_id', $task->id)->orderBy('attempt')->pluck('attempt')->all());
        $this->assertSame(['print-v2.png'], array_column(app(SubmissionOverview::class)->resubmission($task)['latest'], 'name'));
        $this->assertSame('Second note', OperationsReviewCycle::where('design_task_id', $task->id)->orderByDesc('cycle_no')->first()->resubmission_note);
        $this->actingAs($this->user('admin'))->get(route('admin.tasks.show', $task))->assertOk()->assertSee('Phone number is still wrong.');
    }

    public function test_only_the_right_people_can_act_and_only_once(): void
    {
        $task = $this->reject($this->submitted(), ['content_verification' => ['text_spelling']]);
        $service = app(OperationsReworkService::class);

        // BD cannot approve before the Designer submitted; the Designer cannot skip BD.
        $this->actingAs($this->bd)->post(route('bd.tasks.operation-rework.verify', $task))->assertSessionHasErrors('rework_review');
        $this->refused(fn () => app(OperationsHandoverService::class)->handover($task->fresh(), $this->designer, 'signage'), ValidationException::class);
        $this->refused(fn () => $service->submitForReview($task->fresh(), $this->user('designer'), [], null, null, 1), AuthorizationException::class);

        // The Operations Head holds the job: nothing moves.
        $task->update(['head_control' => 'hold']);
        $this->refused(fn () => $this->submitRework($task->fresh()), ValidationException::class);
        $task->update(['head_control' => null]);

        $this->submitRework($task->fresh());
        $this->refused(fn () => $this->submitRework($task->fresh()), ValidationException::class);
        $this->assertSame(1, OperationsReworkSubmission::where('design_task_id', $task->id)->count());

        // While BD has it, the Designer cannot upload printing files or change it, and other users cannot approve it.
        $this->tab($task)->assertForbidden();
        foreach ([$this->designer, $this->ops, $this->user('bd')] as $other) {
            $this->actingAs($other)->post(route('bd.tasks.operation-rework.verify', $task))->assertForbidden();
        }
        $this->actingAs($this->bd)->post(route('bd.tasks.operation-rework.verify', $task))->assertSessionHasNoErrors();
        $this->actingAs($this->bd)->post(route('bd.tasks.operation-rework.verify', $task))->assertSessionHasErrors('rework_review');
        $this->assertSame(1, DesignTaskStatusHistory::where('design_task_id', $task->id)->where('change_source', 'operation_rework_verified')->count());
    }

    private function refused(callable $act, string $exception): void
    {
        try {
            $act();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);

            return;
        }
        $this->fail('This should have been refused.');
    }

    public function test_the_voice_remark_plays_for_the_designer_and_the_bd_of_the_ticket_only(): void
    {
        $task = $this->reject($this->submitted(), ['content_verification' => ['text_spelling']]);
        Storage::disk('local')->put('operations/voice-remarks/x.webm', 'voice');
        $remark = OperationsCorrectionRemark::where('design_task_id', $task->id)->sole();
        $remark->update(['voice_path' => 'operations/voice-remarks/x.webm']);
        $url = route('tasks.operations-remarks.voice', [$task, $remark]);

        $this->form($task)->assertSeeHtml($url);
        $this->actingAs($this->designer)->get($url)->assertOk();
        $this->actingAs($this->bd)->get($url)->assertOk();
        $this->actingAs($this->user('designer'))->get($url)->assertForbidden();
        $this->actingAs($this->designer)->get(route('tasks.operations-remarks.voice', [$this->submitted(), $remark]))->assertNotFound();
    }

    public function test_the_preview_check_leaves_out_the_files_of_the_earlier_submission(): void
    {
        $names = fn (DesignTask $task) => array_column(app(PreviewMatchService::class)->report($task->fresh())['items'], 'label');
        $files = fn (DesignTask $task) => array_map(fn ($i) => $i['file']['version'], app(PreviewMatchService::class)->report($task->fresh())['items']);
        $task = $this->submitted();
        $task->update(['printing_attachments' => [['name' => 'sheet.png'] + $task->printing_attachments[0]]]);
        $this->assertSame(['sheet.png'], $names($task));

        $this->submitRework($this->reject($task, ['content_verification' => ['text_spelling']]));
        app(OperationsReworkService::class)->moveToPreparePrintingFile($task->fresh(), $this->bd);
        $this->upload($task, 'sheet.png'); // the same name again, as Version 2
        $this->assertSame([2], $files($task));

        $this->handOverAgain($task->fresh());
        $this->assertSame([2], $files($task), 'Also after the handover.');
    }

    public function test_a_normal_ticket_is_unaffected(): void
    {
        $task = $this->submitted();

        $this->assertSame(['completed', 'received', 0], [$task->status, $task->operations_status, (int) $task->operations_rework_count]);
        $this->assertFalse($task->isOperationRework());
        $this->assertSame(6, DesignerHandoverStage::where('design_task_id', $task->id)->count());
        $this->assertSame(0, OperationsReworkSubmission::where('design_task_id', $task->id)->count() + OperationsReviewCycle::where('design_task_id', $task->id)->count());
        $this->assertSame('completed', $this->column($this->designer, DesignerKanban::class, $task));
        foreach ([[$this->designer, 'designer.tasks.show'], [$this->bd, 'bd.tasks.show']] as [$who, $route]) {
            $this->actingAs($who)->get(route($route, $task))->assertOk()->assertDontSee('operation-rework-label')->assertDontSee('Operation Rework');
        }
    }
}
