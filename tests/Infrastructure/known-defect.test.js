import assert from 'node:assert/strict';
import test from 'node:test';
import { classify, expectKnownDefect } from '../Browser/support/known-defect.js';

const states = { defect: { open: true, results: 0 }, correct: { open: true, results: 2 }, settle: 5, timeout: 50 };
const sequence = (...values) => () => values.length > 1 ? values.shift() : values[0];

test('classifies only the exact states', () => {
  assert.equal(classify({ open: true, results: 0 }, states), 'defect');
  assert.equal(classify({ open: true, results: 2 }, states), 'correct');
  for (const other of [{ open: false, results: 0 }, { open: true }, { open: true, results: 0, more: 1 }, { open: true, results: '0' }, null, undefined, 0, []]) {
    assert.equal(classify(other, states), 'other');
  }
});

test('a function must return true, not only something', () => {
  assert.equal(classify('x', { defect: 'y', correct: () => 1 }), 'other');
  assert.equal(classify('x', { defect: 'y', correct: () => undefined }), 'other');
  assert.equal(classify('x', { defect: 'y', correct: value => value === 'x' }), 'correct');
});

test('refuses descriptions that overlap', () => {
  assert.throws(() => classify('x', { defect: 'x', correct: 'x' }), /overlap/);
  assert.throws(() => classify('x', { defect: 'x', correct: () => true }), /overlap/);
});

test('passes while the defect is there', async () => {
  await expectKnownDefect('GS-00', async () => ({ open: true, results: 0 }), states);
  await expectKnownDefect('GS-00', { open: true, results: 0 }, states);
  await expectKnownDefect('GS-00', sequence('starting', { open: true, results: 0 }), states);
});

test('fails when the behavior is correct', async () => {
  await assert.rejects(expectKnownDefect('GS-00', async () => ({ open: true, results: 2 }), states), /GS-00 no longer occurs/);
  await assert.rejects(expectKnownDefect('GS-00', { open: true, results: 2 }, states), /GS-00 no longer occurs/);
});

test('fails when the defect is only a moment on the way to the correct state', async () => {
  await assert.rejects(expectKnownDefect('GS-00', sequence({ open: true, results: 0 }, { open: true, results: 2 }), states), /no longer occurs/);
});

test('fails for every other state', async () => {
  for (const other of [{ open: false, results: 0 }, { open: true, results: 1 }, null, undefined, '']) {
    await assert.rejects(expectKnownDefect('GS-00', async () => other, states), /GS-00: unrelated failure/);
  }
});

test('never takes an error for the defect', async () => {
  for (const error of [new TypeError('x is not a function'), new Error('locator.click: Timeout 5000ms exceeded'), new Error('strict mode violation'), new Error('net::ERR_CONNECTION_REFUSED')]) {
    await assert.rejects(expectKnownDefect('GS-00', async () => { throw error; }, states), thrown => thrown === error);
    await assert.rejects(expectKnownDefect('GS-00', () => { throw error; }, states), thrown => thrown === error);
  }
});

test('an error in the second observation fails too', async () => {
  let reads = 0;
  await assert.rejects(expectKnownDefect('GS-00', async () => {
    if (++reads === 2) throw new Error('page closed');
    return { open: true, results: 0 };
  }, states), /page closed/);
});
