import assert from 'node:assert/strict';
import { test } from 'node:test';

const listeners = {};
const bell = { addEventListener(type, cb) { listeners[type] = cb; } };
const badge = { hidden: true, textContent: '' };
const more = { hidden: true, textContent: '' };
const pin = { hidden: true, dataset: {}, innerHTML: '', querySelector: selector => selector === '.prof-pin-more' ? more : {addEventListener() {}} };
const pop = { hidden: true, innerHTML: '', querySelector: () => null };
const requests = [];
const store = new Map([['fsLmsNotifLastId', '9999'], ['fsLmsNotifLastId:8', '800']]);
const docListeners = {};
globalThis.window = {
    fsProfile: { user: {id: 7}, notifications: { nonce: 'n', actions: {count: 'count', list: 'list'} } },
    localStorage: {getItem: key => store.get(key), setItem: (key, value) => store.set(key, value)},
};
globalThis.document = {
    hidden: false,
    getElementById: id => ({profBell: bell, profBellBadge: badge, profNotifPop: pop, profPin: pin}[id] || null),
    querySelector: () => null,
    addEventListener(type, cb) { docListeners[type] = cb; },
};

const {initNotifications} = await import('../../src/js/profile/notifications.js');
window.FS_LMS_API.request = (action, nonce, params) => new Promise(resolve => requests.push({action, params, resolve}));
const flush = () => new Promise(resolve => setImmediate(resolve));

test('first count still renders pinned messages, isolates account cursor and cannot restore a seen badge', async () => {
    // Prevent a real one-minute timer from keeping the test process alive.
    const realSetTimeout = globalThis.setTimeout;
    const realClearTimeout = globalThis.clearTimeout;
    globalThis.setTimeout = () => 1;
    globalThis.clearTimeout = () => {};
    try {
        initNotifications();
        initNotifications();
        await flush();
        assert.equal(requests.length, 1);
        assert.equal(requests[0].action, 'count');
        assert.deepEqual(requests[0].params, {});
        document.hidden = true;
        docListeners.visibilitychange();
        document.hidden = false;
        docListeners.visibilitychange();
        assert.equal(requests.length, 1);
        listeners.click({stopPropagation() {}});
        assert.equal(requests[1].action, 'list');
        requests[1].resolve({items: []});
        await flush();
        requests[0].resolve({unseen: 3, latest_id: 50, pinned: [{id: 50, type: 'deadline_soon', title: 'Важное'}], fresh: []});
        await flush();
        assert.equal(badge.hidden, true);
        assert.equal(pin.hidden, false);
        assert.match(pin.innerHTML, /Важное/);
        assert.equal(store.get('fsLmsNotifLastId:7'), '50');
        assert.equal(store.get('fsLmsNotifLastId:8'), '800');
    } finally {
        globalThis.setTimeout = realSetTimeout;
        globalThis.clearTimeout = realClearTimeout;
    }
});
