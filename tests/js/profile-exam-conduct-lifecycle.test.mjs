import assert from 'node:assert/strict';
import test from 'node:test';
import { FS_LMS_API } from '../../src/js/profile/api.js';
import { openExamConductFor, renderExamConduct, pauseExamConduct, resumeExamConduct } from '../../src/js/profile/exams/exam-conduct.js';

const tick = () => new Promise(resolve => setImmediate(resolve));

test('direct session navigation requests only that session, ignores old errors, and pauses timers off-screen', async t => {
    const oldRequest = FS_LMS_API.request;
    const oldWindow = globalThis.window;
    const oldDocument = globalThis.document;
    const requests = [], timers = new Map();
    let nextTimer = 0;
    globalThis.window = {
        fsProfile: { exams: { actions: { getConduct: 'conduct' } } },
        setInterval(fn) { const id = ++nextTimer; timers.set(id, fn); return id; },
        clearInterval(id) { timers.delete(id); },
    };
    globalThis.document = { getElementById: () => null, hidden: false };
    t.after(() => { pauseExamConduct(); FS_LMS_API.request = oldRequest; globalThis.window = oldWindow; globalThis.document = oldDocument; });
    FS_LMS_API.request = (action, nonce, params) => new Promise((resolve, reject) => requests.push({ action, params, resolve, reject }));
    const root = { innerHTML: '', isConnected: true, closest: () => ({ classList: { contains: () => true } }) };
    openExamConductFor('23');
    renderExamConduct(root);
    await tick();
    assert.deepEqual(requests.map(r => r.params), [{ session_id: 23, all: 0 }]);
    assert.equal(timers.size, 2);
    openExamConductFor(99);
    renderExamConduct(root);
    await tick();
    assert.deepEqual(requests.map(r => r.params.session_id), [23, 99]);
    assert.equal(timers.size, 2);
    requests[1].resolve({ board: null });
    await tick();
    assert.match(root.innerHTML, /Экзамены не назначены/);
    requests[0].reject(new Error('old error'));
    await tick();
    assert.match(root.innerHTML, /Экзамены не назначены/);
    pauseExamConduct();
    assert.equal(timers.size, 0);
    resumeExamConduct();
    resumeExamConduct();
    assert.equal(timers.size, 2);
});
