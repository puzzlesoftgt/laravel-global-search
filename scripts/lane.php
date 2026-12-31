<?php

/**
 * Tests one combination in a private copy of the package. It uses the PHP version that runs the script.
 *
 *   php scripts/lane.php --laravel=13 --livewire=3 [--deps=stable|lowest] [--checks=php,chromium,firefox,webkit]
 *                        [--php=8.4] [--dir=<parent directory>] [--snapshot=<directory>] [--keep]
 *
 * --php       fails if another PHP version runs the script
 * --snapshot  code to test, made by scripts/matrix.php. The default is the working tree of this moment
 * --keep      keeps the complete copy. Normally only its folder "artifacts" remains
 *
 * A browser check first runs the tests of the browser test helpers in that engine. They need the dependencies
 * of the copy.
 *
 * Livewire 3 is the official baseline: the manifest keeps the published constraint.
 * Livewire 4 is experimental: only the manifest of the copy changes. A good result does not mean support.
 */

require __DIR__.'/support.php';

$options = getopt('', ['laravel:', 'livewire:', 'deps:', 'checks:', 'dir:', 'php:', 'snapshot:', 'keep']) + ['deps' => 'stable', 'checks' => 'php'];
$laravel = $options['laravel'] ?? '';
$livewire = $options['livewire'] ?? '';
$deps = $options['deps'];
$checks = explode(',', $options['checks']);
$php = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

in_array($laravel, ['12', '13'], true) || fail('--laravel must be 12 or 13.');
in_array($livewire, ['3', '4'], true) || fail('--livewire must be 3 or 4.');
in_array($deps, ['stable', 'lowest'], true) || fail('--deps must be stable or lowest.');
array_diff($checks, ['php', 'chromium', 'firefox', 'webkit']) === [] || fail('--checks accepts php, chromium, firefox and webkit.');
($options['php'] ?? $php) === $php || fail("PHP {$options['php']} was requested, but this is PHP ".PHP_VERSION.' ('.PHP_BINARY.').');

$name = "php{$php}-laravel{$laravel}-livewire{$livewire}-{$deps}";
$work = new WorkDirectory($options['dir'] ?? sys_get_temp_dir().'/gs-lanes', $name);
$lane = $work->path;
$artifacts = $lane.'/artifacts';
mkdir($artifacts);
mkdir($lane.'/tmp');
$log = $artifacts.'/lane.log';
// Temporary files of all tests stay in the copy, so that an interrupted run leaves nothing elsewhere.
$temporary = ['TMP' => $lane.'/tmp', 'TEMP' => $lane.'/tmp', 'TMPDIR' => $lane.'/tmp'];

$summary = ['lane' => $name, 'status' => $livewire === '3' && $php !== '8.6' ? 'official' : 'experimental', 'passed' => false, 'versions' => ['php' => PHP_VERSION], 'checks' => [], 'artifacts' => $artifacts];
$finish = function (?string $problem = null) use (&$summary, $artifacts, $work, $options): never {
    if ($problem !== null) {
        $summary['checks']['problem'] = $problem;
        $summary['passed'] = false;
    }

    file_put_contents($artifacts.'/summary.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    isset($options['keep']) ? $work->release() : $work->finish(keep: 'artifacts');
    echo json_encode($summary, JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit($summary['passed'] ? 0 : 1);
};

// 1. The code: one snapshot for the PHP tests, the browser tests and the application.
$source = $options['snapshot'] ?? $lane.'/snapshot';
isset($options['snapshot']) || mkdir($source);
$snapshot = isset($options['snapshot']) ? readSnapshot($source) : createSnapshot($source);
$summary['snapshot'] = ['id' => $snapshot['id'], 'head' => $snapshot['head']];
$files = array_values(array_filter($snapshot['files'], fn (string $file) => ! str_starts_with($file, 'docs/')));

foreach ($files as $file) {
    @mkdir(dirname($lane.'/'.$file), 0777, true);
    copy($source.'/files/'.$file, $lane.'/'.$file) || $finish("{$file} cannot be copied.");
}

$tested = array_values(array_diff($files, ['composer.json']));
$testedId = snapshotId($source.'/files', $tested);
snapshotId($lane, $tested) === $testedId || $finish('The copy is different from the snapshot.');

// 2. The manifest. It belongs to the copy, and it cannot be weakened by the global settings of Composer.
$manifest = json_decode(file_get_contents($lane.'/composer.json'), true);
$manifest['require-dev']['orchestra/testbench'] = ['12' => '^10.0', '13' => '^11.0'][$laravel];
$manifest['config']['policy'] = ['advisories' => ['block' => true, 'audit' => 'fail'], 'malware' => ['block' => true, 'audit' => 'fail']];

if ($livewire === '4') {
    $manifest['require']['livewire/livewire'] = '^4.4.14';
}

file_put_contents($lane.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

$composer = composer();
[$status, $platform] = run([...$composer, 'show', '--platform', '--format=json', '--no-interaction', 'php'], $lane, $temporary);
$seen = json_decode(substr($platform, (int) strpos($platform, '{')), true)['versions'][0] ?? 'unknown';
$status === 0 && $seen === PHP_VERSION || $finish("Composer works with PHP {$seen} instead of ".PHP_VERSION.'. Remove "platform" from its settings.');

// 3. The dependencies.
foreach ([
    'validate' => ['validate', '--strict', '--no-interaction'],
    'update' => ['update', '--no-interaction', '--no-progress', '--prefer-stable', ...($deps === 'lowest' ? ['--prefer-lowest'] : [])],
    'audit' => ['audit', '--no-interaction'],
] as $step => $arguments) {
    [$status] = run([...$composer, ...$arguments], $lane, $temporary, $log);
    $summary['checks'][$step] = $status === 0 ? 'ok' : "exit {$status}";
    $status === 0 || $finish();
}

$packages = ['laravel/framework', 'livewire/livewire', 'orchestra/testbench', 'phpunit/phpunit'];
$versions = installedVersions($lane, $packages);
$summary['versions'] += $versions;

foreach (['laravel/framework' => $laravel, 'livewire/livewire' => $livewire, 'orchestra/testbench' => ['12' => '10', '13' => '11'][$laravel]] as $package => $major) {
    str_starts_with($versions[$package], $major.'.') || $finish("wrong major version of {$package}");
}

// 4. Proof of the strategy: resolve again, without installing, and compare every package.
$lock = function (string $directory): array {
    $content = json_decode(file_get_contents($directory.'/composer.lock'), true);
    $list = [...$content['packages'], ...$content['packages-dev']];
    $versions = array_column($list, 'version', 'name');
    ksort($versions);

    return $versions;
};
$resolve = function (string $strategy, array $arguments) use ($lane, $composer, $temporary, $log, $lock, $finish): array {
    $directory = $lane.'/tmp/resolve-'.$strategy;
    mkdir($directory);
    copy($lane.'/composer.json', $directory.'/composer.json');
    [$status] = run([...$composer, 'update', '--no-install', '--no-autoloader', '--no-scripts', '--no-interaction', '--no-progress', '--prefer-stable', ...$arguments], $directory, $temporary, $log);
    $status === 0 || $finish("The control resolution \"{$strategy}\" failed.");

    return $lock($directory);
};
$latest = $resolve('stable', []);
$expected = $deps === 'lowest' ? $resolve('lowest', ['--prefer-lowest']) : $latest;
$declared = $manifest['require'] + $manifest['require-dev'];

foreach ($packages as $package) {
    $summary['resolution'][$package] = array_filter([
        'declared' => $declared[$package] ?? ($package === 'laravel/framework' ? $declared['illuminate/contracts'].' (illuminate/contracts)' : null),
        // Lowest version that Composer accepts today. Versions with a security advisory are blocked, so it can be
        // higher than the declared minimum.
        'lowest without advisories' => $deps === 'lowest' ? ltrim($expected[$package], 'v') : null,
        'latest' => ltrim($latest[$package], 'v'),
        'installed' => $versions[$package],
    ]);
}

$installed = $lock($lane);
$different = array_keys(array_diff_assoc($installed, $expected) + array_diff_assoc($expected, $installed));
$different === [] || $finish("These are not the \"{$deps}\" versions: ".implode(', ', array_slice($different, 0, 8)));
$summary['checks']['strategy'] = $deps === 'lowest' && $expected === $latest ? 'ok, lowest and latest are the same today' : 'ok';

// 5. The tests.
$passed = true;

if (array_diff($checks, ['php']) !== []) {
    // The browser tests run from the copy too. Node needs its packages next to them.
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT.'/node_modules', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
        $target = $lane.'/node_modules/'.substr($file->getPathname(), strlen(ROOT.'/node_modules/'));
        @mkdir(dirname($target), 0777, true);
        copy($file->getPathname(), $target);
    }
}

foreach ($checks as $check) {
    if ($check === 'php') {
        [$status] = run([PHP_BINARY, 'vendor/bin/phpunit', '--colors=never', '--exclude-testsuite', 'Scripts', '--log-junit', $artifacts.'/phpunit.xml'], $lane, $temporary, $log);
        $totals = is_file($artifacts.'/phpunit.xml') ? simplexml_load_file($artifacts.'/phpunit.xml')->testsuite[0] : ['tests' => 0, 'assertions' => 0, 'failures' => 0, 'errors' => 0];
        $result = ['exit' => $status];
        foreach (['tests', 'assertions', 'failures', 'errors'] as $key) {
            $result[$key] = (int) $totals[$key];
        }
        $good = $status === 0 && $result['tests'] > 0;
    } else {
        $node = PHP_OS_FAMILY === 'Windows' ? 'node.exe' : 'node';
        [$helperStatus, $helperOutput] = run([$node, '--test', 'tests/Infrastructure/*.test.js'], $lane, [...$temporary, 'GS_PACKAGE_DIR' => $lane, 'GS_BROWSER' => $check], $log);
        // No test found must not count as a pass.
        $helpers = preg_match('/^(?:#|ℹ) pass (\d+)/mu', $helperOutput, $match) === 1 ? (int) $match[1] : 0;
        [$status, $output] = run([$node, 'node_modules/@playwright/test/cli.js', 'test', '--project='.$check], $lane, [
            ...$temporary, 'GS_PACKAGE_DIR' => $lane, 'GS_PHP' => PHP_BINARY, 'GS_ARTIFACTS' => $artifacts.'/'.$check,
            'GS_EXPECT_PHP' => $php, 'GS_EXPECT_LARAVEL' => $laravel, 'GS_EXPECT_LIVEWIRE' => $livewire,
        ], $log);
        $report = is_file($file = $artifacts.'/'.$check.'/browser.json') ? json_decode(file_get_contents($file), true) : null;
        $stats = $report['stats'] ?? [];
        $result = ['exit' => $status, 'passed' => $stats['expected'] ?? 0, 'failed' => $stats['unexpected'] ?? 0, 'flaky' => $stats['flaky'] ?? 0, 'skipped' => $stats['skipped'] ?? 0, 'helpers' => ['exit' => $helperStatus, 'passed' => $helpers]];
        // Written by environment.spec.js: the versions that really answered.
        $seen = preg_match('/^VERSIONS (\{.*\})/m', $output, $match) ? json_decode($match[1], true) : [];
        $summary['versions'] += array_intersect_key($seen, array_flip([$check, 'playwright', 'node']));
        $good = $helperStatus === 0 && $helpers > 0 && $status === 0 && $result['passed'] > 0 && $result['skipped'] === 0 && ($seen['php'] ?? null) === PHP_VERSION
            && $seen['laravel'] === $versions['laravel/framework'] && $seen['livewire'] === $versions['livewire/livewire'];
    }

    $summary['checks'][$check] = $result;
    $passed = $passed && $good;
}

snapshotId($lane, $tested) === $testedId || $finish('The files changed during the tests.');
$summary['passed'] = $passed;
$finish();
