<?php

/**
 * Loads files in a new process, as an application would. The caller expects no output at all.
 *
 *   php load-files.php <package directory> <file>...
 *
 * One exception: a deprecation that a dependency has in its own code when PHP loads its file. Old releases have
 * them on new PHP versions, and this package cannot change that. A deprecation that appears because a file of
 * this package calls a dependency is reported, although PHP names the file of the dependency.
 */

[, $package] = $argv;
$package = realpath($package).DIRECTORY_SEPARATOR;
$vendor = $package.'vendor'.DIRECTORY_SEPARATOR;

set_error_handler(function (int $level, string $message, string $file) use ($package, $vendor): bool {
    if (! str_starts_with($file, $vendor)) {
        return false;
    }

    // From the error outwards: which comes first, the loading of a file or a call from this package?
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        $caller = $frame['file'] ?? '';

        if (in_array($frame['function'], ['include', 'include_once', 'require', 'require_once'], true)) {
            return true;
        }

        if (str_starts_with($caller, $package) && ! str_starts_with($caller, $vendor)) {
            return false;
        }
    }

    return true;
}, E_DEPRECATED | E_USER_DEPRECATED);

require $vendor.'autoload.php';

foreach (array_slice($argv, 2) as $file) {
    require_once $file;
}
