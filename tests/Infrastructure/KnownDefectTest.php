<?php

namespace PuzzleSoft\GlobalSearch\Tests\Infrastructure;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use PuzzleSoft\GlobalSearch\Tests\Support\KnownDefect;
use RuntimeException;
use TypeError;

/** An expected failure may only accept the documented defect. */
class KnownDefectTest extends TestCase
{
    use KnownDefect;

    private function messageOf(mixed $observed, mixed $defect, mixed $correct): string
    {
        try {
            $this->assertKnownDefect('GS-00', $observed, $defect, $correct);
        } catch (AssertionFailedError $error) {
            return $error->getMessage();
        }

        return 'accepted';
    }

    public function test_it_accepts_the_exact_defect(): void
    {
        $this->assertSame('accepted', $this->messageOf(['unused'], ['unused'], []));
    }

    public function test_it_reports_a_corrected_defect(): void
    {
        $this->assertStringContainsString('GS-00 no longer occurs', $this->messageOf([], ['unused'], []));
        $this->assertStringContainsString('GS-00 no longer occurs', $this->messageOf(7, 99, fn (int $value) => $value < 10));
    }

    /** @return iterable<string, array{mixed}> */
    public static function unrelatedValues(): iterable
    {
        yield 'another defect at the same time' => [['unused', 'other']];
        yield 'another value' => [['other']];
        yield 'nothing was read' => [null];
        yield 'equal but not identical' => [[true]];
    }

    #[DataProvider('unrelatedValues')]
    public function test_it_rejects_an_unrelated_failure(mixed $observed): void
    {
        $this->assertStringContainsString('unrelated failure', $this->messageOf($observed, ['unused'], []));
    }

    public function test_it_rejects_overlapping_descriptions(): void
    {
        $this->assertStringContainsString('overlap', $this->messageOf(1, 1, fn () => true));
    }

    /** The value is read before the call, so nothing can be caught by mistake. */
    public function test_errors_while_reading_the_value_are_not_accepted(): void
    {
        foreach ([new RuntimeException('server'), new TypeError('null'), new ExpectationFailedException('precondition')] as $error) {
            try {
                $this->assertKnownDefect('GS-00', (fn () => throw $error)(), 1, 2);
                $caught = null;
            } catch (\Throwable $caught) {
            }

            $this->assertSame($error, $caught);
        }

        // An error inside the description of the correct behavior is an error of the test.
        $this->expectException(TypeError::class);
        $this->assertKnownDefect('GS-00', 1, 1, fn () => throw new TypeError('description'));
    }
}
