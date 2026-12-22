<?php

namespace App\Services;

use App\Models\FileUpload;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * STORAGE_TYPE=local counterpart of the bucket's multipart upload: the browser / mobile app sends the
 * parts to this app (signed URL, see LocalStorageController) and they are joined on this machine.
 */
class LocalMultipartStore
{
    /** Marks the uploads kept on this machine (file_uploads.multipart_upload_id). */
    public const ID_PREFIX = 'local-';

    private const MAX_PART_BYTES = 16 * 1024 * 1024;

    public static function enabled(): bool
    {
        return config('filesystems.storage_type') === 'local';
    }

    public static function owns(FileUpload $upload): bool
    {
        return str_starts_with((string) $upload->multipart_upload_id, self::ID_PREFIX);
    }

    public function newId(): string
    {
        return self::ID_PREFIX.Str::uuid();
    }

    /** Parts pass through PHP here, so they must stay below post_max_size. */
    public function partSize(): int
    {
        $limit = ini_parse_quantity((string) ini_get('post_max_size'));

        return $limit > 0 ? min(self::MAX_PART_BYTES, intdiv($limit * 3, 4)) : self::MAX_PART_BYTES;
    }

    public function partUrl(FileUpload $upload, int $partNumber): string
    {
        return URL::temporarySignedRoute('local-storage.part', now()->addHours(2), ['uuid' => $upload->uuid, 'part' => $partNumber]);
    }

    /** The exact size a part must have, or null when the part number is outside the file. */
    public function expectedPartBytes(FileUpload $upload, int $partNumber): ?int
    {
        $offset = ($partNumber - 1) * (int) $upload->part_size_bytes;

        return $partNumber < 1 || $offset >= (int) $upload->size_bytes
            ? null
            : min((int) $upload->part_size_bytes, (int) $upload->size_bytes - $offset);
    }

    /** @param  resource  $body  Saves one part; false when its size is not the expected one. */
    public function putPart(FileUpload $upload, int $partNumber, $body): bool
    {
        $expected = $this->expectedPartBytes($upload, $partNumber);

        if ($expected === null) {
            return false;
        }

        File::ensureDirectoryExists($this->directory($upload));
        // Written under a temporary name first, so an interrupted part is never counted as uploaded.
        $temporary = $this->directory($upload).DIRECTORY_SEPARATOR.Str::uuid().'.tmp';
        $target = fopen($temporary, 'wb');

        try {
            $written = stream_copy_to_stream($body, $target, $expected + 1);
        } finally {
            fclose($target);
        }

        if ($written !== $expected) {
            File::delete($temporary);

            return false;
        }

        return File::move($temporary, $this->partPath($upload, $partNumber));
    }

    /** @return array<int, array{etag: string, size: int}> keyed by part number, ascending */
    public function parts(FileUpload $upload): array
    {
        $parts = [];
        clearstatcache();

        foreach (File::glob($this->directory($upload).DIRECTORY_SEPARATOR.'*.part') as $file) {
            $parts[(int) basename($file, '.part')] = ['etag' => '', 'size' => (int) filesize($file)];
        }

        ksort($parts);

        return $parts;
    }

    /** Joins the parts, in order, into the staging file on the disk. */
    public function join(FileUpload $upload): void
    {
        $joined = $this->directory($upload).DIRECTORY_SEPARATOR.'joined.tmp';
        $target = fopen($joined, 'wb');

        try {
            foreach (array_keys($this->parts($upload)) as $number) {
                $part = fopen($this->partPath($upload, $number), 'rb');
                $copied = stream_copy_to_stream($part, $target);
                fclose($part);

                if ($copied === false) {
                    throw new RuntimeException('Could not join the uploaded parts.');
                }
            }
        } finally {
            fclose($target);
        }

        $stream = fopen($joined, 'rb');

        try {
            Storage::disk($upload->cloud_disk)->writeStream($upload->cloud_key, $stream);
        } finally {
            fclose($stream);
        }

        $this->discard($upload);
    }

    public function discard(FileUpload $upload): void
    {
        File::deleteDirectory($this->directory($upload));
    }

    private function directory(FileUpload $upload): string
    {
        return storage_path('app/private/upload-parts/'.$upload->uuid);
    }

    private function partPath(FileUpload $upload, int $partNumber): string
    {
        return $this->directory($upload).DIRECTORY_SEPARATOR.$partNumber.'.part';
    }
}
