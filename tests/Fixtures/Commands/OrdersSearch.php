<?php

namespace PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands;

use Illuminate\Support\Collection;
use PuzzleSoft\GlobalSearch\Commands\GlobalSearchCommand;
use PuzzleSoft\GlobalSearch\Dependencies\SearchDependency;
use PuzzleSoft\GlobalSearch\SearchResult;

/** Record search with 50 matches for any text, and one dependency. The URL names the text, so an old result cannot pass as a new one. */
class OrdersSearch extends GlobalSearchCommand
{
    public static function name(): string
    {
        return 'Find order';
    }

    public static function description(): ?string
    {
        return 'Find an order by number';
    }

    public static function icon(): ?string
    {
        return '#';
    }

    public static function keywords(): array
    {
        return ['invoice', 'Sale'];
    }

    public static function category(): string
    {
        return 'Orders';
    }

    public function search(string $query): Collection
    {
        Recorder::$searches[] = $query;

        if ($query === 'nothing') {
            return collect();
        }

        return collect(range(1, 50))->map(fn (int $id) => SearchResult::make(
            id: $id,
            title: e("{$query} order {$id}"),
            description: e("Client {$id}"),
            url: '/opened/order/'.rawurlencode($query).'/'.$id,
        ));
    }

    public function dependencies(): array
    {
        return [
            SearchDependency::make('order')
                ->setPlaceholder('Which order?')
                ->setSearch(fn (string $query) => $this->search($query))
                ->setResolve(function (string|int $id) {
                    abort_unless((int) $id >= 1 && (int) $id <= 50, 404);

                    return (int) $id;
                }),
        ];
    }

    public function execute(mixed ...$values): ?string
    {
        Recorder::$executions[] = $values;

        return '/opened/order/'.$values[0];
    }
}
