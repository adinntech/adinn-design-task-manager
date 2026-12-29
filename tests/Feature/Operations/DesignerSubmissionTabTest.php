<?php

namespace Tests\Feature\Operations;

use App\Livewire\Designer\PreparePrintingFile;
use App\Models\DesignerHandoverItem;
use App\Models\DesignerHandoverStage;
use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\OperationsReviewCycle;
use App\Models\User;
use App\Services\Operations\DesignerSubmissionRecord;
use App\Support\Designer\HandoverChecklist;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\CompletesHandoverChecklist;
use Tests\TestCase;

/** The Designer's submission on the Operations tab of completed tasks. Runs against a scratch DB (see CLAUDE.md "Testing"). */
class DesignerSubmissionTabTest extends TestCase
{
    use CompletesHandoverChecklist, DatabaseTransactions;

    private User $bd;

    private User $designer;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");
        Notification::fake();
        Storage::fake('spaces');
        Storage::fake('local');
        [$this->bd, $this->designer, $this->admin] = array_map(fn ($role) => User::create([
            'name' => 'Tab '.$role, 'email' => uniqid($role).'@example.test', 'password' => 'Password@123', 'role' => $role, 'is_active' => true,
        ]), ['bd', 'designer', 'admin']);
    }

    private function task(array $values = []): DesignTask
    {
        return DesignTask::create($values + [
            'task_id' => 'DT-SUB-'.uniqid(), 'assigned_at' => now()->subDay(), 'assigned_by' => $this->bd->id, 'task_name' => 'Submission', 'vertical' => 'signage',
            'task_nature' => 'mockup', 'party_type' => 'client', 'party_name' => 'Acme Stores', 'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium',
            'due_at' => now()->addDay(), 'designer_id' => $this->designer->id, 'total_creatives' => 1, 'status' => DesignTask::STATUS_PREPARE_PRINTING_FILE,
            'requirements' => ['board_details' => [['name' => 'Main Board', 'width' => 8, 'height' => 5, 'unit' => 'feet', 'area' => 40]]], 'zoho_project_number' => 'ZP-777',
        ]);
    }

    /** What the page shows: option key => [answer, ticked]. */
    private function shown(string $html): array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html);
        $out = [];
        foreach ((new DOMXPath($dom))->query('//*[@data-testid="ops-submission"]//li[@data-option]') as $li) {
            $box = (new DOMXPath($dom))->query('.//*[@role="img"]', $li)->item(0)->getAttribute('aria-label');
            $out[$li->getAttribute('data-option')] = [$li->getAttribute('data-answer'), $box];
        }

        return $out;
    }

    /** The section of the submission, without the rest of the page. */
    private function section(string $html): string
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html);
        $node = (new DOMXPath($dom))->query('//*[@data-testid="ops-submission"]')->item(0);

        return $node ? $dom->saveHTML($node) : '';
    }

    public function test_everything_filled_in_on_the_real_form_is_shown_as_submitted(): void
    {
        $task = $this->addHandoverFiles($this->task());
        $form = Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task])
            ->call('ingestOcr', 'sheet-a.png', [['text' => '01 - 240 X 144 inch - Backlit Flex - Shop', 'conf' => 95]])
            ->call('ingestOcr', 'sheet-b.png', [['text' => '01 - 30 X 60 inch - Vinyl - Counter', 'conf' => 95]]);
        $this->settlePreviews($task);

        $form->call('startVerification')->assertHasNoErrors();
        foreach (HandoverChecklist::STAGES as $stage) {
            foreach (array_keys($stage['items']) as $item) {
                $form->set('checked.'.$item, true);
            }
            $form->call('saveVerification')->assertHasNoErrors();
        }
        $form->call('moveToOperations')->assertHasNoErrors()->assertRedirect();

        $task->refresh();
        $this->assertSame('completed', $task->status);
        $before = [$task->getAttributes(), DesignerHandoverItem::where('design_task_id', $task->id)->get()->toArray(), DesignTaskStatusHistory::where('design_task_id', $task->id)->count()];

        foreach ([[$this->designer, 'designer.tasks.show'], [$this->bd, 'bd.tasks.show'], [$this->admin, 'admin.tasks.show']] as [$user, $route]) {
            $html = $this->actingAs($user)->get(route($route, $task))->assertOk()->getContent();
            $shown = $this->shown($html);
            $labels = array_merge(...array_values(array_map(fn ($s) => $s['items'], HandoverChecklist::STAGES)));
            $this->assertSame(array_fill_keys(array_keys($labels), ['verified', 'Selected']), $shown, $route);

            $text = html_entity_decode(strip_tags($this->section($html)), ENT_QUOTES);
            foreach ([...array_column(HandoverChecklist::STAGES, 'label'), ...$labels] as $label) {
                $this->assertStringContainsString($label, $text);
            }
            foreach ([count($labels).' of '.count($labels).' selected', $task->operations_handed_over_at->format('d M Y, h:i A'), 'Tab designer', 'Signage', 'ZP-777', 'Acme Stores', 'sheet-a.png', 'sheet-b.png', 'Backlit Flex', 'Vinyl', '240', '144', '240.00', '12.50', '252.50', 'Settled by the test helper.', 'Accepted without a matching preview'] as $value) {
                $this->assertStringContainsString($value, $text, $route.': '.$value);
            }

            // Read-only, and the link and the printing file are still there.
            $this->assertDoesNotMatchRegularExpression('/<(input|textarea|select|button|form|a)\b/i', $this->section($html));
            $this->assertStringContainsString('https://we.tl/t-fixture', $html);
            $this->assertStringContainsString(route('tasks.printing-attachments.download', [$task, 0]), $html);
            $this->assertStringNotContainsString(route('tasks.wetransfer-links.store', $task), $html);
        }

        $task->refresh();
        $this->assertEquals($before, [$task->getAttributes(), DesignerHandoverItem::where('design_task_id', $task->id)->get()->toArray(), DesignTaskStatusHistory::where('design_task_id', $task->id)->count()], 'Looking changes nothing.');
    }

    public function test_unticked_and_unanswered_options_are_told_apart(): void
    {
        $task = $this->task(['status' => 'completed', 'operations_status' => 'received', 'operations_handed_over_at' => now(), 'operations_handed_over_by' => $this->designer->id]);
        DesignerHandoverStage::create(['design_task_id' => $task->id, 'stage_key' => 'size_dimension', 'status' => 'not_verified', 'visited_at' => now(), 'saved_at' => now(), 'saved_by' => $this->designer->id]);
        foreach (['width' => 'verified', 'height' => 'not_verified', 'retired_question' => 'verified'] as $item => $result) {
            DesignerHandoverItem::create(['design_task_id' => $task->id, 'stage_key' => 'size_dimension', 'item_key' => $item, 'result' => $result, 'checked_by' => $this->designer->id, 'checked_at' => now()]);
        }

        $html = $this->actingAs($this->designer)->get(route('designer.tasks.show', $task))->assertOk()->getContent();
        $shown = $this->shown($html);
        $this->assertSame([['verified', 'Selected'], ['not_verified', 'Not selected'], ['none', 'Not selected']], [$shown['width'], $shown['height'], $shown['units']]);
        $this->assertSame(['verified', 'Selected'], $shown['retired_question'], 'An option that left the form keeps its answer.');
        $this->assertCount(21, $shown); // 20 checklist items (3 removed from stages 3 and 5) + the retired one
        $this->assertStringContainsString('2 of 21 selected', $this->section($html));
    }

    public function test_older_tasks_without_the_newer_fields_say_so(): void
    {
        $bare = $this->task(['status' => 'completed', 'operations_status' => 'submitted', 'zoho_project_number' => null]);
        $older = $this->task(['status' => 'completed', 'operations_status' => 'received', 'operations_team' => 'roadshow_signage', 'operations_handed_over_at' => '2026-10-05 15:20:00', 'operations_handed_over_by' => $this->bd->id, 'print_material' => 'Star flex', 'print_sq_ft' => 120.5]);

        foreach ([[$this->designer, 'designer.tasks.show'], [$this->bd, 'bd.tasks.show'], [$this->admin, 'admin.tasks.show']] as [$user, $route]) {
            $html = $this->section($this->actingAs($user)->get(route($route, $bare))->assertOk()->getContent());
            $this->assertSame([], $this->shown($html), 'No answer is made up.');
            foreach (['Not recorded', 'No checklist answers are saved for this task', 'No print details are saved for this task'] as $text) {
                $this->assertStringContainsString($text, $html);
            }

            $html = $this->section($this->actingAs($user)->get(route($route, $older))->assertOk()->getContent());
            foreach (['05 Oct 2026, 03:20 PM', 'Roadshow and Signage', 'Tab designer', 'Moved By', 'Tab bd', 'Star flex', '120.5'] as $text) {
                $this->assertStringContainsString($text, $html);
            }
        }

        $open = $this->task();
        $this->assertStringNotContainsString('data-testid="ops-submission"', $this->actingAs($this->bd)->get(route('bd.tasks.show', $open))->assertOk()->getContent(), 'Nothing was submitted yet.');
    }

    public function test_long_answers_and_resubmissions_are_complete_and_escaped(): void
    {
        $task = $this->task(['status' => 'completed', 'operations_status' => 'resubmitted', 'operations_handed_over_at' => now(), 'operations_handed_over_by' => $this->designer->id]);
        $long = str_repeat('Very long answer ', 60).'<script>alert(1)</script> end';
        OperationsReviewCycle::create(['design_task_id' => $task->id, 'cycle_no' => 2, 'rework_no' => 1, 'status' => OperationsReviewCycle::STATUS_PENDING, 'resubmitted_by' => $this->designer->id, 'resubmitted_at' => now(), 'resubmission_note' => $long]);

        $html = $this->actingAs($this->bd)->get(route('bd.tasks.show', $task))->assertOk()->getContent();
        $this->assertStringContainsString(e($long), $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertSame('Rework 1', app(DesignerSubmissionRecord::class)->for($task)['resubmissions'][0]['label']);
    }
}
