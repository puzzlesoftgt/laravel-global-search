<?php

namespace PuzzleSoft\GlobalSearch\Tests\Fixtures\Commands;

/** What the fixture commands received. Reset before every test. */
final class Recorder
{
    /** @var list<string> */
    public static array $searches = [];

    /** @var list<array<int, mixed>> */
    public static array $executions = [];

    public static function reset(): void
    {
        self::$searches = [];
        self::$executions = [];
    }
}
