import assert from 'node:assert/strict';
import test from 'node:test';
import { FS_LMS_API } from '../../src/js/profile/api.js';
import { renderTeacherCourses, openTeacherCourse } from '../../src/js/profile/teacher-courses.js';

test('legacy teacher course route reloads the same course within the current zone', async t => {
    const previousWindow = globalThis.window;
    const previousRequest = FS_LMS_API.request;
    const block = { nonce: 'nonce', actions: { getProgram: 'program' } };
    const profile = { taughtCourses: block, coursesTaught: [{ id: 5, title: 'Course', subject_key: 'math' }] };
    globalThis.window = {
        fsProfile: profile,
        location: { href: 'https://example.test/profile/?course=5', search: '?course=5' },
        history: { replaceState() {} },
    };
    t.after(() => {
        globalThis.window = previousWindow;
        FS_LMS_API.request = previousRequest;
    });
    const nodes = new Map();
    const root = {
        innerHTML: '',
        querySelector(selector) {
            if (!nodes.has(selector)) nodes.set(selector, { innerHTML: '', textContent: '', addEventListener() {}, querySelectorAll: () => [], closest: () => null });
            return nodes.get(selector);
        },
        querySelectorAll: () => [],
    };
    const calls = [];
    let finishOffice;
    FS_LMS_API.request = (action, nonce, params) => {
        calls.push(params);
        if (!params.teacher_view) return new Promise(resolve => { finishOffice = resolve; });
        return Promise.resolve({ modules: [], can_preview: false });
    };
    renderTeacherCourses(root);
    openTeacherCourse(5);
    window.fsProfile = { ...profile, taughtCourses: { ...block, requestParams: { teacher_view: 1 } } };
    renderTeacherCourses(root);
    openTeacherCourse(5);
    await new Promise(setImmediate);
    const currentHtml = root.querySelector('#tcBody').innerHTML;
    assert.match(currentHtml, /Ничего не найдено/);
    finishOffice({ modules: [{ title: 'Office-only material', lessons: [] }], can_preview: true });
    await new Promise(setImmediate);
    assert.equal(root.querySelector('#tcBody').innerHTML, currentHtml);
    assert.deepEqual(calls, [{ course_id: 5 }, { course_id: 5, teacher_view: 1 }]);
});
