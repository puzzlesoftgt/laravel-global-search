# Testing

For maintainers of the package. Applications that use the package do not need any of this.

## Requirements

- PHP 8.3, 8.4 or 8.5 with Composer 2.
- Git.
- Node.js 22 or later, only for the browser tests.

No database, Docker or external service is needed. The tests create their own Laravel application with [Orchestra Testbench](https://packages.tools/testbench) and use temporary folders.

## Install

The same commands work in Windows PowerShell and on Linux:

```
composer install
npm ci
npm run browsers:install
```

On Linux, `npx playwright install --with-deps` also installs the system libraries.

On Windows, `php` is often a `.bat` file, for example with Laravel Herd. The browser tests need the real program:

```powershell
$env:GS_PHP = "$env:USERPROFILE\.config\herd\bin\php84\php.exe"
```

## Commands

| Task | Command |
|---|---|
| PHP tests | `composer test` |
| Browser tests, Chromium | `npm run test:browser` |
| Browser tests, all engines | `npm run test:browser:all` |
| Known defects, PHP | `composer test:known-defects` |
| Known defects, browser | `npm run test:browser:known-defects` |
| Tests of the browser test helpers | `npm run test:self`, after `composer update`. `GS_BROWSER` selects another engine. `scripts/lane.php` runs them before each browser check |
| Tests of the PHP test helpers and of the scripts | Included in `composer test` |
| PHP syntax | `composer lint:php` |
| Composer metadata | `composer validate --strict` |
| Content of the download, and installation in a new application | `composer check:dist` |
| Private information in the working tree and in the staged files | `composer check:public` |
| Private information in commits that were not pushed yet | `composer check:outgoing` |
| Dependency advisories | `composer audit` and `npm audit` |
| Complete official baseline | `composer matrix -- --checks=php,chromium` |

## Combinations

`scripts/lane.php` tests one combination of Laravel and Livewire in a private copy, with the PHP version that runs it. `scripts/matrix.php` runs several at a time:

```
php scripts/lane.php --laravel=13 --livewire=3 --deps=lowest --checks=php,chromium
composer matrix -- --livewire=3 --laravel=12,13 --php=8.3,8.4,8.5 --deps=stable,lowest --jobs=4
```

- PHP versions are found through Laravel Herd on Windows, or through `GS_PHP_83`, `GS_PHP_84`, `GS_PHP_85` and `GS_PHP_86`.
- With `--php=8.4`, `lane.php` fails if another version runs it. `matrix.php` always checks this.
- All combinations of one matrix test the same copy of the working tree. You can keep working meanwhile. The result contains the identity of that copy.
- The result also proves the versions: "stable" and "lowest" are resolved a second time and compared.
- The results are in `build/matrix-*.json`. The logs are in the folder `gs-lanes` of the system's temporary directory. `--keep` keeps the complete copy.
- Several runs can work at the same time. If one is interrupted, the next one deletes its files.
- **Livewire 3 is the official baseline.** The copy keeps the published constraint.
- **Livewire 4 is experimental.** Only the manifest of the copy changes. A good result does not mean that the package supports it.
- Platform requirements and Composer's security blocking are never disabled. The scripts also remove environment variables that would do it.

## Structure

| Folder | Content |
|---|---|
| `tests/Architecture` | Source files: no byte order mark, no output, no debug code |
| `tests/Package` | Service provider, publishing, translations, generator |
| `tests/Component` | Rendered component and real requests to Livewire |
| `tests/Search` | Commands, authorization, dependencies and results |
| `tests/KnownDefects` | Expected failures in PHP |
| `tests/Infrastructure` | Tests of the test helpers |
| `tests/Scripts` | Tests of `scripts/` |
| `tests/Browser` | Playwright tests and their application |
| `tests/Fixtures` | Search commands that both suites use |

Each PHP test and each browser worker has its own temporary folder. Do not write to `vendor/`: other processes share it.

## Known defects

A defect that is known but not corrected has a test with `assertKnownDefect()` (PHP) or `expectKnownDefect()` (browser). The test describes two exact states: the one that the defect produces and the correct one.

| Observed | Result |
|---|---|
| Exactly the state of the defect | Passes |
| The correct state | Fails: "no longer occurs" |
| Any other state | Fails: "unrelated failure" |
| An error, for example a click that times out | Fails with that error |

When you write one:

- Check every precondition with a normal assertion **before** the call.
- Choose a state that only this defect can produce. "No dialog" is not enough, because many errors have that effect.
- If the defect logs errors, list them with a rule in `tests/Browser/support/errors.js`. A rule matches the complete text.

These tests do not describe intended behavior. When you correct a defect, move the test to the normal tests.

## Rules

- No retries, and no test skipped without a reason in the report. PHPUnit fails on skipped tests.
- Any unexpected error in the browser fails the test.
- In the browser, enter searches with `palette.enter()`. Real typing depends on the speed of the machine.
- The browser tests need a computer that is not overloaded. They wait 10 seconds for an effect and 60 for a complete test. `GS_WORKERS=2` uses fewer browsers.
- **Known problem on Windows:** in rare cases the PHP server of a test application ends right after its start, and the first test fails with "The test application did not start". The cause is unknown. Keep the exit code from the message.
- To delay or replace a response, use `palette.hold()` or `palette.intercept()`. Never search in the text of a request: it contains random checksums.
- Before you check that something did **not** happen, wait until it could have happened. `palette.expectStaysClosed()` does this.
- This repository is public. Report vulnerabilities privately to the owner, never in an issue, a test or a CI log.

## Private information

`scripts/check-public-files.php` looks for private and generated files, credentials, personal paths and words from a private list. It reports the place, never the text that it found.

| Checked | When |
|---|---|
| Working tree and staged files | `composer check:public` |
| Every new commit with its message, not its author | `composer check:outgoing` |
| One commit | `php scripts/check-public-files.php --commit=<commit>` |
| The download | `composer check:dist` |

After `composer hooks:install`, Git checks the staged files before each commit and the new commits before each push. It changes only this repository, and never replaces a hook that it did not create. `composer hooks:remove` removes them.

**Limits:**

- The hooks are optional, and `git commit --no-verify` and `git push --no-verify` skip them.
- CI starts after the push. It can report a mistake, but the content is public by then.
- The private list exists only on the maintainer's computer. Without it, CI and other computers apply only the general rules.
- No tool recognizes every secret. Read the changes before you commit.

## Browsers

Playwright's version is fixed in `package-lock.json`, and with it the browser versions. WebKit is the engine built by Playwright. It does not replace a test in Safari or on an iPhone.

## CI

`.github/workflows/tests.yml` runs only when somebody starts it. Jobs named "required" test the supported versions. Jobs named "experimental" show their result but do not fail the run. There are 49 jobs.
