<?php

namespace Tests\Feature;

use App\Livewire\Designer\PreparePrintingFile;
use App\Models\DesignTask;
use App\Models\DesignTaskEodRecord;
use App\Models\DesignTaskStatusHistory;
use App\Models\User;
use App\Services\OperationsHandoverService;
use App\Services\Printing\PreviewMatchService;
use App\Services\PrintingFilePreviewService;
use GdImage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\CompletesHandoverChecklist;
use Tests\TestCase;
use ZipArchive;

/** Printing files against Progress Update previews. Runs against a scratch DB that already has the schema (see CLAUDE.md "Testing"). */
class PreviewMatchTest extends TestCase
{
    use CompletesHandoverChecklist, DatabaseTransactions;

    private User $designer;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");
        Storage::fake('spaces');
        Storage::fake('local');
        $this->designer = $this->makeUser('designer');
    }

    private function makeUser(string $role): User
    {
        return User::create(['name' => 'Match '.$role, 'email' => uniqid($role).'@example.test', 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    /** A made-up artwork: the same seed always draws the same picture. */
    private function art(int $seed, int $w = 600, int $h = 400, ?string $text = null): GdImage
    {
        mt_srand($seed);
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, mt_rand(120, 250), mt_rand(120, 250), mt_rand(120, 250)));
        for ($i = 0; $i < 7; $i++) {
            $c = imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            [$x, $y, $a, $b] = [mt_rand(0, $w), mt_rand(0, $h), mt_rand((int) ($w / 8), (int) ($w / 2)), mt_rand((int) ($h / 8), (int) ($h / 2))];
            $i % 2 ? imagefilledrectangle($im, $x, $y, $x + $a, $y + $b, $c) : imagefilledellipse($im, $x, $y, $a, $b, $c);
        }
        if ($text !== null) {
            imagefilledrectangle($im, 0, (int) ($h * .4), (int) ($w * .5), (int) ($h * .6), 0xFFFFFF);
            $small = imagecreatetruecolor(9 * strlen($text), 16);
            imagefill($small, 0, 0, 0xFFFFFF);
            imagestring($small, 5, 0, 0, $text, 0);
            imagecopyresampled($im, $small, (int) ($w * .03), (int) ($h * .42), 0, 0, (int) ($w * .44), (int) ($h * .16), imagesx($small), 16);
        }

        return $im;
    }

    private function jpg(GdImage $im, int $quality = 90, float $scale = 1, int $turn = 0): string
    {
        if ($scale !== 1.0) {
            $im = imagescale($im, (int) (imagesx($im) * $scale));
        }
        ob_start();
        imagejpeg($turn ? imagerotate($im, $turn, 0) : $im, null, $quality);

        return (string) ob_get_clean();
    }

    /** @param array<string, string> $entries */
    private function zip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pvm');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /** @param array<string, string> $files */
    private function task(array $files, array $rows = []): DesignTask
    {
        $saved = [];
        foreach ($files as $name => $content) {
            Storage::disk('spaces')->put($path = 'printing-files/'.uniqid().'-'.$name, $content);
            $saved[] = ['disk' => 'spaces', 'path' => $path, 'name' => $name, 'size' => strlen($content), 'version' => 1];
        }

        return DesignTask::create([
            'task_id' => 'DT-PM-'.uniqid(), 'assigned_at' => now(), 'assigned_by' => $this->makeUser('bd')->id, 'zoho_project_number' => 'ZP-TEST-001', 'task_name' => 'Match', 'vertical' => 'signage',
            'task_nature' => 'mockup', 'party_type' => 'client', 'party_name' => 'Acme', 'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium',
            'due_at' => now()->addDay(), 'designer_id' => $this->designer->id, 'total_creatives' => 1, 'status' => DesignTask::STATUS_PREPARE_PRINTING_FILE,
            'requirements' => [], 'printing_attachments' => $saved, 'print_detail_rows' => $rows ?: null, 'wetransfer_links' => ['https://we.tl/t-x'],
        ]);
    }

    /** @param array<string, string|null> $files null: missing in storage */
    private function progress(DesignTask $task, array $files, string $at = 'now'): DesignTaskEodRecord
    {
        $saved = [];
        foreach ($files as $name => $content) {
            $saved[] = ['disk' => 'spaces', 'path' => $path = 'task-updation/'.uniqid().'-'.$name, 'name' => $name];
            $content === null ?: Storage::disk('spaces')->put($path, $content);
        }
        $first = array_shift($saved);

        return DesignTaskEodRecord::create([
            'design_task_id' => $task->id, 'designer_id' => $this->designer->id, 'update_type' => 'progress', 'completed_count' => 1, 'total_creatives_snapshot' => 1,
            'cumulative_completed' => 1, 'remaining_creatives' => 0, 'attachment_disk' => 'spaces', 'attachment_path' => $first['path'],
            'attachment_original_name' => $first['name'], 'extra_attachments' => $saved ?: null, 'submitted_at' => Carbon::parse($at),
        ]);
    }

    private function compared(DesignTask $task): array
    {
        $matches = app(PreviewMatchService::class);
        for ($i = 0; $i < 60 && $matches->advance($task->fresh(), 2)['pending'] > 0; $i++);

        return $matches->report($task->fresh());
    }

    /** A Print Details sheet with its rows: pictures in one line, each caption below its picture. @param list<GdImage> $arts */
    private function sheet(array $arts, array $sizes): array
    {
        $im = imagecreatetruecolor(1600, 700);
        imagefill($im, 0, 0, 0xFFFFFF);
        $rows = [];
        $column = 1600 / count($arts);
        foreach ($arts as $i => $art) {
            $scale = min(0.85 * $column / imagesx($art), 330 / imagesy($art));
            [$w, $h] = [(int) (imagesx($art) * $scale), (int) (imagesy($art) * $scale)];
            $center = $column * ($i + 0.5);
            imagecopyresampled($im, $art, (int) ($center - $w / 2), 440 - $h, 0, 0, $w, $h, imagesx($art), imagesy($art));
            $caption = sprintf('%02d - %s X %s inch - Vinyl - Shop %s', $i + 1, $sizes[$i][0], $sizes[$i][1], chr(65 + $i));
            imagestring($im, 3, (int) ($center - 3.5 * strlen($caption)), 450, $caption, 0);
            $rows[] = [
                'sno' => (string) ($i + 1), 'file_name' => $caption, 'print_type' => 'Vinyl', 'width' => $sizes[$i][0], 'height' => $sizes[$i][1], 'sq_ft' => 1.0, 'section' => 'Vinyl', 'source' => 'sheet.jpg',
                'low_confidence' => false, 'note' => '', 'box' => [($center - 3.5 * strlen($caption)) / 1600, ($center + 3.5 * strlen($caption)) / 1600, 452 / 700, 463 / 700],
            ];
        }

        return [$this->jpg($im), $rows];
    }

    public function test_the_same_picture_matches_whatever_its_name_size_quality_or_turn(): void
    {
        $task = $this->task(['a.jpg' => $this->jpg($this->art(1)), 'b.jpg' => $this->jpg($this->art(2, 1400, 900)), 'c.jpg' => $this->jpg($this->art(3, 500, 800)), 'd.jpg' => $this->jpg($this->art(4))]);
        $this->progress($task, [
            'one.jpg' => $this->jpg($this->art(1)), 'two.jpg' => $this->jpg($this->art(2, 1400, 900), 35, 0.4), 'three.jpg' => $this->jpg($this->art(3, 500, 800), 80, 1, 90), 'four.jpg' => $this->jpg($this->art(4), 20, 1.8),
        ]);

        $report = $this->compared($task);
        $this->assertSame(['one.jpg', 'two.jpg', 'three.jpg', 'four.jpg'], array_column(array_column($report['items'], 'candidate'), 'name'));
        $this->assertSame([4, 4, 0], [$report['counts']['total'], $report['counts']['matched'], $report['counts']['open']], json_encode($report['items']));
        app(PreviewMatchService::class)->assertSettled($task->fresh());
    }

    public function test_a_different_picture_with_a_similar_name_is_a_mismatch(): void
    {
        $task = $this->task(['front-board.jpg' => $this->jpg($this->art(5))]);
        $this->progress($task, ['front-board-final.jpg' => $this->jpg($this->art(6))]);

        $item = $this->compared($task)['items'][0];
        $this->assertSame(['mismatch', 'front-board.jpg', 'front-board-final.jpg', false], [$item['status'], $item['file_name'], $item['candidate']['name'], $item['resolved']]);
    }

    public function test_a_small_change_in_the_same_artwork_is_not_called_a_match(): void
    {
        $task = $this->task(['shop.jpg' => $this->jpg($this->art(7, 900, 600, 'MOKSH TRADERS'))]);
        $this->progress($task, ['shop.jpg' => $this->jpg($this->art(7, 900, 600, 'GAURAV AGENCY'))]);

        $this->assertSame('review', $this->compared($task)['items'][0]['status']);
    }

    public function test_a_missing_preview_is_reported_and_new_progress_updates_are_compared(): void
    {
        $task = $this->task(['a.jpg' => $this->jpg($this->art(8))]);
        $item = $this->compared($task)['items'][0];
        $this->assertSame(['missing', null], [$item['status'], $item['candidate']]);

        $this->progress($task, ['x.jpg' => $this->jpg($this->art(9))], '-2 hours');
        $this->assertSame('pending', app(PreviewMatchService::class)->report($task->fresh())['items'][0]['status']);
        $item = $this->compared($task)['items'][0];
        $this->assertSame(['missing', 'x.jpg'], [$item['status'], $item['candidate']['name']]);

        // An acknowledged gap is opened again by a new preview, which here is the right one.
        app(PreviewMatchService::class)->acknowledge($task->fresh(), $this->designer, [$item['key']], 'Client sent it by mail');
        $this->assertTrue(app(PreviewMatchService::class)->report($task->fresh())['items'][0]['resolved']);
        $this->progress($task, ['y.jpg' => $this->jpg($this->art(8), 60, 0.7)], '-1 hour');
        $item = $this->compared($task)['items'][0];
        $this->assertSame(['matched', 'y.jpg', null], [$item['status'], $item['candidate']['name'], $item['decision']]);
        $this->assertStringContainsString('Submission 2', $item['candidate']['reference']);
    }

    public function test_every_artwork_of_a_sheet_is_checked_on_its_own_also_against_zip_images(): void
    {
        $arts = [$this->art(11, 600, 400), $this->art(12, 400, 600), $this->art(13, 700, 300), $this->art(14, 500, 500)];
        [$sheet, $rows] = $this->sheet($arts, [[60, 40], [40, 60], [70, 30], [50, 50]]);
        $task = $this->task(['sheet.jpg' => $sheet], $rows);
        $this->progress($task, ['pack.zip' => $this->zip(['in/third.jpeg' => $this->jpg($arts[2], 60, 1.5), 'other.jpg' => $this->jpg($this->art(15)), 'notes.txt' => 'x'])], '-3 hours');
        $this->progress($task, ['first.jpg' => $this->jpg($arts[0], 50), 'broken.cdr' => 'x'], '-1 hour');

        $report = $this->compared($task);
        $this->assertSame(['matched', 'missing', 'matched', 'missing'], array_column($report['items'], 'status'), json_encode($report['items']));
        $this->assertSame(['first.jpg', 'third.jpeg'], [$report['items'][0]['candidate']['name'], $report['items'][2]['candidate']['name']]);
        $this->assertStringContainsString('pack.zip', $report['items'][2]['candidate']['reference']);
        $this->assertSame([4, 2, 2, 2], [$report['counts']['total'], $report['counts']['matched'], $report['counts']['missing'], $report['counts']['open']]);

        // The picture shown beside the preview is the artwork itself, in its own proportions.
        $size = getimagesize($this->actingAs($this->designer)->get(route('tasks.preview-check.artwork', [$task, $report['items'][2]['key']]))->assertOk()->baseResponse->getFile()->getPathname());
        $this->assertEqualsWithDelta(700 / 300, $size[0] / $size[1], 0.1);
    }

    public function test_one_picture_for_artworks_of_other_proportions_needs_review(): void
    {
        $icon = $this->art(20, 400, 400);
        [$sheet, $rows] = $this->sheet([$icon, $icon], [[20, 60], [90, 30]]);
        $task = $this->task(['sheet.jpg' => $sheet], $rows);
        $this->progress($task, ['a.jpg' => $this->jpg($this->art(21))]);

        $this->assertSame(['review', 'review'], array_column($this->compared($task)['items'], 'status'));
    }

    public function test_what_cannot_be_compared_is_never_a_match_or_a_mismatch(): void
    {
        $task = $this->task(['a.jpg' => $this->jpg($this->art(22)), 'plain.jpg' => $this->jpg(imagecreatetruecolor(300, 200)), 'old.cdr' => 'x']);
        $this->progress($task, ['gone.jpg' => null, 'black.jpg' => $this->jpg(imagecreatetruecolor(300, 200))]);
        $rows = [['file_name' => 'By hand', 'source' => 'manual', 'width' => 1, 'height' => 1], ['file_name' => 'No place 1', 'source' => 'a.jpg'], ['file_name' => 'No place 2', 'source' => 'a.jpg']];

        $report = $this->compared($task);
        $this->assertSame(['review', 'review', 'review'], array_column($report['items'], 'status'), json_encode($report['items']));
        $this->assertStringContainsString('gone.jpg', $report['items'][0]['reason']);

        $task->update(['print_detail_rows' => $rows]);
        $this->assertSame(array_fill(0, 5, 'review'), array_column($this->compared($task)['items'], 'status'));
    }

    public function test_every_preview_that_could_not_be_read_is_named_and_none_is_called_missing(): void
    {
        $task = $this->task(['a.jpg' => $this->jpg($this->art(23))]);
        $this->progress($task, ['pack.zip' => $this->zip(['other.jpg' => $this->jpg($this->art(24)), 'too-big.jpg' => str_repeat("\0", 5_000_000)])]);

        $item = $this->compared($task)['items'][0];
        $this->assertSame('review', $item['status']);
        $this->assertStringContainsString('too-big.jpg', $item['reason']);
    }

    public function test_a_print_size_preview_is_compared_and_waits_for_review_while_memory_is_short(): void
    {
        $task = $this->task(['wall.jpg' => $this->jpg($this->art(25))]);
        $large = imagecreatetruecolor(7800, 5200); // imagescale() would move the picture by some pixels
        imagecopyresampled($large, $this->art(25), 0, 0, 0, 0, 7800, 5200, 600, 400);
        $this->progress($task, ['pack.zip' => $this->zip(['wall-print.jpg' => $this->jpg($large, 60)])]);
        unset($large);

        $this->app->bind(PrintingFilePreviewService::class, fn () => new class extends PrintingFilePreviewService
        {
            protected function freeMemory(): ?int
            {
                return 50 * 1024 * 1024;
            }
        });
        $item = $this->compared($task)['items'][0];
        $this->assertSame('review', $item['status']);
        $this->assertStringContainsString('wall-print.jpg', $item['reason']);

        // Check again, now with enough memory.
        $this->app->bind(PrintingFilePreviewService::class);
        app(PreviewMatchService::class)->restart($task->fresh());
        $item = $this->compared($task)['items'][0];
        $this->assertSame(['matched', 'wall-print.jpg'], [$item['status'], $item['candidate']['name']], $item['reason']);
    }

    public function test_only_previews_of_the_same_task_and_only_its_designer(): void
    {
        $task = $this->task(['a.jpg' => $this->jpg($this->art(23))]);
        $this->progress($this->task([]), ['a.jpg' => $this->jpg($this->art(23))]);
        $key = $this->compared($task)['items'][0]['key'];
        $this->assertSame('missing', app(PreviewMatchService::class)->report($task->fresh())['items'][0]['status']);

        foreach (['designer', 'bd'] as $role) {
            $this->actingAs($this->makeUser($role))->postJson(route('tasks.preview-check.run', $task))->assertForbidden();
            $this->get(route('tasks.preview-check.artwork', [$task, $key]))->assertForbidden();
        }
        $this->actingAs($this->designer)->postJson(route('tasks.preview-check.run', $task))->assertOk()->assertJson(['pending' => 0]);
        $this->get(route('tasks.preview-check.artwork', [$this->task([]), $key]))->assertNotFound();
    }

    public function test_warnings_are_settled_before_the_handover_and_nothing_else_changes(): void
    {
        [$sheet, $rows] = $this->sheet([$this->art(31), $this->art(32), $this->art(33)], [[60, 40], [60, 40], [60, 40]]);
        $task = $this->task(['sheet.jpg' => $sheet], $rows);
        $record = $this->progress($task, ['a.jpg' => $this->jpg($this->art(31))]);
        $before = [$record->fresh()->getAttributes(), $task->fresh()->only(['print_detail_rows', 'printing_attachments', 'print_sq_ft', 'print_type'])];

        $tab = Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task])->assertSee('Checking')
            ->call('startVerification')->assertHasErrors('previewCheck')->assertSet('verifying', false);

        [$a, $b, $c] = $this->compared($task)['items'];
        $tab->call('$refresh')->assertSeeHtml('data-testid="ppf-preview-alert"')->assertSee('Missing Preview')->assertSee('2 artworks need')
            ->call('startVerification')->assertHasErrors('previewCheck')
            ->set('previewSelected', [$b['key']])->call('acknowledgePreviews')->assertHasErrors('previewReason')
            ->set('previewReason', 'The client approved it by phone')->call('acknowledgePreviews')->assertHasNoErrors()->assertSee('The client approved it by phone')
            ->call('confirmPreview', $c['key'], 'ffffffffffffffffffff-0')->assertHasErrors('previewCheck')
            ->call('confirmPreview', $c['key'], $a['candidate']['key'])->assertHasNoErrors();
        $this->assertSame(['matched', 'missing', 'missing'], array_column($report = app(PreviewMatchService::class)->report($task->fresh())['items'], 'status'), 'A decision does not turn the result into a match.');
        $this->assertSame([null, 'acknowledged', 'confirmed'], array_column($report, 'decision'));
        $this->assertSame(['preview_check_acknowledged', 'preview_check_confirmed'], DesignTaskStatusHistory::where('design_task_id', $task->id)->orderBy('id')->pluck('change_source')->all());

        // Taken back: open again, and refused on the server as well.
        $tab->call('undoPreviewDecision', $c['key']);
        $this->compared($task);
        foreach (['handover' => fn ($s) => $s->handover($task->fresh(), $this->designer, 'signage')] as $go) {
            try {
                $go(app(OperationsHandoverService::class));
                $this->fail('Moved with an open warning.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('previewCheck', $e->errors());
            }
        }
        $this->assertSame($before, [$record->fresh()->getAttributes(), $task->fresh()->only(['print_detail_rows', 'printing_attachments', 'print_sq_ft', 'print_type'])]);

        $tab->call('selectOpenPreviews')->assertSet('previewSelected', [$c['key']])->set('previewReason', 'Added after the last update')->call('acknowledgePreviews')
            ->call('startVerification')->assertHasNoErrors()->assertSet('verifying', true);
        $this->completeHandoverChecklist($task, $this->designer->id);
        $tab->call('moveToOperations')->assertHasNoErrors();
        $this->assertSame('completed', $task->fresh()->status);
    }

    public function test_the_extraction_keeps_the_place_of_each_caption_and_the_figures_stay_the_same(): void
    {
        $task = $this->task([]);
        $lines = [['text' => '01 - 60 X 40 inch - Vinyl - Shop A', 'conf' => 95, 'x0' => 100, 'x1' => 400, 'y0' => 500, 'y1' => 515], ['text' => '02 - 30 X 20 inch - Vinyl - Shop B', 'conf' => 95, 'x0' => 600, 'x1' => 900, 'y0' => 500, 'y1' => 515]];
        Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task])->call('ingestOcr', 'sheet.jpg', $lines, [1000, 1000])->set('detailRows.0.box', ['x', 5, -1, 0]);

        $rows = $task->fresh()->print_detail_rows;
        $this->assertSame([16.67, 4.17], array_column($rows, 'sq_ft'));
        $this->assertArrayNotHasKey('box', $rows[0]);
        $this->assertEquals([0.6, 0.9, 0.5, 0.515], $rows[1]['box']);
    }
}
