<?php

namespace App\Support\Storage;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem as LaravelDisk;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use Throwable;

/**
 * The "spaces" disk when STORAGE_TYPE=local. Every write, copy, move and delete happens in a folder
 * on this machine; the live bucket is never changed. Files that are not on this machine (uploaded
 * earlier, while STORAGE_TYPE=space) are still read from the bucket, so old attachments keep opening.
 */
class LocalSpacesAdapter implements FilesystemAdapter
{
    private readonly LocalFilesystemAdapter $local;

    private ?LaravelDisk $bucketDisk = null;

    /** @param  Closure(): LaravelDisk|null  $bucket  the live bucket, used for reading only; null = no bucket configured */
    public function __construct(private readonly string $root, private readonly ?Closure $bucket = null)
    {
        $this->local = new LocalFilesystemAdapter($root);
    }

    /** Files on this machine are served by the app; older files keep their bucket URL. */
    public function getUrl(string $path): string
    {
        $path = ltrim($path, '/');

        if ($this->bucket !== null && ($path === '' || ! $this->local->fileExists($path))) {
            return $this->bucketDisk()->url($path);
        }

        return url('/local-files/'.$path);
    }

    public function fileExists(string $path): bool
    {
        return $this->local->fileExists($path) || $this->inBucket(fn ($bucket) => $bucket->fileExists($path));
    }

    public function directoryExists(string $path): bool
    {
        return $this->local->directoryExists($path) || $this->inBucket(fn ($bucket) => $bucket->directoryExists($path));
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->local->write($path, $contents, $config);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->local->writeStream($path, $contents, $config);
    }

    public function read(string $path): string
    {
        return $this->isLocal($path) ? $this->local->read($path) : $this->bucketDriver()->read($path);
    }

    public function readStream(string $path)
    {
        return $this->isLocal($path) ? $this->local->readStream($path) : $this->bucketDriver()->readStream($path);
    }

    public function delete(string $path): void
    {
        $this->local->delete($path);
    }

    public function deleteDirectory(string $path): void
    {
        $this->local->deleteDirectory($path);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->local->createDirectory($path, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        if ($this->local->fileExists($path) || $this->local->directoryExists($path)) {
            $this->local->setVisibility($path, $visibility);
        }
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->isLocal($path)
            ? $this->local->visibility($path)
            : new FileAttributes($path, null, $this->bucketDriver()->visibility($path));
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->isLocal($path)
            ? $this->local->mimeType($path)
            : new FileAttributes($path, null, null, null, $this->bucketDriver()->mimeType($path));
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->isLocal($path)
            ? $this->local->lastModified($path)
            : new FileAttributes($path, null, null, $this->bucketDriver()->lastModified($path));
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->isLocal($path)
            ? $this->local->fileSize($path)
            : new FileAttributes($path, $this->bucketDriver()->fileSize($path));
    }

    public function listContents(string $path, bool $deep): iterable
    {
        if ($this->bucket === null || $this->local->directoryExists($path)) {
            return $this->local->listContents($path, $deep);
        }

        return $this->bucketDriver()->listContents($path, $deep);
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->copy($source, $destination, $config);
        $this->local->delete($source);
    }

    /** A bucket file may be the source (cloning an older task); the copy is always made on this machine. */
    public function copy(string $source, string $destination, Config $config): void
    {
        if ($this->isLocal($source)) {
            $this->local->copy($source, $destination, $config);

            return;
        }

        try {
            $stream = $this->bucketDriver()->readStream($source);
            $this->local->writeStream($destination, $stream, $config);

            if (is_resource($stream)) {
                fclose($stream);
            }
        } catch (Throwable $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }

    /** Without a bucket everything is treated as local, so a missing file gives the normal local error. */
    private function isLocal(string $path): bool
    {
        return $this->bucket === null || $this->local->fileExists($path);
    }

    /** An existence check must not break a page when the bucket cannot be reached (e.g. offline). */
    private function inBucket(Closure $check): bool
    {
        if ($this->bucket === null) {
            return false;
        }

        try {
            return $check($this->bucketDriver());
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function bucketDisk(): LaravelDisk
    {
        return $this->bucketDisk ??= ($this->bucket)();
    }

    private function bucketDriver(): \League\Flysystem\FilesystemOperator
    {
        return $this->bucketDisk()->getDriver();
    }
}
