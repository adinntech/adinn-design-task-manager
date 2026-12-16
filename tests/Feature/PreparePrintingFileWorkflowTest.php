<?php

namespace Tests\Feature;

use App\Livewire\Bd\TaskKanban as BdKanban;
use App\Livewire\Designer\PreparePrintingFile;
use App\Livewire\Designer\TaskKanban as DesignerKanban;
use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\FileUpload;
use App\Models\User;
use App\Notifications\TaskStatusChangedNotification;
use App\Services\CloudMultipartUploadService;
use App\Services\DesignTaskProgressService;
use App\Services\OperationsHandoverService;
use App\Services\PrintingFileUploadPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * BD Review -> Prepare Printing File -> Operations. Runs against a scratch DB that already has
 * the schema (see CLAUDE.md "Testing").
 */
class PreparePrintingFileWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private User $bd;

    private User $designer;

    private User $operations;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        Notification::fake();
        Mail::fake();
        Storage::fake('spaces');

        $this->bd = $this->makeUser('bd');
        $this->designer = $this->makeUser('designer');
        $this->operations = $this->makeUser('operations');

        $this->partialMock(DesignTaskProgressService::class, fn ($m) => $m->shouldReceive('percentage')->andReturn(100));
    }

    private function makeUser(string $role): User
    {
        static $n = 0;
        $n++;

        return User::create(['name' => ucfirst($role).' '.$n, 'email' => "ppf{$role}{$n}@example.test", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    private function makeTask(string $status = 'waiting_confirmation'): DesignTask
    {
        return DesignTask::create([
            'task_id' => 'DT-TEST-'.uniqid(), 'assigned_at' => now()->subDay(), 'assigned_by' => $this->bd->id,
            'task_name' => 'Printing task', 'vertical' => 'roadshow', 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => 'Acme', 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id,
            'total_creatives' => 5, 'status' => $status, 'requirements' => ['sample_files' => ['uploads/sample/a.pdf']],
        ]);
    }

    private function rate(DesignTask $task, string $type = 'prepare_printing_file', ?User $as = null)
    {
        $stars = ['designer_attitude' => 5, 'design_satisfaction' => 5, 'rework_iteration' => 5, 'meeting_deadline' => 5, 'client_satisfaction' => 5];

        return $this->actingAs($as ?? $this->bd)->post(route('bd.tasks.complete-with-rating', $task), $stars + ['completion_type' => $type]);
    }

    private function prepared(): DesignTask
    {
        $task = $this->makeTask();
        $this->rate($task)->assertSessionHasNoErrors();

        return $task->fresh();
    }

    private function tab(DesignTask $task)
    {
        return Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task]);
    }

    private function upload(DesignTask $task, User $owner, string $purpose = 'printing_file', string $status = 'completed', string $name = 'hoarding-final.pdf', string $content = "%PDF-1.4\n%test\n"): FileUpload
    {
        $key = '_uploads-staging/'.$purpose.'/'.Str::uuid().'.zip';
        Storage::disk('spaces')->put($key, $content);

        return FileUpload::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $owner->id, 'design_task_id' => $task->id, 'purpose' => $purpose,
            'original_filename' => $name, 'size_bytes' => strlen($content), 'cloud_disk' => 'spaces', 'cloud_key' => $key,
            'multipart_upload_id' => 'x', 'part_size_bytes' => 5, 'status' => $status,
        ]);
    }

    public function test_1_bd_can_move_a_ticket_to_prepare_printing_file(): void
    {
        $task = $this->makeTask();
        $this->rate($task)->assertSessionHasNoErrors();

        $task->refresh();
        $this->assertSame('prepare_printing_file', $task->status);
        $this->assertNull($task->operations_status);
        $this->assertNull($task->operations_handed_over_at);
    }

    public function test_bd_cannot_skip_the_stage_by_posting_the_old_operations_value(): void
    {
        $task = $this->makeTask();
        $this->rate($task, 'operations')->assertSessionHasNoErrors();

        $this->assertSame('prepare_printing_file', $task->fresh()->status);
        $this->assertNull($task->fresh()->operations_status);
    }

    public function test_mobile_api_value_enters_the_same_stage(): void
    {
        $task = $this->makeTask();
        $this->actingAs($this->bd, 'sanctum')->postJson("/api/v1/bd/tasks/{$task->id}/complete", [
            'designer_attitude' => 5, 'design_satisfaction' => 5, 'rework_iteration' => 5, 'meeting_deadline' => 5, 'client_satisfaction' => 5,
            'completion_type' => 'prepare_printing_file',
        ])->assertOk()->assertJsonPath('task.status', 'prepare_printing_file');

        $this->assertNull($task->fresh()->operations_status);
    }

    public function test_bd_detail_page_offers_prepare_printing_file_instead_of_operations(): void
    {
        $this->actingAs($this->bd)->get(route('bd.tasks.show', $this->makeTask()))
            ->assertOk()
            ->assertSee('Move to Prepare Printing File')
            ->assertSee('Move to Completed')
            ->assertDontSee('Move to Operations');
    }

    public function test_move_to_completed_is_unchanged(): void
    {
        $task = $this->makeTask();
        $this->rate($task, 'completed')->assertSessionHasNoErrors();

        $this->assertSame('completed', $task->fresh()->status);
        $this->assertNull($task->fresh()->operations_status);
    }

    public function test_2_ticket_appears_in_the_prepare_printing_file_column_for_designer_and_bd(): void
    {
        $task = $this->prepared();

        foreach ([[$this->designer, DesignerKanban::class], [$this->bd, BdKanban::class]] as [$user, $class]) {
            $board = Livewire::actingAs($user)->test($class);
            $keys = array_keys($board->viewData('statuses'));
            $this->assertContains('prepare_printing_file', $keys);
            $this->assertLessThan(array_search('completed', $keys, true), array_search('prepare_printing_file', $keys, true));

            $cards = $board->viewData('tasks')->where('id', $task->id);
            $this->assertCount(1, $cards, $class);
            $this->assertSame('prepare_printing_file', $cards->first()->status);
            $board->assertSee('Prepare Printing File')->assertSee($task->task_id)->assertSee('Acme');
        }
    }

    public function test_another_designer_and_another_bd_do_not_see_the_ticket(): void
    {
        $task = $this->prepared();

        $this->assertFalse(Livewire::actingAs($this->makeUser('designer'))->test(DesignerKanban::class)->viewData('tasks')->contains('id', $task->id));
        $this->assertFalse(Livewire::actingAs($this->makeUser('bd'))->test(BdKanban::class)->viewData('tasks')->contains('id', $task->id));
    }

    public function test_4_printing_file_tab_shows_links_attachments_and_team_selection(): void
    {
        $task = $this->prepared();

        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))
            ->assertOk()
            ->assertSee('Printing File')
            ->assertSee('WeTransfer Link(s)')
            ->assertSee('Attachments')
            ->assertSee('Select Operations Team')
            ->assertSeeInOrder(['Roadshow', 'Signage', 'Outdoor', 'Fixtures', 'Events'])
            ->assertDontSee('Roadshow and Signage')
            ->assertSee('Cancel')
            ->assertSee('Move to Operations')
            ->assertDontSee('Submit Link');
    }

    public function test_only_printing_and_operations_stage_tickets_get_the_five_tab_layout(): void
    {
        $base = ['Overview', 'History'];
        $work = ['Overview', 'History', 'Progress Updates'];
        $five = ['Overview', 'History', 'Progress Updates', 'Ratings', 'Operations'];

        $cases = [
            ['assigned_tasks', null, $base],
            ['review_analysis', null, $base],
            ['need_clarification', null, $base],
            ['yet_to_start', null, $base],
            ['in_progress', null, $work],
            ['waiting_confirmation', null, $work],
            ['rework', null, $work],
            ['prepare_printing_file', null, $five],
            ['prepare_printing_file', 'received', $five], // older row: still one Operations tab, not two
            ['operations', 'received', $five],
            // Not the Operations stage: status and operations_status must both match.
            ['operations', null, $base],
            ['in_progress', 'received', [...$work, 'Operations']],
            ['completed', null, [...$work, 'Ratings']],
            ['completed', 'submitted', $five], // already had these five before this change
            ['completed', 'received', $five], // older row, same as before
        ];

        foreach ($cases as [$status, $operationsStatus, $expected]) {
            $task = $this->makeTask($status);
            $task->update(['operations_status' => $operationsStatus]);

            // A ?tab= in the URL must not influence which tabs the server renders.
            foreach ([[], ['tab' => 'operations'], ['tab' => 'ratings'], ['tab' => 'printing-file']] as $query) {
                $html = $this->actingAs($this->designer)->get(route('designer.tasks.show', ['task' => $task] + $query))->assertOk()->getContent();
                preg_match_all('#<button class="detail-tab"[^>]*@click="tab = \'[a-z-]+\'">([^<]+)</button>#', $html, $m);

                $this->assertSame($expected, $m[1], $status.' / '.($operationsStatus ?? 'null'));
            }
        }
    }

    public function test_5_email_fields_are_gone(): void
    {
        $html = $this->tab($this->prepared())->html();

        foreach (['>To<', '>CC<', 'Subject', 'Mail Body', 'Signature', 'Mail Attachments', 'Send Mail'] as $needle) {
            $this->assertStringNotContainsString($needle, $html);
        }
    }

    public static function selectableTeams(): array
    {
        return [['roadshow', 'Roadshow'], ['signage', 'Signage'], ['outdoor', 'Outdoor'], ['fixtures', 'Fixtures'], ['events', 'Events']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('selectableTeams')]
    public function test_each_team_can_be_selected_and_displays_when_the_ticket_is_reopened(string $key, string $label): void
    {
        $task = $this->prepared();

        $this->tab($task)->set('operationsTeam', $key)->call('moveToOperations')->assertHasNoErrors();

        $fresh = $task->fresh();
        $this->assertSame($key, $fresh->operations_team);
        $this->assertSame($label, $fresh->operations_team_label);
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))->assertOk()->assertSee($label);
    }

    public function test_legacy_combined_team_still_displays_but_cannot_be_selected(): void
    {
        $done = $this->makeTask('completed');
        $done->update(['operations_status' => 'received', 'operations_team' => 'roadshow_signage']);

        $this->actingAs($this->designer)->get(route('designer.tasks.show', $done))->assertOk()->assertSee('Roadshow and Signage');
        $this->actingAs($this->bd)->get(route('bd.tasks.show', $done))->assertOk()->assertSee('Roadshow and Signage');
        $this->assertSame('roadshow_signage', $done->fresh()->operations_team, 'Stored value is untouched.');

        $task = $this->prepared();
        $task->update(['operations_team' => 'roadshow_signage']);

        $this->tab($task)->assertSet('operationsTeam', '')
            ->set('operationsTeam', 'roadshow_signage')->call('moveToOperations')->assertHasErrors('operationsTeam');

        $this->expectException(ValidationException::class);
        app(OperationsHandoverService::class)->handover($task, $this->designer, 'roadshow_signage');
    }

    public function test_6_operations_team_is_required_and_must_be_in_the_list(): void
    {
        $task = $this->prepared();

        $this->tab($task)->call('moveToOperations')->assertHasErrors('operationsTeam');
        $this->tab($task)->set('operationsTeam', 'made_up')->call('moveToOperations')->assertHasErrors('operationsTeam');

        // And below the UI, in the service itself.
        foreach ([null, '', 'made_up'] as $team) {
            try {
                app(OperationsHandoverService::class)->handover($task, $this->designer, $team);
                $this->fail('Handover accepted team '.var_export($team, true));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('operationsTeam', $e->errors());
            }
        }

        $this->assertSame('prepare_printing_file', $task->fresh()->status);
    }

    public function test_7a_invalid_links_are_rejected(): void
    {
        $task = $this->prepared();

        foreach (['not a url', 'ftp://example.com/a', 'javascript:alert(1)', 'https://we.tl/ok nonsense'] as $bad) {
            $this->tab($task)->set('linkInput', $bad)->call('addLink')->assertHasErrors('linkInput');
        }

        // An invalid link still sitting in the input blocks the handover.
        $this->tab($task)->set('operationsTeam', 'outdoor')->set('linkInput', 'nope')->call('moveToOperations')->assertHasErrors('linkInput');

        $this->assertNull($task->fresh()->wetransfer_links);
        $this->assertSame('prepare_printing_file', $task->fresh()->status);
    }

    public function test_links_can_be_added_edited_and_removed(): void
    {
        $task = $this->prepared();

        $tab = $this->tab($task)
            ->set('linkInput', 'https://we.tl/t-one https://we.tl/t-two')->call('addLink')->assertHasNoErrors()
            ->assertSee('https://we.tl/t-one')->assertSee('https://we.tl/t-two');

        $tab->call('editLink', 0)->set('editingValue', 'bad')->call('updateLink')->assertHasErrors('editingValue');
        $tab->set('editingValue', 'https://we.tl/t-three')->call('updateLink')->assertHasNoErrors();
        $this->assertSame(['https://we.tl/t-three', 'https://we.tl/t-two'], $task->fresh()->wetransfer_links);

        $tab->call('removeLink', 1);
        $this->assertSame(['https://we.tl/t-three'], $task->fresh()->wetransfer_links);
    }

    public function test_7b_invalid_attachments_are_rejected(): void
    {
        $task = $this->prepared();

        $invalid = [
            'someone else\'s upload' => $this->upload($task, $this->makeUser('designer')),
            'another ticket\'s upload' => $this->upload($this->makeTask(), $this->designer),
            'wrong purpose' => $this->upload($task, $this->designer, 'comment'),
            'unfinished upload' => $this->upload($task, $this->designer, 'printing_file', 'uploading'),
        ];

        foreach ($invalid as $upload) {
            $this->tab($task)->set('uploadIds', (string) $upload->id)->call('saveAttachments')->assertHasErrors('uploadIds');
        }

        $this->assertNull($task->fresh()->printing_attachments);

        // Existing size / format rule applies to the new purpose.
        $this->expectException(ValidationException::class);
        app(CloudMultipartUploadService::class)->initiate($this->designer, $task, 'printing_file', 'huge.pdf', 2 * 1024 * 1024 * 1024);
    }

    public static function uploadSets(): array
    {
        $mb = 1024 * 1024;
        $gb = 1024 * $mb;

        return [
            'single png' => [[['a.png', 2 * $mb]], true],
            'multiple types below 350 MB' => [[['a.png', 100 * $mb], ['b.pdf', 120 * $mb], ['c.cdr', 100 * $mb]], true],
            'multiple exactly 350 MB' => [[['a.png', 200 * $mb], ['b.pdf', 150 * $mb]], true],
            'multiple one byte over 350 MB' => [[['a.png', 200 * $mb], ['b.pdf', 150 * $mb + 1]], false],
            'two zips over 350 MB' => [[['a.zip', 300 * $mb], ['b.zip', 300 * $mb]], false],
            'large zip plus another file' => [[['a.zip', 400 * $mb], ['b.png', $mb]], false],
            'single zip below 6 GB' => [[['a.zip', 5 * $gb]], true],
            'single zip exactly 6 GB' => [[['a.zip', 6 * $gb]], true],
            'zip over 6 GB' => [[['a.zip', 6 * $gb + 1]], false],
            'non-zip over 350 MB' => [[['a.pdf', 351 * $mb]], false],
            'executable' => [[['setup.exe', $mb]], false],
            'php script' => [[['shell.php', $mb]], false],
            'no extension' => [[['README', $mb]], false],
            'empty file' => [[['a.png', 0]], false],
            'twenty files' => [array_fill(0, 20, ['a.png', 1000]), true],
            'twenty one files' => [array_fill(0, 21, ['a.png', 1000]), false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('uploadSets')]
    public function test_upload_size_count_and_type_rules(array $files, bool $allowed): void
    {
        $set = array_map(fn ($f) => ['name' => $f[0], 'size' => $f[1]], $files);

        try {
            app(PrintingFileUploadPolicy::class)->assertSet($set);
            $this->assertTrue($allowed, 'Set was accepted.');
        } catch (ValidationException $e) {
            $this->assertFalse($allowed, $e->getMessage());
            $this->assertNotEmpty($e->errors()['file'][0]);
        }
    }

    public function test_upload_endpoint_rejects_bad_files_before_touching_storage(): void
    {
        $task = $this->prepared();

        foreach ([['setup.exe', 1000], ['big.pdf', 351 * 1024 * 1024], ['big.zip', 6 * 1024 * 1024 * 1024 + 1]] as [$name, $size]) {
            $this->actingAs($this->designer)->postJson(route('designer.uploads.initiate'), [
                'task_id' => $task->id, 'purpose' => 'printing_file', 'filename' => $name, 'size_bytes' => $size,
            ])->assertStatus(422)->assertJsonValidationErrors('file');
        }

        $this->assertSame(0, FileUpload::where('design_task_id', $task->id)->count());
    }

    public function test_save_counts_files_already_saved_toward_the_350_mb_limit(): void
    {
        $task = $this->prepared();
        $existing = [['disk' => 'spaces', 'path' => 'x/old.pdf', 'name' => 'old.pdf', 'size' => 350 * 1024 * 1024]];
        $task->update(['printing_attachments' => $existing]);
        $upload = $this->upload($task, $this->designer);

        $this->tab($task)->set('uploadIds', (string) $upload->id)->call('saveAttachments')
            ->assertHasErrors('uploadIds')->assertSee('350 MB');

        $this->assertEquals($existing, $task->fresh()->printing_attachments, 'Existing attachments untouched.');
        $this->assertNull($upload->fresh()->consumed_at);
    }

    public function test_save_checks_the_detected_mime_type_and_the_stored_size(): void
    {
        $task = $this->prepared();

        $bad = [
            'html named png' => $this->upload($task, $this->designer, name: 'x.png', content: '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>'),
            'text named pdf' => $this->upload($task, $this->designer, name: 'x.pdf', content: 'just some text'),
            'html named txt' => $this->upload($task, $this->designer, name: 'x.txt', content: '<!DOCTYPE html><html><body>hi</body></html>'),
            'size mismatch' => tap($this->upload($task, $this->designer))->update(['size_bytes' => 3]),
        ];

        foreach ($bad as $label => $upload) {
            $this->tab($task)->set('uploadIds', (string) $upload->id)->call('saveAttachments')->assertHasErrors('uploadIds');
            $this->assertNull($upload->fresh()->consumed_at, $label);
        }

        $this->assertNull($task->fresh()->printing_attachments);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        $good = $this->upload($task, $this->designer, name: 'proof.png', content: $png);
        $this->tab($task)->set('uploadIds', (string) $good->id)->call('saveAttachments')->assertHasNoErrors();
        $this->assertSame('proof.png', $task->fresh()->printing_attachments[0]['name']);
    }

    public function test_upload_endpoint_is_closed_outside_the_stage(): void
    {
        $task = $this->makeTask('in_progress');

        $this->actingAs($this->designer)->postJson(route('designer.uploads.initiate'), [
            'task_id' => $task->id, 'purpose' => 'printing_file', 'filename' => 'a.pdf', 'size_bytes' => 10,
        ])->assertForbidden();
    }

    public function test_attachments_are_saved_listed_downloadable_and_removable(): void
    {
        $task = $this->prepared();
        $upload = $this->upload($task, $this->designer);

        $tab = $this->tab($task)->set('uploadIds', (string) $upload->id)->call('saveAttachments')->assertHasNoErrors()
            ->assertSee('hoarding-final.pdf')->assertSee('PDF')->assertSee('Download');

        $files = $task->fresh()->printing_attachments;
        $this->assertCount(1, $files);
        Storage::disk('spaces')->assertExists($files[0]['path']);
        $this->assertNotNull($upload->fresh()->consumed_at);
        $this->assertSame(['sample_files' => ['uploads/sample/a.pdf']], $task->fresh()->requirements, 'Original attachments preserved.');

        $url = route('tasks.printing-attachments.download', [$task, 0]);
        $this->actingAs($this->designer)->get($url)->assertOk()->assertDownload('hoarding-final.pdf');
        $this->actingAs($this->bd)->get($url)->assertOk();
        $this->actingAs($this->operations)->get($url)->assertForbidden();
        $this->actingAs($this->makeUser('designer'))->get($url)->assertForbidden();

        $tab = $this->tab($task->fresh())->call('removeAttachment', 0);
        $this->assertNull($task->fresh()->printing_attachments);
        Storage::disk('spaces')->assertMissing($files[0]['path']);
    }

    public function test_8_cancel_does_not_hand_over_and_keeps_saved_information(): void
    {
        $task = $this->prepared();

        // Cancel is a plain link away from the page: no action is called.
        $this->tab($task)
            ->set('linkInput', 'https://we.tl/t-saved')->call('addLink')
            ->set('operationsTeam', 'outdoor')
            ->assertSeeHtml('href="'.route('designer.tasks.index').'">Cancel</a>');

        $this->actingAs($this->designer)->get(route('designer.tasks.index'))->assertOk();

        $fresh = $task->fresh();
        $this->assertSame('prepare_printing_file', $fresh->status);
        $this->assertNull($fresh->operations_status);
        $this->tab($fresh)->assertSee('https://we.tl/t-saved');
    }

    public function test_9_successful_handover_moves_the_same_ticket_with_all_details(): void
    {
        $task = $this->prepared();
        $count = DesignTask::count();
        $upload = $this->upload($task, $this->designer);

        // The typed link and the finished upload have not been saved yet: the handover saves both.
        $this->tab($task)
            ->set('operationsTeam', 'roadshow')
            ->set('linkInput', 'https://we.tl/t-final')
            ->set('uploadIds', (string) $upload->id)
            ->call('moveToOperations')
            ->assertHasNoErrors()
            ->assertRedirect(route('designer.tasks.show', ['task' => $task, 'tab' => 'operations']));

        $fresh = $task->fresh();
        $this->assertSame($count, DesignTask::count(), 'No duplicate task record.');
        $this->assertSame($task->task_id, $fresh->task_id);
        $this->assertSame(['completed', 'received', 'roadshow'], [$fresh->status, $fresh->operations_status, $fresh->operations_team]);
        $this->assertSame($this->designer->id, (int) $fresh->operations_handed_over_by);
        $this->assertNotNull($fresh->operations_handed_over_at);
        $this->assertSame(['https://we.tl/t-final'], $fresh->wetransfer_links);
        $this->assertSame('hoarding-final.pdf', $fresh->printing_attachments[0]['name']);
        $this->assertSame((int) $task->assigned_by, (int) $fresh->assigned_by);
        $this->assertSame($task->requirements, $fresh->requirements);

        // Everything stays on the completed ticket, for both the Designer and the BD.
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))
            ->assertOk()->assertSee('Roadshow')->assertSee('https://we.tl/t-final')->assertSee('hoarding-final.pdf')->assertSee('a.pdf')->assertDontSee('Submit Link');
        $this->actingAs($this->bd)->get(route('bd.tasks.show', $task))
            ->assertOk()->assertSee('Roadshow')->assertSee('https://we.tl/t-final')->assertSee('hoarding-final.pdf');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_10_history_and_notifications(): void
    {
        $head = $this->makeUser('designer_head');
        $admin = $this->makeUser('admin');

        $task = $this->prepared();

        Notification::assertSentTo([$this->designer, $head, $admin], TaskStatusChangedNotification::class,
            fn ($n, $channels, $user) => $n->toArray($user)['to_status'] === 'moved_to_prepare_printing_file');
        Notification::assertNotSentTo($this->operations, TaskStatusChangedNotification::class);

        app(OperationsHandoverService::class)->handover($task, $this->designer, 'fixtures');

        Notification::assertNotSentTo($this->operations, TaskStatusChangedNotification::class);
        Notification::assertSentTo([$this->bd, $head, $admin], TaskStatusChangedNotification::class,
            fn ($n, $channels, $user) => $n->toArray($user)['to_status'] === 'moved_to_operations' && str_contains($n->toArray($user)['message'], 'Fixtures'));
        Notification::assertNotSentTo($this->designer, TaskStatusChangedNotification::class,
            fn ($n, $channels, $user) => $n->toArray($user)['to_status'] === 'moved_to_operations');

        $rows = DesignTaskStatusHistory::where('design_task_id', $task->id)->orderBy('id')->get();
        $this->assertSame(['bd_move_to_prepare_printing_file', 'moved_to_operations'], $rows->pluck('change_source')->all());
        $this->assertSame(['waiting_confirmation', 'prepare_printing_file'], $rows->pluck('from_status')->all());
        $this->assertSame(['prepare_printing_file', 'completed'], $rows->pluck('to_status')->all());
        $this->assertSame([$this->bd->id, $this->designer->id], $rows->pluck('changed_by')->map(fn ($v) => (int) $v)->all());
    }

    public function test_11_unauthorized_users_cannot_perform_the_transitions(): void
    {
        $unreviewed = $this->makeTask();
        $this->rate($unreviewed, 'prepare_printing_file', $this->makeUser('bd'))->assertForbidden();
        $this->rate($unreviewed, 'prepare_printing_file', $this->designer)->assertForbidden();
        $this->assertSame('waiting_confirmation', $unreviewed->fresh()->status);

        $task = $this->prepared();

        foreach ([$this->makeUser('designer'), $this->bd, $this->operations, $this->makeUser('admin'), $this->makeUser('designer_head')] as $user) {
            Livewire::actingAs($user)->test(PreparePrintingFile::class, ['task' => $task])->assertForbidden();

            try {
                app(OperationsHandoverService::class)->handover($task, $user, 'outdoor');
                $this->fail($user->role.' was allowed to hand over.');
            } catch (AuthorizationException) {
            }
        }

        // A tab left open while the ticket is reassigned loses its rights.
        $open = $this->tab($task);
        $task->update(['designer_id' => $this->makeUser('designer')->id]);
        $open->set('operationsTeam', 'outdoor')->call('moveToOperations')->assertForbidden();

        $this->assertSame('prepare_printing_file', $task->fresh()->status);
    }

    public function test_12_duplicate_and_out_of_order_handovers_are_rejected(): void
    {
        $task = $this->prepared();
        $service = app(OperationsHandoverService::class);

        $this->tab($task)->assertSeeHtml('wire:loading.attr="disabled" wire:target="moveToOperations"');

        $service->handover($task, $this->designer, 'events');

        // $task is now a stale copy, exactly like a second request racing the first.
        try {
            $service->handover($task, $this->designer, 'outdoor');
            $this->fail('A second handover was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('handover', $e->errors());
        }

        $this->assertSame('events', $task->fresh()->operations_team);
        $this->assertSame(1, DesignTaskStatusHistory::where('design_task_id', $task->id)->where('change_source', 'moved_to_operations')->count());

        foreach (['in_progress', 'waiting_confirmation', 'completed'] as $status) {
            try {
                $service->handover($this->makeTask($status), $this->designer, 'outdoor');
                $this->fail("Handover from {$status} was accepted.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('handover', $e->errors());
            }
        }

        // BD cannot send the same ticket into the stage again.
        $this->rate($task)->assertSessionHasErrors('status');
    }
}
