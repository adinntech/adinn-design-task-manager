<?php

namespace App\Support\Printing;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optional voice notes of the Printing Operator (handover entry, pause). Same rules as the Operations review
 * voice notes: audio only, up to 10 MB, kept on the private disk and streamed only through an authorised route.
 */
class PrintingVoice
{
    public const DISK = 'local';

    public const MAX_KB = 10240;

    public const MIMES = 'webm,weba,ogg,oga,opus,mp3,mpga,m4a,mp4,aac,wav';

    private const TYPES = ['webm' => 'audio/webm', 'weba' => 'audio/webm', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg',
        'mp3' => 'audio/mpeg', 'mpga' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'mp4' => 'audio/mp4', 'aac' => 'audio/aac', 'wav' => 'audio/wav'];

    /** The uploaded voice note, or null when none was sent. A file that is not a valid recording is refused. */
    public static function validated(mixed $file, string $key = 'voice_note'): ?UploadedFile
    {
        if ($file === null || $file === '') {
            return null;
        }
        if (! $file instanceof UploadedFile || validator([$key => $file], [$key => ['file', 'max:'.self::MAX_KB, 'mimes:'.self::MIMES]])->fails()) {
            throw ValidationException::withMessages([$key => 'The voice note must be an audio file (webm, ogg, mp3, m4a or wav) of up to 10 MB.']);
        }

        return $file;
    }

    /** Stores the recording on the private disk. @return array{voice_path: string, voice_mime: string, voice_size: int} */
    public static function store(UploadedFile $file, string $folder): array
    {
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'webm');
        $ext = array_key_exists($ext, self::TYPES) ? $ext : 'webm';
        $path = $file->storeAs('printing/voice-notes/'.trim($folder, '/'), Str::uuid().'.'.$ext, self::DISK);
        if (! $path) {
            throw ValidationException::withMessages(['voice_note' => 'The voice note could not be saved. Try again.']);
        }

        return ['voice_path' => $path, 'voice_mime' => Str::limit((string) $file->getMimeType(), 100, ''), 'voice_size' => (int) $file->getSize()];
    }

    /** Removes a file stored by this request when the save that needed it failed. */
    public static function forget(?array $stored): void
    {
        if ($stored && filled($stored['voice_path'] ?? null)) {
            Storage::disk(self::DISK)->delete($stored['voice_path']);
        }
    }

    /** Streams the recording inline for the audio player (never a storage URL). */
    public static function stream(?string $path, string $name): Response
    {
        abort_if(blank($path), 404);
        $disk = Storage::disk(self::DISK);
        abort_unless($disk->exists($path), 404);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return $disk->response($path, $name.'.'.$ext, [
            'Content-Type' => self::TYPES[$ext] ?? 'audio/webm',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; media-src 'self'",
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }
}
