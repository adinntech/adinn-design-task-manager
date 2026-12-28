<?php

namespace Tests\Feature;

use App\Livewire\Designer\PreparePrintingFile;
use App\Models\DesignTask;
use App\Models\DesignTaskEodRecord;
use App\Models\User;
use App\Services\PrintingFilePreviewService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

/** Preview of the saved printing files. Runs against a scratch DB that already has the schema (see CLAUDE.md "Testing"). */
class PrintingFilePreviewTest extends TestCase
{
    use DatabaseTransactions;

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
        return User::create(['name' => 'Preview '.$role, 'email' => uniqid($role).'@example.test', 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
    }

    /** @param array<string, string> $files name => content */
    private function task(array $files): DesignTask
    {
        $saved = [];
        foreach ($files as $name => $content) {
            Storage::disk('spaces')->put($path = 'printing-files/'.uniqid().'-'.$name, $content);
            $saved[] = ['disk' => 'spaces', 'path' => $path, 'name' => $name, 'size' => strlen($content), 'version' => 1];
        }

        return DesignTask::create([
            'task_id' => 'DT-PV-'.uniqid(), 'assigned_at' => now(), 'assigned_by' => $this->makeUser('bd')->id, 'task_name' => 'Preview', 'vertical' => 'signage',
            'task_nature' => 'mockup', 'party_type' => 'client', 'party_name' => 'Acme', 'contact_person' => 'Jo', 'mobile_number' => '9898989898', 'priority' => 'medium',
            'due_at' => now()->addDay(), 'designer_id' => $this->designer->id, 'total_creatives' => 1, 'status' => DesignTask::STATUS_PREPARE_PRINTING_FILE,
            'requirements' => [], 'printing_attachments' => $saved,
        ]);
    }

    private function image(int $width, int $height, string $type = 'jpeg'): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
        ob_start();
        match ($type) {
            'png' => imagepng($image),
            'webp' => imagewebp($image),
            default => imagejpeg($image),
        };

        return (string) ob_get_clean();
    }

    /** @param array<string, string> $entries */
    private function zip(array $entries, ?string $password = null): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ppv');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
            if ($password) {
                $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
            }
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    private function preview(DesignTask $task, int $index = 0, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->designer)->getJson(route('tasks.printing-attachments.preview', [$task, PrintingFilePreviewService::keyFor($task->printing_attachments[$index])]));
    }

    public function test_images_are_shown_exactly_as_uploaded_each_with_its_own_preview(): void
    {
        $task = $this->task(['a.jpg' => $a = $this->image(300, 200), 'b.png' => $b = $this->image(120, 400, 'png')]);

        foreach ([[$a, 'a.jpg', 'JPG', 'image/jpeg'], [$b, 'b.png', 'PNG', 'image/png']] as $i => [$bytes, $name, $type, $mime]) {
            $info = $this->preview($task, $i)->assertOk()->assertJson(['name' => $name, 'type' => $type, 'state' => 'ok', 'kind' => 'original', 'reduced' => false])->assertJsonCount(1, 'items')->json();
            $picture = $this->get($info['items'][0]['view'])->assertOk()->assertHeader('Content-Type', $mime)->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertSame($bytes, $picture->streamedContent() ?: file_get_contents($picture->baseResponse->getFile()->getPathname()));
            $this->assertSame($bytes, Storage::disk('spaces')->get($task->printing_attachments[$i]['path']), 'The original is untouched.');
        }
    }

    public function test_a_very_large_image_is_reduced_in_its_own_proportions(): void
    {
        $task = $this->task(['big.jpg' => $this->image(9000, 4500)]);

        $info = $this->preview($task)->assertJson(['state' => 'ok', 'reduced' => true])->json();
        $this->assertSame([5000, 2500], array_slice(getimagesize($this->get($info['items'][0]['view'])->assertOk()->baseResponse->getFile()->getPathname()), 0, 2));
    }

    public function test_a_print_size_image_in_a_zip_is_opened_once_for_both_sizes(): void
    {
        $task = $this->task(['pack.zip' => $this->zip(['wall.jpg' => $this->image(9000, 4500).random_bytes(900_000)])]);
        $info = $this->preview($task)->assertJson(['state' => 'ok', 'skipped' => 0])->json();
        $size = fn (string $url) => array_slice(getimagesize($this->get($url)->assertOk()->baseResponse->getFile()->getPathname()), 0, 2);

        $this->assertSame([420, 210], $size($info['items'][0]['thumb']));
        $this->assertNotEmpty(preg_grep('#/0-view\.jpg$#', Storage::disk('local')->allFiles('print-previews')), 'Made together with the thumbnail.');
        $this->assertSame([2000, 1000], $size($info['items'][0]['view']));
    }

    public function test_a_cmyk_image_is_shown_in_the_colours_of_the_inks(): void
    {
        // 16 x 16 pixels, cyan 100 %. GD alone makes it 0, 255, 255.
        $cyan = base64_decode('/9j/7gAOQWRvYmUAZAAAAAAA/9sAQwANCQoLCggNCwoLDg4NDxMgFRMSEhMnHB4XIC4pMTAuKS0sMzpKPjM2RjcsLUBXQUZMTlJTUjI+WmFaUGBKUVJP/8AAFAgAEAAQBEMRAE0RAFkRAEsRAP/EABUAAQEAAAAAAAAAAAAAAAAAAAAH/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAA4EQwBNAFkASwAAPwCYKcpynAAAAP/Z');
        $task = $this->task(['pack.zip' => $this->zip(['cyan.jpg' => $cyan])]);

        $path = $this->get($this->preview($task)->json('items.0.view'))->assertOk()->baseResponse->getFile()->getPathname();
        $rgb = imagecolorat(imagecreatefromjpeg($path), 8, 8);
        foreach ([0, 174, 239] as $i => $value) {
            $this->assertEqualsWithDelta($value, ($rgb >> (16 - 8 * $i)) & 255, 6);
        }
    }

    public function test_a_zip_shows_its_jpgs_as_reduced_images_and_is_fetched_once(): void
    {
        $bytes = $this->zip(['one.jpg' => $this->image(1600, 800), 'folder/two.JPEG' => $this->image(300, 900), '../../evil.jpg' => $this->image(50, 50), 'notes.txt' => 'x', 'art.png' => $this->image(9, 9, 'png'), '__MACOSX/._one.jpg' => 'x', 'broken.jpg' => 'not an image']);
        $task = $this->task(['pack.zip' => $bytes]);

        $info = $this->preview($task)->assertJson(['state' => 'ok', 'kind' => 'zip', 'skipped' => 2])->json();
        $this->assertSame(['one.jpg', 'two.JPEG', 'evil.jpg', 'broken.jpg'], array_column($info['items'], 'name'));
        $this->assertSame($bytes, Storage::disk('spaces')->get($task->printing_attachments[0]['path']));

        // Everything after the first opening comes from the kept copy.
        Storage::disk('spaces')->delete($task->printing_attachments[0]['path']);
        $size = fn (string $url) => array_slice(getimagesize($this->get($url)->assertOk()->baseResponse->getFile()->getPathname()), 0, 2);
        $this->assertSame([420, 210], $size($info['items'][0]['thumb']));
        $this->assertSame([1600, 800], $size($info['items'][0]['view']), 'Never enlarged.');
        $this->assertSame([140, 420], $size($info['items'][1]['thumb']));
        $this->get($info['items'][3]['thumb'])->assertNotFound();
        $this->preview($task)->assertJson(['state' => 'ok']);

        // Nothing was written outside the numbered cache files.
        foreach (Storage::disk('local')->allFiles() as $file) {
            $this->assertMatchesRegularExpression('#^print-previews/[a-f0-9]{20}/(info\.json|lock|archive\.zip|\d+-(thumb|view)\.jpg)$#', $file);
        }
    }

    public function test_files_that_cannot_be_previewed_say_why(): void
    {
        $task = $this->task([
            'art.cdr' => 'x', 'fake.jpg' => 'not an image', 'damaged.zip' => 'not a zip', 'docs.zip' => $this->zip(['a.txt' => 'x']),
            'locked.zip' => $this->zip(['a.jpg' => $this->image(20, 20)], 'secret'), 'bomb.zip' => $this->zip(['a.jpg' => str_repeat("\0", 5_000_000)]),
        ]);

        foreach (['unsupported', 'error', 'error', 'unsupported', 'too_large', 'too_large'] as $i => $state) {
            $this->assertNotSame('', $this->preview($task, $i)->assertOk()->assertJson(['state' => $state, 'items' => []])->json('message'));
        }

        // Missing in storage: reported, and not remembered as failed.
        Storage::disk('spaces')->put('printing-files/later.jpg', '');
        $task->update(['printing_attachments' => [['disk' => 'spaces', 'path' => 'printing-files/gone.jpg', 'name' => 'gone.jpg', 'size' => 1]]]);
        $this->preview($task)->assertJson(['state' => 'error']);
        Storage::disk('spaces')->put('printing-files/gone.jpg', $this->image(10, 10));
        $this->preview($task)->assertJson(['state' => 'ok']);
    }

    public function test_only_people_who_may_download_the_file_see_its_preview(): void
    {
        $task = $this->task(['a.jpg' => $this->image(20, 20)]);
        $this->preview($task)->assertOk();
        $this->preview($task, 0, $this->makeUser('designer'))->assertForbidden();
        $this->preview($task, 0, $this->makeUser('bd'))->assertForbidden();
        $this->actingAs($this->designer)->getJson(route('tasks.printing-attachments.preview', [$task, str_repeat('0', 20)]))->assertNotFound();
        $this->actingAs($this->makeUser('designer'))->get(route('tasks.printing-attachments.preview.picture', [$task, PrintingFilePreviewService::keyFor($task->printing_attachments[0]), 0, 'view']))->assertForbidden();
    }

    public function test_the_tab_offers_the_preview_of_each_file_and_removing_a_file_drops_its_preview(): void
    {
        $task = $this->task(['a.jpg' => $this->image(20, 20), 'b.jpg' => $this->image(30, 30)]);
        [$a, $b] = array_map(PrintingFilePreviewService::keyFor(...), $task->printing_attachments);
        $line = [['text' => '01 - 12 X 12 inch - Vinyl - Shop', 'conf' => 95]];

        $tab = Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task])->call('ingestOcr', 'a.jpg', $line)->call('ingestOcr', 'b.jpg', $line)->call('ingestOcr', 'unsaved.jpg', $line);
        preg_match_all('/data-ppf-preview="([^"]*)" data-name="([^"]*)"[^>]*ppf-group-preview/', $tab->html(), $m);
        $this->assertSame([[$a, $b, ''], ['a.jpg', 'b.jpg', 'unsaved.jpg']], [$m[1], $m[2]]);
        $this->assertSame(2, substr_count($tab->html(), 'data-testid="ppf-file-preview"'));

        $this->preview($task)->assertOk();
        Storage::disk('local')->assertExists('print-previews/'.$a.'/original');
        $tab->call('removeAttachment', 0);
        Storage::disk('local')->assertMissing('print-previews/'.$a.'/original');
        $this->actingAs($this->designer)->getJson(route('tasks.printing-attachments.preview', [$task, $b]))->assertOk()->assertJson(['name' => 'b.jpg']);
    }

    /** @param array<string, string|null> $files name => content; null: missing in storage */
    private function progressUpdate(DesignTask $task, array $files, string $type = 'progress', string $at = 'now'): DesignTaskEodRecord
    {
        $saved = [];
        foreach ($files as $name => $content) {
            $saved[] = ['disk' => 'spaces', 'path' => $path = 'task-updation/'.uniqid().'-'.$name, 'name' => $name];
            $content === null ?: Storage::disk('spaces')->put($path, $content);
        }
        $first = array_shift($saved);

        return DesignTaskEodRecord::create([
            'design_task_id' => $task->id, 'designer_id' => $this->designer->id, 'update_type' => $type, 'completed_count' => 1, 'total_creatives_snapshot' => 1,
            'cumulative_completed' => 1, 'remaining_creatives' => 0, 'attachment_disk' => $first ? 'spaces' : null, 'attachment_path' => $first['path'] ?? null,
            'attachment_original_name' => $first['name'] ?? null, 'extra_attachments' => $saved ?: null, 'submitted_at' => Carbon::parse($at),
        ]);
    }

    private function progressPreview(DesignTask $task, array $file, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->designer)->getJson(route('tasks.printing-attachments.preview', [$task, PrintingFilePreviewService::keyFor($file)]));
    }

    public function test_the_tab_lists_the_files_of_every_progress_update_with_their_reference(): void
    {
        $task = $this->task([]);
        $this->progressUpdate($task, []);
        Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task])
            ->assertSee('Files from Progress Updates')->assertSee('No files were sent with the Progress Updates');

        $this->progressUpdate($task, ['one.jpg' => $this->image(30, 20), 'pack.zip' => $this->zip(['a.jpg' => $this->image(20, 20)])], 'progress', '+1 hour');
        $this->progressUpdate($task, ['two.jpg' => $this->image(30, 20)], 'rework', '+2 hours');
        $this->progressUpdate($this->task([]), ['other-task.jpg' => $this->image(30, 20)]);

        $html = Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task])->assertDontSee('other-task.jpg')->html();
        preg_match_all('/data-name="([^"]*)" data-reference="(\\D+\\d+) · [^"]*"[^>]*ppf-progress-preview/', $html, $m);
        $this->assertSame([['two.jpg', 'one.jpg', 'pack.zip'], ['Rework update 1', 'Submission 2', 'Submission 2']], [$m[1], $m[2]]);
        $this->assertSame(1, substr_count($html, 'type="file"'), 'Only the existing upload field.');
    }

    public function test_progress_update_files_are_previewed_without_changing_them(): void
    {
        $task = $this->task(['print.jpg' => $this->image(10, 10)]);
        $files = ['a.jpeg' => $this->image(300, 200), 'pack.zip' => $this->zip(['x.jpg' => $this->image(800, 400), 'in/y.jpeg' => $this->image(90, 60)]), 'c.webp' => $this->image(40, 30, 'webp')];
        $record = $this->progressUpdate($task, $files);
        [$image, $zip, $webp] = $record->storedFiles();
        $before = [$record->fresh()->getAttributes(), $task->fresh()->getAttributes(), DesignTaskEodRecord::count()];

        $info = $this->progressPreview($task, $image)->assertOk()->assertJson(['name' => 'a.jpeg', 'state' => 'ok', 'kind' => 'original', 'reduced' => false, 'download' => $record->attachment_url])->json();
        $this->assertNotSame('', $info['size']);
        $this->assertSame($files['a.jpeg'], file_get_contents($this->get($info['items'][0]['view'])->assertOk()->baseResponse->getFile()->getPathname()));

        $info = $this->progressPreview($task, $zip)->assertJson(['state' => 'ok', 'kind' => 'zip'])->json();
        $this->assertSame(['x.jpg', 'y.jpeg'], array_column($info['items'], 'name'));
        $this->assertSame([420, 210], array_slice(getimagesize($this->get($info['items'][0]['thumb'])->assertOk()->baseResponse->getFile()->getPathname()), 0, 2));

        $info = $this->progressPreview($task, $webp)->assertJson(['state' => 'ok', 'kind' => 'original'])->json();
        $this->get($info['items'][0]['view'])->assertOk()->assertHeader('Content-Type', 'image/webp');

        // Clearing the printing files leaves the Progress Updates alone.
        $this->assertSame($before, [$record->fresh()->getAttributes(), $task->fresh()->getAttributes(), DesignTaskEodRecord::count()]);
        Livewire::actingAs($this->designer)->test(PreparePrintingFile::class, ['task' => $task])->call('clearAll')->assertSee('a.jpeg');
        foreach ($record->storedFiles() as $file) {
            $this->assertSame($files[$file['name']], Storage::disk('spaces')->get($file['path']));
        }
        $this->assertSame($before[0], $record->fresh()->getAttributes());
    }

    public function test_progress_update_files_that_cannot_be_shown_say_why(): void
    {
        $task = $this->task([]);
        $record = $this->progressUpdate($task, ['gone.jpg' => null, 'art.cdr' => 'x', 'fake.jpg' => 'not an image', 'damaged.zip' => 'not a zip']);

        foreach (['error' => 'no longer in storage', 'unsupported' => 'CDR'] as $state => $text) {
            $message = $this->progressPreview($task, $record->storedFiles()[$state === 'error' ? 0 : 1])->assertOk()->assertJson(['state' => $state])->json('message');
            $this->assertStringContainsString($text, $message);
        }
        $this->progressPreview($task, $record->storedFiles()[2])->assertOk()->assertJson(['state' => 'error']);
        $this->progressPreview($task, $record->storedFiles()[3])->assertOk()->assertJson(['state' => 'error']);
    }

    public function test_progress_update_files_open_only_on_their_own_task(): void
    {
        [$task, $other] = [$this->task([]), $this->task([])];
        $file = $this->progressUpdate($task, ['a.jpg' => $this->image(20, 20)])->storedFiles()[0];

        $this->progressPreview($task, $file)->assertOk();
        $this->progressPreview($other, $file)->assertNotFound();
        $this->getJson(route('tasks.printing-attachments.preview.picture', [$other, PrintingFilePreviewService::keyFor($file), 0, 'view']))->assertNotFound();
        $this->progressPreview($task, $file, $this->makeUser('designer'))->assertForbidden();
        $this->progressPreview($task, $file, User::find($task->assigned_by))->assertOk();
    }

    public function test_previews_nobody_opened_lately_are_pruned(): void
    {
        $task = $this->task(['a.jpg' => $this->image(20, 20), 'b.jpg' => $this->image(20, 20)]);
        $this->preview($task);
        $this->preview($task, 1);
        [$a, $b] = array_map(PrintingFilePreviewService::keyFor(...), $task->printing_attachments);
        touch(Storage::disk('local')->path("print-previews/{$a}/info.json"), now()->subDays(8)->getTimestamp());

        $this->artisan('printing-previews:prune')->assertSuccessful();
        $this->assertSame(["print-previews/{$b}"], Storage::disk('local')->directories('print-previews'));
    }
}
