<?php

namespace App\Services;

use App\Models\DesignTask;
use App\Models\DesignTaskComment;
use App\Models\DesignTaskCommentAttachment;
use App\Models\FileUpload;
use App\Models\User;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Direct-to-cloud multipart upload for large (up to 6 GB) ZIP submissions —
 * bytes go straight from the browser to the `spaces` disk via presigned
 * per-part URLs, never through PHP. Files land in a staging key first;
 * promoteToFinalPath() does a bucket-internal S3 CopyObject (not a PHP
 * re-upload) to the same human-readable path convention the rest of the
 * app already uses, once the owning workflow (Progress Update / Rework)
 * actually submits.
 *
 * With STORAGE_TYPE=local the parts go to this app instead (LocalMultipartStore) and the bucket is not used.
 */
class CloudMultipartUploadService
{
    public const PURPOSES = ['progress_update', 'rework', 'mail_attachment', 'comment', 'printing_file'];

    public const MAX_SIZE_BYTES = 6 * 1024 * 1024 * 1024; // 6 GB — matches the app-wide cap

    /** Progress Update only: below this, existing supported file types are allowed; at/above, ZIP only. */
    public const PROGRESS_UPDATE_ZIP_ONLY_THRESHOLD_BYTES = 350 * 1024 * 1024; // 350 MB

    /** Printing File mail attachments only: below this, existing supported file types are allowed; at/above, ZIP only. */
    public const MAIL_ATTACHMENT_ZIP_ONLY_THRESHOLD_BYTES = 1 * 1024 * 1024 * 1024; // 1 GB

    /** Task-chat attachments: up to 10 files, 350 MB in total (a single file may use the whole 350 MB). */
    public const COMMENT_MAX_TOTAL_BYTES = 350 * 1024 * 1024;

    public const COMMENT_MAX_FILES = 10;

    public const PART_SIZE_BYTES = 64 * 1024 * 1024; // 64 MB (S3 minimum is 5 MB)

    private const DISK = 'spaces';

    private const STAGING_PREFIX = '_uploads-staging';

    public function __construct(private readonly LocalMultipartStore $localStore) {}

    public function initiate(User $user, DesignTask $task, string $purpose, string $filename, int $sizeBytes): FileUpload
    {
        if (! in_array($purpose, self::PURPOSES, true)) {
            throw ValidationException::withMessages(['purpose' => 'Invalid upload purpose.']);
        }

        if ($sizeBytes < 1 || $sizeBytes > self::MAX_SIZE_BYTES) {
            throw ValidationException::withMessages(['file' => 'Maximum file size is 6 GB.']);
        }

        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        if ($purpose === 'comment') {
            if ($sizeBytes > self::COMMENT_MAX_TOTAL_BYTES) {
                throw ValidationException::withMessages(['file' => 'Chat attachments can total up to 350 MB.']);
            }
        } elseif ($purpose === 'printing_file') {
            app(PrintingFileUploadPolicy::class)->assertFile($filename, $sizeBytes);
        } elseif ($purpose === 'mail_attachment') {
            if ($sizeBytes >= self::MAIL_ATTACHMENT_ZIP_ONLY_THRESHOLD_BYTES && $extension !== 'zip') {
                throw ValidationException::withMessages(['file' => 'Files smaller than 1 GB can be uploaded in any supported format. Files that are 1 GB or larger must be in ZIP format.']);
            }
        } elseif ($sizeBytes >= self::PROGRESS_UPDATE_ZIP_ONLY_THRESHOLD_BYTES && $extension !== 'zip') {
            throw ValidationException::withMessages(['file' => 'Files below 350 MB can use the supported file types. Files 350 MB or larger must be ZIP format.']);
        }

        $existing = FileUpload::query()
            ->where('user_id', $user->id)
            ->where('design_task_id', $task->id)
            ->where('purpose', $purpose)
            ->where('status', 'uploading')
            ->whereNull('consumed_at')
            ->latest('id')
            ->first();

        if ($existing) {
            // Same file re-selected (e.g. after navigating away or reopening
            // the browser) — hand back the same session so already-uploaded
            // parts can be skipped instead of re-sent.
            if ($this->usesCurrentStorage($existing) && $existing->original_filename === $filename && (int) $existing->size_bytes === $sizeBytes) {
                return $existing;
            }

            // A different file for the same task+purpose: the old session is
            // now orphaned. Abort it immediately rather than waiting for the
            // scheduled sweep, so no abandoned parts linger unnecessarily.
            $this->abort($existing);
        }

        $uuid = (string) Str::uuid();
        $key = self::STAGING_PREFIX.'/'.$purpose.'/'.$uuid.'.zip';

        $local = LocalMultipartStore::enabled();
        $uploadId = $local ? $this->localStore->newId() : $this->client()->createMultipartUpload([
            'Bucket' => $this->bucket(),
            'Key' => $key,
            'ACL' => 'public-read',
        ])['UploadId'];

        return FileUpload::create([
            'uuid' => $uuid,
            'user_id' => $user->id,
            'design_task_id' => $task->id,
            'purpose' => $purpose,
            'original_filename' => $filename,
            'size_bytes' => $sizeBytes,
            'cloud_disk' => self::DISK,
            'cloud_key' => $key,
            'multipart_upload_id' => $uploadId,
            'part_size_bytes' => $local ? $this->localStore->partSize() : self::PART_SIZE_BYTES,
            'status' => 'uploading',
        ]);
    }

    public function partUrl(FileUpload $upload, int $partNumber): string
    {
        $this->assertCurrentStorage($upload);

        if (LocalMultipartStore::owns($upload)) {
            return $this->localStore->partUrl($upload, $partNumber);
        }

        $command = $this->client()->getCommand('UploadPart', [
            'Bucket' => $this->bucket(),
            'Key' => $upload->cloud_key,
            'UploadId' => $upload->multipart_upload_id,
            'PartNumber' => $partNumber,
        ]);

        return (string) $this->client()->createPresignedRequest($command, '+2 hours')->getUri();
    }

    /** @return array<int, array{etag: string, size: int}> keyed by part number, ascending */
    public function listedParts(FileUpload $upload): array
    {
        $this->assertCurrentStorage($upload);

        if (LocalMultipartStore::owns($upload)) {
            return $this->localStore->parts($upload);
        }

        $parts = [];
        $marker = null;

        do {
            $args = [
                'Bucket' => $this->bucket(),
                'Key' => $upload->cloud_key,
                'UploadId' => $upload->multipart_upload_id,
            ];

            if ($marker !== null) {
                $args['PartNumberMarker'] = $marker;
            }

            $result = $this->client()->listParts($args);

            foreach ($result['Parts'] ?? [] as $part) {
                $parts[(int) $part['PartNumber']] = ['etag' => $part['ETag'], 'size' => (int) $part['Size']];
            }

            $marker = ($result['IsTruncated'] ?? false) ? $result['NextPartNumberMarker'] : null;
        } while ($marker);

        return $parts;
    }

    public function complete(FileUpload $upload): FileUpload
    {
        $parts = $this->listedParts($upload);

        if ($parts === []) {
            throw ValidationException::withMessages(['file' => 'No uploaded data found — the upload may have been abandoned. Please start again.']);
        }

        $uploadedBytes = array_sum(array_column($parts, 'size'));

        if ($uploadedBytes !== (int) $upload->size_bytes) {
            $upload->update(['uploaded_bytes' => $uploadedBytes]);

            throw ValidationException::withMessages(['file' => 'The upload is incomplete. Please finish uploading before submitting.']);
        }

        if (LocalMultipartStore::owns($upload)) {
            $this->localStore->join($upload);
        } else {
            $this->client()->completeMultipartUpload([
                'Bucket' => $this->bucket(),
                'Key' => $upload->cloud_key,
                'UploadId' => $upload->multipart_upload_id,
                'MultipartUpload' => [
                    'Parts' => collect($parts)->map(fn ($part, $number) => ['ETag' => $part['etag'], 'PartNumber' => $number])->values()->all(),
                ],
            ]);
        }

        $extension = strtolower((string) pathinfo($upload->original_filename, PATHINFO_EXTENSION));
        $zipOnlyThreshold = match ($upload->purpose) {
            'mail_attachment' => self::MAIL_ATTACHMENT_ZIP_ONLY_THRESHOLD_BYTES,
            'printing_file' => PHP_INT_MAX, // non-ZIP files are capped at 350 MB on initiate
            'comment' => PHP_INT_MAX, // chat files are capped at 350 MB; only a file named .zip is verified as a ZIP
            default => self::PROGRESS_UPDATE_ZIP_ONLY_THRESHOLD_BYTES,
        };
        $mustBeZip = $extension === 'zip'
            || (int) $upload->size_bytes >= $zipOnlyThreshold;

        if ($mustBeZip && ! $this->looksLikeZip($upload)) {
            $this->deleteObject($upload->cloud_key);
            $upload->update(['status' => 'failed']);

            throw ValidationException::withMessages(['file' => 'The uploaded file is not a valid ZIP archive.']);
        }

        $upload->update(['status' => 'completed', 'completed_at' => now(), 'uploaded_bytes' => $uploadedBytes]);

        return $upload->fresh();
    }

    public function abort(FileUpload $upload): void
    {
        try {
            if (LocalMultipartStore::owns($upload)) {
                $this->localStore->discard($upload);
            } elseif (! LocalMultipartStore::enabled()) { // STORAGE_TYPE=local never changes the bucket
                $this->client()->abortMultipartUpload([
                    'Bucket' => $this->bucket(),
                    'Key' => $upload->cloud_key,
                    'UploadId' => $upload->multipart_upload_id,
                ]);
            }
        } catch (Throwable $e) {
            report($e);
        }

        $upload->update(['status' => 'abandoned']);
    }

    /**
     * Validates the completed chat uploads a comment is being posted with: all belong to this user and
     * task, are finished and unused, and together stay within the chat limits. Returns them in order.
     *
     * @return array<int, FileUpload>
     */
    public function resolveCommentUploads(User $user, DesignTask $task, ?string $uploadIds, string $errorField = 'attachments'): array
    {
        $ids = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $uploadIds)), 'ctype_digit')));

        if ($ids === []) {
            return [];
        }

        if (count($ids) > self::COMMENT_MAX_FILES) {
            throw ValidationException::withMessages([$errorField => 'You can attach up to '.self::COMMENT_MAX_FILES.' files to one message.']);
        }

        $found = FileUpload::query()
            ->whereIn('id', $ids)
            ->where('user_id', $user->id)
            ->where('design_task_id', $task->id)
            ->where('purpose', 'comment')
            ->where('status', 'completed')
            ->whereNull('consumed_at')
            ->get()
            ->keyBy('id');

        if ($found->count() !== count($ids)) {
            throw ValidationException::withMessages([$errorField => 'An attachment is not ready yet. Wait for the upload to finish, then send.']);
        }

        $uploads = array_map(fn ($id) => $found[(int) $id], $ids);

        if (array_sum(array_map(fn ($u) => (int) $u->size_bytes, $uploads)) > self::COMMENT_MAX_TOTAL_BYTES) {
            throw ValidationException::withMessages([$errorField => 'Chat attachments can total up to 350 MB.']);
        }

        return $uploads;
    }

    /** Moves the finished chat uploads to the comment's own folder and records them as its attachments. */
    public function attachToComment(DesignTaskComment $comment, DesignTask $task, array $uploads): void
    {
        foreach (array_values($uploads) as $index => $upload) {
            $originalBase = Str::slug(pathinfo($upload->original_filename, PATHINFO_FILENAME));
            $extension = strtolower((string) pathinfo($upload->original_filename, PATHINFO_EXTENSION)) ?: 'bin';

            $fileName = sprintf(
                '%s__comment-%05d__%s__%s__%02d.%s',
                $task->task_id,
                $comment->id,
                $originalBase !== '' ? $originalBase : 'attachment',
                now()->format('Ymd-His-v'),
                $index + 1,
                $extension
            );

            $directory = implode('/', [
                trim((string) env('DO_SPACES_ROOT', 'design_task_manager'), '/'),
                now()->format('Y'),
                $task->vertical,
                $task->task_id.'_'.Str::slug($task->task_name),
                Str::slug($task->task_nature),
                'comments',
                'comment-'.$comment->id,
            ]);

            $path = $directory.'/'.$fileName;
            $this->promoteToFinalPath($upload, $path);

            DesignTaskCommentAttachment::create([
                'design_task_comment_id' => $comment->id,
                'disk' => 'spaces',
                'path' => $path,
                'original_name' => $upload->original_filename,
                'mime_type' => MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? 'application/octet-stream',
                'size' => (int) $upload->size_bytes,
            ]);
        }
    }

    public function promoteToFinalPath(FileUpload $upload, string $finalPath): void
    {
        Storage::disk($upload->cloud_disk)->copy($upload->cloud_key, $finalPath);
        $this->deleteObject($upload->cloud_key);
        $upload->update(['consumed_at' => now()]);
    }

    private function deleteObject(string $key): void
    {
        try {
            Storage::disk(self::DISK)->delete($key);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Content-based check (ZIP local-file-header / empty-archive magic
     * bytes), not the client-reported filename — reads only the first few
     * KB via an S3 ranged GetObject, never the whole file.
     */
    private function looksLikeZip(FileUpload $upload): bool
    {
        try {
            if (LocalMultipartStore::owns($upload)) {
                $stream = Storage::disk($upload->cloud_disk)->readStream($upload->cloud_key);
                $bytes = (string) fread($stream, 4);
                fclose($stream);
            } else {
                $head = $this->client()->getObject([
                    'Bucket' => $this->bucket(),
                    'Key' => $upload->cloud_key,
                    'Range' => 'bytes=0-4103',
                ]);

                $bytes = (string) $head['Body'];
            }
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return str_starts_with($bytes, "PK\x03\x04") || str_starts_with($bytes, "PK\x05\x06");
    }

    private function usesCurrentStorage(FileUpload $upload): bool
    {
        return LocalMultipartStore::owns($upload) === LocalMultipartStore::enabled();
    }

    /** An upload started before STORAGE_TYPE was changed cannot continue in the other storage. */
    private function assertCurrentStorage(FileUpload $upload): void
    {
        if (! $this->usesCurrentStorage($upload)) {
            throw ValidationException::withMessages(['file' => 'The storage setting was changed during this upload. Please select the file again.']);
        }
    }

    private function client(): S3Client
    {
        return Storage::disk(self::DISK)->getClient();
    }

    private function bucket(): string
    {
        return (string) config('filesystems.disks.'.self::DISK.'.bucket');
    }
}
