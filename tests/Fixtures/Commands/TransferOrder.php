<?php

namespace PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands;

use Illuminate\Support\Collection;
use PuzzleSoft\GlobalSearch\Commands\GlobalSearchCommand;
use PuzzleSoft\GlobalSearch\Dependencies\SearchDependency;
use PuzzleSoft\GlobalSearch\SearchResult;

/** An action with two dependencies. */
class TransferOrder extends GlobalSearchCommand
{
    public static function name(): string
    {
        return 'Transfer order';
    }

    public function universal(): bool
    {
        return false;
    }

    public function search(string $query): Collection
    {
        return collect();
    }

    public function dependencies(): array
    {
        return [
            $this->dependency('order', 'Which order?'),
            $this->dependency('client', 'Which client?'),
        ];
    }

    public function execute(mixed ...$values): ?string
    {
        Recorder::$executions[] = $values;

        return '/opened/transfer/'.implode('/', $values);
    }

    private function dependency(string $name, string $placeholder): SearchDependency
    {
        return SearchDependency::make($name)
            ->setPlaceholder($placeholder)
            ->setSearch(fn (string $query) => collect(range(1, 30))
                ->map(fn (int $id) => SearchResult::make($id, e("{$name} {$query} {$id}"))))
            ->setResolve(fn (string|int $id) => "{$name}-{$id}");
    }
}
