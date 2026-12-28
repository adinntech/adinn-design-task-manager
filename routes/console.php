<?php
use Illuminate\Support\Facades\Artisan;
Artisan::command('inspire', function () { $this->comment('Create with clarity.'); })->purpose('Display an inspiring quote');

// Generated previews of printing files that nobody opened for a week (the files themselves are not touched).
Artisan::command('printing-previews:prune', function (\App\Services\PrintingFilePreviewService $previews) {
    $this->info($previews->prune().' preview(s) removed.');
})->purpose('Remove old generated previews of printing files')->daily();
