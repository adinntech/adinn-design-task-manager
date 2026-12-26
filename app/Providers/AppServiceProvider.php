<?php

namespace App\Providers;

use App\Events\Operations\OperationsCalendarChanged;
use App\Support\Storage\LocalSpacesAdapter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Illuminate\Support\Facades\Route;
use League\Flysystem\Filesystem;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    /**
     * Live calendar: any write to a table the calendar shows (including raw updates, which fire no model
     * events) sends one OperationsCalendarChanged after the transaction commits. Once per request. A socket
     * problem never affects the request that made the change.
     */
    private function broadcastCalendarChanges(): void
    {
        $tables = array_map(fn (string $m) => (new $m)->getTable(), [
            \App\Models\DesignTask::class, \App\Models\PrintingAllocation::class, \App\Models\PrintingCollection::class,
            \App\Models\OperationsReviewCycle::class, \App\Models\PrintingEvent::class, \App\Models\OperationsOutsourceJob::class,
        ]);
        $queued = false;
        DB::listen(function (QueryExecuted $query) use ($tables, &$queued) {
            if ($queued || ! preg_match('/^\s*(?:insert\s+into|update|delete\s+from)\s+[`"]?(\w+)[`"]?/i', $query->sql, $m) || ! in_array(strtolower($m[1]), $tables, true)) {
                return;
            }
            $queued = true;
            DB::afterCommit(function () use (&$queued) {
                $queued = false;
                try {
                    event(new OperationsCalendarChanged);
                } catch (\Throwable $e) {
                    Log::warning('Calendar broadcast failed', ['error' => $e->getMessage()]);
                }
            });
        });
    }

    public function boot(): void
    {
        // STORAGE_TYPE=local: the 'spaces' disk is a folder on this machine (see config/filesystems.php).
        Storage::extend('local-spaces', function ($app, array $config) {
            $bucket = $config['bucket'] ?? null;
            $adapter = new LocalSpacesAdapter($config['root'], $bucket ? fn () => Storage::build($bucket) : null);

            return new FilesystemAdapter(new Filesystem($adapter, ['visibility' => 'public']), $adapter, $config);
        });

        $this->broadcastCalendarChanges();

        if ($this->app->environment('production')) {
            URL::forceRootUrl(config('app.url'));
            URL::forceScheme('https');



Livewire::setUpdateRoute(function ($handle) {
                return Route::post(
                    '/livewire-da2b704c/update',
                    $handle
                );
            });

        }
    }
}


