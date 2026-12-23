import test from 'node:test';
import assert from 'node:assert/strict';
import { orderedCardKeys, mergeCardOrder, dropCardIndex, initSettingsCardOrder } from '../../src/js/profile/manage/card-order.js';

test('card order restores across async responses and keeps new cards', () => {
    const saved = ['ranking', 'subjects', 'rooms'];
    assert.deepEqual(orderedCardKeys(saved, ['subjects', 'exams']), ['subjects', 'exams']);
    assert.deepEqual(orderedCardKeys(saved, ['subjects', 'rooms', 'exams', 'ranking']), ['ranking', 'subjects', 'rooms', 'exams']);
});

test('moving available cards preserves preferences for unavailable cards', () => {
    const stored = mergeCardOrder(['ranking', 's3', 'subjects'], ['subjects', 'exams', 'ranking']);
    assert.deepEqual(stored, ['subjects', 's3', 'exams', 'ranking']);
    assert.deepEqual(orderedCardKeys(stored, ['ranking', 'subjects', 'exams']), ['subjects', 'exams', 'ranking']);
});

test('drop slots before, between and after cards work with different heights', () => {
    const bounds = [{ top: 10, bottom: 60 }, { top: 80, bottom: 400 }];
    assert.deepEqual([0, 40, 100, 230, 250, 450].map(y => dropCardIndex(bounds, y)), [0, 1, 1, 1, 2, 2]);
});

test('keyboard move reorders across renderer roots without moving DOM and remembers per tab', t => {
    const old = { window: globalThis.window, localStorage: globalThis.localStorage };
    const store = new Map();
    globalThis.window = { fsProfile: { user: { id: 8 } } };
    globalThis.localStorage = { getItem: key => store.get(key), setItem: (key, value) => store.set(key, value) };
    t.after(() => Object.assign(globalThis, old));
    const handlers = new Map();
    let visible;
    const status = {};
    const root = {
        querySelectorAll: () => visible,
        querySelector: () => status,
        addEventListener: (name, fn) => handlers.set(name, fn),
        removeEventListener: name => handlers.delete(name),
    };
    const card = key => {
        const parentElement = { closest: () => null, parentElement: root, setAttribute() {} };
        const item = { dataset: { settingsCard: key }, parentElement, style: {}, scrollIntoView() {},
            getBoundingClientRect: () => ({ top: 70 * Number(item.style.order) }),
            querySelector: selector => selector.includes('move') ? handle : { textContent: key } };
        const handle = { closest: selector => selector.includes('move') ? handle : item };
        return item;
    };
    const first = card('subjects'), second = card('ranking');
    visible = [first, second];
    const parents = visible.map(item => item.parentElement);
    const order = initSettingsCardOrder(root, new URL('https://lms.test/profile/'));
    order.route('learning');
    assert.deepEqual(visible.map(item => item.style.order), ['1', '2']);
    handlers.get('keydown')({ target: second.querySelector('move'), key: 'ArrowUp', preventDefault() {} });
    assert.deepEqual(visible.map(item => item.style.order), ['2', '1']);
    assert.deepEqual(visible.map(item => item.parentElement), parents);
    assert.match(status.textContent, /позиция 1 из 2/);
    assert.deepEqual(JSON.parse(store.get('fsManageCardOrder:v1:/profile/:8:learning')), ['ranking', 'subjects']);
    order.route('system');
    assert.deepEqual(visible.map(item => item.style.order), ['1', '2']);
    order.route('learning');
    assert.deepEqual(visible.map(item => item.style.order), ['2', '1']);
    order.dispose();
    assert.equal(handlers.size, 0);
});

test('pointer drag commits on release, cancellation leaves the order intact', t => {
    const old = Object.fromEntries(['window', 'localStorage', 'document', 'getComputedStyle', 'requestAnimationFrame', 'cancelAnimationFrame', 'DOMMatrixReadOnly'].map(key => [key, globalThis[key]]));
    const store = new Map();
    globalThis.window = { fsProfile: { user: { id: 8 } } };
    globalThis.localStorage = { getItem: key => store.get(key), setItem: (key, value) => store.set(key, value) };
    globalThis.document = {};
    globalThis.getComputedStyle = () => ({ overflowY: 'visible', transform: 'none' });
    globalThis.DOMMatrixReadOnly = class { m42 = 0; };
    globalThis.requestAnimationFrame = () => 1;
    globalThis.cancelAnimationFrame = () => {};
    t.after(() => Object.assign(globalThis, old));
    const handlers = new Map();
    let visible;
    const root = {
        querySelectorAll: () => visible, querySelector: () => null,
        addEventListener: (name, fn) => handlers.set(name, fn), removeEventListener() {},
        setAttribute() {}, removeAttribute() {},
    };
    const animationCalls = [];
    const create = key => {
        const attrs = new Map();
        const item = { dataset: { settingsCard: key }, attrs, parentElement: root, style: {}, scrollIntoView() {},
            getBoundingClientRect: () => {
                const translation = Number(item.style.transform?.match(/translateY\((-?[\d.]+)px\)/)?.[1] || 0);
                const top = 10 + (Number(item.style.order) - 1) * 70 + translation;
                return { top, bottom: top + 50 };
            },
            animate: (keyframes, options) => {
                animationCalls.push({ key, keyframes, options });
                return { cancel() {} };
            },
            querySelector: () => handle, setAttribute: (name, value) => attrs.set(name, value), removeAttribute: name => attrs.delete(name) };
        let captured;
        const handle = { focus() {}, closest: selector => selector.includes('move') ? handle : item,
            setPointerCapture: id => { captured = id; }, hasPointerCapture: id => captured === id, releasePointerCapture: () => { captured = null; } };
        return item;
    };
    // These are direct children, as with legacy link cards.
    root.closest = () => null;
    const first = create('roles'), second = create('import');
    visible = [first, second];
    const order = initSettingsCardOrder(root, new URL('https://lms.test/profile/'));
    order.route('system');
    const event = { target: first.querySelector(), pointerId: 1, button: 0, clientY: 20, preventDefault() {} };
    handlers.get('pointerdown')(event);
    handlers.get('pointermove')({ ...event, clientY: 50 });
    assert.equal(first.getBoundingClientRect().top, 40, 'the lifted card follows the pointer before a swap');
    assert.deepEqual(visible.map(item => item.style.order), ['1', '2']);
    handlers.get('pointermove')({ ...event, clientY: 140 });
    assert.deepEqual(visible.map(item => item.style.order), ['2', '1']);
    assert.equal(first.getBoundingClientRect().top, 80, 'the lifted card stays within the list at its lower edge');
    assert.equal(store.size, 0, 'preview does not persist');
    assert.equal(animationCalls[0].key, 'import');
    assert.deepEqual(animationCalls[0].keyframes, [{ transform: 'translateY(70px)' }, { transform: 'none' }]);
    assert.equal(animationCalls[0].options.duration, 200);
    handlers.get('pointermove')({ ...event, clientY: 15 });
    assert.deepEqual(visible.map(item => item.style.order), ['1', '2'], 'the preview can move back before release');
    handlers.get('pointermove')({ ...event, clientY: 140 });
    assert.deepEqual(visible.map(item => item.style.order), ['2', '1']);
    handlers.get('pointercancel')(event);
    assert.deepEqual(visible.map(item => item.style.order), ['1', '2']);
    assert.equal(first.style.transform, '');
    assert.equal(store.size, 0, 'cancel does not persist');
    handlers.get('pointerdown')(event);
    handlers.get('pointermove')({ ...event, clientY: 140 });
    handlers.get('pointermove')({ ...event, clientY: 75 });
    assert.deepEqual(visible.map(item => item.style.order), ['2', '1']);
    handlers.get('pointerup')(event);
    assert.deepEqual(visible.map(item => item.style.order), ['2', '1']);
    assert.equal(first.attrs.has('data-settings-card-dragging'), false);
    assert.deepEqual(JSON.parse(store.get('fsManageCardOrder:v1:/profile/:8:system')), ['import', 'roles']);
    assert.equal(first.style.transform, '', 'the lifted card settles into its slot');
    assert.equal(first.attrs.has('data-settings-card-settling'), true);
    assert.deepEqual(animationCalls.at(-1), { key: 'roles', keyframes: [{ transform: 'translateY(-15px)' }, { transform: 'none' }], options: { duration: 200, easing: 'ease-out' } });
    order.dispose();
    assert.equal(first.attrs.has('data-settings-card-settling'), false);

    // Reduced motion still allows direct dragging but disables the FLIP effects.
    globalThis.window.matchMedia = () => ({ matches: true });
    const reduced = initSettingsCardOrder(root, new URL('https://lms.test/profile/'));
    reduced.route('system');
    const before = animationCalls.length;
    const secondEvent = { ...event, clientY: 90 };
    handlers.get('pointerdown')(secondEvent);
    handlers.get('pointermove')({ ...secondEvent, clientY: 10 });
    handlers.get('pointerup')(secondEvent);
    assert.deepEqual(visible.map(item => item.style.order), ['1', '2']);
    assert.equal(animationCalls.length, before);
    reduced.dispose();
});
