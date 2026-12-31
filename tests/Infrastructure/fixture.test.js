import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

/**
 * Runs browser/fixture.spec.js, whose tests must pass or fail as their name says, each for its own reason.
 * This proves that an unexpected error in the page fails a test. GS_BROWSER selects the engine.
 */
const reasons = {
  'fail: an error in a script': /unexpected errors in the page[\s\S]*gsUnrelatedFunction/,
  'fail: a logged error': /unexpected errors in the page[\s\S]*gsUnrelated/,
  'fail: a rejection with an object': /unexpected errors in the page[\s\S]*Unhandled rejection: \{\\?"gsUnrelated\\?":1\}/,
  'fail: a listed error and another one': /unexpected errors in the page[\s\S]*gsUnrelatedFunction/,
  'fail: a known defect whose click never works': /Timeout 300ms exceeded/,
  'fail: a known defect with an ambiguous element': /strict mode violation/,
  'fail: a known defect in a page that cannot be opened': /page\.goto: /,
};
const passing = ['pass: a page without errors', 'pass: a listed error', 'pass: only the chosen search is held, not one with the same letters in its checksum'];

test('the browser fixture passes and fails for the right reasons', { timeout: 90_000 }, async () => {
  const root = fileURLToPath(new URL('../..', import.meta.url));
  const output = await mkdtemp(path.join(tmpdir(), 'gs-meta-'));

  try {
    const child = spawn(process.execPath, [
      path.join(root, 'node_modules/@playwright/test/cli.js'), 'test',
      '--config', path.join(root, 'tests/Infrastructure/browser/playwright.config.js'), '--project', process.env.GS_BROWSER ?? 'chromium',
    ], { cwd: root, env: { ...process.env, GS_META_OUTPUT: output, FORCE_COLOR: '0' }, stdio: ['ignore', 'pipe', 'inherit'] });
    let json = '';
    child.stdout.setEncoding('utf8').on('data', data => { json += data; });
    await new Promise(resolve => child.on('close', resolve));

    const report = JSON.parse(json);
    const specs = report.suites.flatMap(function all(suite) { return [...suite.specs, ...(suite.suites ?? []).flatMap(all)]; });
    const results = Object.fromEntries(specs.map(spec => [spec.title, spec.tests[0].results[0]]));

    assert.deepEqual(report.errors, []);
    assert.deepEqual(Object.keys(results).sort(), [...passing, ...Object.keys(reasons)].sort());
    for (const title of passing) assert.equal(results[title].status, 'passed', `${title}\n${JSON.stringify(results[title].errors)}`);
    for (const [title, reason] of Object.entries(reasons)) {
      assert.equal(results[title].status, 'failed', title);
      assert.equal(results[title].errors.length, 1, title);
      assert.match(results[title].errors[0].message, reason, title);
    }
  } finally {
    await rm(output, { recursive: true, force: true });
  }
});
