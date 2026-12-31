# Compatibility matrix: `puzzlesoft/laravel-global-search`

Tested on 2026-12-30 with the code of 1.0.4, which has not changed since. How to repeat it: [testing](TESTING.md).

- **Official:** Livewire 3. The package manifest allows it (`^3.6`).
- **Experimental:** Livewire 4 and PHP 8.6. **They are not supported.** The published package refuses to install with Livewire 4. The tests change the manifest of a temporary copy, and a good result there is not a promise of support.

## 1. Versions

| | Laravel 12 | Laravel 13 |
|---|---|---|
| **Livewire 3** | Official: PHP 8.3, 8.4, 8.5 | Official: PHP 8.3, 8.4, 8.5. Experimental: PHP 8.6 |
| **Livewire 4** | Experimental: PHP 8.3, 8.4, 8.5 | Experimental: PHP 8.3, 8.4, 8.5, 8.6 |

The minimum PHP version is 8.3, starting with the next release. Version 1.0.4 allows PHP 8.2.

Not supported and not tested:

| Combination | Reason |
|---|---|
| PHP 8.2 | Below the minimum |
| Laravel 11 or older | Excluded by the manifest |
| Laravel 12 with PHP 8.6 | Laravel 12 itself causes deprecations there |
| Livewire's CSP-safe mode | The search does not start |
| A second Alpine.js next to the one in Livewire | Livewire provides Alpine |

## 2. Results

Every combination was resolved by Composer from nothing, without ignoring platform requirements or security advisories. No test failed, was skipped or was repeated. A second resolution proves that each run used the newest or the lowest versions.

"Newest" and "lowest" are the ends of what Composer accepts. Composer refuses versions with a known advisory, so the lowest versions are higher than the manifest says: Laravel 12.77.0 and 13.46.0, and Livewire 3.8.12. **The versions between the manifest and these are not tested.** New advisories can raise the lowest versions at any time.

### PHP tests: 161 tests, 413 assertions in every run

| Laravel | Livewire | PHP 8.3.37 | PHP 8.4.28 | PHP 8.5.13 | PHP 8.6.0 | Status |
|---|---|---|---|---|---|---|
| 12.78.0 (newest) | 3.8.15 | Pass | Pass | Pass | n/a | Official |
| 12.77.0 (lowest) | 3.8.12 | Pass | Pass | Pass | n/a | Official |
| 13.50.0 (newest) | 3.8.15 | Pass | Pass | Pass | Pass, experimental | Official |
| 13.46.0 (lowest) | 3.8.12 | Pass | Pass | Pass | Not run | Official |
| 12.78.0 (newest) | 4.4.14 | Pass | Pass | Pass | n/a | Experimental |
| 12.77.0 (lowest) | 4.4.14 | Pass | Pass | Pass | n/a | Experimental |
| 13.50.0 (newest) | 4.4.14 | Pass | Pass | Pass | Pass | Experimental |
| 13.46.0 (lowest) | 4.4.14 | Pass | Pass | Pass | Not run | Experimental |

Test tools: Testbench 10.15.1 and 11.5.1 (lowest: 10.2.0 and 11.0.0), PHPUnit 12.5.52 (lowest: 12.5.22).

### Browser tests: 60 with Livewire 3, 61 with Livewire 4

| Laravel | Livewire | PHP | Chromium 161 | Firefox 162 | WebKit 27.2 | Status |
|---|---|---|---|---|---|---|
| 12.78.0 | 3.8.15 | 8.3 | Pass | Pass | Pass | Official |
| 12.78.0 | 3.8.15 | 8.4, 8.5 | Pass | Not run | Not run | Official |
| 13.50.0 | 3.8.15 | 8.3, 8.4 | Pass | Not run | Not run | Official |
| 13.50.0 | 3.8.15 | 8.5 | Pass | Pass | Pass | Official |
| 12.78.0 | 4.4.14 | 8.3, 8.4, 8.5 | Pass | Not run | Not run | Experimental |
| 13.50.0 | 4.4.14 | 8.3, 8.4 | Pass | Not run | Not run | Experimental |
| 13.50.0 | 4.4.14 | 8.5 | Pass | Pass | Pass | Experimental |

Playwright 1.66.1. WebKit is the engine that Playwright builds. **These results say nothing about Safari on a Mac or an iPhone.**

### "Pass" includes known defects

A pass means that the search works as described by the tests and that each known defect is still there, neither better nor worse. Some defects depend on the Livewire version:

| Defect | Livewire 3 | Livewire 4 |
|---|---|---|
| GS-04: the loading state never ends after a failed request | Occurs | Does not occur |
| GS-14: the search does not start in CSP-safe mode | No such mode | Occurs |
| GS-16: the input sometimes has no focus after PHP opens the search | Does not occur | Occurs |

The other known defects occur with both. The newest ones are:

- **GS-17:** when the search closes and opens again within one frame, the browser console shows an error of Alpine. The search still works.
- **GS-18:** if another element of the page ends an Alpine transition while the search opens, the input can stay without the focus. A click on it helps.

All known defects are in `tests/KnownDefects` and `tests/Browser/known-defects.spec.js`.

### Operating systems

The results above are from Windows 11. The same code also passed completely on Linux (in a container, PHP 8.3.38, Laravel 13.50.0): the PHP tests and all three browsers, with Livewire 3.8.15 and 4.4.14.

### History

| Check | Result |
|---|---|
| First version of the tests | Passed on Windows: 142 PHP tests, and 51 or 52 browser tests |
| Independent audit | Two tests in WebKit and one in Firefox were unstable on Linux. The statement that no test was unstable was true only for Windows |
| Corrections | The causes were a mistake in the tests, GS-17 and GS-18. Each affected test then passed 50 times in a row on Linux, in WebKit and Firefox, with Livewire 3 and 4 |

## 3. CI

`.github/workflows/tests.yml` contains all these combinations and starts only by hand.

**Status on GitHub: no successful run yet.** The first run, on 2026-12-31 (UTC), failed: the PHP, syntax and download jobs passed, but no browser test ran there, because of the setup of those jobs. The setup has been corrected. Results of later runs are on the [Actions page](https://github.com/puzzlesoftgt/laravel-global-search/actions/workflows/tests.yml). The tables above show local runs.

## 4. Not verified yet

| Topic | When |
|---|---|
| Safari on a physical iPhone | Phase 06 |
| Real applications and their CSS frameworks | Phase 06. Only Bootstrap 5.3.9 with an open modal is tested |
| Firefox and WebKit with every PHP version | Not planned. The oldest and the newest combination represent them |
| Browser tests with the lowest dependencies and with PHP 8.6 | Not planned |
| Official support for Livewire 4 | [Phase 04](ROADMAP.md) |
