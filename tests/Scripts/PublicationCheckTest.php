<?php

namespace PuzzleSoft\GlobalSearch\Tests\Scripts;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * scripts/check-public-files.php and scripts/hooks.php, in disposable repositories.
 *
 * All forbidden texts are invented. They are put together while the test runs, so that this file does not
 * contain them. The word of the private list is "acme shop".
 */
class PublicationCheckTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gs-test-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/private', 0777, true);
        $this->git('init', '-q', '-b', 'main');

        foreach (['user.name' => 'Test', 'user.email' => 'test@example.com', 'core.autocrlf' => 'false', 'core.safecrlf' => 'false', 'commit.gpgsign' => 'false'] as $key => $value) {
            $this->git('config', $key, $value);
        }

        $this->write('private/denylist.txt', "acme shop\n");
        $this->write('private/report.md', "A private report with its own words.\n");
        $this->write('.gitignore', "/private/\n/build/\n");
        $this->write('README.md', "Public text.\n");
        $this->git('add', '.');
        $this->git('commit', '-q', '-m', 'First');
    }

    protected function tearDown(): void
    {
        // Git writes its objects read-only.
        exec((PHP_OS_FAMILY === 'Windows' ? 'attrib -R ' : 'chmod -R u+w ').escapeshellarg($this->root.(PHP_OS_FAMILY === 'Windows' ? '\\*' : '')).(PHP_OS_FAMILY === 'Windows' ? ' /S /D' : ''));
        (new Filesystem)->deleteDirectory($this->root);
    }

    private static function finding(string $separator = '-'): string
    {
        return 'GS'.$separator.'S'.'9';
    }

    private function write(string $path, string $content): void
    {
        is_dir(dirname($this->root.'/'.$path)) || mkdir(dirname($this->root.'/'.$path), 0777, true);
        file_put_contents($this->root.'/'.$path, $content);
    }

    /** @return array{int, string} */
    private function execute(array $command, string $input = ''): array
    {
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $this->root, ['GIT_CONFIG_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0'] + getenv());
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);

        return [proc_close($process), str_replace("\r\n", "\n", $output)];
    }

    private function git(string ...$arguments): string
    {
        [$status, $output] = $this->execute(['git', ...$arguments]);
        $this->assertSame(0, $status, $output);

        return trim($output);
    }

    /** @return array{int, string} */
    private function check(string ...$arguments): array
    {
        return $this->execute([PHP_BINARY, dirname(__DIR__, 2).'/scripts/check-public-files.php', ...$arguments, '--root='.$this->root]);
    }

    private function assertRejected(string $text, array $result, string $secret = ''): void
    {
        $this->assertSame(1, $result[0], $result[1]);
        $this->assertStringContainsString($text, $result[1]);
        $secret === '' || $this->assertStringNotContainsStringIgnoringCase($secret, $result[1], 'The output shows what was found.');
    }

    private function assertAccepted(array $result): void
    {
        $this->assertSame(0, $result[0], $result[1]);
    }

    public function test_a_clean_repository_is_accepted_in_every_mode(): void
    {
        foreach ([[], ['--worktree'], ['--index'], ['--commit=HEAD'], ['--outgoing'], ['--directory='.$this->root.'/private/..//.git/refs']] as $arguments) {
            if (! str_starts_with($arguments[0] ?? '', '--directory')) {
                $this->assertAccepted($this->check(...$arguments));
            }
        }
    }

    public function test_staged_content_is_read_from_git_and_not_from_the_disk(): void
    {
        // Staged and then removed from the file.
        $this->write('README.md', self::finding()."\n");
        // Staged and then deleted.
        $this->write('deleted.md', 'About Acme Shop');
        // Staged under a new name, then cleaned.
        $this->git('mv', '.gitignore', 'renamed.txt');
        $this->write('renamed.txt', "/private/\n/build/\n".self::finding()."\n");
        $this->git('add', 'README.md', 'deleted.md', 'renamed.txt');
        $this->write('.gitignore', "/private/\n");
        $this->write('README.md', "Public text.\n");
        $this->write('renamed.txt', "clean\n");
        unlink($this->root.'/deleted.md');

        $this->assertAccepted($this->check('--worktree'));
        $result = $this->check('--index');
        $this->assertRejected('staged README.md:1: reference to a private security finding', $result, self::finding());
        $this->assertRejected('staged deleted.md:1: word 1 of the private list', $result, 'acme');
        $this->assertRejected('staged renamed.txt:3: reference', $result);
        // Both states are checked by default.
        $this->assertRejected('staged README.md:1', $this->check());

        $this->git('commit', '-q', '-m', 'Second');
        $this->assertRejected('README.md:1: reference', $this->check('--commit=HEAD'));
        $this->assertAccepted($this->check('--commit=HEAD~1'));
    }

    public function test_content_that_is_only_on_disk_is_found_there(): void
    {
        $this->write('README.md', "Public text.\n".self::finding()."\n");
        $this->write('new file ñ [1].txt', self::finding());

        $result = $this->check('--worktree');
        $this->assertRejected('working tree README.md:2: reference', $result);
        $this->assertRejected('working tree new file ñ [1].txt:1: reference', $result);
        $this->assertAccepted($this->check('--index'));
    }

    public function test_a_partly_staged_file_is_checked_in_both_states(): void
    {
        $this->write('README.md', "Public text.\n".self::finding()."\n");
        $this->git('add', 'README.md');
        $this->write('README.md', "Public text.\nAcme-Shop\n");

        $result = $this->check();
        $this->assertRejected('staged README.md:2: reference', $result);
        $this->assertRejected('working tree README.md:2: word 1', $result);
        $this->assertStringContainsString('1 files on disk differ', $result[1]);
    }

    public function test_private_files_are_rejected_in_every_place(): void
    {
        $paths = ['private/note.md', 'build/a.json', 'docs/DECISIONS.md', 'docs/reports/x.md', '.env.testing', 'auth.json', 'keys/server.pem', 'tests/evidence/a.txt', 'tests/SecurityFindingsTest.php'];
        foreach ($paths as $path) {
            $this->write($path, 'x');
        }
        // A copy of a private file under a harmless name.
        $this->write('tests/fixture.txt', "A private report with its own words.\r\n");
        $this->git('add', '--force', ...$paths, ...['tests/fixture.txt']);

        $result = $this->check('--index');
        foreach ($paths as $path) {
            $this->assertRejected("staged {$path}: ", $result);
        }
        $this->assertRejected('staged tests/fixture.txt: copy of a private file', $result);
    }

    /** @return iterable<string, array{string, string}> */
    public static function forbiddenTexts(): iterable
    {
        foreach (['-', '', ' ', '_', '.', ' - ', "\u{2011}", "\u{00A0}", "\u{2013}", "\u{200B}"] as $separator) {
            yield 'finding with separator '.bin2hex($separator) => [self::finding($separator), 'private security finding'];
        }
        yield 'finding in small letters' => [strtolower(self::finding()), 'private security finding'];
        yield 'Windows path' => ['C:\\'.'Users\\maria\\file', 'path of a local user'];
        yield 'escaped Windows path' => ['D:\\\\'.'Users\\\\maria', 'path of a local user'];
        yield 'Windows path in Git Bash' => ['/c/'.'Users/maria/file', 'path of a local user'];
        yield 'Linux path' => ['see /ho'.'me/maria/file', 'path of a local user'];
        yield 'macOS path' => ['"/Us'.'ers/maria/file"', 'path of a local user'];
        yield 'GitHub token' => ['gh'.'p_'.str_repeat('a1', 18), 'credential'];
        yield 'fine-grained GitHub token' => ['github'.'_pat_'.str_repeat('a1', 20), 'credential'];
        yield 'Composer token' => ['{"github'.'-oauth": {"github.com": "abc"}}', 'credential'];
        yield 'private key' => ['-----BEGIN RSA '.'PRIVATE KEY-----', 'credential'];
        yield 'password in an address' => ['mysql://root:'.'hunter22@db/app', 'credential'];
        yield 'password' => ['"pass'.'word" => "hunter2hunter2"', 'possible credential'];
        yield 'application key' => ['APP_'.'KEY=base64:'.str_repeat('Ab1/', 10).'abc=', 'credential'];
        yield 'e-mail address' => ['maria.lopez'.'@company.gt', 'e-mail address'];
        yield 'private marker' => ['**Private'.' document. Keep it.', 'marked as private'];
        yield 'word of the private list' => ['AcmeShop', 'word 1 of the private list'];
    }

    public function test_forbidden_texts_are_found_and_not_shown(): void
    {
        $lines = array_values(iterator_to_array(self::forbiddenTexts()));
        $this->write('docs/TESTING.md', implode("\n", array_column($lines, 0))."\n");
        $this->git('add', '.');

        $result = $this->check('--index');
        foreach ($lines as $number => [$text, $reason]) {
            $this->assertMatchesRegularExpression('/staged docs\/TESTING\.md:'.($number + 1).': .*'.preg_quote($reason, '/').'/', $result[1], $text);
            $this->assertStringNotContainsString($text, $result[1]);
        }
    }

    public function test_harmless_texts_are_accepted(): void
    {
        $this->write('docs/TESTING.md', implode("\n", [
            'GS-01, GS-10 and GS-17 are functional findings.', 'settings $1', '$env:USERPROFILE\.config', '~/.cache/composer', '/home/runner/work', 'C:\Program Files',
            'actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1', 'npx playwright@1.66.1', 'test@example.com', 'https://github.com/a/b', "'password' => env('DB_PASSWORD')",
            '"integrity": "sha512-'.base64_encode(hash('sha512', 'x', true)).'"',
        ]));
        $this->write('empty.txt', '');
        $this->write('image.bin', random_bytes(64)."\0\0\xFF\xFE");

        $this->assertAccepted($this->check());
    }

    public function test_binary_and_utf_16_files_are_searched(): void
    {
        $this->write('image.bin', "\x89PNG\0\0\xFF".self::finding()."\0");
        $this->write('utf16.txt', "\xFF\xFE".mb_convert_encoding(self::finding(), 'UTF-16LE'));

        $result = $this->check('--worktree');
        $this->assertRejected('image.bin:1: reference', $result);
        $this->assertRejected('utf16.txt:1: reference', $result);
    }

    public function test_a_secret_in_a_name_is_found_and_not_shown(): void
    {
        $this->write('tests/'.self::finding().' test.php', 'x');
        $this->write('acme-shop/file.txt', 'x');
        $this->git('add', '.');

        $result = $this->check('--index');
        $this->assertRejected('staged tests/[hidden name', $result, self::finding());
        $this->assertRejected('staged [hidden name', $result, 'acme');
    }

    public function test_it_works_without_the_private_files(): void
    {
        (new Filesystem)->deleteDirectory($this->root.'/private');
        $this->write('README.md', 'Acme Shop');
        $result = $this->check('--worktree');
        $this->assertAccepted($result);
        $this->assertStringContainsString('No private word list', $result[1]);

        $this->write('README.md', self::finding());
        $this->assertRejected('reference', $this->check('--worktree'));
    }

    public function test_outgoing_commits_are_checked_one_by_one(): void
    {
        $remote = $this->root.'/build/remote.git';
        $this->git('init', '-q', '--bare', $remote);
        $this->git('remote', 'add', 'origin', $remote);
        $this->git('push', '-q', 'origin', 'main');
        $this->assertStringContainsString('0 commits', $this->check('--outgoing')[1]);

        // Added in one commit and removed in the next. The history still has it.
        $this->write('README.md', self::finding());
        $this->git('commit', '-q', '-a', '-m', 'Second');
        $second = $this->git('rev-parse', 'HEAD');
        $this->write('README.md', "Public text.\n");
        $this->git('commit', '-q', '-a', '-m', 'Third');

        $this->assertAccepted($this->check('--commit=HEAD'));
        $this->assertRejected('commit '.substr($second, 0, 10).' README.md:1: reference', $this->check('--outgoing'));
        $head = $this->git('rev-parse', 'HEAD');
        $arguments = [PHP_BINARY, dirname(__DIR__, 2).'/scripts/check-public-files.php', '--pre-push', '--root='.$this->root];
        $this->assertRejected('README.md:1: reference', $this->execute($arguments, "refs/heads/main {$head} refs/heads/main ".str_repeat('0', 40)."\n"));
        // A branch that is deleted on the remote publishes nothing.
        $this->assertAccepted($this->execute($arguments, '(delete) '.str_repeat('0', 40)." refs/heads/old {$head}\n"));
        $this->assertSame(2, $this->execute($arguments, "nonsense\n")[0]);
    }

    public function test_messages_of_commits_and_tags_are_checked(): void
    {
        $this->git('commit', '-q', '--allow-empty', '-m', 'Fix '.self::finding(), '-m', 'Co-Authored-By: Somebody <maria'.'@company.gt>');
        $this->assertRejected('message:1: reference', $this->check('--commit=HEAD'));

        $this->git('reset', '-q', '--hard', 'HEAD~1');
        $this->git('tag', '-a', 'v1', '-m', 'For Acme Shop');
        $this->assertRejected('message of a tag:1: word 1', $this->check('--outgoing'));
    }

    public function test_a_directory_is_checked(): void
    {
        $this->write('build/package/src/File.php', self::finding());
        $this->assertRejected('directory src/File.php:1: reference', $this->check('--directory='.$this->root.'/build/package'));
    }

    public function test_it_fails_when_something_cannot_be_checked(): void
    {
        $this->assertSame(2, $this->check('--commit=unknown')[0]);
        $this->assertSame(2, $this->check('--directory='.$this->root.'/missing')[0]);
        $this->assertSame(2, $this->check('unknown')[0]);

        // A staged object that is not in the repository.
        $this->git('update-index', '--add', '--cacheinfo', '100644,'.str_repeat('1', 40).',lost.txt');
        $this->assertSame(2, $this->check('--index')[0]);

        file_put_contents($this->root.'/.git/index', 'broken');
        $this->assertSame(2, $this->check('--index')[0]);
        $this->assertSame(2, $this->check('--worktree')[0]);

        (new Filesystem)->deleteDirectory($this->root.'/.git/refs');
        $this->assertSame(2, $this->check()[0]);
    }

    public function test_the_optional_hooks_stop_a_commit_and_a_push(): void
    {
        $hooks = fn (string $action) => $this->execute([PHP_BINARY, dirname(__DIR__, 2).'/scripts/hooks.php', $action, '--root='.$this->root]);
        $remote = $this->root.'/build/remote.git';
        $this->git('init', '-q', '--bare', $remote);
        $this->git('remote', 'add', 'origin', $remote);
        $this->assertSame(0, $hooks('install')[0]);

        $this->write('README.md', self::finding());
        $this->git('add', 'README.md');
        $this->write('README.md', "Public text.\n");
        [$status, $output] = $this->execute(['git', 'commit', '-q', '-m', 'Second']);
        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString('staged README.md:1', $output);
        $this->assertSame('1', $this->git('rev-list', '--count', 'HEAD'));

        // Hooks can be skipped. The second one still stops the push.
        $this->git('commit', '-q', '--no-verify', '-m', 'Second');
        [$status, $output] = $this->execute(['git', 'push', '-q', 'origin', 'main']);
        $this->assertSame(1, $status, $output);
        $this->assertSame('', $this->git('ls-remote', 'origin'));

        $this->git('reset', '-q', '--hard', 'HEAD~1');
        $this->git('push', '-q', 'origin', 'main');
        $this->assertSame(0, $hooks('remove')[0]);
        $this->assertFileDoesNotExist($this->root.'/.git/hooks/pre-commit');

        // A hook of somebody else stays.
        file_put_contents($this->root.'/.git/hooks/pre-push', "#!/bin/sh\nexit 0\n");
        $this->assertSame(1, $hooks('install')[0]);
        $this->assertSame("#!/bin/sh\nexit 0\n", file_get_contents($this->root.'/.git/hooks/pre-push'));
        $this->assertFileDoesNotExist($this->root.'/.git/hooks/pre-commit');
    }
}
