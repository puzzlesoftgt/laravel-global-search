<?php

namespace PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands;

use Illuminate\Support\Collection;
use PuzzleSoft\GlobalSearch\Commands\GlobalSearchCommand;

/** An action that closes the palette instead of opening a URL. */
class ClearCache extends GlobalSearchCommand
{
    public static function name(): string
    {
        return 'Clear cache';
    }

    public function universal(): bool
    {
        return false;
    }

    public function search(string $query): Collection
    {
        return collect();
    }
}
