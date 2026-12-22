<?php

namespace Tests\Feature;

use App\Models\DesignTask;
use App\Models\FileUpload;
use App\Models\User;
use App\Services\CloudMultipartUploadService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * STORAGE_TYPE=local keeps every upload on this machine and never changes the bucket. The "bucket"
 * here is a plain temporary folder, so nothing can reach the live one. Scratch DB only (CLAUDE.md -> Testing).
 */
class StorageTypeTest extends TestCase
{
    use DatabaseTransactions;

    private string $dir;

    private array $bucketBefore;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.'.config('database.default').'.database');
        $this->assertTrue(str_contains($db, 'test') || str_contains($db, 'scratch'), "Refusing to run against '{$db}'.");

        $this->dir = storage_path('framework/testing/storage-type-'.Str::random(8));
        File::ensureDirectoryExists($this->dir.'/bucket/old');
        File::put($this->dir.'/bucket/old/board.pdf', '%PDF-1.4 old');
        $this->bucketBefore = $this->bucketFiles();

        config([
            'filesystems.storage_type' => 'local',
            'filesystems.disks.spaces' => [
                'driver' => 'local-spaces', 'root' => $this->dir.'/local', 'visibility' => 'public', 'throw' => true,
                'bucket' => ['driver' => 'local', 'root' => $this->dir.'/bucket', 'url' => 'https://cdn.example.test', 'throw' => true],
            ],
        ]);
        Storage::forgetDisk('spaces');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function bucketFiles(): array
    {
        return collect(File::allFiles($this->dir.'/bucket'))->mapWithKeys(fn ($f) => [$f->getRelativePathname() => md5_file($f->getPathname())])->all();
    }

    /** @return array{0: User, 1: DesignTask} */
    private function designerTask(): array
    {
        $tag = strtolower(Str::random(8));
        $make = fn (string $role) => User::create(['name' => $role, 'username' => $role.$tag, 'email' => "{$role}.{$tag}@adinn-test.com", 'password' => 'Password@123', 'role' => $role, 'is_active' => true]);
        $designer = $make('designer');

        return [$designer, DesignTask::create([
            'task_id' => 'DT-ST-'.strtoupper($tag), 'assigned_at' => now(), 'assigned_by' => $make('bd')->id, 'task_name' => 'Board', 'vertical' => 'signage',
            'task_nature' => 'creative_adaptation_requirements', 'party_type' => 'client', 'party_name' => 'Client', 'contact_person' => 'Jo', 'mobile_number' => '9898989898',
            'priority' => 'medium', 'due_at' => now()->addDays(3), 'designer_id' => $designer->id, 'total_creatives' => 1, 'status' => 'in_progress', 'requirements' => [],
        ])];
    }

    public function test_the_env_value_selects_the_disk(): void
    {
        $load = function (?string $value) {
            $old = $_ENV['STORAGE_TYPE'] ?? null;
            $oldServer = $_SERVER['STORAGE_TYPE'] ?? null;
            if ($value === null) { unset($_ENV['STORAGE_TYPE'], $_SERVER['STORAGE_TYPE']); } else { $_ENV['STORAGE_TYPE'] = $_SERVER['STORAGE_TYPE'] = $value; }
            try {
                $config = require config_path('filesystems.php');

                return [$config['storage_type'], $config['disks']['spaces']['driver']];
            } finally {
                if ($old === null) { unset($_ENV['STORAGE_TYPE']); } else { $_ENV['STORAGE_TYPE'] = $old; }
                if ($oldServer === null) { unset($_SERVER['STORAGE_TYPE']); } else { $_SERVER['STORAGE_TYPE'] = $oldServer; }
            }
        };

        $this->assertSame(['space', 's3'], $load('space'));
        $this->assertSame(['space', 's3'], $load(''), 'Empty keeps the live behaviour.');
        $this->assertSame(['local', 'local-spaces'], $load('local'));
        $this->expectException(\InvalidArgumentException::class);
        $load('locall');
    }

    public function test_local_writes_and_deletes_never_change_the_bucket(): void
    {
        $disk = Storage::disk('spaces');
        $path = UploadedFile::fake()->create('new.pdf', 5)->storePubliclyAs('design/2026', 'new.pdf', 'spaces');

        $this->assertFileExists($this->dir.'/local/'.$path);
        $this->assertSame(url('/local-files/'.$path), $disk->url($path));

        // Older files are still readable, and cloning one makes the copy here.
        $this->assertTrue($disk->exists('old/board.pdf'));
        $this->assertSame('%PDF-1.4 old', $disk->get('old/board.pdf'));
        $this->assertSame(12, $disk->size('old/board.pdf'));
        $this->assertSame('https://cdn.example.test/old/board.pdf', $disk->url('old/board.pdf'));
        $this->assertTrue($disk->copy('old/board.pdf', 'clone/board.pdf'));
        $this->assertFileExists($this->dir.'/local/clone/board.pdf');

        $disk->delete('old/board.pdf');
        $disk->deleteDirectory('old');
        $disk->put('old/board.pdf', 'changed');
        $this->assertSame('changed', $disk->get('old/board.pdf'));
        $this->assertFalse($disk->exists('nowhere.pdf'));
        $this->assertSame($this->bucketBefore, $this->bucketFiles(), 'The bucket is unchanged.');

        // Windows: the app's descriptive paths are longer than 260 characters.
        $long = implode('/', array_fill(0, 4, str_repeat('a', 80))).'/file.pdf';
        $disk->put($long, 'x');
        $this->assertSame('x', $disk->get($long));
    }

    public function test_a_designer_pdf_is_uploaded_in_parts_and_kept_locally(): void
    {
        [$designer, $task] = $this->designerTask();
        $content = '%PDF-1.4 '.str_repeat('0123456789', 5);
        $this->actingAs($designer);

        $id = $this->postJson(route('designer.uploads.initiate'), ['task_id' => $task->id, 'purpose' => 'progress_update', 'filename' => 'board.pdf', 'size_bytes' => strlen($content)])->assertOk()->json('id');
        $upload = FileUpload::findOrFail($id);
        $this->assertStringStartsWith('local-', $upload->multipart_upload_id);
        $this->assertLessThan(ini_parse_quantity(ini_get('post_max_size')) ?: PHP_INT_MAX, $upload->part_size_bytes);
        $upload->update(['part_size_bytes' => 40]);

        $url = fn (int $n) => $this->getJson(route('designer.uploads.part-url', [$id, 'part_number' => $n]))->assertOk()->json('url');
        $put = fn (string $to, string $body) => $this->call('PUT', $to, [], [], [], [], $body);

        $put($url(1), substr($content, 0, 40))->assertOk();
        $this->postJson(route('designer.uploads.complete', $id))->assertStatus(422);
        $put($url(2), 'short')->assertStatus(422);
        $put(route('local-storage.part', ['uuid' => $upload->uuid, 'part' => 2]), substr($content, 40))->assertForbidden();
        $this->getJson(route('designer.uploads.parts', $id))->assertJsonPath('part_numbers', [1]);
        $put($url(2), substr($content, 40))->assertOk();
        $this->postJson(route('designer.uploads.complete', $id))->assertOk()->assertJsonPath('status', 'completed');

        $upload->refresh();
        app(\App\Services\PrintingFileUploadPolicy::class)->assertStoredContent($upload);
        app(CloudMultipartUploadService::class)->promoteToFinalPath($upload, 'final/board.pdf');
        $this->assertSame($content, File::get($this->dir.'/local/final/board.pdf'));
        $this->assertDirectoryDoesNotExist(storage_path('app/private/upload-parts/'.$upload->uuid));
        $this->assertSame($this->bucketBefore, $this->bucketFiles());

        $this->get('/local-files/final/board.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/local-files/final/missing.pdf')->assertNotFound();
        $this->get('/local-files/..%2f..%2f..%2f..%2f.env')->assertNotFound();
        Storage::disk('spaces')->put('final/page.html', '<script>1</script>');
        $this->assertStringStartsWith('attachment', $this->get('/local-files/final/page.html')->headers->get('Content-Disposition'));

        config(['filesystems.storage_type' => 'space']);
        $this->get('/local-files/final/board.pdf')->assertNotFound();
    }

    public function test_a_fake_zip_is_refused_and_a_bucket_upload_is_not_continued_locally(): void
    {
        [$designer, $task] = $this->designerTask();
        $this->actingAs($designer);
        $cloud = FileUpload::create(['uuid' => (string) Str::uuid(), 'user_id' => $designer->id, 'design_task_id' => $task->id, 'purpose' => 'rework', 'original_filename' => 'a.zip', 'size_bytes' => 5,
            'cloud_disk' => 'spaces', 'cloud_key' => 'x', 'multipart_upload_id' => 'bucket-id', 'part_size_bytes' => 100, 'status' => 'uploading']);
        $this->getJson(route('designer.uploads.part-url', [$cloud->id, 'part_number' => 1]))->assertStatus(422);

        $id = $this->postJson(route('designer.uploads.initiate'), ['task_id' => $task->id, 'purpose' => 'rework', 'filename' => 'a.zip', 'size_bytes' => 5])->assertOk()->json('id');
        $this->assertNotSame($cloud->id, $id);
        $this->assertSame('abandoned', $cloud->fresh()->status);
        $this->call('PUT', $this->getJson(route('designer.uploads.part-url', [$id, 'part_number' => 1]))->json('url'), [], [], [], [], 'hello')->assertOk();
        $this->postJson(route('designer.uploads.complete', $id))->assertStatus(422)->assertJsonPath('errors.file.0', 'The uploaded file is not a valid ZIP archive.');
        $this->assertSame([], Storage::disk('spaces')->allFiles('_uploads-staging'));
    }
}
