<?php

namespace App\Services;

use Closure;
use GdImage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Previews of the printing files and Progress Update files of a ticket. The stored original is only ever read.
 *
 *  - PNG / JPG / WebP / GIF: the original itself, or for a very large file one reduced render of it.
 *  - ZIP: the JPG / JPEG images inside, as thumbnails and larger views made one by one when asked for.
 *
 * What was made is kept on the private local disk under print-previews/<hash of the stored path>. A stored
 * path never gets other content, so a preview stays valid; prune() drops what nobody opened lately.
 */
class PrintingFilePreviewService
{
    /** Up to these limits an image is shown exactly as uploaded; above them as a reduced render. */
    public const EXACT_BYTES = 25 * 1024 * 1024;

    public const EXACT_PIXELS = 40_000_000;

    /** Print files are this large: 117 x 96 inch at 100 dpi has 112 million. Decoding takes about 4 bytes of memory per pixel. */
    public const MAX_PIXELS = 250_000_000;

    public const MAX_IMAGE_BYTES = PrintingFileUploadPolicy::MAX_COMBINED_BYTES;

    public const MAX_ZIP_BYTES = 500 * 1024 * 1024;

    public const MAX_ZIP_ENTRIES = 5000;

    public const MAX_ZIP_IMAGES = 200;

    public const MAX_ENTRY_BYTES = 300 * 1024 * 1024;

    public const MAX_ZIP_RATIO = 100;

    private const IMAGES = ['jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP, 'gif' => IMAGETYPE_GIF];

    private const RENDER_SIDE = 5000;

    private const SIZES = ['thumb' => [420, 72], 'view' => [2000, 82]];

    private const DIRECTORY = 'print-previews';

    private const VERSION = 2;

    /** What the inks look like on paper, for each mix of cyan (1), magenta (2) and yellow (4). */
    private const INKS = [[255, 255, 255], [0, 174, 239], [236, 0, 140], [46, 49, 146], [255, 242, 0], [0, 166, 81], [237, 28, 36], [35, 31, 32]];

    public static function keyFor(array $file): string
    {
        return substr(sha1(($file['disk'] ?? 'spaces').'|'.($file['path'] ?? '')), 0, 20);
    }

    /**
     * @return array{state: string, kind: string, message: string, reduced: bool, items: array<int, array{name: string, width: int, height: int}>, skipped: int, unread?: list<string>}
     *                                                                                                                                                                                  state: ok, unsupported, too_large, error; kind: original, zip
     */
    public function describe(array $file): array
    {
        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $kind = $extension === 'zip' ? 'zip' : 'original';

        if (! in_array($extension, [...array_keys(self::IMAGES), 'zip'], true)) {
            return $this->result('unsupported', $kind, 'There is no preview for '.($extension !== '' ? strtoupper($extension) : 'this type of').' files. Download the file to open it.');
        }

        try {
            return $this->locked($file, function (string $dir) use ($file, $kind) {
                $saved = $dir.'/info.json';
                if (is_file($saved) && is_array($info = json_decode((string) file_get_contents($saved), true)) && ($info['version'] ?? 0) === self::VERSION) {
                    touch($saved);

                    return $info;
                }

                $disk = Storage::disk($file['disk'] ?? 'spaces');
                if (! $disk->exists($file['path'])) { // not kept either
                    return $this->result('error', $kind, 'This file is no longer in storage, so it cannot be shown.');
                }

                foreach (glob($dir.'/*') ?: [] as $old) { // made by an earlier version
                    if (basename($old) !== 'lock') {
                        @unlink($old);
                    }
                }
                $info = ['version' => self::VERSION, 'bytes' => $disk->size($file['path'])] + ($kind === 'zip' ? $this->openZip($file, $dir) : $this->openImage($file, $dir));
                $this->write($saved, (string) json_encode($info, JSON_INVALID_UTF8_SUBSTITUTE));

                return $info;
            });
        } catch (Throwable $e) {
            report($e); // not kept: storage may answer next time

            return $this->result('error', $kind, 'The preview could not be made. Try again, or download the file.');
        }
    }

    /** Local path of one picture of the preview; null when there is none. */
    public function picture(array $file, int $item, string $size): ?string
    {
        $info = $this->describe($file);
        if ($info['state'] !== 'ok' || ! isset($info['items'][$item])) {
            return null;
        }

        $dir = $this->directory($file);
        if ($info['kind'] === 'original') {
            return is_file($dir.'/original') ? $dir.'/original' : null;
        }

        $path = $dir.'/'.$item.'-'.$size.'.jpg';
        if (is_file($path)) {
            return $path;
        }

        try {
            return $this->locked($file, function (string $dir) use ($info, $item, $size, $path) {
                if (! is_file($path)) {
                    $entry = $dir.'/entry-'.$item.'.tmp';
                    try {
                        $this->extract($dir.'/archive.zip', (int) $info['items'][$item]['entry'], $entry);
                        // A print-size image takes seconds to open, so all its sizes are made at once.
                        $sizes = $this->isLarge($entry) ? array_reverse(array_keys(self::SIZES)) : [$size];
                        $this->render($entry, array_map(fn ($s) => [$dir.'/'.$item.'-'.$s.'.jpg', ...self::SIZES[$s]], $sizes));
                    } finally {
                        @unlink($entry);
                    }
                }

                return $path;
            });
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Local path of a small JPEG of one picture (also of an original), for comparing; null when there is none. */
    public function sample(array $file, int $item): ?string
    {
        $info = $this->describe($file);
        if ($info['state'] !== 'ok' || $info['kind'] !== 'original') {
            return $this->picture($file, $item, 'thumb');
        }

        return $item === 0 ? $this->keep($file, '0-thumb.jpg', fn (string $path, string $dir) => $this->render($dir.'/original', [[$path, ...self::SIZES['thumb']]])) : null;
    }

    /**
     * A file made from a previewed file and kept beside its preview.
     *
     * @param  Closure(string, string): mixed  $make  gets the path to write and the folder of the preview
     */
    public function keep(array $file, string $name, Closure $make): ?string
    {
        $path = $this->directory($file).'/'.$name;
        if (is_file($path)) {
            return $path;
        }

        try {
            return $this->locked($file, function (string $dir) use ($path, $make) {
                if (! is_file($path)) {
                    $make($path, $dir);
                }

                return $path;
            });
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** The picture as browsers show it (turned by its EXIF note). A CMYK picture still needs paperColours(). */
    public function load(string $path): GdImage
    {
        return $this->upright($this->decode($path), $path);
    }

    public function isCmyk(string $path): bool
    {
        $size = @getimagesize($path);

        return $size && $size[2] === IMAGETYPE_JPEG && ($size['channels'] ?? 3) === 4;
    }

    /**
     * GD turns CMYK into much too bright and strong colours. This gives them about the colours of the printed inks, as
     * other programs show them, so a print file can be compared with an RGB picture of it.
     */
    public function paperColours(GdImage $image): GdImage
    {
        [$w, $h] = [imagesx($image), imagesy($image)];
        $known = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgb = imagecolorat($image, $x, $y) & 0xFCFCFC;
                if (! isset($known[$rgb])) {
                    $ink = [1 - (($rgb >> 16) & 255) / 252, 1 - (($rgb >> 8) & 255) / 252, 1 - ($rgb & 255) / 252];
                    $sum = [0.0, 0.0, 0.0];
                    foreach (self::INKS as $mix => $colour) {
                        $part = ($mix & 1 ? $ink[0] : 1 - $ink[0]) * ($mix & 2 ? $ink[1] : 1 - $ink[1]) * ($mix & 4 ? $ink[2] : 1 - $ink[2]);
                        foreach ($colour as $c => $value) {
                            $sum[$c] += $part * $value;
                        }
                    }
                    $known[$rgb] = ((int) round($sum[0]) << 16) | ((int) round($sum[1]) << 8) | (int) round($sum[2]);
                }
                imagesetpixel($image, $x, $y, $known[$rgb]);
            }
        }

        return $image;
    }

    public function forget(array $file): void
    {
        Storage::disk('local')->deleteDirectory(self::DIRECTORY.'/'.self::keyFor($file));
    }

    /** Removes the previews not opened for some days. */
    public function prune(int $days = 7): int
    {
        $disk = Storage::disk('local');
        $removed = 0;
        foreach ($disk->directories(self::DIRECTORY) as $directory) {
            $info = $disk->path($directory.'/info.json');
            $used = is_file($info) ? filemtime($info) : @filemtime($disk->path($directory));
            if ($used !== false && $used < now()->subDays($days)->getTimestamp()) {
                $disk->deleteDirectory($directory);
                $removed++;
            }
        }

        return $removed;
    }

    private function openImage(array $file, string $dir): array
    {
        if (Storage::disk($file['disk'] ?? 'spaces')->size($file['path']) > self::MAX_IMAGE_BYTES) {
            return $this->result('too_large', 'original', 'This image is too large to preview. Download the file to open it.');
        }

        $copy = $dir.'/copy.tmp';
        try {
            $this->copy($file, $copy);
            $size = @getimagesize($copy);
            if (! $size || ! in_array($size[2], self::IMAGES, true)) {
                return $this->result('error', 'original', 'This file is damaged or is not a real image.');
            }

            [$width, $height] = $size;
            $reduced = filesize($copy) > self::EXACT_BYTES || $width * $height > self::EXACT_PIXELS;
            if ($reduced && $width * $height > self::MAX_PIXELS) {
                return $this->result('too_large', 'original', 'This image ('.$width.' × '.$height.' pixels) is too large to preview. Download the file to open it.');
            }

            $reduced ? $this->render($copy, [[$dir.'/original', self::RENDER_SIDE, 88]]) : rename($copy, $dir.'/original');
        } finally {
            @unlink($copy);
        }

        return ['reduced' => $reduced, 'items' => [['name' => $file['name'], 'width' => $width, 'height' => $height]]] + $this->result('ok', 'original');
    }

    private function openZip(array $file, string $dir): array
    {
        if (Storage::disk($file['disk'] ?? 'spaces')->size($file['path']) > self::MAX_ZIP_BYTES) {
            return $this->result('too_large', 'zip', 'This ZIP is larger than '.(self::MAX_ZIP_BYTES / 1024 / 1024).' MB, too large to preview. Download the file to open it.');
        }

        $archive = $dir.'/archive.zip';
        $this->copy($file, $archive);
        $zip = new ZipArchive;
        if ($zip->open($archive, ZipArchive::RDONLY) !== true) {
            @unlink($archive);

            return $this->result('error', 'zip', 'This ZIP is damaged and could not be opened.');
        }

        $items = [];
        $unread = [];
        $skipped = 0;
        try {
            if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
                return $this->result('too_large', 'zip', 'This ZIP holds too many files to preview. Download the file to open it.');
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $name = str_replace('\\', '/', (string) ($entry['name'] ?? ''));
                $base = basename($name);
                if ($entry === false || str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || str_starts_with($base, '.')) {
                    continue; // folders and system files
                }

                $image = in_array(strtolower(pathinfo($base, PATHINFO_EXTENSION)), ['jpg', 'jpeg'], true);
                $safe = $entry['size'] > 0 && $entry['size'] <= self::MAX_ENTRY_BYTES && ($entry['encryption_method'] ?? 0) === ZipArchive::EM_NONE
                    && $entry['size'] <= max(1, $entry['comp_size']) * self::MAX_ZIP_RATIO;
                if (! $image || ! $safe || count($items) >= self::MAX_ZIP_IMAGES) {
                    $skipped++;
                    if ($image && ! $safe && count($unread) < 20) {
                        $unread[] = mb_strimwidth(mb_scrub($base), 0, 200, '…');
                    }

                    continue;
                }

                // The name is only ever shown: files made from the archive are numbered.
                $items[] = ['name' => mb_strimwidth(mb_scrub($base), 0, 200, '…'), 'width' => 0, 'height' => 0, 'entry' => $i];
            }
        } finally {
            $zip->close();
            if ($items === []) {
                @unlink($archive);
            }
        }

        if ($items === [] && $unread !== []) {
            return ['skipped' => $skipped, 'unread' => $unread] + $this->result('too_large', 'zip', 'The images in this ZIP are too large or cannot be opened safely. Download the file to open it.');
        }

        return $items === []
            ? ['skipped' => $skipped] + $this->result('unsupported', 'zip', 'There are no JPG / JPEG images in this ZIP that can be previewed. Download the file to open it.')
            : ['items' => $items, 'skipped' => $skipped, 'unread' => $unread] + $this->result('ok', 'zip');
    }

    /** Copies one entry out, never more than allowed: the size written in the archive may be false. */
    private function extract(string $archive, int $index, string $target): void
    {
        $zip = new ZipArchive;
        if ($zip->open($archive, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The cached archive could not be opened.');
        }

        try {
            $in = $zip->getStreamIndex($index) ?: throw new RuntimeException('The image could not be read from the ZIP.');
            $out = fopen($target, 'wb');
            $copied = stream_copy_to_stream($in, $out, self::MAX_ENTRY_BYTES + 1);
            fclose($in);
            fclose($out);
            if ($copied === false || $copied < 1 || $copied > self::MAX_ENTRY_BYTES) {
                throw new RuntimeException('The image in the ZIP is damaged or larger than it states.');
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * JPEGs of the picture, each inside a square of its side, never enlarged, in its own proportions.
     *
     * @param  non-empty-list<array{0: string, 1: int, 2: int}>  $targets  path, side and quality, the largest first
     */
    private function render(string $source, array $targets): void
    {
        $turn = $this->isLarge($source) ? $this->oneAtATime() : null;
        try {
            $image = $this->shrink($this->decode($source), $targets[0][1]);
        } finally {
            if ($turn) {
                fclose($turn); // gives the lock back
            }
        }
        if ($this->isCmyk($source)) {
            $this->paperColours($image);
        }
        $image = $this->upright($image, $source);
        foreach ($targets as [$target, $side, $quality]) {
            $this->save($this->shrink($image, $side), $target, $quality);
        }
    }

    private function shrink(GdImage $image, int $side): GdImage
    {
        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1, $side / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // JPEG has no transparency
        imagecopyresampled($out, $image, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);

        return $out;
    }

    private function isLarge(string $source): bool
    {
        $size = @getimagesize($source);

        return $size && $size[0] * $size[1] > self::EXACT_PIXELS;
    }

    /** Large images are opened one after another on the whole server: each takes hundreds of MB of memory. @return resource */
    private function oneAtATime()
    {
        $lock = fopen(Storage::disk('local')->path(self::DIRECTORY).'/large.lock', 'c') ?: throw new RuntimeException('The preview folder is not writable.');
        flock($lock, LOCK_EX);

        return $lock;
    }

    /** Memory this server can still give, in bytes; null when it does not say (Windows). */
    protected function freeMemory(): ?int
    {
        $free = [];
        if (preg_match('/^MemAvailable:\s+(\d+) kB/m', (string) @file_get_contents('/proc/meminfo'), $m)) {
            $free[] = (int) $m[1] * 1024;
        }
        $most = trim((string) @file_get_contents('/sys/fs/cgroup/memory.max')); // the limit of a container
        if (ctype_digit($most)) {
            $free[] = max(0, (int) $most - (int) @file_get_contents('/sys/fs/cgroup/memory.current'));
        }

        return $free === [] ? null : min($free);
    }

    public function save(GdImage $image, string $target, int $quality): void
    {
        imageinterlace($image, true);
        if (! imagejpeg($image, $target.'.part', $quality)) {
            throw new RuntimeException('The preview could not be written.');
        }
        rename($target.'.part', $target);
    }

    private function decode(string $source): GdImage
    {
        $size = @getimagesize($source);
        if (! $size || ! in_array($size[2], self::IMAGES, true) || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw new RuntimeException('Not a supported image, or too many pixels.');
        }

        $needed = $size[0] * $size[1] * 5 + 160 * 1024 * 1024;
        if ($size[0] * $size[1] > self::EXACT_PIXELS && ($free = $this->freeMemory()) !== null && $free < $size[0] * $size[1] * 4.5 + 64 * 1024 * 1024) {
            throw new RuntimeException('Not enough free memory on the server to open this large image now.');
        }
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit < $needed) {
            ini_set('memory_limit', (string) $needed);
        }

        $image = match ($size[2]) {
            IMAGETYPE_PNG => @imagecreatefrompng($source),
            IMAGETYPE_WEBP => @imagecreatefromwebp($source),
            IMAGETYPE_GIF => @imagecreatefromgif($source),
            default => @imagecreatefromjpeg($source),
        };
        if (! $image instanceof GdImage) {
            throw new RuntimeException('The image could not be decoded.');
        }

        return $image;
    }

    /** Browsers turn a photo by its EXIF orientation; a copy loses that note, so it is turned here. */
    private function upright(GdImage $out, string $source): GdImage
    {
        $turn = (@getimagesize($source) ?: [2 => 0])[2] === IMAGETYPE_JPEG ? (int) ((@exif_read_data($source) ?: [])['Orientation'] ?? 1) : 1;
        if (in_array($turn, [2, 4, 5, 7], true)) {
            imageflip($out, $turn === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        $angle = [3 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$turn] ?? 0;

        return $angle ? imagerotate($out, $angle, 0) : $out;
    }

    private function copy(array $file, string $target): void
    {
        $in = Storage::disk($file['disk'] ?? 'spaces')->readStream($file['path']);
        if (! is_resource($in)) {
            throw new RuntimeException('The stored file could not be read.');
        }
        $out = fopen($target, 'wb');
        try {
            if (stream_copy_to_stream($in, $out) === false) {
                throw new RuntimeException('The stored file could not be copied.');
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /** One request at a time makes the previews of a file; the others wait and find them made. */
    private function locked(array $file, Closure $work): mixed
    {
        $dir = $this->directory($file);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @set_time_limit(180);

        $lock = fopen($dir.'/lock', 'c');
        if (! $lock) {
            throw new RuntimeException('The preview folder is not writable.');
        }
        try {
            flock($lock, LOCK_EX);

            return $work($dir);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function directory(array $file): string
    {
        return Storage::disk('local')->path(self::DIRECTORY.'/'.self::keyFor($file));
    }

    private function write(string $path, string $content): void
    {
        file_put_contents($path.'.part', $content);
        rename($path.'.part', $path);
    }

    private function result(string $state, string $kind, string $message = ''): array
    {
        return ['state' => $state, 'kind' => $kind, 'message' => $message, 'reduced' => false, 'items' => [], 'skipped' => 0];
    }
}
