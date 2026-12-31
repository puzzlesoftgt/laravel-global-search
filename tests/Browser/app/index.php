<?php

/**
 * Router script of the browser test application: a Testbench skeleton plus the package under test.
 *
 * tests/Browser/support/server.js starts one server per Playwright worker and sets:
 * GS_PACKAGE_DIR  package with its own vendor/ (this repository or a lane of scripts/lane.php)
 * GS_APP_DIR      private copy of Testbench's Laravel skeleton. Laravel writes caches while it starts, so
 *                 servers that share the skeleton in vendor/ collide
 * GS_APP_KEY      random key of this server
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\Foundation\Application;
use PuzzleSoft\GlobalSearch\GlobalSearchServiceProvider;
use PuzzleSoft\GlobalSearch\Tests\Browser\app\TestApplicationProvider;

require getenv('GS_PACKAGE_DIR').'/vendor/autoload.php';

$app = Application::create(
    basePath: getenv('GS_APP_DIR'),
    options: ['extra' => [
        'dont-discover' => ['*'],
        'providers' => [TestApplicationProvider::class, LivewireServiceProvider::class, GlobalSearchServiceProvider::class],
    ]],
);

$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request = Request::capture())->send();
$kernel->terminate($request, $response);
