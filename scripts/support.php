<?php

/** Shared helpers of the maintainer scripts. They need PHP, Composer and Git, nothing else. */

const ROOT = __DIR__.DIRECTORY_SEPARATOR.'..';

function fail(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

/**
 * The environment of every command. Composer has variables that ignore platform requirements, disable the
 * blocking of insecure versions or change how versions are chosen. Only harmless ones are passed on.
 */
function cleanEnvironment(): array
{
    $allowed = ['COMPOSER_ALLOW_SUPERUSER', 'COMPOSER_AUTH', 'COMPOSER_BINARY', 'COMPOSER_CACHE_DIR', 'COMPOSER_HOME', 'COMPOSER_NO_INTERACTION'];

    return array_filter(getenv(), fn (string $name) => ! str_starts_with(strtoupper($name), 'COMPOSER') || in_array(strtoupper($name), $allowed, true), ARRAY_FILTER_USE_KEY);
}

/** @return array{int, string} Exit code and the complete output. */
function run(array $command, ?string $directory = null, array $environment = [], ?string $log = null): array
{
    $file = $log ?? tempnam(sys_get_temp_dir(), 'gs-run-');
    file_put_contents($file, '$ '.implode(' ', $command).PHP_EOL, FILE_APPEND);
    clearstatcache();
    $start = filesize($file);

    $process = proc_open($command, [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['file', $file, 'a'], ['file', $file, 'a']], $pipes, $directory ?? ROOT, [...cleanEnvironment(), ...$environment]);
    $status = is_resource($process) ? proc_close($process) : 127;
    clearstatcache();
    $output = substr(file_get_contents($file), $start);

    if ($log === null) {
        unlink($file);
    }

    return [$status, $output];
}

/**
 * Only the standard output of Git. Its warnings, for example about line endings, must not become part of a list.
 * Returns null if Git fails.
 */
function gitOutput(array $arguments, string $root = ROOT): ?string
{
    $file = tempnam(sys_get_temp_dir(), 'gs-git-');
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(['git', ...$arguments], [['file', $null, 'r'], ['file', $file, 'w'], ['file', $null, 'w']], $pipes, $root, cleanEnvironment());
    $status = is_resource($process) ? proc_close($process) : 127;
    $output = file_get_contents($file);
    unlink($file);

    return $status === 0 ? $output : null;
}

/** Composer as a PHP file, so that it runs with the PHP version under test. */
function composer(): array
{
    $candidates = array_filter([getenv('COMPOSER_BINARY') ?: null]);

    foreach (explode(PATH_SEPARATOR, getenv('PATH')) as $directory) {
        array_push($candidates, $directory.'/composer.phar', $directory.'/composer');
    }

    foreach ($candidates as $candidate) {
        if (is_file($candidate) && str_contains(file_get_contents($candidate, length: 200), 'php')) {
            return [PHP_BINARY, $candidate];
        }
    }

    fail('Composer was not found. Set COMPOSER_BINARY to composer.phar.');
}

/** @return list<string> Tracked files and new files that Git does not ignore, if they exist on disk. */
function publicFiles(string $root = ROOT): array
{
    $output = gitOutput(['ls-files', '-z', '--cached', '--others', '--exclude-standard'], $root) ?? fail('Git cannot list the files.');

    $files = array_values(array_filter(array_unique(explode("\0", $output)), fn (string $file) => $file !== '' && is_file($root.'/'.$file)));
    sort($files, SORT_STRING);

    return $files;
}

/** The same content gives the same hash on every system, also when Git changed the line endings. */
function contentHash(string $file): string
{
    $content = file_get_contents($file);
    $content !== false || fail("{$file} cannot be read.");

    return hash('sha256', str_contains($content, "\0") ? $content : str_replace("\r\n", "\n", $content));
}

/** @param list<string> $files */
function snapshotId(string $root, array $files): string
{
    sort($files, SORT_STRING);

    return substr(hash('sha256', implode("\n", array_map(fn (string $file) => $file.' '.contentHash($root.'/'.$file), $files))), 0, 16);
}

/**
 * Copies the public files of the working tree once. Everything that has to test the same code then uses the copy,
 * so that a change in the working tree during a long run cannot mix two states.
 *
 * @return array{id: string, head: string, files: list<string>}
 */
function createSnapshot(string $directory): array
{
    $files = publicFiles();
    $id = snapshotId(ROOT, $files);

    foreach ($files as $file) {
        @mkdir(dirname($directory.'/files/'.$file), 0777, true);
        copy(ROOT.'/'.$file, $directory.'/files/'.$file) || fail("{$file} cannot be copied.");
    }

    $snapshot = ['id' => $id, 'head' => trim(gitOutput(['rev-parse', 'HEAD']) ?? 'none'), 'files' => $files];
    snapshotId($directory.'/files', $files) === $id || fail('The working tree changed while it was copied. Try again.');
    file_put_contents($directory.'/snapshot.json', json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return $snapshot;
}

/** @return array{id: string, head: string, files: list<string>} */
function readSnapshot(string $directory): array
{
    $snapshot = json_decode((string) @file_get_contents($directory.'/snapshot.json'), true) ?? fail("{$directory} is not a snapshot.");
    snapshotId($directory.'/files', $snapshot['files']) === $snapshot['id'] || fail('The snapshot is not complete or was changed.');

    return $snapshot;
}

/**
 * Deletes as much as possible and never fails: a process of an interrupted run can still use a file or create
 * one. The marker of a work directory is deleted last, so that a later run finds what is left and tries again.
 */
function deleteDirectory(string $directory): void
{
    $marker = false;

    foreach (array_diff(@scandir($directory) ?: [], ['.', '..']) as $entry) {
        $path = $directory.DIRECTORY_SEPARATOR.$entry;

        if ($entry === '.gs-work') {
            $marker = true;
        } elseif (is_dir($path) && ! is_link($path) && realpath($path) === realpath($directory).DIRECTORY_SEPARATOR.$entry) {
            deleteDirectory($path);
        } else {
            // A file or a link. The target of a link is never touched, not even its permissions. On Windows a
            // junction is a directory that is_link() does not see.
            is_link($path) || is_dir($path) || @chmod($path, 0666);
            @unlink($path) || @rmdir($path);
        }
    }

    $marker && count(@scandir($directory) ?: []) === 3 && @unlink($directory.DIRECTORY_SEPARATOR.'.gs-work');
    @rmdir($directory);
}

/**
 * A directory that only this process uses. The lock in .gs-work shows that the process is alive.
 * What an interrupted run left behind is deleted here: marked as active, but not locked by anybody.
 */
final class WorkDirectory
{
    public readonly string $path;

    /** @var resource */
    private $lock;

    public function __construct(string $parent, string $name)
    {
        is_dir($parent) || @mkdir($parent, 0777, true) || is_dir($parent) || fail("{$parent} cannot be created.");
        self::removeAbandoned($parent);

        $path = $parent.'/'.$name.'-'.bin2hex(random_bytes(4));
        mkdir($path) || fail("{$path} cannot be created.");
        $this->path = realpath($path);
        $this->lock = fopen($this->path.'/.gs-work', 'c+');
        // Nobody else knows this name. At most, another run looks at the marker for a moment.
        flock($this->lock, LOCK_EX) || fail("{$path} cannot be locked.");
        $this->write('active');
    }

    /** Deletes everything, or everything except one folder. */
    public function finish(?string $keep = null): void
    {
        if (! is_resource($this->lock)) {
            return;
        }

        if ($keep === null) {
            fclose($this->lock);
            deleteDirectory($this->path);

            return;
        }

        foreach (array_diff(scandir($this->path), ['.', '..', '.gs-work', $keep]) as $entry) {
            $entry = $this->path.'/'.$entry;
            is_dir($entry) && ! is_link($entry) ? deleteDirectory($entry) : unlink($entry);
        }

        $this->release();
    }

    /** Keeps everything. */
    public function release(): void
    {
        $this->write('finished');
        fclose($this->lock);
    }

    private function write(string $state): void
    {
        ftruncate($this->lock, 0);
        rewind($this->lock);
        fwrite($this->lock, $state);
        fflush($this->lock);
    }

    private static function removeAbandoned(string $parent): void
    {
        foreach (glob(str_replace('\\', '/', $parent).'/*/.gs-work') ?: [] as $marker) {
            $handle = @fopen($marker, 'r+');

            if ($handle === false) {
                continue;
            }

            $abandoned = flock($handle, LOCK_EX | LOCK_NB) && stream_get_contents($handle) === 'active';
            fclose($handle);
            $abandoned && deleteDirectory(dirname($marker));
        }
    }
}

/** @return array<string, string> */
function installedVersions(string $directory, array $packages): array
{
    return versionsIn(json_decode(file_get_contents($directory.'/vendor/composer/installed.json'), true)['packages'], $packages);
}

/** @return array<string, string> */
function versionsIn(array $list, array $packages): array
{
    $versions = array_column($list, 'version', 'name');

    return array_map(fn (string $package) => ltrim($versions[$package] ?? 'missing', 'v'), array_combine($packages, $packages));
}
