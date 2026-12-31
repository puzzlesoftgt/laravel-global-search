<?php

namespace PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands;

use Illuminate\Support\Collection;
use PuzzleSoft\GlobalSearch\Commands\GlobalSearchCommand;

/** An action: only appears after typing ">". */
class CreateOrder extends GlobalSearchCommand
{
    public static function name(): string
    {
        return 'Create order';
    }

    public function universal(): bool
    {
        return false;
    }

    public function search(string $query): Collection
    {
        Recorder::$searches[] = 'create-order:'.$query;

        return collect();
    }

    public function execute(mixed ...$values): ?string
    {
        Recorder::$executions[] = $values;

        return '/opened/new-order';
    }
}
