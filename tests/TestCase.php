<?php

namespace PuzzleSoft\GlobalSearch\Tests;

use Illuminate\Filesystem\Filesystem;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as Testbench;
use PuzzleSoft\GlobalSearch\GlobalSearchServiceProvider;
use PuzzleSoft\GlobalSearch\Services\SearchManager;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\Recorder;

abstract class TestCase extends Testbench
{
    /** Private to each test, so that parallel runs never share a file. */
    protected string $temporary;

    protected function setUp(): void
    {
        $this->temporary = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gs-test-'.bin2hex(random_bytes(8));

        foreach (['app', 'bootstrap/cache', 'config', 'lang', 'resources', 'storage/framework/cache', 'storage/framework/views', 'storage/framework/sessions', 'storage/logs'] as $directory) {
            mkdir($this->temporary.'/'.$directory, 0777, true);
        }

        Recorder::reset();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem)->deleteDirectory($this->temporary);
    }

    /** Laravel writes its package manifest while it starts. In the shared skeleton, parallel runs collide. */
    protected function resolveApplication()
    {
        return tap(parent::resolveApplication(), fn ($app) => $app->useBootstrapPath($this->temporary.DIRECTORY_SEPARATOR.'bootstrap'));
    }

    protected function getPackageProviders($app): array
    {
        return [LivewireServiceProvider::class, GlobalSearchServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // Resolve the "App\" namespace from the skeleton before app/ moves to the temporary directory.
        $app->getNamespace();

        $app->useAppPath($this->temporary.DIRECTORY_SEPARATOR.'app');
        $app->useConfigPath($this->temporary.DIRECTORY_SEPARATOR.'config');
        $app->useLangPath($this->temporary.DIRECTORY_SEPARATOR.'lang');
        $app->useStoragePath($this->temporary.DIRECTORY_SEPARATOR.'storage');

        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'logging.default' => 'null',
            'session.driver' => 'array',
            'view.compiled' => $this->temporary.'/storage/framework/views',
        ]);
    }

    /** @param class-string ...$commands */
    protected function register(string ...$commands): SearchManager
    {
        $manager = $this->app->make(SearchManager::class);
        $manager->register($commands);

        return $manager;
    }

    protected function invoke(string $method, mixed ...$arguments): Testable
    {
        return Livewire::test('global-search')->call($method, ...$arguments);
    }

    /** The value that the browser receives from a call to a component method. */
    protected function returned(string $method, mixed ...$arguments): mixed
    {
        $component = $this->invoke($method, ...$arguments)->assertOk();

        $this->assertArrayHasKey('returns', $component->effects);

        return $component->effects['returns'][0];
    }
}
