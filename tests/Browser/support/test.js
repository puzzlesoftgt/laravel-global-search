import { test as base, expect } from '@playwright/test';
import { ErrorLog } from './errors.js';
import { startServer } from './server.js';

export { expect };
export { expectKnownDefect } from './known-defect.js';

const isUpdate = request => request.method() === 'POST' && /\/livewire[^/]*\/update$/.test(new URL(request.url()).pathname);
const callsOf = request => request.postDataJSON().components.flatMap(component => component.calls.map(({ method, params }) => ({ method, params })));

/** The palette as a user sees it, plus the requests it sends. */
class Palette {
  constructor(page) {
    this.page = page;
    this.errors = new ErrorLog();
    this.dialogs = page.locator('.ps-search__dialog:visible');
    this.overlays = page.locator('.ps-search__overlay');
    this.input = page.getByRole('searchbox');
    this.results = page.locator('.ps-search__result:visible');
    this.active = page.locator('.ps-search__result--active:visible');
    this.titles = page.locator('.ps-search__result-title:visible');
    this.groups = page.locator('.ps-search__group-title:visible');
    this.message = page.locator('.ps-search__message:visible');
    this.spinner = page.locator('.ps-search__spinner:visible');
    /**
     * Every call to the server. `outcome` is "pending", "failed" (no answer) or the HTTP status.
     * @type {{method: string, params: unknown[], at: number, answered: number, outcome: string | number}[]}
     */
    this.calls = [];

    /** Addresses that the page asked for, also if they are still loading. */
    this.visited = [];

    const sent = new Map();
    page.on('request', request => {
      if (request.isNavigationRequest() && request.frame() === page.mainFrame()) this.visited.push(new URL(request.url()).pathname);
      if (!isUpdate(request)) return;
      const calls = callsOf(request).map(call => ({ ...call, at: Date.now(), outcome: 'pending' }));
      sent.set(request, calls);
      this.calls.push(...calls);
    });
    const finish = (request, outcome) => sent.get(request)?.forEach(call => { call.outcome = outcome; });
    page.on('response', response => {
      sent.get(response.request())?.forEach(call => { call.answered = Date.now(); });
      finish(response.request(), response.status());
    });
    page.on('requestfailed', request => finish(request, 'failed'));
  }

  searches() {
    return this.calls.filter(call => call.method === 'searchAll').map(call => call.params[0]);
  }

  /** What happened to each search, for example { first: 200, second: 'pending' }. */
  outcomes() {
    return Object.fromEntries(this.calls.filter(call => call.method === 'searchAll').map(call => [call.params[0], call.outcome]));
  }

  path() {
    return new URL(this.page.url()).pathname;
  }

  /** The element with the focus, in words that a report can show. */
  focused() {
    return this.page.evaluate(() => {
      const element = document.activeElement;
      if (element.matches('.ps-search__input')) return 'search input';
      if (element.closest('#modal')) return 'modal';

      return element.id ? `#${element.id}` : element.className ? `.${element.className}` : element.tagName.toLowerCase();
    });
  }

  async visit(path) {
    await this.page.goto(path);
    await this.page.waitForFunction(() => window.Livewire && window.Alpine);
    // Livewire has started when Alpine's directives have run.
    await expect(this.page.locator('[x-cloak]:visible')).toHaveCount(0);
  }

  /** The default shortcut: Ctrl+K, or Command+K where the browser reports macOS. */
  async pressShortcut() {
    const mac = await this.page.evaluate(() => /Mac|iPhone|iPad/.test(navigator.platform));
    await this.page.keyboard.press(mac ? 'Meta+k' : 'Control+k');
  }

  async open() {
    await this.pressShortcut();
    await expect(this.input).toBeFocused();
  }

  /**
   * The search did not open. A dialog appears some frames after the key, so an immediate check proves nothing.
   * Alpine's own state shows the decision without that delay.
   */
  async expectStaysClosed() {
    await this.page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(resolve, 300)))));
    const open = await this.page.evaluate(() => [...document.querySelectorAll('.ps-search')].map(root => window.Alpine.$data(root).isOpen));
    expect(open.length, 'searches on the page').toBeGreaterThan(0);
    expect(open).toEqual(open.map(() => false));
    await expect(this.dialogs).toHaveCount(0);
  }

  /** Real key presses. Their speed depends on the machine, so searches use enter(). */
  async type(text) {
    await this.page.keyboard.type(text, { delay: 25 });
  }

  /** The complete text in one input event. */
  async enter(text) {
    await this.input.fill(text);
  }

  /**
   * Delays or replaces the answer to the calls that match.
   *
   * Never search in the text of the request. It contains a hexadecimal checksum, and a word such as "abc" is
   * in the checksum of one page in 66.
   */
  async intercept(matches, handler) {
    await this.page.route(url => /\/livewire[^/]*\/update$/.test(url.pathname), async route => {
      if (callsOf(route.request()).some(matches)) return handler(route);
      return route.fallback();
    });
  }

  /** Holds the answer to one search until the returned function is called. */
  async hold(text) {
    let release;
    const released = new Promise(resolve => { release = resolve; });
    await this.intercept(call => call.params.at(-1) === text, async route => { await released; await route.fallback(); });

    return release;
  }
}

export const test = base.extend({
  server: [async ({}, use) => {
    const server = await startServer();
    await use(server);
    await server.stop();
  }, { scope: 'worker', timeout: 60_000 }],

  baseURL: async ({ server }, use) => use(server.url),

  /** Changes the configuration of the application for one test. */
  configure: async ({ context, server }, use) => use(values => context.addCookies([
    { name: 'gs_config', value: encodeURIComponent(JSON.stringify(values)), url: server.url },
  ])),

  /** Errors that this test expects, as rules of errors.js. Everything else fails the test. */
  allowedErrors: async ({}, use) => use({ rules: [] }),

  palette: async ({ page, allowedErrors }, use) => {
    const palette = new Palette(page);
    await palette.errors.attach(page);
    await use(palette);

    expect(await palette.errors.unexpected(allowedErrors.rules), 'unexpected errors in the page').toEqual([]);
  },
});
