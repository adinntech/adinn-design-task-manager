<?php

namespace Tests\Feature\Operations;

use App\Livewire\Designer\PreparePrintingFile;
use App\Livewire\Operations\IncomingSubmissions;
use App\Livewire\Operations\SubmissionReview;
use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\FileUpload;
use App\Models\OperationsReviewCycle;
use App\Models\User;
use App\Services\Operations\OperationsReworkService;
use App\Services\Operations\PrintQueueService;
use App\Services\Operations\SubmissionOverview;
use App\Services\Operations\SubmissionReviewService;
use App\Support\Operations\ReviewChecklist;
use App\Services\OperationsHandoverService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\CompletesOperationRework;
use Tests\TestCase;

/**
 * Rework resubmission: the Designer replaces the files, the same job returns to Submission Job, the new
 * files are the active ones on Overview and the earlier files stay as history. Scratch DB only.
 */
class ResubmittedFilesTest extends TestCase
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

    private function upload(DesignTask $task, string $name, ?User $owner = null): int
    {
        $content = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=')."%{$name}\n";
        $key = '_uploads-staging/printing_file/'.Str::uuid().'.png';
        Storage::disk('spaces')->put($key, $content);

        return FileUpload::create([
            'uuid' => (string) Str::uuid(), 'user_id' => ($owner ?? $this->designer)->id, 'design_task_id' => $task->id, 'purpose' => 'printing_file',
            'original_filename' => $name, 'size_bytes' => strlen($content), 'cloud_disk' => 'spaces', 'cloud_key' => $key,
            'multipart_upload_id' => 'x', 'part_size_bytes' => 5, 'status' => 'completed',
        ])->id;
    }

    private function tab(DesignTask $task)
    {
        return Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task->fresh()]);
    }

    private function save(DesignTask $task, array $names): void
    {
        $this->tab($task)->set('uploadIds', implode(',', array_map(fn ($n) => $this->upload($task, $n), $names)))->call('saveAttachments')->assertHasNoErrors();
    }

    /** A job handed over with three files (through the real Designer tab). */
    private function submitted(): DesignTask
    {
        $task = DesignTask::create([
            'task_id' => 'DT-RF-'.Str::random(8), 'assigned_at' => now()->subDay(), 'assigned_by' => $this->bd->id, 'zoho_project_number' => 'ZP-TEST-001', 'task_name' => 'Resubmit board',
            'vertical' => 'signage', 'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => 'Acme',
            'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium', 'due_at' => now()->addDays(3),
            'designer_id' => $this->designer->id, 'total_creatives' => 1, 'status' => DesignTask::STATUS_PREPARE_PRINTING_FILE, 'requirements' => ['location' => 'Chennai', 'board_details' => [['name' => 'Main Board', 'width' => 8, 'height' => 5, 'unit' => 'feet', 'area' => 40]]],
        ]);
        $this->completeHandoverChecklist($task, $this->designer->id);
        $this->save($task, ['one.png', 'two.png', 'three.png']);
        $task->update(['wetransfer_links' => ['https://we.tl/t-fixture']]);
        $tab = $this->tab($task)->call('ingestOcr', 'sheet.png', [['text' => '01 - 96 X 60 inch - Vinyl - Shop', 'conf' => 95]]);
        $this->settlePreviews($task);
        $tab->call('moveToOperations')->assertHasNoErrors();

        return $task->fresh();
    }

    private function sendForRework(DesignTask $task, bool $approve = false): DesignTask
    {
        $review = app(SubmissionReviewService::class);
        $first = OperationsReviewCycle::where('design_task_id', $task->id)->count() < 2;
        $review->startReview($task->fresh(), $this->ops, $first ? 'in_house' : null, $first ? now()->addDays(4)->format('Y-m-d').'T15:00' : null);
        foreach (ReviewChecklist::STAGES as $stage => $def) {
            $bad = ! $approve && $stage === 'content_verification' ? ['text_spelling'] : [];
            $review->completeStage($task->fresh(), $this->ops, $stage,
                collect($def['items'])->map(fn ($l, $k) => in_array($k, $bad, true) ? 'failed' : 'passed')->all(),
                ReviewChecklist::reasonsForFailed($stage, $bad), $bad === [] ? null : 'Fix it.');
        }
        $approve
            ? $review->completeVerification($task->fresh(), $this->ops, now()->addDays(4)->format('Y-m-d').'T15:00')
            : $review->sendCorrectionRequest($task->fresh(), $this->ops);

        return $task->fresh();
    }

    private function names(array $files): array
    {
        return collect($files)->pluck('name')->sort()->values()->all();
    }

    public function test_corrected_files_replace_the_submission_and_earlier_files_stay_as_history(): void
    {
        $task = $this->submitted();
        $overview = app(SubmissionOverview::class);
        $this->assertNull($overview->resubmission($task));
        $printId = $task->print_id;
        $original = $task->printing_attachments;
        $this->assertCount(3, $original);
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id])->assertSee('one.png')->assertDontSee('Designer Resubmitted Files')->assertSeeHtml('data-testid="rp-no-rework"');

        $task = $this->sendForRework($task);
        $this->assertSame(['rework', 'correction_required'], [$task->status, $task->operations_status]);

        // The printing files wait until BD approved the new creatives.
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))->assertOk()->assertSee('operation-rework-form')->assertDontSee('ppfUploadInput');
        $this->tab($task)->assertForbidden();
        $this->submitRework($task->fresh(), 'Fixed.');
        app(OperationsReworkService::class)->moveToPreparePrintingFile($task->fresh(), $this->bd);

        // Removing keeps the record and the stored file, and is audited.
        $this->tab($task)->assertSee('Previous submission files')->call('removeAttachment', 0)->assertHasNoErrors()->assertSee('Removed from active submission')
            ->call('removeAttachment', 0)->call('removeAttachment', 1);
        $files = $task->fresh()->printing_attachments;
        $this->assertCount(3, $files);
        $this->assertSame([true, true, false], array_map(fn ($f) => isset($f['removed_at']), $files));
        $this->assertSame($this->designer->id, $files[0]['removed_by']);
        foreach ($original as $file) {
            Storage::disk('spaces')->assertExists($file['path']);
        }
        $this->assertSame(2, DesignTaskStatusHistory::where('design_task_id', $task->id)->where('change_source', 'printing_attachment_superseded')->count());

        // Without a corrected printing file it cannot be handed over.
        $this->completeHandoverChecklist($task->fresh(), $this->designer->id);
        try {
            app(OperationsHandoverService::class)->handover($task->fresh(), $this->designer, 'signage');
            $this->fail('Handed over without a corrected printing file.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('uploadIds', $e->errors());
        }

        // A corrected file is a draft for Operations until the Designer resubmits; a draft can still be deleted.
        $this->save($task, ['fixed-a.png', 'fixed-b.png', 'wrong.png']);
        $this->tab($task)->call('removeAttachment', 5);
        $this->assertCount(5, $task->fresh()->printing_attachments);
        $this->assertNotContains('fixed-a.png', $this->names($overview->creativeFiles($task->fresh())));

        $jobs = DesignTask::count();
        $this->handOverAgain($task->fresh());
        $task = $task->fresh();

        $this->assertSame($jobs, DesignTask::count());
        $this->assertSame([$printId, 'completed', 'resubmitted', 1], [$task->print_id, $task->status, $task->operations_status, $task->operations_rework_count]);
        $this->assertSame(1, DesignTask::where('print_id', $printId)->count());
        Livewire::actingAs($this->ops)->test(IncomingSubmissions::class)->set('search', $task->task_id)->assertSee($task->task_id);

        $cycle = OperationsReviewCycle::where('design_task_id', $task->id)->orderByDesc('cycle_no')->first();
        $this->assertSame([2, 1, $this->designer->id], [$cycle->cycle_no, $cycle->rework_no, $cycle->resubmitted_by]);

        $sections = $overview->resubmission($task);
        $this->assertSame(['fixed-a.png', 'fixed-b.png'], $this->names($sections['latest']));
        $this->assertSame(['Original Submission'], array_keys($sections['previous']));
        $this->assertSame(['one.png', 'three.png', 'two.png'], $this->names($sections['previous']['Original Submission']));

        $page = $this->actingAs($this->ops)->get(route('operations.submissions.show', $task->task_id))->assertOk();
        // Progress tab -> Rework Progress: the round with its resubmitted files and link, then the Original Submission (no copy on the Overview).
        $page->assertDontSee('Designer Resubmitted Files')
            ->assertSeeInOrder(['Rework Progress', 'Rework 1', 'Submission 1', 'Printing File', 'V2', 'fixed-a.png', 'fixed-b.png', 'https://we.tl/t-fixture', 'Original Submission', 'one.png', 'two.png', 'three.png', 'https://we.tl/t-fixture']);

        // New files and links can be opened; earlier files and links are plain text with nothing to click.
        $this->assertSame(['Original Submission' => ['https://we.tl/t-fixture']], $sections['previous_links']);
        $page->assertSeeHtml('data-testid="opsr-previous-link"')->assertSeeHtml('data-testid="opsr-new-link"')
            ->assertSee('Same link as before')
            ->assertSee($sections['latest'][0]['download_url'], false);
        foreach ($sections['previous']['Original Submission'] as $old) {
            $page->assertDontSee($old['download_url'], false);
        }

        // Every file still downloads its own content; other verticals and other roles are refused.
        $outsider = $this->user('operations', ['roadshow']);
        foreach ([...$sections['latest'], ...$sections['previous']['Original Submission']] as $file) {
            $this->assertStringContainsString('%'.$file['name'], $this->actingAs($this->ops)->get($file['download_url'])->assertOk()->streamedContent());
            $this->actingAs($outsider)->get($file['download_url'])->assertNotFound();
        }
        $this->actingAs($this->ops)->get(route('tasks.printing-attachments.download', [$task, 0]))->assertOk();

        // API: every submitted file with its version and which ones are active.
        $api = collect($this->actingAs($this->ops)->getJson('/api/v1/operations/submissions/'.$task->task_id)->assertOk()->json('data.files'));
        $this->assertSame(['fixed-a.png', 'fixed-b.png'], $this->names($api->where('is_active', true)->all()));
        $this->assertSame([1, 1, 1, 2, 2], $api->pluck('version')->all());

        // A second resubmission of the same correction is refused and writes nothing.
        try {
            app(OperationsReworkService::class)->submitForReview($task, $this->designer, [], null, null, 1);
            $this->fail('A duplicate resubmission was accepted.');
        } catch (ValidationException) {
        }
        $this->assertSame(2, OperationsReviewCycle::where('design_task_id', $task->id)->count());
    }

    public function test_a_second_rework_keeps_every_round_and_the_approval_uses_the_latest_files(): void
    {
        $task = $this->submitted();
        foreach (['v2.png', 'v3.png'] as $name) {
            $this->sendForRework($task);
            $this->finishRework($task->fresh(), null, fn ($t) => $this->save($t, [$name]));
        }

        $sections = app(SubmissionOverview::class)->resubmission($task->fresh());
        $this->assertSame(['v3.png'], $this->names($sections['latest']));
        $this->assertSame(['Rework 1', 'Original Submission'], array_keys($sections['previous']));

        // Rework Progress: two rounds, one failed item each, one resubmission each; resubmitting does not resolve.
        $rp = app(\App\Services\Operations\ReworkProgressService::class)->build($task->fresh(), [], $sections);
        $this->assertSame(['corrections' => 2, 'rounds' => 2, 'resubmitted' => 2, 'resolved' => 0], $rp['summary']);
        $this->assertSame([2, 1], array_column($rp['rounds'], 'round'), 'Latest round first.');
        $this->assertSame(['Resubmitted to Operations', 'Resubmitted to Operations'], array_column(array_column($rp['rounds'], 'status'), 'label'));
        $this->assertSame([[3, 'v3.png'], [2, 'v2.png']], array_map(fn ($r) => [$r['version'], $this->names($r['files'])[0]], $rp['rounds']));
        $this->assertSame(['addressed'], array_column($rp['rounds'][0]['corrections'], 'resolution'));
        $this->assertSame([1, 0, 1], [$rp['rounds'][0]['total'], $rp['rounds'][0]['resolved'], $rp['rounds'][0]['pending']]);
        $this->assertSame(['Stage 1 · Client Details & Content Verification', 'All text and spelling are correct', 'Fix it.'], [$rp['rounds'][0]['corrections'][0]['stage'], $rp['rounds'][0]['corrections'][0]['item'], $rp['rounds'][0]['corrections'][0]['remark']]);
        Livewire::actingAs($this->ops)->test(SubmissionReview::class, ['taskId' => $task->id, 'tab' => 'progress'])
            ->assertSeeHtml('data-testid="rp-total-rounds">2<')->assertSeeHtml('data-testid="rp-total-resubmitted">2<')->assertSeeHtml('data-testid="rp-total-resolved">0<')
            ->assertSeeInOrder(['Rework 2', 'All text and spelling are correct', 'Fix it.', 'Submission 1', 'V3', 'v3.png', 'Rework 1', 'Submission 1', 'V2', 'v2.png'])
            ->assertDontSee('Designer Resubmitted Files');
        $this->assertSame(2, \App\Models\OperationsCorrectionRemark::where('design_task_id', $task->id)->count(), 'Viewing creates nothing.');

        // Third correction: files of an older round are history and are not changed by Remove.
        $this->sendForRework($task);
        $this->submitRework($task->fresh());
        app(OperationsReworkService::class)->moveToPreparePrintingFile($task->fresh(), $this->bd);
        $before = $task->fresh()->printing_attachments;
        $this->tab($task)->call('removeAttachment', 0);
        $this->assertSame($before, $task->fresh()->printing_attachments);

        // Approved: only the newest files go on to Approved Jobs / printing.
        $this->save($task, ['v4.png']);
        $this->handOverAgain($task->fresh());
        $this->assertSame('approved', $this->sendForRework($task, approve: true)->operations_status);
        $this->assertSame(4, OperationsReviewCycle::where('design_task_id', $task->id)->orderByDesc('cycle_no')->value('approved_version'));
        $row = app(PrintQueueService::class)->inHouse($this->ops, ['search' => $task->task_id])[0];
        $this->assertSame(['v4.png'], $this->names(collect($row['files'])->all()));

        // Approved: the existing workflow resolves every correction.
        $rp = app(\App\Services\Operations\ReworkProgressService::class)->build($task->fresh(), [], app(SubmissionOverview::class)->resubmission($task->fresh()));
        $this->assertSame(['corrections' => 3, 'rounds' => 3, 'resubmitted' => 3, 'resolved' => 3], $rp['summary']);
        $this->assertSame(['Resolved', 'Resolved', 'Resolved'], array_column(array_column($rp['rounds'], 'status'), 'label'));
    }

    public function test_only_the_assigned_designer_with_their_own_valid_uploads_can_replace_files(): void
    {
        $task = $this->submitRework($this->sendForRework($this->submitted()));
        $task = app(OperationsReworkService::class)->moveToPreparePrintingFile($task, $this->bd);
        $other = $this->user('designer');

        Livewire::actingAs($other)->test(PreparePrintingFile::class, ['task' => $task])->assertForbidden();
        $this->tab($task)->set('uploadIds', (string) $this->upload($task, 'theirs.png', $other))->call('saveAttachments')->assertHasErrors('uploadIds');
        $this->tab($task)->set('uploadIds', (string) $this->upload($task, 'virus.exe'))->call('saveAttachments')->assertHasErrors('uploadIds');
        $this->assertCount(3, $task->fresh()->printing_attachments);
    }
}
