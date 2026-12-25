import assert from 'node:assert/strict';
import { test } from 'node:test';

const elem = { innerHTML: '', addEventListener() {}, querySelectorAll: () => [], querySelector: () => null, closest: () => null };
const root = (screen) => ({ dataset: {screen}, innerHTML: '', querySelector: selector => selector === '#learnerChild' ? null : elem });
const home = root('student-home');
const lessons = root('student-lessons');
const pending = [];
const fallback = [];
const handlers = {};
globalThis.window = {
    fsProfile: { learner: {nonce: 'profile-n', actions: {getProfile: 'get_profile', visitProfile: 'visit_profile'}} },
    addEventListener() {},
};
globalThis.document = {
    visibilityState: 'visible', addEventListener: (name, fn) => { handlers[name] = fn; },
    querySelector: () => home, querySelectorAll: () => [],
};

const { renderLearnerHome, renderLearnerLessons } = await import('../../src/js/profile/learner.js');
window.FS_LMS_API.request = (action, nonce, params) => new Promise((resolve, reject) => pending.push({action, nonce, params, resolve, reject}));
const visit = (page, nonce = 'activity-n') => ({page, nonce, sent: false, log: () => fallback.push(page)});
const profile = {deadlines: [], groups: [], courses: []};
const settle = () => new Promise(resolve => setImmediate(resolve));
// Mirror the application navigation: independent log only when the query did not consume the visit.
function open(render, v) {
    render(v);
    if (!v.sent) v.log();
}

test('first profile request consumes activity; pending/cached screens retain their own log; background refresh does not log', async () => {
    const first = visit('home');
    open(v => renderLearnerHome(home, {visit: v}), first);
    assert.equal(pending[0].action, 'visit_profile');
    assert.deepEqual(pending[0].params, {activity_page: 'home', activity_security: 'activity-n'});
    assert.equal(first.sent, true);
    assert.deepEqual(fallback, []);

    const next = visit('lessons');
    open(v => renderLearnerLessons(lessons, v), next);
    assert.equal(pending.length, 1);
    assert.deepEqual(fallback, ['lessons']);

    pending[0].resolve({...profile, activity_recorded: true});
    await settle();
    assert.deepEqual(fallback, ['lessons']);

    document.visibilityState = 'hidden';
    handlers.visibilitychange();
    document.visibilityState = 'visible';
    handlers.visibilitychange();
    assert.equal(pending[1].action, 'get_profile');
    assert.deepEqual(pending[1].params, {});
    pending[1].resolve(profile);
    await settle();
    assert.deepEqual(fallback, ['lessons']);
});

test('missing support, failed profile and rejected bundled activity fall back to the original log', async () => {
    const legacy = visit('home', null);
    open(v => renderLearnerHome(home, {visit: v}), legacy);
    assert.equal(pending[2].action, 'get_profile');
    assert.deepEqual(pending[2].params, {});
    pending[2].resolve(profile);
    await settle();
    assert.deepEqual(fallback.slice(-1), ['home']);

    const retry = visit('home');
    open(v => renderLearnerHome(home, {visit: v}), retry);
    pending[3].resolve({...profile, activity_recorded: false});
    await settle();
    assert.deepEqual(fallback.slice(-2), ['home', 'home']);

    const failed = visit('home');
    open(v => renderLearnerHome(home, {visit: v}), failed);
    pending[4].reject(new Error('offline'));
    await settle();
    assert.equal(fallback.filter(page => page === 'home').length, 3);
});
