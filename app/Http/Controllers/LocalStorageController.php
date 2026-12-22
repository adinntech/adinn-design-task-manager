<?php

namespace App\Http\Controllers;

use App\Models\FileUpload;
use App\Services\LocalMultipartStore;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\WhitespacePathNormalizer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * STORAGE_TYPE=local only (404 otherwise): what the bucket does in "space" mode. Receives upload
 * parts on short-lived signed URLs and serves the stored files by their path.
 */
class LocalStorageController extends Controller
{
    /** Shown in the browser; every other type is downloaded, because these files share the app's own address. */
    private const INLINE = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'pdf', 'mp4', 'webm', 'mov', 'm4v', 'mp3', 'wav', 'ogg', 'm4a'];

    public function part(Request $request, LocalMultipartStore $store, string $uuid, int $part): Response
    {
        abort_unless(LocalMultipartStore::enabled(), 404);

        $upload = FileUpload::query()->where('uuid', $uuid)->where('status', 'uploading')->firstOrFail();
        abort_unless(LocalMultipartStore::owns($upload), 404);
        abort_unless($store->putPart($upload, $part, $request->getContent(true)), 422, 'The part is incomplete.');

        return response('', 200);
    }

    public function show(string $path): BinaryFileResponse
    {
        abort_unless(LocalMultipartStore::enabled(), 404);

        try {
            $path = (new WhitespacePathNormalizer)->normalizePath($path);
        } catch (Throwable) {
            abort(404);
        }

        $file = Storage::disk('spaces')->path($path);
        abort_unless($path !== '' && is_file($file), 404);

        $inline = in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::INLINE, true);

        $response = response()->file($file, ['X-Content-Type-Options' => 'nosniff']);

        return $inline ? $response : $response->setContentDisposition('attachment');
    }
}
