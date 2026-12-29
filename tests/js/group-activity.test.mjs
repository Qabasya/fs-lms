import test from 'node:test';
import assert from 'node:assert/strict';
import { renderActivity, selectActivityGroup } from '../../src/js/profile/activity.js';
import { FS_LMS_API } from '../../src/js/profile/api.js';

test('a late activity response cannot replace the selected group', async () => {
    const originalWindow = globalThis.window;
    const originalRequest = FS_LMS_API.request;
    const pending = new Map();
    const root = { innerHTML: '', querySelector: () => null, querySelectorAll: () => [] };
    globalThis.window = {
        fsProfile: {
            groups: [{ id: 1, name: 'First' }, { id: 2, name: 'Second' }],
            activity: { events: { nonce: 'n', actions: { getEvents: 'get_events' } }, program: {}, attempts: {} },
        },
        location: { href: 'https://test.local/profile/?screen=activity' },
        history: { replaceState() {} },
    };
    FS_LMS_API.request = (_action, _nonce, params) => new Promise(resolve => pending.set(params.group_id, resolve));
    const data = actor => ({
        events: [{ actor, action: 'learning.lesson_opened', created_at: '2026-12-29 12:00:00' }],
        total: 1, page: 1,
    });
    try {
        renderActivity(root, { deferLoad: true });
        selectActivityGroup(1, () => {});
        selectActivityGroup(2, () => {});
        pending.get(2)(data('Second actor'));
        await new Promise(resolve => setImmediate(resolve));
        assert.match(root.innerHTML, /Second actor/);
        pending.get(1)(data('First actor'));
        await new Promise(resolve => setImmediate(resolve));
        assert.match(root.innerHTML, /Second actor/);
        assert.doesNotMatch(root.innerHTML, /First actor/);
        assert.match(root.innerHTML, /К составу/);
        assert.doesNotMatch(root.innerHTML, /actGroupBtn/);
    } finally {
        globalThis.window = originalWindow;
        FS_LMS_API.request = originalRequest;
    }
});
