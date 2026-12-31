import assert from 'node:assert/strict';
import test from 'node:test';
import { FS_LMS_API } from '../../src/js/profile/api.js';
import { renderWorkReview, openWorkReview, closeWorkReview } from '../../src/js/profile/work-review.js';

const block = { nonce: 'nonce', actions: { getDetail: 'get_work_detail' } };

function setup(t) {
    const previousWindow = globalThis.window;
    const previousRequest = FS_LMS_API.request;
    globalThis.window = { fsProfile: { review: block } };
    const root = { innerHTML: '', replaceChildren() { this.innerHTML = ''; } };
    renderWorkReview(root);
    t.after(() => {
        closeWorkReview();
        globalThis.window = previousWindow;
        FS_LMS_API.request = previousRequest;
    });
    return root;
}

test('review transport uses the current zone after switching without remounting', async t => {
    setup(t);
    const calls = [];
    FS_LMS_API.request = async (action, nonce, params) => {
        calls.push({ action, nonce, params });
        throw new Error('Denied');
    };
    await openWorkReview('attempt', 10, 'exam-results');
    window.fsProfile = { review: { ...block, requestParams: { teacher_view: 1 } } };
    await openWorkReview('attempt', 20, 'exam-conduct');
    window.fsProfile = { review: block };
    await openWorkReview('attempt', 30, 'exam-results');
    assert.deepEqual(calls.map(c => c.params), [
        { source_type: 'attempt', source_id: 10 },
        { source_type: 'attempt', source_id: 20, teacher_view: 1 },
        { source_type: 'attempt', source_id: 30 },
    ]);
});

test('late response from previous zone does not replace current review or restore closed screen', async t => {
    const root = setup(t);
    let complete;
    FS_LMS_API.request = () => new Promise(resolve => { complete = resolve; });
    const old = openWorkReview('attempt', 10, 'exam-results');
    closeWorkReview();
    window.fsProfile = { review: { ...block, requestParams: { teacher_view: 1 } } };
    FS_LMS_API.request = async () => { throw new Error('No access'); };
    await openWorkReview('attempt', 20, 'exam-conduct');
    assert.match(root.innerHTML, /No access/);
    complete({ kind: 'exam', tasks: [] });
    await old;
    assert.match(root.innerHTML, /No access/);
    closeWorkReview();
    assert.equal(root.innerHTML, '');
});
