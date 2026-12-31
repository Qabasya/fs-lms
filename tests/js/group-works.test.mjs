import test from 'node:test';
import assert from 'node:assert/strict';
import { matrixMark, matrixCounts, renderGroupWorks, stopGroupWorks } from '../../src/js/profile/group-works.js';
import { FS_LMS_API } from '../../src/js/profile/api.js';

const tasks = [{ id: 1 }, { id: 2 }];

test('matrix separates completed, working and not started students', () => {
    const work = { tasks, students: [
        { all_answers_submitted: true, marks: ['correct', 'accepted'] },
        { all_answers_submitted: false, marks: ['pending', 'remaining'], task_details: { 1: { recorded: true } } },
        { all_answers_submitted: false, marks: ['pending', 'pending'], task_details: { 1: { recorded: false }, 2: { recorded: false } } },
    ] };
    assert.deepEqual(matrixCounts(work), { done: 1, working: 1, missing: 1 });
    assert.equal(matrixMark(work.students[2], tasks[0], 0), 'remaining');
});

test('switching zones discards late results and does not reuse another zone student selection', async () => {
    const previousWindow = globalThis.window;
    const previousRequest = FS_LMS_API.request;
    const calls = [];
    const root = { innerHTML: '', querySelectorAll: () => [] };
    const location = { href: 'https://site.test/profile/?zone=learn&screen=works' };
    const group = { id: 1001, self_paced_course_id: 8 };
    try {
        globalThis.window = { location, history: { replaceState: (_, __, url) => { location.href = String(url); } }, fsProfile: {
            works: { actions: { getLessonMatrix: 'matrix' } },
            summary: { actions: { getGroupWorkStudent: 'student' }, requestParams: { teacher_view: 1 } },
            review: { actions: {} },
        } };
        FS_LMS_API.request = (action, nonce, params, signal) => new Promise(resolve => calls.push({ action, params, signal, resolve }));
        renderGroupWorks(root, group, { mode: 'students', personId: 55 });
        assert.equal(calls[0].params.student_person_id, 55);
        location.href = 'https://site.test/profile/?zone=manage&screen=works';
        window.fsProfile.summary.requestParams = { teacher_view: 0 };
        renderGroupWorks(root, group);
        assert.equal(calls[0].signal.aborted, true);
        assert.equal(calls[1].signal.aborted, false);
        assert.equal(calls[1].params.student_person_id, 0);
        assert.equal(calls[1].params.teacher_view, 0);
        calls[1].resolve({ person_id: 77, students: [{ person_id: 77, name: 'Current student' }], summary: { lessons: [] } });
        await new Promise(resolve => setImmediate(resolve));
        assert.match(root.innerHTML, /Current student/);
        calls[0].resolve({ person_id: 55, students: [{ person_id: 55, name: 'Stale student' }], summary: { lessons: [] } });
        await new Promise(resolve => setImmediate(resolve));
        assert.match(root.innerHTML, /Current student/);
        assert.doesNotMatch(root.innerHTML, /Stale student/);
        assert.equal(new URL(location.href).searchParams.get('works_p'), '77');
        // The refresh keeps the current selection, but an authorization failure removes its contents.
        root.onclick({ target: { closest: () => ({ dataset: {}, hasAttribute: key => key === 'data-refresh' }) } });
        assert.equal(calls[2].params.student_person_id, 77);
        calls[2].resolve(Promise.reject(Object.assign(new Error('Access revoked'), { status: 403 })));
        await new Promise(resolve => setImmediate(resolve));
        assert.match(root.innerHTML, /Access revoked/);
        assert.doesNotMatch(root.innerHTML, /Current student/);
    } finally {
        stopGroupWorks();
        globalThis.window = previousWindow;
        FS_LMS_API.request = previousRequest;
    }
});
