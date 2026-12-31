/**
 * Errors of the page. Every error fails the test, except those that the test lists one by one.
 *
 * A rule needs the type and the complete text. It can also limit the address and the logged object.
 * Never add a rule that matches errors in general: it would hide a new defect.
 */

/** Names of the component that its view uses. Without the component, Alpine reports each one. */
const names = 'puzzleGlobalSearch|handleShortcut|isOpen|items|loading|placeholder|query|step';

/** GS-01 and GS-02: the component is not registered. The wording depends on the engine. */
export const componentNotRegistered = [
  { type: 'pageerror', text: new RegExp(`^(?:(?:${names}) is not defined|Can't find variable: (?:${names}))$`) },
];

/** GS-14: Livewire's CSP-safe build cannot evaluate the view. JSON is the first thing that it misses. */
export const componentNotEvaluated = [
  { type: 'pageerror', text: new RegExp(`^Undefined variable: (?:JSON|${names})$`) },
];

/**
 * What the browser and the package log when a request to Livewire fails. Only Livewire 4 rejects the call,
 * so only there the package logs "Global Search:".
 */
export const failedUpdate = status => [
  {
    type: 'console',
    text: status === null ? 'Failed to load resource: net::ERR_FAILED' : new RegExp(`^Failed to load resource: the server responded with a status of ${status} \\([\\w ]+\\)$`),
    url: /\/livewire[^/]*\/update$/,
  },
  { type: 'console', text: /^Global Search: \S/, logged: value => value?.status === status && value.errors === null },
];

/** GS-17: Alpine cancels its own closing transition and nobody handles the rejection yet. */
export const cancelledTransition = [
  { type: 'console', text: 'Unhandled rejection: {"isFromCancelledTransition":true}' },
  // The same rejection in the words of each engine. The line above shows its complete content.
  { type: 'pageerror', text: /^(?:\[object Object\]|Object(?: \{ isFromCancelledTransition \})?)$/ },
];

const matches = (rule, entry) => rule.type === entry.type
  && (rule.text instanceof RegExp ? rule.text.test(entry.text) : rule.text === entry.text)
  && (!rule.url || rule.url.test(entry.url ?? ''))
  && (!rule.logged || rule.logged(entry.logged) === true);

export const unexpectedErrors = (entries, rules) => entries.filter(entry => !rules.some(rule => matches(rule, entry)));

export class ErrorLog {
  entries = [];
  #reading = [];

  async attach(page) {
    page.on('pageerror', error => this.entries.push({ type: 'pageerror', text: error.message }));
    page.on('console', message => {
      if (message.type() !== 'error' && !/multiple instances/i.test(message.text())) return;
      const entry = { type: 'console', text: message.text(), url: message.location().url };
      this.entries.push(entry);
      // Firefox shows a logged object only as "JSHandle@object".
      const argument = message.args()[1];
      if (argument) this.#reading.push(argument.jsonValue().then(value => { entry.logged = value; }, () => {}));
    });
    // The browser reports a rejection with a plain object as "[object Object]". This shows its content.
    await page.addInitScript(() => window.addEventListener('unhandledrejection', ({ reason }) => {
      if (!(reason instanceof Error)) console.error(`Unhandled rejection: ${JSON.stringify(reason)}`);
    }));
  }

  async unexpected(rules) {
    await Promise.all(this.#reading);

    return unexpectedErrors(this.entries, rules);
  }

  rejections() {
    return this.entries.filter(({ text }) => text.startsWith('Unhandled rejection: ')).map(({ text }) => JSON.parse(text.slice(21)));
  }
}
