<?php

namespace PuzzleSoft\GlobalSearch\Tests\Support;

use Closure;
use PHPUnit\Framework\Assert;

/**
 * Expected failure: passes only while exactly the documented defect is observed.
 *
 * - Check every precondition with a normal assertion before this call.
 * - $observed is a value that was already read. An exception while reading it fails the test like any other.
 * - $defect is the exact value that the defect produces.
 * - $correct is the exact correct value, or a closure if more than one is correct. Observing it also fails the
 *   test: the defect is gone, and the test moves to the baseline suite.
 * - Any other value is an unrelated failure and fails the test.
 */
trait KnownDefect
{
    protected function assertKnownDefect(string $id, mixed $observed, mixed $defect, mixed $correct): void
    {
        $isDefect = $observed === $defect;
        $isCorrect = $correct instanceof Closure ? $correct($observed) === true : $observed === $correct;

        if ($isDefect && $isCorrect) {
            Assert::fail("{$id}: the descriptions of the defect and of the correct behavior overlap.");
        }

        if ($isCorrect) {
            Assert::fail("{$id} no longer occurs. Find out why, then move this test to the baseline suite.");
        }

        Assert::assertSame($defect, $observed, "{$id}: unrelated failure. The value is neither the documented defect nor the correct behavior.");
    }
}
