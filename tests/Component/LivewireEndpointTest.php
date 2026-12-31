<?php

namespace PuzzleSoft\GlobalSearch\Tests\Component;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\OrdersSearch;
use PuzzleSoft\GlobalSearch\Tests\TestCase;

/** Real HTTP requests through Laravel's kernel, without Livewire's test helpers. */
class LivewireEndpointTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->middleware('web')->get('/page', fn () => $this->app['blade.compiler']->render(
            '<!DOCTYPE html><html><head></head><body><livewire:global-search /></body></html>'
        ));
    }

    /** Historical regression 1, on the response itself. */
    public function test_livewire_javascript_is_served_unchanged(): void
    {
        $asset = collect(Route::getRoutes())->map->uri()->first(fn (string $uri) => preg_match('#livewire[^/]*/livewire(\.min)?\.js$#', $uri));
        $this->assertNotNull($asset);

        ob_start();
        $this->get('/'.$asset)->assertOk()->baseResponse->sendContent();
        $served = ob_get_clean();

        $original = file_get_contents(InstalledVersions::getInstallPath('livewire/livewire').'/dist/'.basename($asset));

        $this->assertSame(strlen($original), strlen($served));
        $this->assertSame(hash('sha256', $original), hash('sha256', $served));
    }

    public function test_page_has_no_output_before_the_document(): void
    {
        $this->assertStringStartsWith('<!DOCTYPE html>', $this->get('/page')->assertOk()->getContent());
    }

    public function test_search_works_through_the_update_endpoint(): void
    {
        $this->register(OrdersSearch::class);

        $page = $this->get('/page')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $page, $snapshot));

        $response = $this->withHeaders(['X-Livewire' => '1'])->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => html_entity_decode($snapshot[1]),
            'updates' => [],
            'calls' => [['path' => '', 'method' => 'searchAll', 'params' => ['abc'], 'metadata' => []]],
        ]]])->assertOk();

        $this->assertStringStartsWith('{', $response->getContent());
        $this->assertCount(10, $response->json('components.0.effects.returns.0'));
    }
}
