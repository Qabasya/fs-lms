import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createNotificationPoller } from '../../src/js/profile/notification-poller.js';

const tick = () => new Promise(resolve => setImmediate(resolve));

function setup() {
    let time = 0;
    let hidden = false;
    let next = 0;
    const timers = new Map();
    const requests = [];
    const poller = createNotificationPoller({
        refresh: () => new Promise((resolve, reject) => requests.push({ resolve, reject })),
        isHidden: () => hidden, now: () => time,
        schedule: (fn, delay) => { timers.set(++next, {fn, at: time + delay}); return next; },
        cancel: id => timers.delete(id),
    });
    return {
        poller, requests, timers,
        setHidden(value) { hidden = value; poller.visibilityChanged(); },
        advance(ms) {
            time += ms;
            for (const [id, timer] of [...timers]) {
                if (timer.at <= time) { timers.delete(id); timer.fn(); }
            }
        },
        scheduledAt() { assert.equal(timers.size, 1); return [...timers.values()][0].at; },
    };
}

test('polling joins initial, timer and visibility triggers; active and hidden cadences remain bounded', async () => {
    const s = setup();
    s.poller.start();
    s.poller.start();
    s.setHidden(true);
    s.setHidden(false);
    await tick();
    assert.equal(s.requests.length, 1);
    assert.equal(s.timers.size, 0);
    s.requests[0].resolve();
    await tick();
    assert.equal(s.scheduledAt(), 60000);
    s.advance(1000);
    s.setHidden(true);
    assert.equal(s.scheduledAt(), 300000);
    s.setHidden(false);
    assert.equal(s.scheduledAt(), 60000); // freshly read, no extra HTTP
    s.advance(59000);
    s.setHidden(true);
    s.setHidden(false);
    await tick();
    assert.equal(s.requests.length, 2);
    s.requests[1].resolve();
    await tick();
    assert.equal(s.scheduledAt(), 120000);
});

test('return from a hidden tab resets a five-minute timer and retries errors', async () => {
    const s = setup();
    s.setHidden(true);
    s.poller.start();
    await tick();
    s.requests[0].resolve();
    await tick();
    assert.equal(s.scheduledAt(), 300000);
    s.advance(10000);
    s.setHidden(false);
    await tick();
    assert.equal(s.requests.length, 2);
    s.requests[1].reject(new Error('offline'));
    await tick();
    assert.equal(s.scheduledAt(), 70000);
    s.setHidden(true);
    s.setHidden(false);
    await tick();
    assert.equal(s.requests.length, 3);
    s.requests[2].resolve();
    await tick();
    assert.equal(s.scheduledAt(), 70000);
});
