<?php

/**
 * Builds the archive that Composer downloads from GitHub, compares its content with the runtime files,
 * and installs it in a new Laravel application.
 *
 *   php scripts/verify-dist.php [--laravel=12|13] [--files-only]
 */

require __DIR__.'/support.php';

$options = getopt('', ['laravel:', 'files-only']);
$laravel = $options['laravel'] ?? '13';
in_array($laravel, ['12', '13'], true) || fail('--laravel must be 12 or 13.');

$directory = new WorkDirectory(sys_get_temp_dir().'/gs-dist', 'laravel'.$laravel);
register_shutdown_function(fn () => $directory->finish());
$work = $directory->path;
$snapshot = snapshotId(ROOT, publicFiles());

$check = function (string $name, bool $passed, string $detail = ''): void {
    echo ($passed ? 'ok    ' : 'FAIL  ').$name.PHP_EOL;
    $passed || fail($detail);
};

// The working tree as Git would commit it. A temporary index and object directory leave .git untouched.
$gitPath = function (string $name): string {
    $path = trim(gitOutput(['rev-parse', '--git-path', $name]) ?? fail('This is not a Git repository.'));

    return realpath(is_file(ROOT.'/'.$path) || is_dir(ROOT.'/'.$path) ? ROOT.'/'.$path : $path);
};
copy($gitPath('index'), $work.'/index');
mkdir($work.'/objects');
$git = ['GIT_INDEX_FILE' => $work.'/index', 'GIT_OBJECT_DIRECTORY' => $work.'/objects', 'GIT_ALTERNATE_OBJECT_DIRECTORIES' => $gitPath('objects')];
[$status, $output] = run(['git', 'add', '--all'], environment: $git);
$status === 0 || fail($output);
[$status, $tree] = run(['git', 'write-tree'], environment: $git);
$status === 0 && preg_match('/^[0-9a-f]{40,64}$/', trim($tree)) === 1 || fail($tree);
[$status, $output] = run(['git', 'archive', '--format=tar', '--output='.$work.'/package.tar', trim($tree)], environment: $git);
$status === 0 || fail($output);

(new PharData($work.'/package.tar'))->extractTo($work.'/package');

$list = function (string $root, string $directory = ''): array {
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
        $files[] = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
    }

    return $files;
};

$expected = ['CHANGELOG.md', 'LICENSE', 'README.md', 'composer.json'];
foreach (['config', 'lang', 'resources', 'src', 'stubs'] as $directory) {
    array_push($expected, ...$list(realpath(ROOT), $directory));
}
$actual = $list($work.'/package');
sort($expected);
sort($actual);

$check('the archive contains the '.count($expected).' expected files and no others', $actual === $expected, print_r([
    'missing' => array_values(array_diff($expected, $actual)),
    'unexpected' => array_values(array_diff($actual, $expected)),
], true));
echo '      '.implode(PHP_EOL.'      ', $actual).PHP_EOL;
$check('their content is the content of the working tree', snapshotId($work.'/package', $actual) === snapshotId(realpath(ROOT), $actual));
$check('the working tree did not change meanwhile', snapshotId(ROOT, publicFiles()) === $snapshot);
[$status, $output] = run([PHP_BINARY, __DIR__.'/check-public-files.php', '--directory='.$work.'/package']);
$check('nothing private is in the archive', $status === 0, $output);

if (isset($options['files-only'])) {
    exit(0);
}

$app = $work.'/app';
$composer = composer();
$step = function (string $name, array $command, string $expectedOutput = '') use ($app, $check): string {
    [$status, $output] = run($command, $app);
    $check($name, $status === 0 && str_contains($output, $expectedOutput), $output);

    return $output;
};

[$status, $output] = run([...$composer, 'create-project', 'laravel/laravel', $app, "^{$laravel}.0", '--no-install', '--no-scripts', '--no-interaction', '--quiet'], $work);
$check("new Laravel {$laravel} application", $status === 0, $output);

$manifest = json_decode(file_get_contents($app.'/composer.json'), true);
$manifest['repositories'] = [['type' => 'path', 'url' => $work.'/package', 'options' => ['symlink' => false, 'versions' => ['puzzlesoft/laravel-global-search' => '1.999.0']]]];
$manifest['require']['puzzlesoft/laravel-global-search'] = '1.999.0';
$manifest['require-dev'] = new stdClass;
file_put_contents($app.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
copy($app.'/.env.example', $app.'/.env');
file_put_contents($app.'/.env', "\nAPP_KEY=base64:".base64_encode(random_bytes(32))."\nSESSION_DRIVER=file\nCACHE_STORE=file\n", FILE_APPEND);

$step('composer installs and Laravel discovers the package', [...$composer, 'update', '--no-interaction', '--no-progress', '--no-ansi'], 'puzzlesoft/laravel-global-search');
$installed = installedVersions($app, ['laravel/framework', 'livewire/livewire']);
$check("Laravel {$laravel} and Livewire 3 are installed", str_starts_with($installed['laravel/framework'], $laravel.'.') && str_starts_with($installed['livewire/livewire'], '3.'), json_encode($installed));
$providers = (require $app.'/bootstrap/cache/packages.php')['puzzlesoft/laravel-global-search']['providers'] ?? [];
$check('the provider is in the discovery cache', $providers === ['PuzzleSoft\\GlobalSearch\\GlobalSearchServiceProvider']);

$step('the generator works', [PHP_BINARY, 'artisan', 'make:global-search', 'OrdersSearch', '--no-ansi'], 'created successfully');
foreach (['config' => 'config/global-search.php', 'views' => 'resources/views/vendor/global-search/global-search.blade.php', 'css' => 'resources/vendor/global-search/global-search.css', 'translations' => 'lang/vendor/global-search/es/global-search.php'] as $tag => $file) {
    $step("global-search-{$tag} can be published", [PHP_BINARY, 'artisan', 'vendor:publish', "--tag=global-search-{$tag}", '--no-ansi']);
    $check("  {$file} exists", is_file($app.'/'.$file));
}

file_put_contents($app.'/config/global-search.php', str_replace("// \\App\\Search\\OrdersSearch::class,", '\\App\\Search\\OrdersSearch::class,', file_get_contents($app.'/config/global-search.php')));
file_put_contents($app.'/resources/views/welcome.blade.php', "<!DOCTYPE html><html><body>@livewire('global-search')</body></html>");
file_put_contents($app.'/check.php', <<<'PHP'
    <?php
    require __DIR__.'/vendor/autoload.php';
    $app = require __DIR__.'/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $kernel->bootstrap();
    $app->setLocale($argv[1]);
    $response = $kernel->handle(Illuminate\Http\Request::create('/'));
    $page = $response->getContent();
    foreach (['Orders Search', 'puzzleGlobalSearch(', 'ps-search__overlay', "Alpine.data('puzzleGlobalSearch'", 'livewire.', $argv[2]] as $text) {
        str_contains($page, $text) || exit("Missing in the page: {$text}\n".substr($page, 0, 2000));
    }
    echo $response->getStatusCode() === 200 ? 'PAGE-OK' : 'HTTP '.$response->getStatusCode();
    PHP);
foreach (['en', 'es'] as $locale) {
    $label = (require $work."/package/lang/{$locale}/global-search.php")['type_to_search'];
    $step("the component renders with view, styles, script, the generated command and labels in \"{$locale}\"", [PHP_BINARY, 'check.php', $locale, trim(json_encode($label), '"')], 'PAGE-OK');
}

// GS-03: the published constraint excludes Livewire 4. Phase 04 replaces this check.
[$status, $output] = run([...$composer, 'require', 'livewire/livewire:^4.4.14', '--dry-run', '--no-interaction', '--no-ansi'], $app);
$check('GS-03 (known): Composer rejects the package with Livewire 4', $status !== 0 && str_contains($output, 'requires livewire/livewire ^3.6'), $output);

echo 'installed: '.json_encode(['php' => PHP_VERSION] + $installed + ['snapshot' => $snapshot], JSON_UNESCAPED_SLASHES).PHP_EOL;
