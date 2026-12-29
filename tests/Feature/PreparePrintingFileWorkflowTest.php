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
use App\Services\TaskNotificationUrlResolver;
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
    use \Tests\Concerns\CompletesHandoverChecklist;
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
        $task = DesignTask::create([
            'task_id' => 'DT-TEST-'.uniqid(), 'assigned_at' => now()->subDay(), 'assigned_by' => $this->bd->id,
            'zoho_project_number' => 'ZP-TEST-001', 'task_name' => 'Printing task', 'vertical' => 'roadshow', 'task_nature' => 'creative_adaptation_requirements',
            'party_type' => 'client', 'party_name' => 'Acme', 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $this->designer->id,
            'total_creatives' => 5, 'status' => $status, 'requirements' => ['sample_files' => ['uploads/sample/a.pdf'], 'creative_width' => '10', 'creative_height' => '4'],
        ]);
        $this->completeHandoverChecklist($task, $this->designer->id);

        return $task;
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

    /** The tab with valid Printing Details filled in (required for Move to Operations), unless $withPrintDetails is false. */
    private function tab(DesignTask $task, bool $withPrintDetails = true)
    {
        $tab = Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task]);

        if ($withPrintDetails) {
            $tab->call('ingestOcr', 'sheet.png', [['text' => '01 - 240 X 144 inch - Backlit Flex - Shop', 'conf' => 95]]);
            $this->settlePreviews($task);
        }

        return $tab;
    }

    private static function PNG(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    }

    private function upload(DesignTask $task, User $owner, string $purpose = 'printing_file', string $status = 'completed', string $name = 'hoarding-final.png', ?string $content = null): FileUpload
    {
        $content ??= self::PNG();
        $key = '_uploads-staging/'.$purpose.'/'.Str::uuid().'.bin';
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
        return [['roadshow', 'roadshow', 'Roadshow'], ['signage', 'signage', 'Signage'], ['outdoor', 'outdoor', 'Outdoor'], ['fixtures', 'fixtures', 'Fixtures'], ['events_activations', 'events', 'Events'], ['pop_offsets', 'pop_offsets', 'POP and Offsets'], ['media', 'media', 'Media']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('selectableTeams')]
    public function test_each_vertical_routes_to_its_own_team_and_displays_when_the_ticket_is_reopened(string $vertical, string $key, string $label): void
    {
        $task = $this->addHandoverFiles($this->prepared());
        $task->update(['vertical' => $vertical]);

        $this->tab($task->fresh())->assertSet('operationsTeam', $key)->call('moveToOperations')->assertHasNoErrors();

        $fresh = $task->fresh();
        $this->assertSame($key, $fresh->operations_team);
        $this->assertSame($label, $fresh->operations_team_label);
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))->assertOk()->assertSee($label);
    }

    public function test_legacy_combined_team_still_displays_but_cannot_be_selected(): void
    {
        $done = $this->addHandoverFiles($this->makeTask('completed'));
        $done->update(['operations_status' => 'received', 'operations_team' => 'roadshow_signage']);

        $this->actingAs($this->designer)->get(route('designer.tasks.show', $done))->assertOk()->assertSee('Roadshow and Signage');
        $this->actingAs($this->bd)->get(route('bd.tasks.show', $done))->assertOk()->assertSee('Roadshow and Signage');
        $this->assertSame('roadshow_signage', $done->fresh()->operations_team, 'Stored value is untouched.');

        $task = $this->addHandoverFiles($this->prepared());
        $task->update(['operations_team' => 'roadshow_signage']);

        $this->tab($task)->assertSet('operationsTeam', 'roadshow') // the retired team is not pre-selected; the ticket's vertical is
            ->set('operationsTeam', 'roadshow_signage')->call('moveToOperations')->assertHasNoErrors(); // the posted team is ignored: the vertical decides
        $this->assertSame('roadshow', $task->fresh()->operations_team);

        $this->expectException(ValidationException::class);
        app(OperationsHandoverService::class)->handover($task, $this->designer, 'roadshow_signage');
    }

    public function test_6_operations_team_is_required_and_must_be_in_the_list(): void
    {
        $task = $this->addHandoverFiles($this->prepared());

        // A vertical with a team of its own locks the team; Digital has none, so the Designer must pick a valid one.
        $digital = $this->addHandoverFiles($this->prepared());
        $digital->update(['vertical' => 'digital_inhouse']);
        $this->tab($digital->fresh())->set('operationsTeam', '')->call('moveToOperations')->assertHasErrors('operationsTeam');
        $this->tab($digital->fresh())->set('operationsTeam', 'made_up')->call('moveToOperations')->assertHasErrors('operationsTeam');
        $this->tab($digital->fresh())->set('operationsTeam', 'signage')->call('moveToOperations')->assertHasNoErrors();
        $this->assertSame('signage', $digital->fresh()->operations_team);

        // The service refuses a team that does not match the ticket's vertical.
        try {
            app(OperationsHandoverService::class)->handover($task, $this->designer, 'outdoor');
            $this->fail('A team that does not match the vertical was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('operationsTeam', $e->errors());
        }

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
        $task->update(['printing_attachments' => [['disk' => 'spaces', 'path' => 'fixtures/print-v1.png', 'name' => 'print-v1.png', 'size' => 2048, 'version' => 1]]]); // a file is saved, the link is wrong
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
            'multiple types below 350 MB' => [[['a.png', 100 * $mb], ['b.jpg', 120 * $mb], ['c.jpeg', 100 * $mb]], true],
            'multiple exactly 350 MB' => [[['a.png', 200 * $mb], ['b.jpg', 150 * $mb]], true],
            'multiple one byte over 350 MB' => [[['a.png', 200 * $mb], ['b.jpg', 150 * $mb + 1]], false],
            'two zips over 350 MB' => [[['a.zip', 300 * $mb], ['b.zip', 300 * $mb]], false],
            'large zip plus another file' => [[['a.zip', 400 * $mb], ['b.png', $mb]], false],
            'single zip below 6 GB' => [[['a.zip', 5 * $gb]], false],
            'pdf' => [[['a.pdf', $mb]], false],
            'psd' => [[['a.psd', $mb]], false],
            'cdr' => [[['a.cdr', $mb]], false],
            'gif' => [[['a.gif', $mb]], false],
            'uppercase jpg' => [[['A.JPG', $mb]], true],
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
        $existing = [['disk' => 'spaces', 'path' => 'x/old.png', 'name' => 'old.png', 'size' => 350 * 1024 * 1024]];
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
            'text named jpg' => $this->upload($task, $this->designer, name: 'x.jpg', content: 'just some text'),
            'png bytes named jpg' => $this->upload($task, $this->designer, name: 'x.jpg'),
            'real pdf' => $this->upload($task, $this->designer, name: 'x.pdf', content: "%PDF-1.4\n%test\n"),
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
            ->assertSee('hoarding-final.png')->assertSee('PNG')->assertSee('Download');

        $files = $task->fresh()->printing_attachments;
        $this->assertCount(1, $files);
        Storage::disk('spaces')->assertExists($files[0]['path']);
        $this->assertNotNull($upload->fresh()->consumed_at);
        $this->assertSame(['sample_files' => ['uploads/sample/a.pdf']], $task->fresh()->requirements, 'Original attachments preserved.');

        $url = route('tasks.printing-attachments.download', [$task, 0]);
        $this->actingAs($this->designer)->get($url)->assertOk()->assertDownload('hoarding-final.png');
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

        // The typed link and the finished upload have not been saved yet: the handover saves both. The new file has
        // to be compared with the Progress Update previews before the ticket moves.
        $tab = $this->tab($task)
            ->set('operationsTeam', 'roadshow')
            ->set('linkInput', 'https://we.tl/t-final')
            ->set('uploadIds', (string) $upload->id)
            ->call('moveToOperations')
            ->assertHasErrors('previewCheck');
        $this->assertSame('prepare_printing_file', $task->fresh()->status);
        $this->settlePreviews($task);
        $tab->call('moveToOperations')
            ->assertHasNoErrors()
            ->assertRedirect(route('designer.tasks.show', ['task' => $task, 'tab' => 'operations']));

        $fresh = $task->fresh();
        $this->assertSame($count, DesignTask::count(), 'No duplicate task record.');
        $this->assertSame($task->task_id, $fresh->task_id);
        $this->assertSame(['completed', 'received', 'roadshow'], [$fresh->status, $fresh->operations_status, $fresh->operations_team]);
        $this->assertSame($this->designer->id, (int) $fresh->operations_handed_over_by);
        $this->assertNotNull($fresh->operations_handed_over_at);
        $this->assertSame(['https://we.tl/t-final'], $fresh->wetransfer_links);
        $this->assertSame('hoarding-final.png', $fresh->printing_attachments[0]['name']);
        $this->assertSame((int) $task->assigned_by, (int) $fresh->assigned_by);
        $this->assertSame($task->requirements, $fresh->requirements);

        // Everything stays on the completed ticket, for both the Designer and the BD.
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))
            ->assertOk()->assertSee('Roadshow')->assertSee('https://we.tl/t-final')->assertSee('hoarding-final.png')->assertSee('a.pdf')->assertDontSee('Submit Link');
        $this->actingAs($this->bd)->get(route('bd.tasks.show', $task))
            ->assertOk()->assertSee('Roadshow')->assertSee('https://we.tl/t-final')->assertSee('hoarding-final.png');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_10_history_and_notifications(): void
    {
        $head = $this->makeUser('designer_head');
        $admin = $this->makeUser('admin');

        $task = $this->addHandoverFiles($this->prepared());

        Notification::assertSentTo([$this->designer, $head, $admin], TaskStatusChangedNotification::class,
            fn ($n, $channels, $user) => $n->toArray($user)['to_status'] === 'moved_to_prepare_printing_file');
        Notification::assertNotSentTo($this->operations, TaskStatusChangedNotification::class);

        app(OperationsHandoverService::class)->handover($task, $this->designer, 'roadshow');

        Notification::assertNotSentTo($this->operations, TaskStatusChangedNotification::class);
        Notification::assertSentTo([$this->bd, $head, $admin], TaskStatusChangedNotification::class,
            fn ($n, $channels, $user) => $n->toArray($user)['to_status'] === 'moved_to_operations' && str_contains($n->toArray($user)['message'], 'Roadshow'));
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
                app(OperationsHandoverService::class)->handover($task, $user, 'roadshow');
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
        $task = $this->addHandoverFiles($this->prepared());
        $service = app(OperationsHandoverService::class);

        $this->tab($task)->assertSeeHtml('wire:loading.attr="disabled" wire:target="startVerification"');

        $service->handover($task, $this->designer, 'roadshow');

        // $task is now a stale copy, exactly like a second request racing the first.
        try {
            $service->handover($task, $this->designer, 'roadshow');
            $this->fail('A second handover was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('handover', $e->errors());
        }

        $this->assertSame('roadshow', $task->fresh()->operations_team);
        $this->assertSame(1, DesignTaskStatusHistory::where('design_task_id', $task->id)->where('change_source', 'moved_to_operations')->count());

        foreach (['in_progress', 'waiting_confirmation', 'completed'] as $status) {
            try {
                $service->handover($this->makeTask($status), $this->designer, 'roadshow');
                $this->fail("Handover from {$status} was accepted.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('handover', $e->errors());
            }
        }

        // BD cannot send the same ticket into the stage again.
        $this->rate($task)->assertSessionHasErrors('status');
    }

    public function test_the_designer_has_no_print_type_material_or_sq_ft_fields(): void
    {
        $this->tab($this->prepared(), false)->assertDontSee('Material')->assertDontSee('Select Print Type')->assertDontSee('total of the table below')->assertSee('Print Details');
    }

    public function test_the_print_details_table_is_required_and_reported_with_the_team(): void
    {
        $task = $this->prepared();

        $this->tab($task, false)->set('operationsTeam', '')->call('moveToOperations')->assertHasErrors('detailRows');

        $fresh = $task->fresh();
        $this->assertSame('prepare_printing_file', $fresh->status);
        $this->assertNull($fresh->print_type);
    }

    public function test_print_type_and_sq_ft_come_from_the_ocr_table_at_handover(): void
    {
        $task = $this->addHandoverFiles($this->prepared());

        $tab = $this->tab($task, false)->call('ingestOcr', 'sheet.png', self::ocrLines());
        $this->settlePreviews($task);
        $tab->set('operationsTeam', 'roadshow')->call('moveToOperations')->assertHasNoErrors();

        $fresh = $task->fresh();
        $this->assertSame(['completed', 'received'], [$fresh->status, $fresh->operations_status]);
        $this->assertSame('UV Backlit Fabric, Vinyl - Eco Solvent w Matt Lamination', $fresh->print_type);
        $this->assertSame('25.75', (string) $fresh->print_sq_ft);
        $this->assertNull($fresh->print_material);
        $this->assertNull($fresh->requested_delivery_at);
        $this->assertCount(4, $fresh->print_detail_rows);
    }

    public function test_the_service_still_validates_details_for_callers_that_pass_them(): void
    {
        $task = $this->prepared();

        try {
            app(OperationsHandoverService::class)->handover($task, $this->designer, 'roadshow', ['print_type' => 'made_up', 'print_material' => '', 'print_sq_ft' => '0']);
            $this->fail('Handover accepted invalid printing details.');
        } catch (ValidationException $e) {
            $this->assertEqualsCanonicalizing(['printType', 'printMaterial', 'printSqFt'], array_keys($e->errors()));
        }
    }
    public function test_handover_without_printing_details_still_works_for_older_callers(): void
    {
        $task = $this->addHandoverFiles($this->prepared());

        app(OperationsHandoverService::class)->handover($task, $this->designer, 'roadshow');

        $fresh = $task->fresh();
        $this->assertSame('received', $fresh->operations_status);
        $this->assertNull($fresh->print_type);
        $this->assertNull($fresh->printMaterialAndArea());
    }

    public function test_operations_team_defaults_from_the_tickets_vertical(): void
    {
        foreach (['roadshow' => 'roadshow', 'signage' => 'signage', 'outdoor' => 'outdoor', 'fixtures' => 'fixtures', 'events_activations' => 'events', 'pop_offsets' => 'pop_offsets', 'media' => 'media', 'digital_inhouse' => ''] as $vertical => $team) {
            $task = $this->addHandoverFiles($this->prepared());
            $task->update(['vertical' => $vertical]);
            $this->tab($task->fresh(), false)->assertSet('operationsTeam', $team);
        }

        // A stale saved team never overrides the vertical; only Digital (no team of its own) keeps a saved choice.
        $task = $this->addHandoverFiles($this->prepared());
        $task->update(['operations_team' => 'fixtures']);
        $this->tab($task->fresh())->assertSet('operationsTeam', 'roadshow')->call('moveToOperations')->assertHasNoErrors();
        $this->assertSame('roadshow', $task->fresh()->operations_team);

        $digital = $this->addHandoverFiles($this->prepared());
        $digital->update(['vertical' => 'digital_inhouse', 'operations_team' => 'fixtures']);
        $this->tab($digital->fresh())->assertSet('operationsTeam', 'fixtures');
    }

    public function test_handover_shows_one_success_message_and_notifies_the_verticals_operations_users(): void
    {
        $roadshowOps = User::create(['name' => 'Roadshow Ops', 'email' => 'ppfops.rs.'.uniqid().'@example.test', 'password' => 'Password@123', 'role' => 'operations', 'is_active' => true, 'operation_verticals' => ['roadshow']]);
        $signageOps = User::create(['name' => 'Signage Ops', 'email' => 'ppfops.sg.'.uniqid().'@example.test', 'password' => 'Password@123', 'role' => 'operations', 'is_active' => true, 'operation_verticals' => ['signage']]);
        $inactiveOps = User::create(['name' => 'Idle Ops', 'email' => 'ppfops.in.'.uniqid().'@example.test', 'password' => 'Password@123', 'role' => 'operations', 'is_active' => false, 'operation_verticals' => ['roadshow']]);
        $task = $this->addHandoverFiles($this->prepared()); // vertical roadshow

        $this->tab($task)->call('moveToOperations')->assertHasNoErrors()
            ->assertRedirect(route('designer.tasks.show', ['task' => $task, 'tab' => 'operations']));

        // One success message, no extra popup.
        $this->assertNull(session('popup'));
        $message = session('success');
        $this->assertStringContainsString($task->task_id.' moved to Operations', $message);
        $this->assertStringContainsString('Roadshow Ops', $message);
        $this->assertStringNotContainsString('Signage Ops', $message);

        Notification::assertSentTo($roadshowOps, TaskStatusChangedNotification::class, function ($n) use ($roadshowOps, $task) {
            $data = $n->toArray($roadshowOps);

            return $data['title'] === 'New Incoming Submission' && $data['task_id'] === $task->id
                && TaskNotificationUrlResolver::forNotificationData($roadshowOps, $data) === route('operations.submissions.show', ['printJobId' => $task->id]);
        });
        Notification::assertNotSentTo($signageOps, TaskStatusChangedNotification::class);
        Notification::assertNotSentTo($inactiveOps, TaskStatusChangedNotification::class);

        // The message shows once on the next page, then is gone.
        session()->flash('success', $message);
        session()->ageFlashData(); // as at the end of the Move to Operations request
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))
            ->assertOk()->assertSee($task->task_id.' moved to Operations')->assertDontSee('data-testid="app-popup"', false);
        $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))->assertDontSee($task->task_id.' moved to Operations');

        // The Operations user's bell link opens the submission, which they can see.
        $this->actingAs($roadshowOps)->get(route('operations.submissions.show', ['printJobId' => $task->id]))->assertOk()->assertSee($task->task_id);
        $this->actingAs($roadshowOps)->get(route('operations.submissions.index'))->assertOk()->assertSee('data-testid="app-toast"', false);
    }

    public function test_designer_is_told_when_no_operations_user_covers_the_vertical(): void
    {
        $task = $this->addHandoverFiles($this->prepared());
        $task->update(['vertical' => 'media']);

        $this->tab($task->fresh())->set('operationsTeam', 'outdoor')->call('moveToOperations')->assertHasNoErrors();

        $this->assertStringContainsString('No Operations user is assigned to this vertical yet', session('success'));
    }

    public function test_the_jobs_own_width_and_height_are_shown_read_only(): void
    {
        $task = $this->prepared(); // creative 10 x 4 ft from BD
        $this->tab($task)->assertSeeHtml('data-testid="ppf-size"')->assertSee('Board Details')->assertSeeHtml('value="10 ft"')->assertSeeHtml('value="4 ft"')
            ->assertDontSeeHtml('data-testid="ppf-size-width-input"')->assertSee('From the task details.')
            ->set('sizeRows', [['name' => 'X', 'width' => '99', 'height' => '99']])->call('saveSize')->assertHasNoErrors();
        $req = $task->fresh()->requirements;
        $this->assertSame(['10', '4'], [$req['creative_width'], $req['creative_height']]); // never changed here
        $this->assertArrayNotHasKey('board_details', $req);

        // BD's Board Details rows are shown row by row, read only.
        $task->update(['requirements' => ['board_details' => [['name' => 'Main Board', 'width' => 20.0, 'height' => 10.0, 'unit' => 'feet', 'area' => 200.0]]]]);
        $this->tab($task->fresh())->assertSeeHtml('value="Main Board"')->assertSeeHtml('value="20 ft"')->assertSeeHtml('value="10 ft"')->assertSeeHtml('value="200 sq. ft."');
    }

    public function test_a_job_without_a_size_needs_board_details_before_moving_to_operations(): void
    {
        $task = $this->addHandoverFiles($this->prepared());
        $task->update(['requirements' => ['sample_files' => ['uploads/sample/a.pdf']]]);

        $tab = $this->tab($task->fresh())->assertSeeHtml('data-testid="ppf-size-width-input"')->assertSee('Width (ft)')->assertSee('Height (ft)')->assertSee('This job has no Board Details.');
        $tab->call('moveToOperations')->assertHasErrors(['sizeRows']);
        $this->assertSame('prepare_printing_file', $task->fresh()->status);

        // A half-filled or wrong row is refused; nothing is saved.
        $tab->set('sizeRows', [['name' => 'Main', 'width' => 'abc', 'height' => '']])->call('saveSize')->assertHasErrors(['sizeRows']);
        $this->assertArrayNotHasKey('board_details', $task->fresh()->requirements);

        // Two rows (an empty third row is skipped), saved in BD's format, shown read only; the Operations Overview reads them.
        $tab->call('addSizeRow')->call('addSizeRow')
            ->set('sizeRows', [['name' => 'Main Board', 'width' => '12.50', 'height' => '6'], ['name' => '', 'width' => '3', 'height' => '2'], ['name' => '', 'width' => '', 'height' => '']])
            ->call('saveSize')->assertHasNoErrors()->assertSeeHtml('value="Main Board"')->assertSeeHtml('value="12.5 ft"')->assertSeeHtml('value="75 sq. ft."');
        $req = $task->fresh()->requirements;
        $this->assertSame([['name' => 'Main Board', 'width' => 12.5, 'height' => 6, 'unit' => 'feet', 'area' => 75], ['name' => '', 'width' => 3, 'height' => 2, 'unit' => 'feet', 'area' => 6]], $req['board_details']);
        $this->assertSame(['uploads/sample/a.pdf'], $req['sample_files']);
        $this->assertTrue(\App\Models\DesignTaskStatusHistory::query()->where('design_task_id', $task->id)->where('change_source', 'job_size_added')->exists());
        $this->assertStringContainsString('Main Board: 12.5 x 6 feet (75 sq. ft.)', (string) app(\App\Services\Operations\SubmissionOverview::class)->printingDimensions($task->fresh()));

        $tab->call('moveToOperations')->assertHasNoErrors();
        $this->assertSame('received', $task->fresh()->operations_status);
    }

    public function test_typed_board_details_are_saved_with_move_to_operations(): void
    {
        $task = $this->addHandoverFiles($this->prepared());
        $task->update(['requirements' => []]);
        $this->tab($task->fresh())->set('sizeRows', [['name' => '', 'width' => '20', 'height' => '10']])->call('moveToOperations')->assertHasNoErrors();
        $this->assertSame([200, 'received'], [$task->fresh()->requirements['board_details'][0]['area'], $task->fresh()->operations_status]);
    }

    public function test_move_to_operations_submits_at_once_when_all_six_stages_are_verified(): void
    {
        $task = $this->addHandoverFiles($this->prepared()); // all six stages verified (makeTask)

        // One click: no stepper, no confirmation popup; the job goes to the Operational Team.
        $this->tab($task)->call('startVerification')->assertHasNoErrors()->assertSet('verifying', false)
            ->assertRedirect(route('designer.tasks.show', ['task' => $task, 'tab' => 'operations']));
        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame('received', $task->operations_status);
        $this->assertNull(session('popup'));
        $this->assertSame(1, \App\Models\DesignTaskStatusHistory::query()->where('design_task_id', $task->id)->where('change_source', 'moved_to_operations')->count());

        // A second submission is refused under the row lock (see test_12_duplicate_and_out_of_order_handovers_are_rejected).
        try {
            app(\App\Services\OperationsHandoverService::class)->handover($task->fresh(), $this->designer, 'roadshow');
            $this->fail('A second handover must be refused.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('handover', $e->errors());
        }
        $this->assertSame(1, \App\Models\DesignTaskStatusHistory::query()->where('design_task_id', $task->id)->where('change_source', 'moved_to_operations')->count());
    }

    public function test_an_incomplete_stage_blocks_the_handover_and_is_named(): void
    {
        $task = $this->addHandoverFiles($this->prepared());
        \App\Models\DesignerHandoverStage::query()->where('design_task_id', $task->id)->where('stage_key', 'media_material')->update(['status' => \App\Models\DesignerHandoverStage::OPEN]);

        // Move to Operations opens the stepper at that stage; nothing is handed over.
        $this->tab($task->fresh())->call('startVerification')->assertHasNoErrors()->assertSet('verifying', true)->assertSet('stage', 'media_material');
        $this->assertSame('prepare_printing_file', $task->fresh()->status);

        // Submitting anyway names the stage.
        $tab = $this->tab($task->fresh())->call('moveToOperations')->assertHasErrors('handover');
        $this->assertStringContainsString('Stage 3 (Media & Material Verification) is not verified yet.', $tab->errors()->first('handover'));
        $this->assertNull($task->fresh()->operations_status);
    }

    public function test_a_wetransfer_link_and_a_printing_file_are_required_to_move_to_operations(): void
    {
        $task = $this->prepared();

        // Both missing: both reported at once, with the other fields, before the verification opens.
        $this->tab($task)->set('operationsTeam', 'roadshow')->call('startVerification')->assertHasErrors(['linkInput', 'uploadIds'])->assertSet('verifying', false);
        $this->tab($task)->set('operationsTeam', 'roadshow')->call('moveToOperations')->assertHasErrors(['linkInput', 'uploadIds']);

        // A link typed but not added yet counts (it is saved next); the file is still missing.
        $this->tab($task)->set('operationsTeam', 'roadshow')->set('linkInput', 'https://we.tl/t-typed')->call('moveToOperations')->assertHasErrors(['uploadIds'])->assertHasNoErrors(['linkInput']);
        $this->assertSame('prepare_printing_file', $task->fresh()->status);

        // The service refuses as well, whatever calls it.
        try {
            app(OperationsHandoverService::class)->handover($task->fresh(), $this->designer, 'roadshow');
            $this->fail('Handed over without a link and a file.');
        } catch (ValidationException $e) {
            $this->assertSame(['linkInput', 'uploadIds', 'handover'], array_keys($e->errors()));
        }
        $task->update(['wetransfer_links' => ['https://we.tl/t-only-link']]);
        try {
            app(OperationsHandoverService::class)->handover($task->fresh(), $this->designer, 'roadshow');
            $this->fail('Handed over without a file.');
        } catch (ValidationException $e) {
            $this->assertSame(['uploadIds', 'handover'], array_keys($e->errors()));
        }
        $this->assertSame('prepare_printing_file', $task->fresh()->status);

        // With both, the handover goes through.
        $this->addHandoverFiles($task->fresh());
        $this->tab($task->fresh())->set('operationsTeam', 'roadshow')->call('moveToOperations')->assertHasNoErrors();
        $this->assertSame(['completed', 'received'], [$task->fresh()->status, $task->fresh()->operations_status]);
    }

    public function test_a_ticket_without_a_project_number_cannot_move_to_operations_until_the_designer_fills_it(): void
    {
        $task = $this->prepared();
        $this->addHandoverFiles($task->fresh());
        $task->update(['zoho_project_number' => null]);

        // The Operations tab asks for it (required); BD's number would be shown read-only instead.
        $this->tab($task->fresh())->assertSeeHtml('data-testid="ppf-project-input"')->assertDontSeeHtml('data-testid="ppf-project-number"');

        // Missing: reported before the verification opens, and Move to Operations is refused.
        $this->tab($task->fresh())->set('operationsTeam', 'roadshow')->call('startVerification')->assertHasErrors(['projectNumber'])->assertSet('verifying', false);
        $this->tab($task->fresh())->set('operationsTeam', 'roadshow')->call('moveToOperations')->assertHasErrors(['projectNumber']);
        $this->assertSame('prepare_printing_file', $task->fresh()->status);

        // The service refuses as well, whatever calls it.
        try {
            app(OperationsHandoverService::class)->handover($task->fresh(), $this->designer, 'roadshow');
            $this->fail('Handed over without a Project Number.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('projectNumber', $e->errors());
        }

        // Filled in by the Designer: saved on the ticket with a history row, then the handover goes through.
        $this->tab($task->fresh())->set('operationsTeam', 'roadshow')->set('projectNumber', '  ZP-4521 ')->call('moveToOperations')->assertHasNoErrors();
        $this->assertSame(['ZP-4521', 'completed', 'received'], [$task->fresh()->zoho_project_number, $task->fresh()->status, $task->fresh()->operations_status]);
        $this->assertTrue(\App\Models\DesignTaskStatusHistory::where('design_task_id', $task->id)->where('change_source', 'project_number_added')->exists());
    }

    public function test_the_project_number_from_bd_is_shown_read_only_and_never_changed(): void
    {
        $task = $this->prepared();
        $this->tab($task->fresh())->assertSeeHtml('data-testid="ppf-project-number"')->assertDontSeeHtml('data-testid="ppf-project-input"')
            ->set('projectNumber', 'OTHER-1')->call('saveProjectNumber');
        $this->assertSame('ZP-TEST-001', $task->fresh()->zoho_project_number);
    }

    public function test_the_operations_tab_marks_link_and_attachments_as_required(): void
    {
        $html = $this->tab($this->prepared())->assertSee('At least one link is required.')->assertSee('At least one file is required.')->html();
        // Required star on Project Number, Printing Details, WeTransfer Link(s), Attachments and Operations Team.
        $this->assertSame(5, substr_count($html, '<span style="color:#b4232f" aria-hidden="true">*</span>'));
        foreach (['ppfLinksTitle', 'ppfFilesTitle'] as $id) {
            $title = \Illuminate\Support\Str::before(\Illuminate\Support\Str::after($html, 'id="'.$id.'"'), '</h3>');
            $this->assertStringContainsString('aria-hidden="true">*</span>', $title, $id);
        }
    }

    public function test_rework_is_split_into_bd_rework_and_operational_rework_on_the_designer_board(): void
    {
        $bdRework = $this->makeTask('rework');
        $opsRework = $this->makeTask('rework');
        $opsRework->update(['operations_status' => 'correction_required']);

        $board = Livewire::actingAs($this->designer)->test(DesignerKanban::class);
        $statuses = $board->viewData('statuses');
        $keys = array_keys($statuses);
        $this->assertSame(['BD Rework', 'Operation Rework'], [$statuses['rework'], $statuses['operational_rework']]);
        $this->assertSame(array_search('rework', $keys, true) + 1, array_search('operational_rework', $keys, true), 'Operation Rework follows BD Rework.');

        $html = $board->html();
        $column = fn (string $key) => \Illuminate\Support\Str::before(\Illuminate\Support\Str::after($html, 'data-kanban-list data-status="'.$key.'"'), '<section class="kanban-column');
        $this->assertStringContainsString($bdRework->task_id, $column('rework'));
        $this->assertStringNotContainsString($opsRework->task_id, $column('rework'));
        $this->assertStringContainsString($opsRework->task_id, $column('operational_rework'));
        $this->assertStringNotContainsString($bdRework->task_id, $column('operational_rework'));

        // Only the column differs: the status of both is still rework.
        $this->assertSame(['rework', 'rework'], [$bdRework->fresh()->status, $opsRework->fresh()->status]);
    }
    // ---- Print Details OCR table ---------------------------------------------------------------

    private static function ocrLines(): array
    {
        return [
            ['text' => 'UV Backlit Fabric', 'conf' => 95],
            ['text' => '01 - 38 X 12 inch - UV Backlit Fabric - Sellers Hypermarket', 'conf' => 93],
            ['text' => 'Qty: 1  Total: 3.17 sq.ft', 'conf' => 90],
            ['text' => 'Vinyl', 'conf' => 96],
            ['text' => '02 - 14 X 60 inch - Eco Solvent w Matt Lamination - Bawa Pharmacy', 'conf' => 91],
            ['text' => '03 - 21 X 36 inch - Eco Solvent w Matt Lamination - Sri Kanniga Pharmacy', 'conf' => 90],
            ['text' => '03 - 46 X 36 inch - Eco Solvent w Matt Lamination - Sri Kanniga Pharmacy', 'conf' => 60],
        ];
    }

    public function test_parser_extracts_rows_and_computes_square_feet_itself(): void
    {
        $rows = (new \App\Services\Printing\PrintDetailsParser)->parse(self::ocrLines(), 'sheet.png');

        $this->assertSame(['01', '02', '03', '03'], array_column($rows, 'sno'), 'Duplicate serial numbers are preserved.');
        $this->assertSame([3.17, 5.83, 5.25, 11.5], array_column($rows, 'sq_ft'));
        $this->assertSame('01 - 38 X 12 inch - UV Backlit Fabric - Sellers Hypermarket', $rows[0]['file_name']);
        $this->assertSame('UV Backlit Fabric', $rows[0]['print_type']);
        $this->assertSame('Vinyl - Eco Solvent w Matt Lamination', $rows[1]['print_type']);
        $this->assertTrue($rows[3]['low_confidence'], 'Low OCR confidence is flagged.');
        $this->assertFalse($rows[0]['low_confidence']);
    }

    public function test_parser_never_trusts_printed_square_feet_and_flags_unreadable_dimensions(): void
    {
        $rows = (new \App\Services\Printing\PrintDetailsParser)->parse([
            ['text' => 'Vinyl', 'conf' => 90],
            ['text' => '05 - 10 X 10 inch 999 sq.ft - Matt - Shop', 'conf' => 90],
            ['text' => '06 - 3S X l2 inch - Matt - Shop', 'conf' => 80],
        ]);

        $this->assertCount(2, $rows);
        $this->assertTrue($rows[1]['low_confidence']);
        $this->assertNull($rows[1]['sq_ft']);
        $this->assertSame([], (new \App\Services\Printing\PrintDetailsParser)->parse([['text' => 'random artwork text', 'conf' => 90]]));
    }

    public function test_ocr_rows_are_saved_totalled_restored_and_edits_recalculate(): void
    {
        $task = $this->prepared();

        $tab = $this->tab($task, false)->call('ingestOcr', 'sheet.png', self::ocrLines())->assertHasNoErrors()
            ->assertSet('detailRows.3.sq_ft', 11.5);

        $saved = $task->fresh()->print_detail_rows;
        $this->assertCount(4, $saved);
        $this->assertSame(25.75, (float) $task->fresh()->print_sq_ft);

        $tab->set('detailRows.1.width', '20')->assertSet('detailRows.1.sq_ft', 8.33);
        $this->assertSame(8.33, $task->fresh()->print_detail_rows[1]['sq_ft']);

        // Reopened: the table comes back from the database.
        $this->tab($task->fresh(), false)->assertSet('detailRows.0.sno', '01')->assertSeeHtml('Sellers Hypermarket')->assertSeeHtml('Grand total');

        // Re-reading the same file replaces its rows instead of duplicating them.
        $tab->call('ingestOcr', 'sheet.png', self::ocrLines());
        $this->assertCount(4, $task->fresh()->print_detail_rows);
    }

    public function test_incomplete_ocr_rows_block_the_handover_and_unreadable_images_report_an_error(): void
    {
        $task = $this->addHandoverFiles($this->prepared());

        $this->tab($task)->call('ingestOcr', 'bad.png', [['text' => '06 - 3S X l2 inch - Matt - Shop', 'conf' => 80]])
            ->set('operationsTeam', 'roadshow')->call('moveToOperations')->assertHasErrors('detailRows');
        $this->assertSame('prepare_printing_file', $task->fresh()->status);

        $this->tab($task)->call('ingestOcr', 'photo.png', [['text' => 'no captions here', 'conf' => 90]])
            ->assertSet('ocrFailed', true)->assertSee('no artwork captions were found');
    }

    /** The groups as rendered: [label, state, count] and the row inputs inside each. */
    private function groupsOf($tab): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$tab->html());
        $x = new \DOMXPath($dom);
        $text = fn ($q, $n) => trim((string) $x->query($q, $n)->item(0)?->textContent);

        return array_map(fn ($n) => [
            'name' => $text('.//*[contains(@class,"ppf-fg-name")]', $n), 'state' => $text('.//*[@data-testid="ppf-file-state"]', $n),
            'count' => $text('.//*[@data-testid="ppf-file-count"]', $n), 'message' => $text('.//*[@data-testid="ppf-ocr-message"]', $n),
            'rows' => array_map(fn ($i) => (int) explode('.', $i->getAttribute('wire:model.blur'))[1], iterator_to_array($x->query('.//input[@aria-label="S.No"]', $n))),
        ], iterator_to_array($x->query('//*[@data-testid="ppf-file-group"]')));
    }

    public function test_a_single_image_has_one_group_with_its_artwork_count(): void
    {
        $tab = $this->tab($this->prepared(), false);
        $this->assertSame([], $this->groupsOf($tab));

        $groups = $this->groupsOf($tab->call('ingestOcr', 'sheet.png', self::ocrLines())->assertDispatched('ppf-open-groups'));
        $this->assertCount(1, $groups);
        $this->assertSame(['sheet.png', '4 artworks', [0, 1, 2, 3]], [$groups[0]['name'], $groups[0]['count'], $groups[0]['rows']]);
    }

    public function test_each_image_keeps_its_own_rows_status_and_errors(): void
    {
        $task = $this->prepared();
        $tab = $this->tab($task, false)->call('beginOcr', ['a.png', 'b.png', 'photo.png', 'broken.png']);
        $this->assertSame(['Reading…'], array_values(array_unique(array_column($this->groupsOf($tab), 'state'))));

        $tab->call('ingestOcr', 'a.png', self::ocrLines())
            ->call('ingestOcr', 'b.png', [['text' => '01 - 12 X 12 inch - Vinyl - Shop B', 'conf' => 95]])
            ->call('ingestOcr', 'photo.png', [['text' => 'no captions here', 'conf' => 90]])
            ->call('reportOcrFailure', 'broken.png', 'Decode error.')
            ->call('addDetailRow');

        $groups = $this->groupsOf($tab);
        $this->assertSame(['a.png', 'b.png', 'photo.png', 'broken.png', 'Added manually'], array_column($groups, 'name'));
        $this->assertSame(['4 artworks', '1 artwork', '0 artworks', '0 artworks', '1 artwork'], array_column($groups, 'count'));
        $this->assertSame(['1 to check', 'Extracted', 'Not extracted', 'Not extracted', '1 to fix'], array_column($groups, 'state'));
        $this->assertSame([[0, 1, 2, 3], [4], [], [], [5]], array_column($groups, 'rows'));
        $this->assertStringContainsString('no artwork captions were found', $groups[2]['message']);
        $this->assertStringContainsString('Decode error.', $groups[3]['message']);

        // Editing and removing act on the row of the group on screen; the total covers every file.
        $tab->set('detailRows.5.file_name', 'Extra')->set('detailRows.5.print_type', 'Vinyl')->set('detailRows.5.width', '24')->set('detailRows.5.height', '12')->set('detailRows.4.width', '24');
        $this->assertSame(['b.png', 2.0, 'manual', 2.0], [$task->fresh()->print_detail_rows[4]['source'], (float) $task->fresh()->print_detail_rows[4]['sq_ft'], $task->fresh()->print_detail_rows[5]['source'], (float) $task->fresh()->print_detail_rows[5]['sq_ft']]);
        $this->assertSame(29.75, (float) $task->fresh()->print_sq_ft);

        // Reading one file again replaces only its rows; the other file and the manual row stay.
        $tab->call('ingestOcr', 'a.png', self::ocrLines());
        $this->assertEqualsCanonicalizing(['a.png', 'a.png', 'a.png', 'a.png', 'b.png', 'manual'], array_column($task->fresh()->print_detail_rows, 'source'));

        // Reopened: the groups come back from the saved rows.
        $this->assertEqualsCanonicalizing(['a.png', 'b.png', 'Added manually'], array_column($this->groupsOf($this->tab($task->fresh(), false)), 'name'));
    }

    public function test_clear_all_removes_the_rows_and_the_printing_files_but_keeps_the_links(): void
    {
        $task = $this->prepared();
        $task->update(['wetransfer_links' => ['https://we.tl/t-keep']]);
        $ids = [$this->upload($task, $this->designer, name: 'a.png')->id, $this->upload($task, $this->designer, name: 'b.png')->id];

        $tab = $this->tab($task)->set('uploadIds', implode(',', $ids))->call('saveAttachments')->assertHasNoErrors()
            ->call('reportOcrFailure', 'b.png', 'Decode error.')->assertSee('Clear all');
        $paths = array_column($task->fresh()->printing_attachments, 'path');
        $this->assertCount(2, $paths);

        $tab->call('clearAll')->assertHasNoErrors()->assertDispatched('ppf-cleared')->assertDontSeeHtml('data-testid="ppf-clear-all"');
        $this->assertSame([], $this->groupsOf($tab));
        $this->assertNull($task->fresh()->print_detail_rows);
        $this->assertNull($task->fresh()->printing_attachments);
        $this->assertSame(['https://we.tl/t-keep'], $task->fresh()->wetransfer_links);
        Storage::disk('spaces')->assertMissing($paths);
    }

    public function test_rows_to_fix_open_their_group_when_the_handover_is_refused(): void
    {
        $this->tab($this->addHandoverFiles($this->prepared()))->call('addDetailRow')->call('moveToOperations')
            ->assertHasErrors('detailRows')->assertDispatched('ppf-open-groups', groups: [substr(md5('manual'), 0, 12)]);
    }

    /** Boxed lines as the browser sends them: a red band, then captions side by side. */
    private static function boxedSheet(int $quantity): array
    {
        $line = fn ($text, $x0, $x1, $y0, $y1) => ['text' => $text, 'conf' => 90] + compact('x0', 'x1', 'y0', 'y1');

        return [
            $line('MDF CUTTING', 0, 730, 470, 490), $line('QTY : '.$quantity, 740, 2100, 470, 490),
            $line('05 - 41.5 X 28 Inch - MDF - MOKESH ELECTRICALS - ORD=042379', 100, 400, 800, 813),
            $line('07 - 40 X 54 Inch - MDF - SS Ibrahim Electricals - Ramanathapuram - ORD#042385', 420, 700, 800, 813),
            $line('NONLIT', 0, 730, 1470, 1490), $line('QTY : 1', 740, 2100, 1470, 1490),
            $line('05 - 96 X 36 Inch - Nonht - MOKESH ELECTRICALS - ORD+042382', 100, 900, 1900, 1960),
        ];
    }

    public function test_parser_takes_the_print_type_from_the_band_and_keeps_close_captions_apart(): void
    {
        $parser = new \App\Services\Printing\PrintDetailsParser;
        $rows = $parser->parse(self::boxedSheet(2), 'sheet.png');

        $this->assertSame(['MDF Cutting', 'MDF Cutting', 'Nonlit'], array_column($rows, 'print_type'));
        $this->assertSame([41.5, 40.0, 96.0], array_column($rows, 'width'));
        $this->assertSame('07 - 40 X 54 inch - MDF - SS Ibrahim Electricals - Ramanathapuram - ORD#042385', $rows[1]['file_name']);
        $this->assertStringEndsWith('ORD#042382', $rows[2]['file_name']);
        $this->assertSame(['MDF Cutting' => 2, 'Nonlit' => 1], $parser->quantities);
    }

    public function test_a_section_with_fewer_rows_than_its_quantity_is_reported(): void
    {
        $groups = $this->groupsOf($this->tab($this->prepared(), false)->call('ingestOcr', 'sheet.png', self::boxedSheet(6)));
        $this->assertSame('Compare count', $groups[0]['state']);
        $this->assertStringContainsString('"MDF Cutting" lists 6 on the sheet, but 2 row(s) were read', $groups[0]['message']);

        $this->assertSame('Extracted', $this->groupsOf($this->tab($this->prepared(), false)->call('ingestOcr', 'sheet.png', self::boxedSheet(2)))[0]['state']);
    }

    public function test_delivery_date_field_is_gone_for_the_designer(): void
    {
        $this->tab($this->prepared(), false)->assertDontSee('Requested Delivery')->assertSee('Print Details');
    }
}
