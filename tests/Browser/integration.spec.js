import { test, expect } from './support/test.js';
import { failedUpdate } from './support/errors.js';
import { livewireAsset } from './support/server.js';

const title = page => expect(page.locator('h1'));

async function searchWorksOnce(palette) {
  await palette.open();
  await expect(palette.dialogs).toHaveCount(1);
  await expect(palette.overlays).toHaveCount(1);
  await palette.enter('abc');
  await expect(palette.results).toHaveCount(10);
}

test('Livewire JavaScript arrives unchanged and only once', async ({ page, palette, request }) => {
  await palette.visit('/one');
  const scripts = await page.evaluate(() => [...document.scripts].map(script => script.src).filter(Boolean));
  expect(scripts).toHaveLength(1);

  const served = await (await request.get(scripts[0])).body();
  expect(served.equals(livewireAsset(new URL(scripts[0]).pathname.split('/').pop()))).toBe(true);
});

test('Livewire identifies the root element and Alpine reaches it through $wire', async ({ page, palette }) => {
  await palette.visit('/one');

  expect(await page.evaluate(async () => {
    const component = window.Livewire.getByName('global-search')[0];
    const root = document.querySelector('.ps-search');

    return {
      root: component.$el === root,
      commands: (await window.Alpine.$data(root).wire.searchCommands('')).length,
    };
  })).toEqual({ root: true, commands: 6 });
});

test('the overlay is teleported to the body and leaves with its page', async ({ page, palette }) => {
  await palette.visit('/one');
  expect(await palette.overlays.evaluate(overlay => overlay.parentElement === document.body)).toBe(true);

  await palette.open();
  await page.evaluate(() => { window.Livewire.navigate('/two'); });
  await title(page).toHaveText('two');
  await expect(palette.overlays).toHaveCount(1);
  await expect(palette.dialogs).toHaveCount(0);
});

test('wire:navigate many times keeps one search', async ({ page, palette }) => {
  await palette.visit('/one');
  for (let i = 0; i < 4; i++) {
    for (const target of ['two', 'one']) {
      await page.locator(`#to-${target}`).click();
      await title(page).toHaveText(target);
    }
  }
  await searchWorksOnce(palette);
});

test('back and forward keep one search', async ({ page, palette }) => {
  await palette.visit('/one');
  await page.locator('#to-two').click();
  await title(page).toHaveText('two');
  await page.goBack();
  await title(page).toHaveText('one');
  await searchWorksOnce(palette);

  await page.keyboard.press('Escape');
  // While the old search closes, a new one can open without the focus. That is a defect with its own test: GS-18.
  await expect(palette.dialogs).toHaveCount(0);
  await page.goForward();
  await title(page).toHaveText('two');
  await searchWorksOnce(palette);
});

test('@persist keeps one search', async ({ page, palette }) => {
  await palette.visit('/persist-one');
  await page.evaluate(() => { window.Livewire.navigate('/persist-two'); });
  await title(page).toHaveText('persist-two');
  await searchWorksOnce(palette);
});

test('an update of another component does not disturb the search', async ({ page, palette }) => {
  await palette.visit('/host');
  await page.locator('#increment').click();
  await expect(page.locator('#count')).toHaveText('1');
  await searchWorksOnce(palette);
});

for (const [name, status, fail] of [
  ['HTTP 500', 500, route => route.fulfill({ status: 500, contentType: 'text/html', body: '<h1>Error</h1>' })],
  ['a lost connection', null, route => route.abort()],
]) {
  test.describe(`failed request: ${name}`, () => {
    test.use({ allowedErrors: { rules: failedUpdate(status) } });

    test(`the next search works after ${name}`, async ({ page, palette }) => {
      await palette.visit('/one');
      await palette.intercept(call => call.params[0] === 'abc', fail);
      await palette.open();
      await palette.enter('abc');
      await expect.poll(() => palette.outcomes()).toEqual({ abc: status ?? 'failed' });

      // Livewire shows the error page of the server in its own dialog.
      if (status) {
        await expect(page.locator('#livewire-error')).toBeVisible();
        await page.evaluate(() => document.querySelector('#livewire-error').remove());
      }
      await palette.enter('again');
      await expect(palette.titles.first()).toHaveText('again order 1');
      await expect(palette.spinner).toHaveCount(0);
      expect(palette.outcomes()).toEqual({ abc: status ?? 'failed', again: 200 });
    });

    test(`a search that waits for ${name} is still sent`, async ({ page, palette }) => {
      let release;
      const released = new Promise(resolve => { release = resolve; });
      await palette.visit('/one');
      await palette.intercept(call => call.params[0] === 'abc', async route => { await released; await fail(route); });
      await palette.open();
      await palette.enter('abc');
      await expect.poll(() => palette.outcomes()).toEqual({ abc: 'pending' });
      await palette.enter('again');
      await page.waitForTimeout(500);
      release();

      await expect(palette.titles.first()).toHaveText('again order 1');
      await expect(palette.spinner).toHaveCount(0);
      expect(palette.outcomes()).toEqual({ abc: status ?? 'failed', again: 200 });
    });
  });
}

test.describe('expired page', () => {
  test.use({ allowedErrors: { rules: failedUpdate(419) } });

  test('an expired page asks the user to reload', async ({ page, palette }) => {
    const messages = [];
    page.on('dialog', dialog => { messages.push(dialog.message()); return dialog.dismiss(); });

    await palette.visit('/one');
    await palette.intercept(() => true, route => route.fulfill({ status: 419, contentType: 'application/json', body: '{}' }));
    await palette.open();
    await palette.enter('abc');

    await expect.poll(() => messages).toHaveLength(1);
    expect(messages[0]).toContain('This page has expired');
  });
});
