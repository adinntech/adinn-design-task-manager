<?php

namespace App\Services;

use App\Models\FileUpload;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Upload rules for the printing files on an Operations handover. A ticket's printing
 * attachments are either up to MAX_FILES supported files totalling at most 350 MB,
 * or one single ZIP of up to 6 GB. The Printing File view passes the same numbers to the browser.
 */
class PrintingFileUploadPolicy
{
    public const MAX_FILES = 20;

    public const MAX_COMBINED_BYTES = 350 * 1024 * 1024;

    public const MAX_ZIP_BYTES = 6 * 1024 * 1024 * 1024;

    public const EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff', 'heic',
        'pdf', 'ai', 'eps', 'ps', 'psd', 'psb', 'cdr', 'indd', 'idml',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt',
        'ttf', 'otf', 'zip',
    ];

    /** Never accepted, whatever the file is called. */
    public const BLOCKED_MIME_TYPES = [
        'text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/javascript', 'application/javascript',
        'text/x-php', 'application/x-httpd-php', 'text/x-shellscript', 'text/x-msdos-batch',
        'application/x-dosexec', 'application/x-msdownload', 'application/x-msdos-program',
        'application/vnd.microsoft.portable-executable', 'application/x-executable',
        'application/x-pie-executable', 'application/x-sharedlib', 'application/x-mach-binary',
    ];

    /** Types whose content is reliably detectable, so it must match the extension. */
    private const REQUIRED_MIME_TYPES = [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'gif' => ['image/gif'],
        'webp' => ['image/webp'], 'pdf' => ['application/pdf'], 'zip' => ['application/zip', 'application/x-zip-compressed'],
    ];

    public function assertFile(string $name, int $size): void
    {
        $extension = $this->extension($name);

        if (! in_array($extension, self::EXTENSIONS, true)) {
            $this->fail('"'.$name.'" is not a supported file type. Supported: '.strtoupper(implode(', ', self::EXTENSIONS)).'.');
        }

        if ($size < 1) {
            $this->fail('"'.$name.'" is empty.');
        }

        if ($extension === 'zip') {
            if ($size > self::MAX_ZIP_BYTES) {
                $this->fail('"'.$name.'" is larger than the 6 GB maximum for a ZIP file.');
            }
        } elseif ($size > self::MAX_COMBINED_BYTES) {
            $this->fail('"'.$name.'" is larger than 350 MB. Files over 350 MB must be uploaded as one ZIP file (up to 6 GB).');
        }
    }

    /**
     * Validates the complete set a ticket would hold: what is already saved plus what is being added.
     *
     * @param  array<int, array{name: string, size: int}>  $files
     */
    public function assertSet(array $files): void
    {
        foreach ($files as $file) {
            $this->assertFile($file['name'], (int) $file['size']);
        }

        if (count($files) > self::MAX_FILES) {
            $this->fail('You can attach up to '.self::MAX_FILES.' files to a handover.');
        }

        $total = array_sum(array_column($files, 'size'));
        $singleZip = count($files) === 1 && $this->extension(reset($files)['name']) === 'zip';

        if ($total > self::MAX_COMBINED_BYTES && ! $singleZip) {
            $this->fail('Attachments can total up to 350 MB, including files already saved. For more than 350 MB, upload one ZIP file on its own (up to 6 GB).');
        }
    }

    /** Checks the object actually in storage: its real size, and the MIME type detected from its content. */
    public function assertStoredContent(FileUpload $upload): void
    {
        $disk = Storage::disk($upload->cloud_disk);

        if ((int) $disk->size($upload->cloud_key) !== (int) $upload->size_bytes) {
            $this->fail('"'.$upload->original_filename.'" did not upload completely. Please upload it again.');
        }

        $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($this->head($upload)));
        $required = self::REQUIRED_MIME_TYPES[$this->extension($upload->original_filename)] ?? null;

        if (in_array($mime, self::BLOCKED_MIME_TYPES, true) || ($required !== null && ! in_array($mime, $required, true))) {
            $this->fail('"'.$upload->original_filename.'" is not a valid file of its type (detected '.($mime ?: 'unknown').').');
        }
    }

    /** First few KB only — never pull a multi-GB object through PHP. */
    private function head(FileUpload $upload): string
    {
        $disk = Storage::disk($upload->cloud_disk);

        try {
            if (method_exists($disk, 'getClient')) {
                return (string) $disk->getClient()->getObject([
                    'Bucket' => config('filesystems.disks.'.$upload->cloud_disk.'.bucket'),
                    'Key' => $upload->cloud_key,
                    'Range' => 'bytes=0-8191',
                ])['Body'];
            }

            $stream = $disk->readStream($upload->cloud_key);

            try {
                return (string) fread($stream, 8192);
            } finally {
                fclose($stream);
            }
        } catch (Throwable $e) {
            report($e);
            $this->fail('"'.$upload->original_filename.'" could not be verified in storage. Please upload it again.');
        }
    }

    private function extension(string $name): string
    {
        return strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    }

    private function fail(string $message): never
    {
        // 'file' is the key the upload endpoints' JSON errors use; the Livewire tab re-keys it.
        throw ValidationException::withMessages(['file' => $message]);
    }
}
