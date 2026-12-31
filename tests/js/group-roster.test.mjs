import assert from 'node:assert/strict';
import test from 'node:test';
import { renderGroups, setGroupsGroup } from '../../src/js/profile/groups.js';
import { FS_LMS_API } from '../../src/js/profile/api.js';

const tick = () => new Promise(resolve => setImmediate(resolve));

test('ordinary and self-paced group student tabs use the appropriate existing API and actions', async () => {
    const previousWindow = globalThis.window;
    const previousRequest = FS_LMS_API.request;
    const calls = [];
    const root = { innerHTML: '', querySelector: () => null, querySelectorAll: () => [] };
    try {
        globalThis.window = { location: { href: 'https://site.test/profile/?zone=learn&screen=groups' }, fsProfile: {
            groups: [{ id: 1, name: 'Обычная' }, { id: 2, name: 'Самостоятельная', self_paced_course_id: 8 }],
            roster: { actions: { getRoster: 'roster' }, requestParams: { teacher_view: 1 } },
            summary: { actions: { getStudents: 'students' }, requestParams: { teacher_view: 1 } },
        } };
        FS_LMS_API.request = async (action, nonce, params) => {
            calls.push([action, params]);
            return action === 'roster'
                ? { students: [{ person_id: 10, name: 'Ученик', individual: [] }], can_create_individual: false }
                : { students: [{ person_id: 20, name: 'Участник' }] };
        };
        renderGroups(root, { deferLoad: true, openSummary() {}, openActivity() {} });
        setGroupsGroup('1');
        await tick();
        assert.match(root.innerHTML, /Обычная/);
        assert.match(root.innerHTML, /data-act="journal"/);
        assert.doesNotMatch(root.innerHTML, /<button[^>]+data-add-indi/);
        setGroupsGroup('2');
        await tick();
        assert.match(root.innerHTML, /Самостоятельная/);
        assert.match(root.innerHTML, /Участник/);
        assert.doesNotMatch(root.innerHTML, /data-act="journal"|data-act="activity"|Индивидуальных занятий нет|<button[^>]+data-add-indi/);
        assert.deepEqual(calls, [['roster', { group_id: '1', teacher_view: 1 }], ['students', { group_id: '2', teacher_view: 1 }]]);
    } finally {
        globalThis.window = previousWindow;
        FS_LMS_API.request = previousRequest;
    }
});
