<?php

namespace PuzzleSoft\GlobalSearch\Tests\Search;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\ClearCache;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\CreateOrder;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\ForbiddenSearch;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\NotesSearch;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\OrdersSearch;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\Recorder;
use PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands\TransferOrder;
use PuzzleSoft\GlobalSearch\Tests\TestCase;

class CommandAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->register(OrdersSearch::class, NotesSearch::class, CreateOrder::class, ClearCache::class, TransferOrder::class, ForbiddenSearch::class);
    }

    /** @return iterable<string, array{string, list<mixed>}> */
    public static function actionsWithIdentifier(): iterable
    {
        yield 'openResult' => ['openResult', [1]];
        yield 'dependencies' => ['dependencies', []];
        yield 'searchDependency' => ['searchDependency', ['record', 'text']];
        yield 'executeCommand' => ['executeCommand', [['record' => 1]]];
    }

    #[DataProvider('actionsWithIdentifier')]
    public function test_unauthorized_command_cannot_be_called_directly(string $method, array $arguments): void
    {
        $this->invoke($method, ForbiddenSearch::class, ...$arguments)->assertStatus(403);

        $this->assertSame([], Recorder::$searches);
        $this->assertSame([], Recorder::$executions);
    }

    public function test_unauthorized_command_is_never_listed_or_searched(): void
    {
        $this->assertNotContains(ForbiddenSearch::class, array_column($this->returned('searchCommands', ''), 'id'));
        $this->assertNotContains(ForbiddenSearch::class, array_column($this->returned('searchAll', 'abc'), 'command_id'));
        $this->assertSame(['abc'], Recorder::$searches);
    }

    /** @return iterable<string, array{string, list<mixed>, string}> */
    public static function manipulatedIdentifiers(): iterable
    {
        $identifiers = [
            'empty' => '',
            'framework class' => \Illuminate\Support\Str::class,
            'abstract parent' => \PuzzleSoft\GlobalSearch\Commands\GlobalSearchCommand::class,
            'other letter case' => strtolower(OrdersSearch::class),
            'leading backslash' => '\\'.OrdersSearch::class,
            'trailing space' => OrdersSearch::class.' ',
            'result identifier' => OrdersSearch::class.':1',
        ];

        foreach (self::actionsWithIdentifier() as $action => [$method, $arguments]) {
            foreach ($identifiers as $name => $identifier) {
                yield "{$action} with {$name}" => [$method, $arguments, $identifier];
            }
        }
    }

    #[DataProvider('manipulatedIdentifiers')]
    public function test_unknown_identifier_is_rejected(string $method, array $arguments, string $identifier): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown search command.');

        $this->invoke($method, $identifier, ...$arguments);
    }

    public function test_action_cannot_be_opened_as_a_search_result(): void
    {
        $this->invoke('openResult', CreateOrder::class, 1)->assertStatus(403);

        $this->assertSame([], Recorder::$executions);
    }

    public function test_command_list_describes_each_command(): void
    {
        $commands = $this->returned('searchCommands', '');

        $this->assertSame([OrdersSearch::class, NotesSearch::class, CreateOrder::class, ClearCache::class, TransferOrder::class], array_column($commands, 'id'));
        $this->assertSame([
            'id' => OrdersSearch::class,
            'name' => 'Find order',
            'description' => 'Find an order by number',
            'icon' => '#',
            'keywords' => ['invoice', 'Sale'],
            'has_dependencies' => true,
        ], $commands[0]);
        $this->assertFalse($commands[2]['has_dependencies']);
    }

    /** @return iterable<string, array{string, list<class-string>}> */
    public static function commandFilters(): iterable
    {
        yield 'name, other letter case' => ['FIND', [OrdersSearch::class]];
        yield 'description' => ['by number', [OrdersSearch::class]];
        yield 'keyword' => ['sale', [OrdersSearch::class]];
        yield 'several commands' => ['order', [OrdersSearch::class, CreateOrder::class, TransferOrder::class]];
        yield 'surrounding spaces' => ['  cache ', [ClearCache::class]];
        yield 'nothing' => ['zzz', []];
    }

    #[DataProvider('commandFilters')]
    public function test_command_list_can_be_filtered(string $query, array $expected): void
    {
        $this->assertSame($expected, array_column($this->returned('searchCommands', $query), 'id'));
    }

    public function test_command_without_dependencies_runs(): void
    {
        $this->assertSame('/opened/new-order', $this->returned('executeCommand', CreateOrder::class));
        $this->assertSame([[]], Recorder::$executions);
    }

    public function test_command_may_return_no_url(): void
    {
        $this->assertNull($this->returned('executeCommand', ClearCache::class));
    }

    public function test_dependencies_are_described_in_order(): void
    {
        $this->assertSame([
            ['name' => 'order', 'placeholder' => 'Which order?'],
            ['name' => 'client', 'placeholder' => 'Which client?'],
        ], $this->returned('dependencies', TransferOrder::class));
    }

    public function test_dependencies_are_resolved_in_their_own_order(): void
    {
        $url = $this->returned('executeCommand', TransferOrder::class, ['client' => 7, 'order' => '3', 'ignored' => 1]);

        $this->assertSame('/opened/transfer/order-3/client-7', $url);
        $this->assertSame([['order-3', 'client-7']], Recorder::$executions);
    }

    public function test_value_rejected_by_the_resolver_stops_the_command(): void
    {
        $this->invoke('executeCommand', OrdersSearch::class, ['order' => 999])->assertStatus(404);

        $this->assertSame([], Recorder::$executions);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidValues(): iterable
    {
        yield 'missing' => [['order' => 1], 'Missing dependency [client].'];
        yield 'array' => [['order' => [1], 'client' => 1], 'Invalid dependency value.'];
        yield 'null' => [['order' => null, 'client' => 1], 'Invalid dependency value.'];
        yield 'boolean' => [['order' => true, 'client' => 1], 'Invalid dependency value.'];
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_dependency_values_are_rejected(array $values, string $message): void
    {
        try {
            $this->invoke('executeCommand', TransferOrder::class, $values);
            $this->fail('The values were accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }

        $this->assertSame([], Recorder::$executions);
    }

    public function test_unknown_dependency_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown search dependency.');

        $this->invoke('searchDependency', TransferOrder::class, 'other', 'text');
    }

    public function test_result_without_url_is_opened_by_its_command(): void
    {
        $this->assertSame('/opened/note/n-1', $this->returned('openResult', NotesSearch::class, 'n-1'));
    }
}
