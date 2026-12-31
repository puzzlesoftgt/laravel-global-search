import { isDeepStrictEqual } from 'node:util';

const matches = (state, description) => typeof description === 'function' ? description(state) === true : isDeepStrictEqual(state, description);

/** @returns {'defect' | 'correct' | 'other'} */
export function classify(state, { defect, correct }) {
  const isDefect = isDeepStrictEqual(state, defect);
  const isCorrect = matches(state, correct);
  if (isDefect && isCorrect) throw new Error('The descriptions of the defect and of the correct behavior overlap.');

  return isDefect ? 'defect' : isCorrect ? 'correct' : 'other';
}

/**
 * Expected failure: passes only while exactly the documented defect is observed.
 *
 * - Check every precondition with a normal expect() BEFORE this call.
 * - `observe` reads a plain value, or is one. It must not contain expect(). Everything that it throws fails the test.
 * - `defect` is the exact state that the defect produces.
 * - `correct` is the exact correct state, or a function if more than one is correct. Observing it also fails the
 *   test: the defect is gone, and the test moves to the baseline.
 * - Any other state is an unrelated failure and fails the test.
 *
 * The verdict needs two equal observations, `settle` milliseconds apart.
 */
export async function expectKnownDefect(id, observe, { defect, correct, settle = 1000, timeout = 8000 }) {
  const live = typeof observe === 'function';
  const read = async () => {
    const state = live ? await observe() : observe;
    return { state, kind: classify(state, { defect, correct }) };
  };
  const wait = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));
  const deadline = Date.now() + timeout;
  let last = await read();

  while (live) {
    if (last.kind === 'other') {
      if (Date.now() > deadline) break;
      await wait(100);
      last = await read();
      continue;
    }

    await wait(settle);
    const again = await read();
    if (again.kind === last.kind) break;
    last = again;
  }

  if (last.kind === 'defect') return;

  throw new Error([
    last.kind === 'correct'
      ? `${id} no longer occurs. Find out why, then move this test to the baseline tests.`
      : `${id}: unrelated failure. The state is neither the documented defect nor the correct behavior.`,
    `Observed: ${JSON.stringify(last.state)}`,
    `Defect:   ${JSON.stringify(defect)}`,
    `Correct:  ${typeof correct === 'function' ? correct : JSON.stringify(correct)}`,
  ].join('\n'));
}
