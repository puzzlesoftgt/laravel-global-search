<?php

namespace PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands;

use Illuminate\Support\Collection;
use PuzzleSoft\GlobalSearch\Commands\GlobalSearchCommand;
use PuzzleSoft\GlobalSearch\Dependencies\SearchDependency;
use PuzzleSoft\GlobalSearch\SearchResult;

/** The current user may not use this command. None of its methods may ever run. */
class ForbiddenSearch extends GlobalSearchCommand
{
    public static function name(): string
    {
        return 'Forbidden order';
    }

    public function authorized(): bool
    {
        return false;
    }

    public function search(string $query): Collection
    {
        Recorder::$searches[] = 'forbidden:'.$query;

        return collect([SearchResult::make(1, 'Forbidden record', url: '/opened/forbidden')]);
    }

    public function dependencies(): array
    {
        return [SearchDependency::make('record')->setSearch(fn (string $query) => $this->search($query))];
    }

    public function execute(mixed ...$values): ?string
    {
        Recorder::$executions[] = $values;

        return '/opened/forbidden';
    }
}
