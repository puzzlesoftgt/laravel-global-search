import { componentNotRegistered } from '../../Browser/support/errors.js';
import { expect, expectKnownDefect, test as base } from '../../Browser/support/test.js';

// These tests need no Laravel application. The name says what must happen: fixture.test.js checks it.
const test = base.extend({ server: [async ({}, use) => use({ url: 'http://palette.test' }), { scope: 'worker' }] });

const visit = async (page, script = '', body = '') => {
  await page.route('http://palette.test/', route => route.fulfill({ contentType: 'text/html', body: `<!DOCTYPE html><title>x</title>${body}<script>${script}</script>` }));
  await page.goto('/');
  await page.waitForTimeout(200);
};

test('pass: a page without errors', async ({ page, palette }) => {
  await visit(page);
  expect(palette.searches()).toEqual([]);
});

test('fail: an error in a script', async ({ page, palette }) => {
  await visit(page, 'setTimeout(() => gsUnrelatedFunction())');
  expect(palette.searches()).toEqual([]);
});

test('fail: a logged error', async ({ page, palette }) => {
  await visit(page, 'console.error("gsUnrelated")');
  expect(palette.searches()).toEqual([]);
});

test('fail: a rejection with an object', async ({ page, palette }) => {
  await visit(page, 'Promise.reject({ gsUnrelated: 1 })');
  expect(palette.searches()).toEqual([]);
});

test.describe('with listed errors', () => {
  test.use({ allowedErrors: { rules: componentNotRegistered } });

  test('pass: a listed error', async ({ page, palette }) => {
    await visit(page, 'setTimeout(() => puzzleGlobalSearch())');
    expect(palette.searches()).toEqual([]);
  });

  test('fail: a listed error and another one', async ({ page, palette }) => {
    await visit(page, 'setTimeout(() => puzzleGlobalSearch()); setTimeout(() => gsUnrelatedFunction())');
    expect(palette.searches()).toEqual([]);
  });
});

const button = '<button>one</button><button>two</button>';
const states = { defect: 'defect', correct: 'correct', settle: 50, timeout: 500 };

test('fail: a known defect whose click never works', async ({ page, palette }) => {
  await visit(page);
  await expectKnownDefect('GS-00', async () => { await palette.page.getByText('gsUnrelated missing').click({ timeout: 300 }); return 'defect'; }, states);
});

test('fail: a known defect with an ambiguous element', async ({ page, palette }) => {
  await visit(page, '', button);
  await expectKnownDefect('GS-00', async () => { await palette.page.locator('button').click({ timeout: 300 }); return 'defect'; }, states);
});

test('fail: a known defect in a page that cannot be opened', async ({ page, palette }) => {
  await palette.page.route('**', route => route.abort());
  await expectKnownDefect('GS-00', async () => { await page.goto('/'); return 'defect'; }, states);
});

const request = search => `fetch('/livewire-1a/update', { method: 'POST', body: JSON.stringify({ components: [{ snapshot: '{"checksum":"0abc9"}', calls: [{ method: 'searchAll', params: ['${search}'] }] }] }) })`;

test('pass: only the chosen search is held, not one with the same letters in its checksum', async ({ page, palette }) => {
  await visit(page);
  await page.route('**/update', route => route.fulfill({ body: '{}' }));
  const release = await palette.hold('abc');
  await page.evaluate(`${request('first')}; ${request('abc')}; 0`);
  await expect.poll(() => palette.outcomes()).toEqual({ first: 200, abc: 'pending' });
  release();
});
