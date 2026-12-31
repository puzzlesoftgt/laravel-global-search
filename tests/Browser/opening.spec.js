import { test, expect } from './support/test.js';

test.beforeEach(({ palette }) => palette.visit('/one'));

test('the shortcut opens and closes the search', async ({ palette }) => {
  await expect(palette.dialogs).toHaveCount(0);
  await palette.open();
  await expect(palette.dialogs).toHaveCount(1);
  await palette.pressShortcut();
  await expect(palette.dialogs).toHaveCount(0);
});

test('opening sends no request, focuses the input and accepts text', async ({ page, palette }) => {
  const requests = [];
  page.on('request', request => requests.push(request.url()));

  await page.locator('#outside').focus();
  await palette.open();
  // Longer than the debounce of 200 ms, so that a delayed request is also seen.
  await page.waitForTimeout(700);
  expect(requests, 'after opening').toEqual([]);

  // One character is less than the minimum.
  await palette.type('a');
  await expect(palette.input).toHaveValue('a');
  await expect(palette.message).toHaveText('Type to search');
  await page.waitForTimeout(700);
  expect(requests, 'after one character').toEqual([]);
});

test('the letter of the shortcut alone does not open the search', async ({ page, palette }) => {
  await page.locator('#outside').focus();
  await palette.type('kK');
  await expect(page.locator('#outside')).toHaveValue('kK');
  await palette.expectStaysClosed();

  await page.locator('#outside').blur();
  for (const key of ['k', 'Shift+K', 'Alt+k', 'Control+Shift+K', 'Control+Alt+k', 'Control+Meta+k']) await page.keyboard.press(key);
  await palette.expectStaysClosed();

  // The page still listens: the complete shortcut opens it.
  await palette.open();
});

test('the letter of the shortcut can be typed in the open search', async ({ palette }) => {
  await palette.open();
  await palette.type('k');
  await expect(palette.input).toHaveValue('k');
  await expect(palette.dialogs).toHaveCount(1);
});

for (const [name, close] of [
  ['Escape', ({ page }) => page.keyboard.press('Escape')],
  ['the ESC button', ({ page }) => page.getByRole('button', { name: 'Close' }).click()],
  ['a click outside', ({ page }) => page.locator('.ps-search__backdrop').click({ position: { x: 5, y: 5 } })],
]) {
  test(`${name} closes the search`, async ({ page, palette }) => {
    await palette.open();
    await close({ page });
    await expect(palette.dialogs).toHaveCount(0);
  });
}

test('events open and close the search', async ({ page, palette }) => {
  await page.locator('#open-from-alpine').click();
  await expect(palette.input).toBeFocused();
  await page.evaluate(() => window.dispatchEvent(new CustomEvent('global-search-close')));
  await expect(palette.dialogs).toHaveCount(0);

  await palette.visit('/host');
  await page.locator('#open-from-php').click();
  // The focus after this event has its own test: GS-16.
  await expect(palette.dialogs).toHaveCount(1);
});

test('opening and closing many times leaves one overlay and no requests', async ({ page, palette }) => {
  for (let i = 0; i < 15; i++) {
    await palette.open();
    await page.keyboard.press('Escape');
    await expect(palette.dialogs).toHaveCount(0);
  }

  await expect(palette.overlays).toHaveCount(1);
  expect(palette.calls).toEqual([]);
  await palette.open();
  await expect(palette.dialogs).toHaveCount(1);
});

test('a configured shortcut replaces the default', async ({ page, palette, configure }) => {
  await configure({ 'global-search.keyboard.shortcut': 'alt+shift+j' });
  await palette.visit('/one');

  await palette.pressShortcut();
  await palette.expectStaysClosed();
  for (const key of ['j', 'Alt+j', 'Shift+J']) await page.keyboard.press(key);
  await palette.expectStaysClosed();

  await page.keyboard.press('Alt+Shift+J');
  await expect(palette.input).toBeFocused();
  await page.keyboard.press('Alt+Shift+J');
  await expect(palette.dialogs).toHaveCount(0);
  await page.keyboard.press('Alt+Shift+J');
  await expect(palette.input).toBeFocused();
});

test('a disabled shortcut does nothing, events still work', async ({ page, palette, configure }) => {
  await configure({ 'global-search.keyboard.enabled': false });
  await palette.visit('/one');

  await palette.pressShortcut();
  await palette.expectStaysClosed();

  for (let i = 0; i < 2; i++) {
    await page.locator('#open-from-alpine').click();
    await expect(palette.input).toBeFocused();
    // The shortcut does not close it either, Escape does.
    await palette.pressShortcut();
    await page.waitForTimeout(300);
    await expect(palette.dialogs).toHaveCount(1);
    await page.keyboard.press('Escape');
    await expect(palette.dialogs).toHaveCount(0);
  }
});

for (const prevent of [true, false]) {
  test(`keyboard.prevent_default = ${prevent} decides about the action of the browser`, async ({ page, palette, configure }) => {
    await configure({ 'global-search.keyboard.prevent_default': prevent });
    await palette.visit('/one');

    const prevented = await page.evaluate(() => {
      const mac = /Mac|iPhone|iPad/.test(navigator.platform);
      const press = key => !document.body.dispatchEvent(new KeyboardEvent('keydown', { key, ctrlKey: !mac, metaKey: mac, bubbles: true, cancelable: true }));

      return { shortcut: press('k'), other: press('j') };
    });

    expect(prevented).toEqual({ shortcut: prevent, other: false });
    await expect(palette.dialogs).toHaveCount(1);
  });
}
