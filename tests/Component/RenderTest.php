<?php

namespace PuzzleSoft\GlobalSearch\Tests\Component;

use DOMDocument;
use DOMElement;
use Livewire\Attributes\Renderless;
use Livewire\Livewire;
use PuzzleSoft\GlobalSearch\Components\GlobalSearch;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\ForbiddenSearch;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\OrdersSearch;
use PuzzleSoft\GlobalSearch\Tests\TestCase;
use ReflectionClass;
use ReflectionMethod;

class RenderTest extends TestCase
{
    /** @return list<DOMElement> */
    private function elements(string $html): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><html><body>'.$html.'</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return array_values(array_filter(
            iterator_to_array($document->getElementsByTagName('body')->item(0)->childNodes),
            fn ($node) => $node instanceof DOMElement
        ));
    }

    /** Historical regression 2: style and script were outside the root, so Livewire used the wrong element. */
    public function test_view_has_one_root_element_with_the_component_identity(): void
    {
        $component = Livewire::test('global-search');
        $elements = $this->elements($component->html());

        $this->assertCount(1, $elements);
        $this->assertSame('div', $elements[0]->tagName);
        $this->assertSame($component->id(), $elements[0]->getAttribute('wire:id'));
        $this->assertSame('ps-search', $elements[0]->getAttribute('class'));
        $this->assertSame(1, $elements[0]->getElementsByTagName('style')->length);
        $this->assertSame(1, $elements[0]->getElementsByTagName('script')->length);
    }

    /** Historical regression 3: the view did not pass $wire to Alpine. */
    public function test_view_passes_wire_to_alpine_as_second_argument(): void
    {
        $data = $this->elements(Livewire::test('global-search')->html())[0]->getAttribute('x-data');

        $this->assertMatchesRegularExpression('/^puzzleGlobalSearch\(.+, \$wire, .+\)$/s', $data);
        $this->assertStringContainsString(
            "Alpine.data('puzzleGlobalSearch', (settings, wire, commands, labels) =>",
            file_get_contents(__DIR__.'/../../resources/js/global-search.js')
        );
    }

    public function test_palette_is_teleported_and_hidden_until_opened(): void
    {
        Livewire::test('global-search')->assertSeeHtml('<template x-teleport="body">')->assertSeeHtml('x-cloak');
    }

    public function test_component_has_no_public_state(): void
    {
        $this->assertSame([], Livewire::test('global-search')->snapshot['data']);
    }

    public function test_actions_never_render_the_view_again(): void
    {
        $actions = array_filter(
            (new ReflectionClass(GlobalSearch::class))->getMethods(ReflectionMethod::IS_PUBLIC),
            fn (ReflectionMethod $method) => $method->class === GlobalSearch::class && $method->name !== 'render'
        );

        $this->assertCount(6, $actions);

        foreach ($actions as $action) {
            $this->assertCount(1, $action->getAttributes(Renderless::class), $action->name);
        }

        $this->register(OrdersSearch::class);
        $this->assertArrayNotHasKey('html', $this->invoke('searchAll', 'abc')->effects);
    }

    public function test_page_contains_only_authorized_commands(): void
    {
        $this->register(OrdersSearch::class, ForbiddenSearch::class);

        Livewire::test('global-search')->assertSee('Find order')->assertDontSee('Forbidden order');
    }

    public function test_settings_reach_the_browser(): void
    {
        config([
            'global-search.ui.theme' => 'dark',
            'global-search.ui.placeholder' => 'Find anything',
            'global-search.keyboard.shortcut' => 'alt+j',
        ]);

        Livewire::test('global-search')
            ->assertSeeHtml('data-theme="dark"')
            ->assertSee('Find anything')
            ->assertSee('alt+j');
    }

    public function test_configuration_published_by_an_old_version_still_renders(): void
    {
        config(['global-search' => ['commands' => []]]);

        Livewire::test('global-search')->assertOk();
    }
}
