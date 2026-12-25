import assert from 'node:assert/strict';
import test from 'node:test';
import { createLazyScreen } from '../../src/js/profile/lazy-screen.js';

const tick = () => new Promise(resolve => setImmediate(resolve));
function deferred() {
    let resolve, reject;
    const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
    return { promise, resolve, reject };
}
function surface() {
    const attrs = new Map();
    let retry;
    return {
        dataset: {}, innerHTML: '', attrs,
        setAttribute: (key, value) => attrs.set(key, value),
        removeAttribute: key => attrs.delete(key),
        querySelector: () => ({ addEventListener: (event, fn) => { retry = fn; } }),
        retry: () => retry(),
    };
}

test('no eager module import; same pending chunk only mounts latest navigation and explicit intent', async () => {
    const wait = deferred(), root = surface(), calls = [];
    let imports = 0;
    const screen = createLazyScreen(() => { imports++; return wait.promise; },
        (mod, node, intent) => calls.push(['mount', mod, node, intent]),
        (mod, node, intent) => calls.push(['update', mod, node, intent]));
    assert.equal(imports, 0);
    screen.activate(root, { gid: 1 });
    screen.leave(root);
    screen.activate(root, { gid: 2, date: '2026-12-24' });
    await tick();
    assert.equal(imports, 1);
    assert.equal(root.attrs.get('aria-busy'), 'true');
    const mod = {};
    wait.resolve(mod);
    await tick();
    assert.deepEqual(calls, [['mount', mod, root, { gid: 2, date: '2026-12-24' }]]);
    assert.equal(root.dataset.mounted, 'true');
    assert.equal(root.attrs.has('aria-busy'), false);
    screen.leave(root);
    screen.activate(root, { gid: 3 });
    assert.equal(imports, 1);
    assert.deepEqual(calls.at(-1), ['update', mod, root, { gid: 3 }]);
});

test('leaving before module arrives prevents API/mount and preserves cached code for return', async () => {
    const wait = deferred(), root = surface(), mounted = [];
    let imports = 0;
    const screen = createLazyScreen(() => { imports++; return wait.promise; }, (mod, node, intent) => mounted.push(intent));
    screen.activate(root, { sourceId: 7 });
    screen.leave(root);
    wait.resolve({});
    await tick();
    assert.deepEqual(mounted, []);
    assert.equal(root.dataset.mounted, undefined);
    assert.equal(root.attrs.has('aria-busy'), false);
    screen.activate(root, { sourceId: 9 });
    assert.deepEqual(mounted, [{ sourceId: 9 }]);
    assert.equal(imports, 1);
});

test('failed download leaves retry on current screen and retries the same direct link', async () => {
    const root = surface(), mounted = [];
    let imports = 0;
    const screen = createLazyScreen(() => ++imports === 1 ? Promise.reject(new Error('offline')) : Promise.resolve({}),
        (mod, node, intent) => mounted.push(intent));
    await screen.activate(root, { eventId: 77, anchor: 'task-16' });
    assert.match(root.innerHTML, /role="alert"/);
    assert.equal(root.dataset.mounted, undefined);
    assert.equal(root.attrs.has('aria-busy'), false);
    root.retry();
    await tick();
    assert.deepEqual(mounted, [{ eventId: 77, anchor: 'task-16' }]);
    assert.equal(imports, 2);
});

test('hidden failed load does not show obsolete error; mount and visibility hooks run once per visit', async () => {
    const wait = deferred(), root = surface(), calls = [];
    let imports = 0;
    const screen = createLazyScreen(() => ++imports === 1 ? wait.promise : Promise.resolve({}),
        () => calls.push('mount'), () => calls.push('resume'), () => calls.push('pause'));
    screen.activate(root);
    screen.leave(root);
    wait.reject(new Error('offline'));
    await tick();
    assert.doesNotMatch(root.innerHTML, /role="alert"/);
    await screen.activate(root);
    screen.leave(root);
    screen.activate(root);
    assert.deepEqual(calls, ['mount', 'pause', 'resume']);
});
