<?php

namespace PuzzleSoft\GlobalSearch\Tests\Search;

use Illuminate\Support\Facades\Exceptions;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PuzzleSoft\GlobalSearch\Dependencies\SearchDependency;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\CreateOrder;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\FailingSearch;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\NotesSearch;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\OrdersSearch;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\Recorder;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\TransferOrder;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\WrongTypeSearch;
use PuzzleSoft\GlobalSearch\Tests\TestCase;
use RuntimeException;

class SearchTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function shortQueries(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['     '];
        yield 'one character' => ['a'];
        yield 'one character with spaces' => ['  a  '];
        yield 'one character of several bytes' => ['ñ'];
    }

    #[DataProvider('shortQueries')]
    public function test_short_query_searches_nothing(string $query): void
    {
        $this->register(OrdersSearch::class);

        $this->assertSame([], $this->returned('searchAll', $query));
        $this->assertSame([], $this->returned('searchDependency', OrdersSearch::class, 'order', $query));
        $this->assertSame([], Recorder::$searches);
    }

    public function test_minimum_length_is_configurable_and_counts_characters(): void
    {
        $this->register(OrdersSearch::class);
        config(['global-search.search.min_characters' => 3]);

        $this->assertSame([], $this->returned('searchAll', 'ñá'));
        $this->assertNotSame([], $this->returned('searchAll', 'ñáé'));
    }

    public function test_command_receives_the_trimmed_query(): void
    {
        $this->register(OrdersSearch::class);
        $this->returned('searchAll', "  a%_'\"b ");

        $this->assertSame(["a%_'\"b"], Recorder::$searches);
    }

    public function test_results_are_limited_per_command(): void
    {
        $this->register(OrdersSearch::class, TransferOrder::class);
        $this->assertCount(10, $this->returned('searchAll', 'abc'));

        config(['global-search.search.max_results' => 3]);
        $this->assertCount(3, $this->returned('searchAll', 'abc'));
        $this->assertCount(3, $this->returned('searchDependency', TransferOrder::class, 'client', 'abc'));

        config(['global-search.search.max_results' => 0]);
        $this->assertCount(1, $this->returned('searchAll', 'abc'));
    }

    public function test_result_payload(): void
    {
        $this->register(OrdersSearch::class);

        $this->assertSame([
            'id' => OrdersSearch::class.':1',
            'title' => 'abc order 1',
            'description' => 'Client 1',
            'icon' => '#',
            'url' => '/opened/order/abc/1',
            'result_id' => 1,
            'command_id' => OrdersSearch::class,
            'category' => 'Orders',
        ], $this->returned('searchAll', 'abc')[0]);
    }

    public function test_optional_values_have_defaults(): void
    {
        $this->register(NotesSearch::class);
        $result = $this->returned('searchAll', 'note')[0];

        $this->assertSame('Notes', $result['category']);
        $this->assertNull($result['icon']);
        $this->assertNull($result['url']);
        $this->assertSame('n-1', $result['result_id']);
    }

    /** Documented contract of 1.x: the application escapes, the package does not change the text. */
    public function test_title_and_description_are_delivered_unchanged(): void
    {
        $this->register(NotesSearch::class);
        $result = $this->returned('searchAll', 'note')[0];

        $this->assertSame('<b>Bold</b> note', $result['title']);
        $this->assertSame('<i>Slanted</i>', $result['description']);
    }

    public function test_dependency_result_payload(): void
    {
        $this->register(TransferOrder::class);

        $this->assertSame(
            ['id' => 1, 'title' => 'client abc 1', 'description' => null, 'icon' => null, 'url' => null],
            $this->returned('searchDependency', TransferOrder::class, 'client', 'abc')[0]
        );
    }

    public function test_only_universal_commands_take_part(): void
    {
        $this->register(CreateOrder::class, OrdersSearch::class);
        $results = $this->returned('searchAll', 'abc');

        $this->assertSame([OrdersSearch::class], array_values(array_unique(array_column($results, 'command_id'))));
        $this->assertSame(['abc'], Recorder::$searches);
    }

    public function test_results_keep_the_order_of_registration(): void
    {
        $this->register(NotesSearch::class, OrdersSearch::class);

        $this->assertSame(['Notes', 'Orders'], array_values(array_unique(array_column($this->returned('searchAll', 'note'), 'category'))));
    }

    public function test_failing_command_is_reported_and_the_others_continue(): void
    {
        Exceptions::fake();
        $this->register(FailingSearch::class, OrdersSearch::class);

        $this->assertCount(10, $this->returned('searchAll', 'abc'));
        Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'The search failed.');
    }

    public function test_wrong_result_type_is_reported(): void
    {
        Exceptions::fake();
        $this->register(WrongTypeSearch::class);

        $this->assertSame([], $this->returned('searchAll', 'abc'));
        Exceptions::assertReported(InvalidArgumentException::class);
    }

    public function test_dependency_must_return_search_results(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SearchDependency::make('order')->setSearch(fn () => collect(['text']))->search('abc');
    }

    public function test_dependency_needs_a_resolver(): void
    {
        $this->expectExceptionMessage('Dependency [order] has no resolver.');

        SearchDependency::make('order')->resolve(1);
    }

    public function test_dependency_without_search_has_no_results(): void
    {
        $this->assertCount(0, SearchDependency::make('order')->search('abc'));
    }
}
