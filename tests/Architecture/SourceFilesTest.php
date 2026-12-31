<?php

namespace PuzzleSoft\GlobalSearch\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Historical regression 1: output from package files was added to Livewire's JavaScript response.
 */
class SourceFilesTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    /** @return iterable<string, array{string}> */
    public static function phpFiles(): iterable
    {
        foreach (['config', 'lang', 'src'] as $directory) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT.'/'.$directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                yield str_replace('\\', '/', substr($file->getPathname(), strlen(self::ROOT) + 1)) => [$file->getPathname()];
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function textFiles(): iterable
    {
        yield from self::phpFiles();

        foreach (['resources/views/global-search.blade.php', 'resources/js/global-search.js', 'resources/css/global-search.css', 'stubs/global-search-command.stub'] as $file) {
            yield $file => [self::ROOT.'/'.$file];
        }
    }

    #[DataProvider('textFiles')]
    public function test_file_has_no_byte_order_mark(string $path): void
    {
        $this->assertStringStartsNotWith("\xEF\xBB\xBF", file_get_contents($path));
    }

    #[DataProvider('phpFiles')]
    public function test_php_file_contains_nothing_outside_php(string $path): void
    {
        $tokens = token_get_all(file_get_contents($path));

        $this->assertSame(T_OPEN_TAG, $tokens[0][0], 'There is content before the opening tag.');

        $output = array_filter($tokens, fn ($token) => is_array($token) && in_array($token[0], [T_INLINE_HTML, T_CLOSE_TAG, T_ECHO, T_PRINT], true));

        $this->assertSame([], array_values($output));
    }

    #[DataProvider('phpFiles')]
    public function test_php_file_has_no_debug_calls(string $path): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/(?<![\w>:$])(dd|dump|ddd|ray|var_dump|var_export|print_r|printf|phpinfo|debug_zval_refcount)\s*\(/',
            php_strip_whitespace($path)
        );
    }

    /** Expects not a single byte. The only exception is described in tests/Support/load-files.php. */
    public function test_loading_the_package_prints_nothing(): void
    {
        $files = array_map(fn (array $file) => realpath($file[0]), array_values(iterator_to_array(self::phpFiles())));
        $command = [PHP_BINARY, '-d', 'display_errors=stdout', '-d', 'log_errors=0', '-d', 'error_reporting=-1', __DIR__.'/../Support/load-files.php', self::ROOT, ...$files];

        exec(implode(' ', array_map(escapeshellarg(...), $command)).' 2>&1', $output, $status);

        $this->assertSame([], $output);
        $this->assertSame(0, $status);
    }
}
