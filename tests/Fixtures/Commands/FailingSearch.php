<?php

namespace PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands;

use Illuminate\Support\Collection;
use PuzzleSoft\GlobalSearch\Commands\GlobalSearchCommand;
use RuntimeException;

/** Every search throws. */
class FailingSearch extends GlobalSearchCommand
{
    public static function name(): string
    {
        return 'Failing';
    }

    public function search(string $query): Collection
    {
        throw new RuntimeException('The search failed.');
    }
}
