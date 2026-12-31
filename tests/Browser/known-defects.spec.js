import { test, expect, expectKnownDefect } from './support/test.js';
import { cancelledTransition, componentNotEvaluated, componentNotRegistered, failedUpdate } from './support/errors.js';
import { livewireMajor } from './support/server.js';

/**
 * Defects that exist today. Each test checks its preconditions, observes a state, and compares it with the
 * exact state of the defect and with the correct one. See support/known-defect.js and docs/TESTING.md.
 * They are not a specification: a correction has to change these tests.
 */
const defectOn = (major, id, observe, states) => livewireMajor === major
  ? expectKnownDefect(id, observe, states)
  : expect.poll(observe).toEqual(states.correct);

/** The next frame comes later than any timer. It makes a race between both certain. */
const delayFrames = page => page.addInitScript(() => {
  const nextFrame = window.requestAnimationFrame.bind(window);
  window.requestAnimationFrame = callback => setTimeout(() => nextFrame(callback), 100);
});

/** Records if the search was visible each time that the package moved the focus to its input. */
const recordFocusCalls = page => page.addInitScript(() => {
  window.focusCalls = [];
  const { focus } = HTMLElement.prototype;
  HTMLElement.prototype.focus = function (...options) {
    if (this.matches('.ps-search__input')) window.focusCalls.push(this.checkVisibility() ? 'visible' : 'hidden');
    return focus.apply(this, options);
  };
});

test.describe('known defects', { tag: '@known-defect' }, () => {
  test.describe('late initialization', () => {
    test.use({ allowedErrors: { rules: componentNotRegistered } });

    const expectNotRegistered = async (id, page, palette) => {
      await expect(page.locator('.ps-search')).toHaveCount(1);
      await expect(palette.overlays).toHaveCount(1);
      await palette.pressShortcut();

      await expectKnownDefect(id, async () => ({
        dialogs: await palette.dialogs.count(),
        component: await page.evaluate(() => typeof window.Alpine.$data(document.querySelector('.ps-search')).open),
        missing: palette.errors.entries.some(({ text }) => /\bpuzzleGlobalSearch\b/.test(text)),
      }), {
        defect: { dialogs: 0, component: 'undefined', missing: true },
        correct: { dialogs: 1, component: 'function', missing: false },
      });
    };

    test('GS-01 the search works after wire:navigate from a page without it', async ({ page, palette }) => {
      await palette.visit('/without');
      await page.locator('#to-one').click();
      await expect(page.locator('h1')).toHaveText('one');

      await expectNotRegistered('GS-01', page, palette);
    });

    test('GS-02 the search works when another component inserts it', async ({ page, palette }) => {
      await palette.visit('/without');
      await page.locator('#insert-search').click();

      await expectNotRegistered('GS-02', page, palette);
    });
  });

  for (const [name, status, fail] of [
    ['HTTP 500', 500, route => route.fulfill({ status: 500, contentType: 'text/html', body: '<h1>Error</h1>' })],
    ['a lost connection', null, route => route.abort()],
  ]) {
    test.describe(`failed request: ${name}`, () => {
      test.use({ allowedErrors: { rules: failedUpdate(status) } });

      test(`GS-04 the loading state ends after ${name}`, async ({ palette }) => {
        await palette.visit('/one');
        await palette.intercept(() => true, fail);
        await palette.open();
        await palette.enter('abc');
        await expect.poll(() => palette.outcomes()).toEqual({ abc: status ?? 'failed' });

        // Livewire 4 rejects the promise of a failed call, Livewire 3 never settles it.
        await defectOn(3, 'GS-04', async () => ({
          spinners: await palette.spinner.count(),
          message: (await palette.message.allInnerTexts()).join('|').trim(),
          searches: palette.outcomes(),
        }), {
          defect: { spinners: 1, message: 'Searching...', searches: { abc: status ?? 'failed' } },
          correct: { spinners: 0, message: 'No results found', searches: { abc: status ?? 'failed' } },
        });
      });
    });
  }

  test('GS-05 the input has the focus before the next key can arrive', async ({ page, palette }) => {
    await palette.visit('/one');
    await page.locator('#outside').focus();
    await expect(page.locator('#outside')).toBeFocused();

    // The next key is a new task. Focus therefore has to move within the task of the shortcut.
    const focused = await page.evaluate(async () => {
      const mac = /Mac|iPhone|iPad/.test(navigator.platform);
      document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', ctrlKey: !mac, metaKey: mac, bubbles: true, cancelable: true }));
      for (let i = 0; i < 50; i++) await null;

      return document.activeElement.className || document.activeElement.id;
    });

    // The shortcut did work, only too late.
    await expect(palette.input).toBeFocused();
    await expectKnownDefect('GS-05', focused, { defect: 'outside', correct: 'ps-search__input' });
  });

  test('GS-06 Enter during the debounce does not open a result of the previous text', async ({ page, palette, configure }) => {
    // Much longer than the observation, so that the new search cannot start by itself meanwhile.
    await configure({ 'global-search.search.debounce': 4000 });
    await palette.visit('/one');
    await palette.open();
    await palette.enter('abc');
    await expect(palette.active).toContainText('abc order 1');
    await expect(palette.input).toBeFocused();

    // Both events in one task. On a slow computer, two commands could be further apart than the debounce.
    await palette.input.evaluate(input => {
      input.value = 'abcd';
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    });

    // The address names the text that was searched, so an old result cannot be taken for a new one.
    await expectKnownDefect('GS-06', () => ({ opened: palette.visited.slice(1), searches: palette.searches() }), {
      defect: { opened: ['/opened/order/abc/1'], searches: ['abc'] },
      correct: ({ opened, searches }) => ['', '/opened/order/abcd/1'].includes(opened.join()) && searches.join() === 'abc,abcd',
      settle: 2500, // An old result that opens after the new search is not the correct behavior.
      timeout: 15_000,
    });
  });

  test('GS-07 the search can be used while a Bootstrap modal is open', async ({ page, palette }) => {
    await palette.visit('/modal');
    await page.addStyleTag({ path: 'node_modules/bootstrap/dist/css/bootstrap.min.css' });
    await page.addScriptTag({ path: 'node_modules/bootstrap/dist/js/bootstrap.bundle.min.js' });
    await page.locator('#open-modal').click();
    await expect(page.locator('#modal')).toBeFocused();

    await palette.pressShortcut();
    await expect(palette.dialogs).toHaveCount(1);
    await expect(palette.input).toHaveCount(1);

    // Bootstrap's focus trap takes the focus back.
    await expectKnownDefect('GS-07', () => palette.focused(), { defect: 'modal', correct: 'search input' });
  });

  test('GS-08 the shortcut opens one dialog when the component is on the page twice', async ({ page, palette }) => {
    await palette.visit('/double');
    await expect(page.locator('.ps-search')).toHaveCount(2);
    await expect(palette.overlays).toHaveCount(2);
    await palette.pressShortcut();

    await expectKnownDefect('GS-08', () => palette.dialogs.count(), { defect: 2, correct: 1 });
  });

  test('GS-09 Enter on the ESC button closes the search', async ({ page, palette }) => {
    await palette.visit('/one');
    await palette.open();
    await palette.enter('abc');
    await expect(palette.active).toContainText('abc order 1');

    const button = page.getByRole('button', { name: 'Close' });
    await button.focus();
    await page.waitForTimeout(200);
    await expect(button).toBeFocused();
    await page.keyboard.press('Enter');

    await expectKnownDefect('GS-09', async () => ({ path: palette.path(), dialogs: await palette.dialogs.count() }), {
      defect: { path: '/opened/order/abc/1', dialogs: 0 },
      correct: { path: '/one', dialogs: 0 },
    });
  });

  test('GS-10 "back" on the first dependency returns to the command list', async ({ page, palette }) => {
    await palette.visit('/one');
    await palette.open();
    await palette.enter('>find');
    await page.keyboard.press('Enter');
    await expect(palette.input).toHaveAttribute('placeholder', 'Which order?');
    await page.getByRole('button', { name: 'Back' }).click();
    await expect(palette.dialogs).toHaveCount(1);

    await expectKnownDefect('GS-10', () => palette.input.getAttribute('placeholder'), { defect: 'Search...', correct: 'Search commands...' });
  });

  test('GS-12 a slow search does not delay the next one', async ({ page, palette }) => {
    await palette.visit('/one');
    const answerFirst = await palette.hold('first');
    await palette.open();
    await palette.enter('first');
    await expect.poll(() => palette.outcomes()).toEqual({ first: 'pending' });

    await palette.enter('second');
    // More than ten times the debounce. A prompt request has started long before.
    await page.waitForTimeout(2500);
    const whileFirstIsPending = palette.outcomes();

    // A request that waited for the first answer starts as soon as it arrives. A late one does not know about it.
    answerFirst();
    await expect.poll(() => palette.outcomes()).toEqual({ first: 200, second: 200 });
    await expect(palette.titles.first()).toHaveText('second order 1');
    await expect(palette.spinner).toHaveCount(0);
    const [first, second] = ['first', 'second'].map(text => palette.calls.find(({ params }) => params[0] === text));

    await expectKnownDefect('GS-12', {
      whileFirstIsPending,
      secondStarted: second.at < first.answered ? 'before the answer' : second.at < first.answered + 750 ? 'with the answer' : 'later',
    }, {
      defect: { whileFirstIsPending: { first: 'pending' }, secondStarted: 'with the answer' },
      correct: { whileFirstIsPending: { first: 'pending', second: 200 }, secondStarted: 'before the answer' },
    });
  });

  for (const [name, question, choose] of [
    ['command', 'Which order?', async palette => palette.results.click()],
    ['dependency', 'Which client?', async (palette, page) => {
      await page.keyboard.press('Enter');
      await expect(palette.input).toHaveAttribute('placeholder', 'Which order?');
      await palette.enter('abc');
      await palette.results.nth(1).click();
    }],
  ]) {
    test(`GS-15 the input has the focus after choosing a ${name} with the mouse`, async ({ page, palette }) => {
      await palette.visit('/one');
      await palette.open();
      await palette.enter('>transfer');
      await expect(palette.results).toHaveCount(1);
      await choose(palette, page);
      await expect(palette.input).toHaveAttribute('placeholder', question);
      await expect(palette.input).toHaveValue('');

      await page.waitForTimeout(500);
      await palette.type('ab');
      await expectKnownDefect('GS-15', async () => ({ focus: await palette.focused(), text: await palette.input.inputValue() }), {
        defect: { focus: 'body', text: '' },
        correct: { focus: 'search input', text: 'ab' },
      });
    });
  }

  test('GS-16 the input has the focus after PHP opens the search', async ({ page, palette }) => {
    // The defect depends on whether a timer or the next frame comes first. A late frame makes the order certain.
    await delayFrames(page);
    await recordFocusCalls(page);
    await palette.visit('/host');
    await page.locator('#open-from-php').click();
    await expect(palette.dialogs).toHaveCount(1);

    await defectOn(4, 'GS-16', async () => ({ focus: await palette.focused() === 'search input', calls: await page.evaluate(() => window.focusCalls) }), {
      defect: { focus: false, calls: ['hidden'] },
      correct: { focus: true, calls: ['visible'] },
    });
  });

  test('GS-18 the input has the focus although something else on the page uses Alpine', async ({ page, palette }) => {
    // Alpine has one queue of $nextTick callbacks for the page. Another component, or an element that ends its
    // transition, can release it before the search is visible. A late frame makes the order certain.
    await delayFrames(page);
    await recordFocusCalls(page);
    await palette.visit('/one');
    await page.evaluate(() => {
      const mac = /Mac|iPhone|iPad/.test(navigator.platform);
      window.Alpine.nextTick(() => {});
      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', ctrlKey: !mac, metaKey: mac, bubbles: true, cancelable: true }));
    });
    await expect(palette.dialogs).toHaveCount(1);

    await expectKnownDefect('GS-18', async () => ({ focus: await palette.focused(), calls: await page.evaluate(() => window.focusCalls) }), {
      defect: { focus: 'body', calls: ['hidden'] },
      correct: { focus: 'search input', calls: ['visible'] },
    });
  });

  test.describe('cancelled transition', () => {
    test.use({ allowedErrors: { rules: cancelledTransition } });

    test('GS-17 closing and opening within one frame leaves no unhandled rejection', async ({ page, palette }) => {
      await delayFrames(page);
      await palette.visit('/one');
      const answer = await palette.hold('abc');
      await palette.open();
      await expect(palette.dialogs).toHaveCount(1);
      // The opening transition is over. Only the closing one can be cancelled.
      await page.waitForTimeout(700);
      await palette.enter('abc');
      await expect.poll(() => palette.outcomes()).toEqual({ abc: 'pending' });
      expect(palette.errors.rejections()).toEqual([]);

      await page.evaluate(() => new Promise(resolve => {
        window.dispatchEvent(new CustomEvent('global-search-close'));
        setTimeout(() => { window.dispatchEvent(new CustomEvent('global-search-open')); resolve(); });
      }));
      answer();
      await expect.poll(() => palette.outcomes()).toEqual({ abc: 200 });

      // Apart from the rejection, the search works: it is open, empty, and the old response is discarded.
      const works = { dialogs: 1, results: 0, spinners: 0, text: '', focus: 'search input' };
      await expectKnownDefect('GS-17', async () => ({
        rejections: palette.errors.rejections(),
        dialogs: await palette.dialogs.count(),
        results: await palette.results.count(),
        spinners: await palette.spinner.count(),
        text: await palette.input.inputValue(),
        focus: await palette.focused(),
      }), {
        defect: { rejections: [{ isFromCancelledTransition: true }], ...works },
        correct: { rejections: [], ...works },
      });
    });
  });

  // Livewire 3 has no CSP-safe mode.
  if (livewireMajor >= 4) {
    test.describe('CSP-safe mode', () => {
      test.use({ allowedErrors: { rules: componentNotEvaluated } });

      test('GS-14 the search starts in CSP-safe mode', async ({ page, palette, configure }) => {
        await configure({ 'livewire.csp_safe': true });
        await page.goto('/one');
        await page.waitForFunction(() => window.Livewire && window.Alpine);
        expect(await page.evaluate(() => [...document.scripts].filter(({ src }) => /livewire\.csp|-csp\b/.test(src)).length), "Livewire's CSP-safe build").toBe(1);
        await expect(page.locator('.ps-search')).toHaveCount(1);
        await expect(page.locator('[x-cloak]')).toHaveCount(0);

        // The view cannot be evaluated. Nothing hides the dialog, so it is visible although nobody opened it.
        await expectKnownDefect('GS-14', async () => ({
          visibleBeforeOpening: await palette.dialogs.count(),
          component: await page.evaluate(() => typeof window.Alpine.$data(document.querySelector('.ps-search')).open),
          cause: palette.errors.entries.some(({ text }) => text === 'Undefined variable: JSON'),
        }), {
          defect: { visibleBeforeOpening: 1, component: 'undefined', cause: true },
          correct: { visibleBeforeOpening: 0, component: 'function', cause: false },
        });
      });
    });
  }
});
