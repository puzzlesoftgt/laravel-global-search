<?php

namespace PuzzleSoft\GlobalSearch\Tests\Browser\app;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands;

/** Pages and configuration of the browser test application. */
class TestApplicationProvider extends ServiceProvider
{
    private const CONFIGURABLE = ['global-search.keyboard', 'global-search.search', 'global-search.ui', 'livewire.csp_safe'];

    public function register(): void
    {
        config([
            'app.debug' => true,
            'app.key' => getenv('GS_APP_KEY'),
            'cache.default' => 'file',
            'cache.stores.file.path' => storage_path('framework/cache'),
            'logging.default' => 'null',
            'session.driver' => 'file',
            'session.files' => storage_path('framework/sessions'),
            'view.compiled' => storage_path('framework/views'),
        ]);

        // The complete configuration, as in a published file. Laravel merges only the first level, so without this
        // a test that sets "keyboard.enabled" would also remove "keyboard.shortcut".
        config(['global-search' => require getenv('GS_PACKAGE_DIR').'/config/global-search.php']);
        config(['global-search.commands' => [
            Commands\OrdersSearch::class,
            Commands\NotesSearch::class,
            Commands\CreateOrder::class,
            Commands\ClearCache::class,
            Commands\TransferOrder::class,
            Commands\ForbiddenSearch::class,
            Commands\FailingSearch::class,
        ]]);

        // Lets one test change the configuration without affecting the others.
        foreach (json_decode($_COOKIE['gs_config'] ?? '[]', true) ?: [] as $key => $value) {
            if (Str::startsWith($key, self::CONFIGURABLE)) {
                config([$key => $value]);
            }
        }
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/views', 'app');
        Livewire::component('host', Host::class);

        Route::middleware('web')->group(function () {
            foreach ([
                'one' => [],
                'two' => [],
                'host' => ['host' => true],
                'without' => ['host' => true, 'instances' => 0],
                'double' => ['instances' => 2],
                'persist-one' => ['persist' => true],
                'persist-two' => ['persist' => true],
                'modal' => ['modal' => true],
            ] as $name => $options) {
                Route::get('/'.$name, fn () => view('app::page', ['name' => $name, 'instances' => 1, 'host' => false, 'persist' => false, 'modal' => false, ...$options]));
            }

            Route::get('/opened/{path}', fn (string $path) => view('app::opened', ['path' => $path]))->where('path', '.*');
        });

        // The versions that really answer, not the ones that somebody asked for.
        Route::get('/versions', fn () => [
            'php' => PHP_VERSION,
            'laravel' => $this->app->version(),
            'livewire' => ltrim(InstalledVersions::getPrettyVersion('livewire/livewire'), 'v'),
            'package' => realpath(InstalledVersions::getRootPackage()['install_path']),
        ]);

        Route::get('/favicon.ico', fn () => response()->noContent());
    }
}
