<?php

namespace PuzzleSoft\GlobalSearch\Tests\KnownDefects;

use Illuminate\Support\Arr;
use PuzzleSoft\GlobalSearch\Tests\Support\KnownDefect;
use PuzzleSoft\GlobalSearch\Tests\TestCase;

class UnusedConfigurationTest extends TestCase
{
    use KnownDefect;

    /** @return list<string> The options that no package code reads. */
    private function unusedOptions(): array
    {
        $code = '';

        foreach (['src/Components/GlobalSearch.php', 'src/Services/SearchManager.php', 'src/GlobalSearchServiceProvider.php', 'resources/js/global-search.js', 'resources/views/global-search.blade.php'] as $file) {
            $code .= file_get_contents(__DIR__.'/../../'.$file);
        }

        $options = array_keys(Arr::dot(Arr::except(config('global-search'), 'commands')));

        return array_values(array_filter($options, fn (string $option) => ! preg_match('/\b'.last(explode('.', $option)).'\b/', $code)));
    }

    public function test_gs_10_an_option_has_no_effect(): void
    {
        // Exactly this one. A second unused option is a new defect, not GS-10.
        $this->assertKnownDefect('GS-10', $this->unusedOptions(), defect: ['ui.close_on_select'], correct: []);
    }
}
