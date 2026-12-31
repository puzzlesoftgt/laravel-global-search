<?php

namespace PuzzleSoft\GlobalSearch\Tests\Scripts;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

/** The safeguards of scripts/lane.php, scripts/matrix.php and scripts/support.php that need no installation. */
class LaneTest extends TestCase
{
    private const SCRIPTS = __DIR__.'/../../scripts/';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gs-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
    }

    /** @return array{int, string} */
    private function execute(array $command, array $environment = []): array
    {
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $this->directory, $environment + getenv());
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);

        return [proc_close($process), trim($output)];
    }

    /** Runs code that can use the functions of support.php. */
    private function code(string $code, array $environment = []): array
    {
        file_put_contents($file = $this->directory.'/code-'.bin2hex(random_bytes(4)).'.php', '<?php require '.var_export(realpath(self::SCRIPTS.'support.php'), true).';'.$code);

        return $this->execute([PHP_BINARY, $file], $environment);
    }

    private static function otherVersion(): string
    {
        return PHP_MINOR_VERSION === 3 ? '8.4' : '8.3';
    }

    public function test_a_lane_refuses_another_php_version(): void
    {
        [$status, $output] = $this->execute([PHP_BINARY, self::SCRIPTS.'lane.php', '--laravel=13', '--livewire=3', '--php='.self::otherVersion(), '--dir='.$this->directory.'/lanes']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('PHP '.self::otherVersion().' was requested, but this is PHP '.PHP_VERSION, $output);
        $this->assertDirectoryDoesNotExist($this->directory.'/lanes');
    }

    public function test_the_matrix_refuses_a_binary_of_another_version(): void
    {
        $name = 'GS_PHP_'.str_replace('.', '', self::otherVersion());
        [$status, $output] = $this->execute([PHP_BINARY, self::SCRIPTS.'matrix.php', '--laravel=13', '--php='.self::otherVersion()], [$name => PHP_BINARY]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('was expected to be PHP '.self::otherVersion().', but it is PHP '.PHP_VERSION, $output);
    }

    public function test_dangerous_composer_variables_never_reach_a_command(): void
    {
        $dangerous = ['COMPOSER_IGNORE_PLATFORM_REQS' => '1', 'COMPOSER_IGNORE_PLATFORM_REQ' => 'php', 'COMPOSER_NO_SECURITY_BLOCKING' => '1', 'COMPOSER_NO_BLOCKING' => '1', 'COMPOSER_POLICY' => '0',
            'COMPOSER_POLICY_ADVISORIES_BLOCK' => '0', 'COMPOSER_NO_AUDIT' => '1', 'COMPOSER_PREFER_LOWEST' => '1', 'COMPOSER' => 'other.json', 'COMPOSER_ROOT_VERSION' => '9.9.9'];
        [$status, $output] = $this->code("echo run([PHP_BINARY, '-r', 'echo json_encode(getenv());'])[1];", $dangerous + ['COMPOSER_HOME' => $this->directory, 'GS_TEST' => 'kept']);
        $environment = json_decode($output, true);

        $this->assertSame(0, $status);
        $this->assertSame([], array_intersect_key($environment, $dangerous));
        $this->assertSame([$this->directory, 'kept'], [$environment['COMPOSER_HOME'], $environment['GS_TEST']]);
    }

    public function test_parallel_runs_use_different_directories(): void
    {
        [$status, $output] = $this->code('$a = new WorkDirectory(__DIR__."/lanes", "same"); $b = new WorkDirectory(__DIR__."/lanes", "same");'
            .'echo json_encode([$a->path !== $b->path, is_dir($a->path), is_dir($b->path)]); $a->finish(); $b->finish(); echo count(glob(__DIR__."/lanes/*"));');

        $this->assertSame([0, '[true,true,true]0'], [$status, $output]);
    }

    public function test_an_interrupted_run_is_cleaned_and_a_running_one_is_not(): void
    {
        $code = '<?php require '.var_export(realpath(self::SCRIPTS.'support.php'), true).'; $work = new WorkDirectory(__DIR__."/lanes", "child"); mkdir($work->path."/a/b", 0777, true); touch($work->path."/a/b/file"); file_put_contents(__DIR__."/ready", $work->path); sleep(60);';
        file_put_contents($this->directory.'/child.php', $code);
        $child = proc_open([PHP_BINARY, $this->directory.'/child.php'], [['pipe', 'r'], ['file', $this->directory.'/child.log', 'w'], ['file', $this->directory.'/child.log', 'a']], $pipes);
        for ($i = 0; $i < 100 && ! @filesize($this->directory.'/ready'); $i++) {
            usleep(100_000);
            clearstatcache();
        }
        $path = file_get_contents($this->directory.'/ready');

        // Not created by these scripts, and a finished run. Both stay.
        mkdir($this->directory.'/lanes/of-somebody-else');
        touch($this->directory.'/lanes/of-somebody-else/file');
        $this->code('(new WorkDirectory(__DIR__."/lanes", "done"))->release();');
        $this->assertDirectoryExists($path, 'A running process still uses it.');

        proc_terminate($child, 9);
        proc_close($child);
        $this->code('(new WorkDirectory(__DIR__."/lanes", "next"))->finish();');

        $this->assertDirectoryDoesNotExist($path);
        $this->assertFileExists($this->directory.'/lanes/of-somebody-else/file');
        $this->assertCount(1, glob($this->directory.'/lanes/done-*'));
        $this->assertCount(0, glob($this->directory.'/lanes/next-*'));
    }

    public function test_an_abandoned_directory_that_is_still_used_never_stops_the_next_run(): void
    {
        mkdir($path = $this->directory.'/lanes/old/a/b', 0777, true);
        touch($path.'/file');
        file_put_contents($marker = $this->directory.'/lanes/old/.gs-work', 'active');
        // On Windows a file in use cannot be deleted. This handle stands for a browser that is still running.
        $handle = fopen($path.'/file', 'r+');

        $this->assertSame([0, 'ok'], $this->code('(new WorkDirectory(__DIR__."/lanes", "next"))->finish(); echo "ok";'));
        clearstatcache();
        is_dir($this->directory.'/lanes/old') && $this->assertFileExists($marker, 'Without the marker nobody would delete the rest.');

        fclose($handle);
        $this->assertSame([0, 'ok'], $this->code('(new WorkDirectory(__DIR__."/lanes", "next"))->finish(); echo "ok";'));
        clearstatcache();
        $this->assertDirectoryDoesNotExist($this->directory.'/lanes/old');
    }

    public function test_finishing_can_keep_one_folder(): void
    {
        [$status, $output] = $this->code('$work = new WorkDirectory(__DIR__."/lanes", "x"); mkdir($work->path."/artifacts"); touch($work->path."/artifacts/log"); mkdir($work->path."/vendor"); touch($work->path."/vendor/x"); touch($work->path."/file");'
            .'$work->finish(keep: "artifacts"); echo json_encode(array_values(array_diff(scandir($work->path), [".", "..", ".gs-work"]))), is_file($work->path."/artifacts/log") ? "log" : "";');

        $this->assertSame([0, '["artifacts"]log'], [$status, $output]);
    }

    public function test_deleting_a_directory_never_follows_a_link(): void
    {
        mkdir($this->directory.'/shared');
        touch($this->directory.'/shared/file');
        mkdir($this->directory.'/work');
        $link = $this->directory.DIRECTORY_SEPARATOR.'work'.DIRECTORY_SEPARATOR.'link';
        PHP_OS_FAMILY === 'Windows' ? exec('mklink /J '.escapeshellarg($link).' '.escapeshellarg($this->directory.'\\shared')) : symlink($this->directory.'/shared', $link);
        $this->assertFileExists($link.'/file');

        $this->code('deleteDirectory(__DIR__."/work");');

        $this->assertDirectoryDoesNotExist($this->directory.'/work');
        $this->assertFileExists($this->directory.'/shared/file');
    }

    public function test_a_snapshot_has_the_same_identity_on_every_system_and_notices_changes(): void
    {
        mkdir($this->directory.'/a/files', 0777, true);
        file_put_contents($this->directory.'/a/files/x.txt', "one\r\ntwo\r\n");
        [, $windows] = $this->code('echo snapshotId(__DIR__."/a/files", ["x.txt"]);');
        file_put_contents($this->directory.'/a/files/x.txt', "one\ntwo\n");
        [, $linux] = $this->code('echo snapshotId(__DIR__."/a/files", ["x.txt"]);');
        $this->assertSame($windows, $linux);

        file_put_contents($this->directory.'/a/snapshot.json', json_encode(['id' => $linux, 'head' => 'x', 'files' => ['x.txt']]));
        $this->assertSame([0, 'ok'], $this->code('readSnapshot(__DIR__."/a"); echo "ok";'));
        file_put_contents($this->directory.'/a/files/x.txt', "one\nchanged\n");
        $this->assertSame([1, 'The snapshot is not complete or was changed.'], $this->code('readSnapshot(__DIR__."/a"); echo "ok";'));
    }

    public function test_warnings_of_git_do_not_change_the_list_of_files(): void
    {
        mkdir($repository = $this->directory.'/repository');
        file_put_contents($repository.'/a.txt', "one\r\n");
        file_put_contents($repository.'/ñ b.txt', "two\r\n");
        [$status, $output] = $this->code('$git = fn (...$a) => run(["git", ...$a], __DIR__."/repository"); $git("init", "-q"); $git("config", "core.autocrlf", "input"); $git("config", "core.safecrlf", "warn");'
            .'$warning = $git("add", "--dry-run", ".")[1]; echo json_encode([publicFiles(__DIR__."/repository"), count(array_filter(explode("\0", gitOutput(["diff", "--name-only", "-z"], __DIR__."/repository"))))], JSON_UNESCAPED_UNICODE);');

        $this->assertSame([0, '[["a.txt","ñ b.txt"],0]'], [$status, $output]);
    }
}
