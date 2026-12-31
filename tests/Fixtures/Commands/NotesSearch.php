<?php

namespace PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands;

use Illuminate\Support\Collection;
use PuzzleSoft\GlobalSearch\Commands\GlobalSearchCommand;
use PuzzleSoft\GlobalSearch\SearchResult;

/** Only required methods. Its results have no URL and use the documented HTML support. */
class NotesSearch extends GlobalSearchCommand
{
    public static function name(): string
    {
        return 'Notes';
    }

    public function search(string $query): Collection
    {
        return $query === 'note'
            ? collect([SearchResult::make('n-1', '<b>Bold</b> note', '<i>Slanted</i>')])
            : collect();
    }

    public function execute(mixed ...$values): ?string
    {
        Recorder::$executions[] = $values;

        return '/opened/note/'.$values[0];
    }
}
