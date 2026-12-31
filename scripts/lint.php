<?php

/** Syntax check of every PHP file with the PHP version that runs this script. */

require __DIR__.'/support.php';

$files = array_values(array_filter(publicFiles(), fn (string $file) => str_ends_with($file, '.php') && ! str_ends_with($file, '.blade.php')));
$errors = 0;

foreach ($files as $file) {
    [$status, $output] = run([PHP_BINARY, '-l', $file]);

    if ($status !== 0) {
        $errors++;
        echo $output;
    }
}

echo count($files).' files checked with PHP '.PHP_VERSION.", {$errors} with errors.".PHP_EOL;
exit($errors === 0 ? 0 : 1);
