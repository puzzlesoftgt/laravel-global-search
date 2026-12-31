<?php

/**
 * Runs scripts/lane.php for many combinations, several at a time.
 *
 *   php scripts/matrix.php [--livewire=3,4] [--laravel=12,13] [--php=8.3,8.4,8.5] [--deps=stable,lowest]
 *                          [--checks=php,chromium] [--jobs=4]
 *
 * All combinations test the same snapshot of the working tree, also if a file changes during the run.
 * PHP binaries: GS_PHP_83, GS_PHP_84, GS_PHP_85 and GS_PHP_86, or Laravel Herd on Windows.
 */

require __DIR__.'/support.php';

$options = getopt('', ['livewire:', 'laravel:', 'php:', 'deps:', 'checks:', 'jobs:'])
    + ['livewire' => '3', 'laravel' => '12,13', 'php' => '8.3,8.4,8.5', 'deps' => 'stable', 'checks' => 'php', 'jobs' => '4'];

$binary = function (string $version): string {
    $short = str_replace('.', '', $version);
    $path = getenv("GS_PHP_{$short}") ?: null;

    if ($path === null && $version === PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION) {
        return PHP_BINARY;
    }

    $path ??= getenv('USERPROFILE')."/.config/herd/bin/php{$short}/php.exe";
    is_file($path) || fail("PHP {$version} was not found. Set GS_PHP_{$short}.");
    [, $output] = run([$path, '-r', 'echo PHP_VERSION;']);
    str_starts_with(trim($output), $version.'.') || fail("{$path} was expected to be PHP {$version}, but it is PHP ".trim($output).'.');

    return $path;
};

$work = new WorkDirectory(sys_get_temp_dir().'/gs-snapshots', 'matrix');
register_shutdown_function(fn () => $work->finish());
$snapshot = createSnapshot($work->path);
echo 'snapshot '.$snapshot['id'].', HEAD '.$snapshot['head'].PHP_EOL;

$queue = [];
foreach (explode(',', $options['livewire']) as $livewire) {
    foreach (explode(',', $options['laravel']) as $laravel) {
        foreach (explode(',', $options['php']) as $php) {
            foreach (explode(',', $options['deps']) as $deps) {
                $queue[] = [$binary($php), __DIR__.'/lane.php', "--laravel={$laravel}", "--livewire={$livewire}", "--deps={$deps}", "--php={$php}", '--checks='.$options['checks'], '--snapshot='.$work->path];
            }
        }
    }
}

$running = $results = [];

while ($queue || $running) {
    while ($queue && count($running) < (int) $options['jobs']) {
        $command = array_shift($queue);
        $output = tempnam(sys_get_temp_dir(), 'gs-matrix-');
        $running[] = [proc_open($command, [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['file', $output, 'w'], ['file', $output, 'a']], $pipes, ROOT, cleanEnvironment()), $output, $command];
    }

    foreach ($running as $key => [$process, $output, $command]) {
        if (proc_get_status($process)['running']) {
            continue;
        }

        proc_close($process);
        $lines = explode("\n", trim(file_get_contents($output)));
        unlink($output);
        unset($running[$key]);
        $results[] = $result = json_decode(end($lines), true) ?? ['lane' => implode(' ', array_slice($command, 2)), 'status' => 'unknown', 'passed' => false, 'versions' => [], 'checks' => ['script' => implode("\n", $lines)]];
        ($result['snapshot']['id'] ?? $snapshot['id']) === $snapshot['id'] || $results[array_key_last($results)]['passed'] = $result['passed'] = false;
        echo ($result['passed'] ? 'ok    ' : 'FAIL  ').$result['status'].'  '.$result['lane'].'  '.json_encode($result['versions'], JSON_UNESCAPED_SLASHES).'  '.json_encode($result['checks'], JSON_UNESCAPED_SLASHES).PHP_EOL;
    }

    usleep(200_000);
}

@mkdir(ROOT.'/build');
usort($results, fn (array $a, array $b) => $a['lane'] <=> $b['lane']);
file_put_contents(ROOT.'/build/matrix-'.date('Ymd-His').'.json', json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

$failed = array_filter($results, fn (array $result) => ! $result['passed']);
$blocking = array_filter($failed, fn (array $result) => $result['status'] !== 'experimental');
echo count($results).' lanes, '.count($failed).' failed, '.count($blocking).' of them official.'.PHP_EOL;
exit($blocking === [] ? 0 : 1);
