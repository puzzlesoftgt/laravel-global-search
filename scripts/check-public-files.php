<?php

/**
 * This repository is public. Checks what a commit, a push or the download would publish.
 *
 *   php scripts/check-public-files.php                  working tree and staged files
 *   php scripts/check-public-files.php --worktree       files on disk that Git does not ignore
 *   php scripts/check-public-files.php --index          staged content, as the next commit would store it
 *   php scripts/check-public-files.php --commit=HEAD    all files and the message of one commit
 *   php scripts/check-public-files.php --outgoing       every commit and tag that is not on a remote yet
 *   php scripts/check-public-files.php --pre-push       the commits that Git lists for its pre-push hook
 *   php scripts/check-public-files.php --directory=...  files of a directory, for example an extracted download
 *   --root=<directory>                                  another repository, for the tests of this script
 *
 * Staged and committed content is read from Git, never from the disk. If something cannot be read, the check
 * fails. Exit codes: 0 nothing found, 1 problems, 2 the check could not be completed.
 *
 * The output never shows what was found, only where and why.
 *
 * private/denylist.txt can hold more forbidden words, one per line. It is not published, so another copy of the
 * repository and CI use only the general rules. The rules find known patterns. They do not replace a review.
 */

require __DIR__.'/support.php';

set_error_handler(fn (int $level, string $message) => error_reporting() & $level ? stop($message) : false);

function stop(string $message): never
{
    fwrite(STDERR, 'The check could not be completed: '.trim($message).PHP_EOL);
    exit(2);
}

$modes = ['worktree', 'index', 'commit:', 'outgoing', 'pre-push', 'directory:'];
$options = getopt('', [...$modes, 'root:'], $end);
isset($argv[$end]) && stop("unknown argument {$argv[$end]}.");
$root = realpath($options['root'] ?? ROOT) ?: stop('the repository was not found.');
unset($options['root']);
$options = $options ?: ['worktree' => false, 'index' => false];

// Separators in names of findings: nothing, spaces, dots, underscores and every kind of dash.
$separator = '[\s\p{Z}\p{Pd}\p{Cf}._\x{2212}]{0,3}';

$forbiddenPaths = [
    '#(^|/)(vendor|node_modules|private|build|test-results|playwright-report|blob-report)/#i' => 'generated or private',
    '#^docs/(?!(COMPATIBILITY-MATRIX|ROADMAP|TESTING)\.md$)#i' => 'documents are private unless .gitignore lists them',
    '#(^|/)(\.env(\..+)?|auth\.json|composer\.lock|\.npmrc|\.netrc|id_(rsa|dsa|ecdsa|ed25519)|.+\.(pem|key|pfx|p12|kdbx|sql|sqlite|har))$#i' => 'local settings, credentials or data',
    '#(security-?findings|evidence|denylist|PKG\.GLOBAL-SEARCH\.\d)#i' => 'name of a private document',
];
$forbiddenContent = [
    "/(?<![\\p{L}\\p{N}])GS{$separator}S{$separator}\\d/iu" => 'reference to a private security finding',
    '/\bPRIVATE\. |\*\*Private document|\bPrivate document\. Do not publish/' => 'text that is marked as private',
    '#(?<![\w.])[A-Z]:[\\\\/]+Users[\\\\/]+(?!(?:Public|Default|runneradmin)\b)\w#i' => 'path of a local user',
    '#(?<![\w.:/])/(?:mnt/[a-z]/Users|c/Users|home|Users)/(?!(?:runner|vscode|user|username|you)\b)[\w.-]+#' => 'path of a local user',
    '/-----BEGIN [A-Z ]*PRIVATE KEY-----/' => 'credential',
    '/\b(?:gh[pousr]_[A-Za-z0-9]{30}|github_pat_\w{20}|glpat-[\w-]{20}|npm_[A-Za-z0-9]{36}|AKIA[A-Z0-9]{16}|AIza[\w-]{35}|xox[abprs]-[\w-]{10}|sk-[\w-]{24}|sk_live_\w{16})/' => 'credential',
    '/\beyJ[\w-]{10,}\.eyJ[\w-]{10,}\.[\w-]{10,}/' => 'credential',
    '/"(?:github-oauth|gitlab-token|gitlab-oauth|http-basic|bearer)"\s*:\s*\{\s*"/i' => 'credential',
    '#\b[a-z][a-z0-9+.-]*://[^\s/:@"\']+:[^\s/@"\']+@#i' => 'credential in an address',
    '/\b(?:api[_-]?key|access[_-]?token|auth[_-]?token|client[_-]?secret|passw(?:or)?d|secret)\b["\']?\s*(?:=>|[:=])\s*["\'][^"\'\s${}<>]{8,}["\']/i' => 'possible credential',
    '/\bAPP_KEY\s*=\s*base64:[A-Za-z0-9+\/]{40}/' => 'credential',
    '/(?<![\w.+-])[\w.+-]+@(?!(?:[\w-]+\.)*(?:example\.(?:com|org|net)|example|invalid|test|localhost)\b)[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}\b/i' => 'e-mail address',
];

$denylist = $root.'/private/denylist.txt';
$words = is_file($denylist) ? array_values(array_filter(array_map(trim(...), file($denylist)), fn (string $word) => $word !== '')) : [];

foreach ($words as $number => $word) {
    // "one two" also finds "one-two" and "OneTwo".
    $parts = array_map(fn (string $part) => preg_quote($part, '/'), preg_split('/[\s_-]+/', $word));
    $forbiddenContent['/'.implode('[\s_.-]*', $parts).'/iu'] = 'word '.($number + 1).' of the private list';
}

// The content of the private files of this computer. An exact copy under another name is found.
$private = [];
foreach (['private', 'docs'] as $directory) {
    if (is_dir($root.'/'.$directory)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $path = $directory.'/'.str_replace('\\', '/', substr($file->getPathname(), strlen($root.'/'.$directory) + 1));

            if (preg_match('#^docs/(COMPATIBILITY-MATRIX|ROADMAP|TESTING)\.md$#', $path) !== 1 && $file->getSize() > 0) {
                $private[contentHash($file->getPathname())] = true;
            }
        }
    }
}

/** @var array<string, true> $problems */
$problems = [];
$checked = [];

/** Text for the rules, also from UTF-16, other encodings and binary files. */
$readable = function (string $content): string {
    $content = str_replace("\0", '', $content);

    if (mb_check_encoding($content, 'UTF-8')) {
        return $content;
    }

    // In a binary file a random byte can look like a letter next to the text, so each line is also read without them.
    return implode("\n", array_map(
        fn (string $line) => mb_convert_encoding($line, 'UTF-8', 'Windows-1252').' '.preg_replace('/[\x80-\xFF]+/', ' ', $line),
        explode("\n", $content)
    ));
};

/** @param array<string, string> $rules */
$find = function (string $text, array $rules): ?string {
    foreach ($rules as $pattern => $reason) {
        $found = preg_match($pattern, $text);
        $found === false && stop("the rule \"{$reason}\" failed: ".preg_last_error_msg());

        if ($found === 1) {
            return $reason;
        }
    }

    return null;
};

/** A path can be the secret itself. Then only its first folder is shown. */
$show = function (string $path) use ($find, $readable, $forbiddenContent): string {
    $text = $readable($path);

    return $find($text, $forbiddenContent) === null
        ? preg_replace('/[\p{Cc}]/u', '?', $text)
        : (str_contains($text, '/') && $find(strstr($text, '/', true), $forbiddenContent) === null ? strstr($text, '/', true).'/' : '').'[hidden name '.substr(hash('sha256', $path), 0, 8).']';
};

$checkText = function (string $where, string $content) use (&$problems, $find, $readable, $forbiddenContent): void {
    $text = $readable($content);

    foreach (preg_split('/\R/u', $text) as $number => $line) {
        $reason = $find($line, $forbiddenContent);
        $reason === null || $problems["{$where}:".($number + 1).": {$reason}"] = true;
    }

    // Also what is spread over several lines.
    if (! str_contains(implode("\n", array_keys($problems)), $where.':')) {
        $reason = $find($text, $forbiddenContent);
        $reason === null || $problems["{$where}: {$reason}"] = true;
    }
};

$checkFile = function (string $origin, string $path, string $content) use (&$problems, &$checked, $find, $show, $readable, $forbiddenPaths, $forbiddenContent, $private, $checkText): void {
    $checked[$origin] = ($checked[$origin] ?? 0) + 1;
    $where = "{$origin} ".$show($path);
    $reason = $find($readable($path), $forbiddenPaths + $forbiddenContent);
    $reason === null || $problems["{$where}: {$reason}"] = true;

    $normalized = str_contains($content, "\0") ? $content : str_replace("\r\n", "\n", $content);
    isset($private[hash('sha256', $normalized)]) && $problems["{$where}: copy of a private file"] = true;
    $checkText($where, $content);
};

$git = function (array $arguments) use ($root): string {
    return gitOutput($arguments, $root) ?? stop('git '.$arguments[0].' failed.');
};

/**
 * Objects by their hash, in one process.
 *
 * @param list<string> $ids
 * @return array<string, string>
 */
$objects = function (array $ids) use ($root): array {
    if ($ids === []) {
        return [];
    }

    $ids = array_values(array_unique($ids));
    [$input, $output] = [tempnam(sys_get_temp_dir(), 'gs-ids-'), tempnam(sys_get_temp_dir(), 'gs-out-')];
    file_put_contents($input, implode("\n", $ids)."\n");
    $process = proc_open(['git', 'cat-file', '--batch'], [['file', $input, 'r'], ['file', $output, 'w'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes, $root, cleanEnvironment());
    $status = is_resource($process) ? proc_close($process) : 127;
    $data = file_get_contents($output);
    unlink($input);
    unlink($output);
    $status === 0 || stop('git cat-file failed.');

    $contents = [];
    $position = 0;

    foreach ($ids as $id) {
        $end = strpos($data, "\n", $position);
        $header = $end === false ? '' : substr($data, $position, $end - $position);
        preg_match('/^'.$id.' (blob|commit|tag) (\d+)$/', $header, $match) === 1 || stop('an object of Git cannot be read.');
        $contents[$id] = substr($data, $end + 1, (int) $match[2]);
        strlen($contents[$id]) === (int) $match[2] || stop('an object of Git is not complete.');
        $position = $end + 1 + (int) $match[2] + 1;
    }

    return $contents;
};

/** @param list<array{string, string, string}> $entries Mode, hash and path */
$checkEntries = function (string $origin, array $entries) use (&$problems, $objects, $checkFile, $show): void {
    $contents = $objects(array_column(array_filter($entries, fn (array $entry) => $entry[0] !== '160000'), 1));

    foreach ($entries as [$mode, $id, $path]) {
        if ($mode === '160000') {
            $problems["{$origin} ".$show($path).': submodule, its content cannot be checked'] = true;

            continue;
        }

        $checkFile($origin, $path, $contents[$id]);
    }
};

$seen = [];
$checkCommit = function (string $commit) use (&$seen, $git, $objects, $checkEntries, $checkText, &$checked): void {
    $id = trim($git(['rev-parse', '--verify', '--end-of-options', $commit.'^{commit}']));
    $origin = 'commit '.substr($id, 0, 10);
    $entries = [];

    foreach (array_filter(explode("\0", $git(['ls-tree', '-r', '-z', '--full-tree', $id]))) as $line) {
        preg_match('/^(\d+) (?:blob|commit) ([0-9a-f]+)\t(.+)$/s', $line, $match) === 1 || stop('a tree of Git cannot be read.');

        // Another commit already had this file.
        if (! isset($seen[$match[2].$match[3]])) {
            $seen[$match[2].$match[3]] = true;
            $entries[] = [$match[1], $match[2], $match[3]];
        }
    }

    $checked[$origin] ??= 0;
    $checkEntries($origin, $entries);
    // The name and address of the author are public in every commit on purpose. The message is checked.
    $checkText("{$origin} message", preg_replace('/^(Co-authored-by|Signed-off-by): .*$/mi', '', explode("\n\n", $objects([$id])[$id], 2)[1] ?? ''));
};

foreach ($options as $mode => $value) {
    if ($mode === 'worktree') {
        $files = array_values(array_filter(array_unique(explode("\0", $git(['ls-files', '-z', '--cached', '--others', '--exclude-standard']))), fn (string $file) => $file !== ''));

        foreach ($files as $file) {
            // Deleted, but not staged yet. --index checks what Git still has.
            if (! file_exists($root.'/'.$file) && ! is_link($root.'/'.$file)) {
                continue;
            }

            $content = is_link($root.'/'.$file) ? readlink($root.'/'.$file) : file_get_contents($root.'/'.$file);
            $content === false && stop('a file cannot be read.');
            $checkFile('working tree', $file, $content);
        }
    }

    if ($mode === 'index') {
        $entries = [];

        foreach (array_filter(explode("\0", $git(['ls-files', '-s', '-z']))) as $line) {
            preg_match('/^(\d+) ([0-9a-f]+) (\d)\t(.+)$/s', $line, $match) === 1 || stop('the index cannot be read.');
            $match[3] === '0' || stop('the index has files with conflicts.');
            $entries[] = [$match[1], $match[2], $match[4]];
        }

        $checkEntries('staged', $entries);
        $different = count(array_filter(explode("\0", $git(['diff', '--name-only', '-z']))));
        $different === 0 || $notes[] = "{$different} files on disk differ from the staged ones. Git would commit the staged ones.";
    }

    if ($mode === 'commit') {
        $checkCommit($value);
    }

    if ($mode === 'outgoing' || $mode === 'pre-push') {
        $tips = ['--all'];

        if ($mode === 'pre-push') {
            $tips = [];

            foreach (array_filter(explode("\n", stream_get_contents(STDIN))) as $line) {
                [$reference, $id] = explode(' ', trim($line)) + [1 => ''];
                preg_match('/^[0-9a-f]{40,64}$/', $id) === 1 || stop('Git sent an unknown line.');
                trim($id, '0') === '' || $tips[] = $id;
                $checkText('name of a branch or tag', $reference);
            }
        }

        $tags = $mode === 'outgoing' ? array_filter(explode("\n", $git(['for-each-ref', '--format=%(objecttype) %(objectname)', 'refs/tags']))) : array_map(fn (string $id) => trim($git(['cat-file', '-t', $id])).' '.$id, $tips);

        foreach ($tags as $tag) {
            str_starts_with($tag, 'tag ') && $checkText('message of a tag', explode("\n\n", $objects([substr($tag, 4)])[substr($tag, 4)], 2)[1] ?? '');
        }

        $commits = $tips === [] ? [] : array_filter(explode("\n", $git(['rev-list', '--reverse', ...($tips === ['--all'] ? ['--branches', '--tags', 'HEAD'] : $tips), '--not', '--remotes'])));
        array_map($checkCommit, $commits);
        $notes[] = count($commits).' commits are not on a remote yet.';
        $checked[$mode] ??= 0;
    }

    if ($mode === 'directory') {
        $directory = realpath($value) ?: stop('the directory was not found.');

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $checkFile('directory', str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1)), file_get_contents($file->getPathname()));
        }
    }
}

$checked === [] && stop('there was nothing to check.');
isset($options['worktree']) && ($checked['working tree'] ?? 0) === 0 && stop('the working tree has no files.');

foreach (array_keys($problems) as $problem) {
    echo $problem.PHP_EOL;
}

foreach ($notes ?? [] as $note) {
    echo 'note: '.$note.PHP_EOL;
}

echo implode(', ', array_map(fn (string $origin, int $count) => "{$origin}: {$count} files", array_keys($checked), $checked)).'. '
    .($words === [] ? 'No private word list. ' : count($words).' private words. ').count($problems).' problems.'.PHP_EOL;
exit($problems === [] ? 0 : 1);
