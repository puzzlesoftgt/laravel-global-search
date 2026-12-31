<?php

namespace PuzzleSoft\GlobalSearch\Tests\Infrastructure;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** tests/Support/load-files.php ignores deprecations of dependencies, but not those that the package causes. */
class LoadFilesTest extends TestCase
{
    private string $package;

    protected function setUp(): void
    {
        $this->package = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gs-test-'.bin2hex(random_bytes(8));
        mkdir($this->package.'/vendor', 0777, true);
        mkdir($this->package.'/src');
        file_put_contents($this->package.'/vendor/autoload.php', '<?php spl_autoload_register(function ($class) { if (is_file($file = __DIR__."/$class.php")) { include $file; } });'
            .'function vendor_deprecated() { trigger_error("old call", E_USER_DEPRECATED); }'
            .'function vendor_loads_old_class() { class_exists("Old"); }');
        // Deprecated since PHP 8.4, reported while PHP compiles the file.
        file_put_contents($this->package.'/vendor/Old.php', '<?php class Old { public function run(string $value = null) {} } trigger_error("old file", E_USER_DEPRECATED);');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->package);
    }

    private function load(string $code): array
    {
        file_put_contents($this->package.'/src/file.php', $code);
        $command = [PHP_BINARY, '-d', 'display_errors=stdout', '-d', 'log_errors=0', '-d', 'error_reporting=-1', __DIR__.'/../Support/load-files.php', $this->package, realpath($this->package.'/src/file.php')];
        exec(implode(' ', array_map(escapeshellarg(...), $command)).' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    /** @return iterable<string, array{string}> */
    public static function silent(): iterable
    {
        yield 'clean file' => ['<?php class Fine {}'];
        yield 'class that extends an old one' => ['<?php class Child extends Old {}'];
        yield 'call that makes the dependency load an old file' => ['<?php vendor_loads_old_class();'];
    }

    #[DataProvider('silent')]
    public function test_deprecations_in_the_files_of_a_dependency_are_ignored(string $code): void
    {
        $this->assertSame([0, ''], $this->load($code));
    }

    /** @return iterable<string, array{string, string}> */
    public static function reported(): iterable
    {
        yield 'deprecation in the package' => ['<?php trigger_error("own", E_USER_DEPRECATED);', 'own'];
        yield 'deprecated call of a dependency' => ['<?php vendor_deprecated();', 'old call'];
        yield 'deprecated call inside a callback' => ['<?php array_map(fn () => vendor_deprecated(), [1]);', 'old call'];
        yield 'warning' => ['<?php echo $missing;', 'Undefined variable'];
        yield 'output' => ['<?php echo "x";', 'x'];
        yield 'output before the opening tag' => ["\n<?php class Fine {}", ''];
        yield 'fatal error' => ['<?php undefined_function();', 'undefined_function'];
        yield 'syntax error' => ['<?php class {', 'syntax error'];
    }

    #[DataProvider('reported')]
    public function test_everything_else_is_reported(string $code, string $text): void
    {
        [$status, $output] = $this->load($code);

        $this->assertNotSame([0, ''], [$status, $output === '' && str_starts_with($code, "\n") ? 'empty line' : $output]);
        $this->assertStringContainsString($text, $output);
    }
}
