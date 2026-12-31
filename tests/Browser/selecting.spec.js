import { test, expect } from './support/test.js';

test.beforeEach(async ({ palette }) => {
  await palette.visit('/one');
  await palette.open();
});

const opened = page => expect(page.locator('h1'));

test('arrow keys move and wrap, Enter opens', async ({ page, palette }) => {
  await palette.enter('abc');
  await expect(palette.active).toContainText('abc order 1');

  await page.keyboard.press('ArrowUp');
  await expect(palette.active).toContainText('abc order 10');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowDown');
  await expect(palette.active).toContainText('abc order 2');

  await page.keyboard.press('Enter');
  await opened(page).toHaveText('order/abc/2');
});

test('the mouse selects and opens', async ({ page, palette }) => {
  await palette.enter('abc');
  await palette.results.nth(3).hover();
  await expect(palette.active).toContainText('abc order 4');

  await palette.results.nth(3).click();
  await opened(page).toHaveText('order/abc/4');
});

test('a modified click opens a new tab and keeps the page', async ({ page, palette, context }) => {
  await palette.enter('abc');
  await expect(palette.results).toHaveCount(10);

  const [tab] = await Promise.all([
    context.waitForEvent('page'),
    palette.results.first().click({ modifiers: ['ControlOrMeta'] }),
  ]);

  await opened(tab).toHaveText('order/abc/1');
  await opened(page).toHaveText('one');
});

test('a result without URL is opened by its command', async ({ page, palette }) => {
  await palette.enter('note');
  await palette.results.filter({ hasText: 'Bold note' }).click();
  await opened(page).toHaveText('note/n-1');
});

test('">" lists and filters authorized commands without a request', async ({ palette }) => {
  await palette.enter('>');
  await expect(palette.titles).toHaveText(['Find order', 'Notes', 'Create order', 'Clear cache', 'Transfer order', 'Failing']);

  await palette.enter('> SALE');
  await expect(palette.titles).toHaveText(['Find order']);
  await palette.enter('> zzz');
  await expect(palette.message).toHaveText('No commands found');
  expect(palette.calls).toEqual([]);

  await palette.enter('abc');
  await expect(palette.titles.first()).toHaveText('abc order 1');
});

test('a command without dependencies runs', async ({ page, palette }) => {
  await palette.enter('>create');
  await page.keyboard.press('Enter');
  await opened(page).toHaveText('new-order');
});

test('a command that returns no URL closes the search', async ({ page, palette }) => {
  await palette.enter('>clear');
  await page.keyboard.press('Enter');
  await expect(palette.dialogs).toHaveCount(0);
  await opened(page).toHaveText('one');
});

test('a dependency is searched and then resolved', async ({ page, palette }) => {
  await palette.enter('>find');
  await page.keyboard.press('Enter');
  await expect(palette.input).toHaveAttribute('placeholder', 'Which order?');
  await expect(palette.input).toBeFocused();

  await palette.enter('abc');
  await expect(palette.results).toHaveCount(10);
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Enter');
  await opened(page).toHaveText('order/2');
});

test('several dependencies are asked in order and "back" undoes the last one', async ({ page, palette }) => {
  const asked = async question => {
    await expect(palette.input).toHaveAttribute('placeholder', question);
    await expect(palette.input).toHaveValue('');
    await expect(palette.input).toBeFocused();
  };

  const choose = async position => {
    await palette.enter('abc');
    await expect(palette.results).toHaveCount(10);
    for (let i = 1; i < position; i++) await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
  };

  await palette.enter('>transfer');
  await page.keyboard.press('Enter');
  await asked('Which order?');
  await choose(5);
  await asked('Which client?');
  await page.getByRole('button', { name: 'Back' }).click();
  await asked('Which order?');
  await choose(2);
  await asked('Which client?');
  await choose(3);
  await opened(page).toHaveText('transfer/order-2/client-3');
});
