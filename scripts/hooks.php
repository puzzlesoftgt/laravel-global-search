<?php

/**
 * Optional protection of this copy of the repository: checks the staged files before each commit and the
 * outgoing commits before each push. Nothing is installed unless you run this.
 *
 *   php scripts/hooks.php install | remove [--root=<directory>]
 *
 * It writes only .git/hooks/pre-commit and .git/hooks/pre-push of this repository, and never replaces a hook that
 * it did not write. "git commit --no-verify" and "git push --no-verify" skip hooks, so they are a safety net.
 */

require __DIR__.'/support.php';

const MARK = '# Written by scripts/hooks.php';

$action = $argv[1] ?? '';
$root = realpath(preg_match('/^--root=(.+)$/', $argv[2] ?? '', $match) === 1 ? $match[1] : ROOT);
in_array($action, ['install', 'remove'], true) || fail('Use "install" or "remove".');

[$status, $custom] = run(['git', 'config', '--get', 'core.hooksPath'], $root);
$status === 0 && trim($custom) !== '' && fail('This repository uses core.hooksPath. Add the checks to those hooks by hand.');
[$status, $directory] = run(['git', 'rev-parse', '--absolute-git-dir'], $root);
$status === 0 || fail('This is not a Git repository.');
$directory = trim($directory).'/hooks';
is_dir($directory) || mkdir($directory);

$hooks = ['pre-commit' => '--index', 'pre-push' => '--pre-push'];

foreach (array_keys($hooks) as $hook) {
    is_file($directory.'/'.$hook) && ! str_contains(file_get_contents($directory.'/'.$hook), MARK) && fail("There is another {$hook} hook. It was not changed.");
}

$quote = fn (string $path) => "'".str_replace("'", "'\\''", str_replace('\\', '/', $path))."'";

foreach ($hooks as $hook => $mode) {
    if ($action === 'remove') {
        is_file($directory.'/'.$hook) && unlink($directory.'/'.$hook);

        continue;
    }

    // If PHP or the script is missing, the hook fails and Git stops.
    file_put_contents($directory.'/'.$hook, "#!/bin/sh\n".MARK."\nexec ".$quote(PHP_BINARY).' '.$quote(realpath(__DIR__.'/check-public-files.php'))." {$mode} --root=\"\$(git rev-parse --show-toplevel)\"\n");
    chmod($directory.'/'.$hook, 0755);
}

echo ($action === 'install' ? 'Installed in ' : 'Removed from ').$directory.PHP_EOL;
