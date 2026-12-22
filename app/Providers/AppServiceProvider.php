<?php

namespace App\Providers;

use App\Support\Storage\LocalSpacesAdapter;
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

    public function boot(): void
    {
        // STORAGE_TYPE=local: the 'spaces' disk is a folder on this machine (see config/filesystems.php).
        Storage::extend('local-spaces', function ($app, array $config) {
            $bucket = $config['bucket'] ?? null;
            $adapter = new LocalSpacesAdapter($config['root'], $bucket ? fn () => Storage::build($bucket) : null);

            return new FilesystemAdapter(new Filesystem($adapter, ['visibility' => 'public']), $adapter, $config);
        });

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


