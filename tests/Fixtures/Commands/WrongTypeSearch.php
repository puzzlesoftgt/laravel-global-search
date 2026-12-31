<?php

namespace PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands;

use Illuminate\Support\Collection;
use PuzzleSoft\GlobalSearch\Commands\GlobalSearchCommand;

/** Returns arrays instead of SearchResult objects. */
class WrongTypeSearch extends GlobalSearchCommand
{
    public static function name(): string
    {
        return 'Wrong type';
    }

    public function search(string $query): Collection
    {
        return collect([['id' => 1, 'title' => 'An array']]);
    }
}
