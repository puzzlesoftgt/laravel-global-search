import { test, expect } from './support/test.js';

test.beforeEach(async ({ palette }) => {
  await palette.visit('/one');
  await palette.open();
});

test('universal search shows limited, grouped results in spite of a failing command', async ({ palette }) => {
  await palette.enter('abc');

  await expect(palette.results).toHaveCount(10);
  await expect(palette.groups).toHaveText(['Orders']);
  await expect(palette.titles.first()).toHaveText('abc order 1');
  await expect(palette.results.first()).toContainText('Client 1');
  await expect(palette.active).toHaveCount(1);
  expect(palette.searches()).toEqual(['abc']);
});

test('typing sends one request after the configured debounce', async ({ palette, configure }) => {
  await configure({ 'global-search.search.debounce': 1500 });
  await palette.visit('/one');
  await palette.open();

  await palette.type('several');
  const typed = Date.now();

  await expect(palette.titles.first()).toHaveText('several order 1');
  expect(palette.searches()).toEqual(['several']);
  expect(palette.calls[0].at - typed).toBeGreaterThan(1000);
});

test('the configured minimum length is used', async ({ page, palette, configure }) => {
  await configure({ 'global-search.search.min_characters': 4 });
  await palette.visit('/one');
  await palette.open();

  await palette.enter('abc');
  await expect(palette.message).toHaveText('Type to search');
  await page.waitForTimeout(500);
  expect(palette.calls).toEqual([]);

  await palette.enter('abcd');
  await expect(palette.titles.first()).toHaveText('abcd order 1');
});

test('loading and empty states', async ({ palette }) => {
  const release = await palette.hold('nothing');

  await expect(palette.message).toHaveText('Type to search');
  await palette.enter('nothing');
  await expect(palette.spinner).toHaveCount(1);
  await expect(palette.message).toHaveText('Searching...');

  release();
  await expect(palette.message).toHaveText('No results found');
  await expect(palette.spinner).toHaveCount(0);
});

test('a late response never replaces a newer search', async ({ page, palette }) => {
  const answerFirst = await palette.hold('first');
  // Records every title that is ever displayed.
  await page.evaluate(() => {
    window.shown = new Set();
    new MutationObserver(() => document.querySelectorAll('.ps-search__result-title').forEach(e => window.shown.add(e.textContent)))
      .observe(document.body, { childList: true, subtree: true, characterData: true });
  });

  await palette.enter('first');
  await expect.poll(() => palette.searches()).toEqual(['first']);
  await palette.enter('second');
  await page.waitForTimeout(500);
  answerFirst();

  await expect(palette.titles.first()).toHaveText('second order 1');
  expect(palette.outcomes()).toEqual({ first: 200, second: 200 });
  await page.waitForTimeout(500);
  await expect(palette.titles.first()).toHaveText('second order 1');
  expect([...await page.evaluate(() => [...window.shown])].filter(title => title.startsWith('first'))).toEqual([]);
});

for (const [when, reopenFirst] of [['after', true], ['before', false]]) {
  test(`closing during a search discards a response that arrives ${when} opening again`, async ({ page, palette }) => {
    const answer = await palette.hold('abc');
    await palette.enter('abc');
    await expect.poll(() => palette.outcomes()).toEqual({ abc: 'pending' });

    await page.keyboard.press('Escape');
    // Wait until it is hidden. Opening it again within the same frame is another case: GS-17.
    await expect(palette.dialogs).toHaveCount(0);

    if (reopenFirst) await palette.open();
    answer();
    await expect.poll(() => palette.outcomes()).toEqual({ abc: 200 });
    if (!reopenFirst) await palette.open();
    await page.waitForTimeout(300);

    await expect(palette.dialogs).toHaveCount(1);
    await expect(palette.input).toHaveValue('');
    await expect(palette.results).toHaveCount(0);
    await expect(palette.spinner).toHaveCount(0);

    // The next search is not affected.
    await palette.enter('next');
    await expect(palette.titles.first()).toHaveText('next order 1');
  });
}

test('titles support HTML as documented for 1.x', async ({ palette }) => {
  await palette.enter('note');

  const note = palette.results.filter({ hasText: 'Bold note' });
  await expect(note.locator('.ps-search__result-title b')).toHaveText('Bold');
  await expect(note.locator('.ps-search__result-description i')).toHaveText('Slanted');
});

test('refreshing the component keeps the open search', async ({ page, palette }) => {
  await palette.enter('abc');
  await expect(palette.results).toHaveCount(10);

  const answered = page.waitForResponse(response => /update$/.test(response.url()));
  await page.evaluate(() => { window.Livewire.getByName('global-search')[0].$refresh(); });
  await answered;
  await page.waitForTimeout(200);

  await expect(palette.input).toHaveValue('abc');
  await expect(palette.results).toHaveCount(10);
  await expect(palette.overlays).toHaveCount(1);
});
