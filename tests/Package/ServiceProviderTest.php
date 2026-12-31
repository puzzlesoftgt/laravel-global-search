<?php

namespace PuzzleSoft\GlobalSearch\Tests\Package;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PuzzleSoft\GlobalSearch\Components\GlobalSearch as Component;
use PuzzleSoft\GlobalSearch\Facades\GlobalSearch;
use PuzzleSoft\GlobalSearch\GlobalSearchServiceProvider;
use PuzzleSoft\GlobalSearch\Services\SearchManager;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\CreateOrder;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\OrdersSearch;
use PuzzleSoft\GlobalSearch\Tests\TestCase;

class ServiceProviderTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    public function test_composer_announces_the_provider_to_laravel(): void
    {
        $manifest = json_decode(file_get_contents(self::ROOT.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([GlobalSearchServiceProvider::class], $manifest['extra']['laravel']['providers']);
    }

    public function test_component_is_registered_with_its_public_name(): void
    {
        $this->assertInstanceOf(Component::class, Livewire::test('global-search')->instance());
    }

    public function test_component_tag_and_directive_both_render(): void
    {
        foreach (['<livewire:global-search />', "@livewire('global-search')"] as $template) {
            $this->assertStringContainsString('puzzleGlobalSearch(', $this->blade($template)->__toString());
        }
    }

    public function test_manager_is_shared_and_available_through_the_facade(): void
    {
        $this->assertSame($this->app->make(SearchManager::class), $this->app->make(SearchManager::class));
        $this->assertSame($this->app->make(SearchManager::class), GlobalSearch::getFacadeRoot());
    }

    public function test_default_configuration(): void
    {
        $this->assertSame(require self::ROOT.'/config/global-search.php', config('global-search'));
        $this->assertSame(['shortcut' => 'mod+k', 'enabled' => true, 'prevent_default' => true], config('global-search.keyboard'));
        $this->assertSame(['debounce' => 200, 'min_characters' => 2, 'max_results' => 10], config('global-search.search'));
        $this->assertSame([], config('global-search.commands'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function publishable(): iterable
    {
        yield 'configuration' => ['global-search-config', 'config/global-search.php', 'config/global-search.php'];
        yield 'translations' => ['global-search-translations', 'lang/es/global-search.php', 'lang/vendor/global-search/es/global-search.php'];
        yield 'view' => ['global-search-views', 'resources/views/global-search.blade.php', 'resources/views/vendor/global-search/global-search.blade.php'];
        yield 'stylesheet' => ['global-search-css', 'resources/css/global-search.css', 'resources/vendor/global-search/global-search.css'];
    }

    #[DataProvider('publishable')]
    public function test_resource_can_be_published(string $tag, string $source, string $target): void
    {
        $paths = ServiceProvider::pathsToPublish(GlobalSearchServiceProvider::class, $tag);

        $this->assertCount(1, $paths);

        $from = realpath(array_key_first($paths));
        $to = str_replace('\\', '/', reset($paths));

        $this->assertNotFalse($from);

        // The published path is a file or the folder that contains it.
        $file = is_dir($from) ? $from.'/'.ltrim(substr(realpath(self::ROOT.'/'.$source), strlen($from)), '\\/') : $from;

        $this->assertFileEquals(self::ROOT.'/'.$source, $file);
        $this->assertStringContainsString(is_dir($from) ? 'vendor/global-search' : $target, $to);
    }

    public function test_publishing_copies_the_files(): void
    {
        $this->artisan('vendor:publish', ['--tag' => ['global-search-config', 'global-search-translations']])->assertSuccessful();

        $this->assertFileEquals(self::ROOT.'/config/global-search.php', $this->temporary.'/config/global-search.php');
        $this->assertFileEquals(self::ROOT.'/lang/es/global-search.php', $this->temporary.'/lang/vendor/global-search/es/global-search.php');
    }

    public function test_labels_follow_the_locale(): void
    {
        $this->app->setLocale('es');
        Livewire::test('global-search')->assertSee('Navegar');

        $this->app->setLocale('en');
        Livewire::test('global-search')->assertSee('Navigate');
    }

    public function test_translations_have_the_same_keys_and_no_empty_text(): void
    {
        $english = require self::ROOT.'/lang/en/global-search.php';
        $spanish = require self::ROOT.'/lang/es/global-search.php';

        $this->assertSame(array_keys($english), array_keys($spanish));
        $this->assertNotContains('', $english);
        $this->assertNotContains('', $spanish);
    }

    public function test_every_label_has_a_translation(): void
    {
        Livewire::test('global-search')->assertDontSee('global-search::global-search.');
    }

    public function test_generator_is_available_in_the_console(): void
    {
        $this->assertArrayHasKey('make:global-search', $this->app->make(Kernel::class)->all());
    }

    public function test_configured_commands_are_registered_once(): void
    {
        config(['global-search.commands' => [OrdersSearch::class, CreateOrder::class]]);
        $manager = $this->app->make(SearchManager::class);

        $manager->register(config('global-search.commands'));
        $manager->register(OrdersSearch::class);

        $this->assertSame([OrdersSearch::class, CreateOrder::class], $manager->commands()->map(fn ($command) => $command::class)->all());
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidCommands(): iterable
    {
        yield 'missing class' => ['App\\Search\\Missing'];
        yield 'class that is not a command' => [self::class];
        yield 'object' => [[new \stdClass]];
    }

    #[DataProvider('invalidCommands')]
    public function test_invalid_command_is_rejected(array|string $command): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->app->make(SearchManager::class)->register($command);
    }
}
