import assert from 'node:assert/strict';
import test from 'node:test';
import { cancelledTransition, componentNotEvaluated, componentNotRegistered, failedUpdate, unexpectedErrors } from '../Browser/support/errors.js';

const pageerror = text => ({ type: 'pageerror', text });
const update = 'http://localhost/livewire-1a2b/update';
const resource = (status, url = update) => ({ type: 'console', text: `Failed to load resource: the server responded with a status of ${status} (Internal Server Error)`, url });
const accepted = (rules, ...entries) => assert.deepEqual(unexpectedErrors(entries, rules), []);
const refused = (rules, ...entries) => assert.deepEqual(unexpectedErrors(entries, rules), entries);

test('without rules every error is unexpected', () => {
  refused([], pageerror('x'), resource(500));
});

test('GS-01 and GS-02 accept only the missing component', () => {
  accepted(componentNotRegistered, pageerror('puzzleGlobalSearch is not defined'), pageerror("Can't find variable: isOpen"));
  refused(componentNotRegistered,
    pageerror('gsUnrelatedFunction is not defined'), pageerror("Can't find variable: gsUnrelatedFunction"),
    pageerror('isOpenNow is not defined'), pageerror('x: isOpen is not defined'), pageerror('isOpen is not defined, and more'),
    pageerror("Cannot read properties of undefined (reading 'isOpen')"), { type: 'console', text: 'isOpen is not defined' });
});

test('GS-14 accepts only what the CSP-safe build cannot evaluate', () => {
  accepted(componentNotEvaluated, pageerror('Undefined variable: JSON'), pageerror('Undefined variable: isOpen'));
  refused(componentNotEvaluated, pageerror('Undefined variable: gsUnrelated'), pageerror('isOpen is not defined'), pageerror('Undefined variable: JSON.x'));
});

test('a failed request accepts only its own status and address', () => {
  accepted(failedUpdate(500), resource(500), { type: 'console', text: 'Global Search: [object Object]', logged: { status: 500, body: '', json: null, errors: null } });
  accepted(failedUpdate(null), { type: 'console', text: 'Failed to load resource: net::ERR_FAILED', url: update });
  refused(failedUpdate(500),
    resource(404), resource(500, 'http://localhost/other'), resource(500, `${update}/other`),
    { type: 'console', text: 'Global Search: TypeError', logged: {} }, { type: 'console', text: 'Global Search: x' },
    { type: 'console', text: 'Global Search: x', logged: { status: 419, errors: null } }, pageerror('Global Search: x'), pageerror('gsUnrelatedFunction is not defined'));
});

test('GS-17 accepts only the cancelled transition', () => {
  accepted(cancelledTransition, { type: 'console', text: 'Unhandled rejection: {"isFromCancelledTransition":true}' }, pageerror('[object Object]'), pageerror('Object { isFromCancelledTransition }'));
  refused(cancelledTransition,
    { type: 'console', text: 'Unhandled rejection: {"isFromCancelledTransition":true,"more":1}' }, { type: 'console', text: 'Unhandled rejection: {"status":500}' },
    { type: 'console', text: 'Unhandled rejection: undefined' }, pageerror('TypeError: [object Object]'), pageerror('Object { gsUnrelated }'));
});
