import assert from 'node:assert/strict';
import test from 'node:test';

import { openGradePopPositioned, openGradePopModal, openGradePopDrawer, requestGradePopClose, closeGradePop } from '../../src/js/profile/utils.js';

function stand(t) {
    const previousWindow = globalThis.window;
    const previousDocument = globalThis.document;
    const listeners = new Set();
    const classes = new Set();
    let writes = 0;
    const style = new Proxy({}, { set(target, key, value) { writes++; target[key] = value; return true; } });
    const pop = {
        style,
        get offsetWidth() { return Math.min(620, globalThis.window.innerWidth - 20); },
        offsetHeight: 400,
        classList: {
            add: (...names) => names.forEach(name => classes.add(name)),
            remove: (...names) => names.forEach(name => classes.delete(name)),
            contains: name => classes.has(name),
        },
    };
    const anchor = {
        isConnected: true,
        getBoundingClientRect: () => anchor.isConnected ? { left: 1400, top: 200, bottom: 240, width: 100 } : { left: 0, top: 0, bottom: 0, width: 0 },
    };
    globalThis.window = {
        innerWidth: 3008, innerHeight: 1500,
        addEventListener: (name, callback) => { if (name === 'resize') listeners.add(callback); },
        removeEventListener: (name, callback) => { if (name === 'resize') listeners.delete(callback); },
    };
    globalThis.document = { getElementById: id => id === 'profGradePop' ? pop : null };
    t.after(() => {
        closeGradePop();
        globalThis.window = previousWindow;
        globalThis.document = previousDocument;
    });
    return { pop, anchor, listeners, classes, writes: () => writes, resize: () => [...listeners].forEach(fn => fn()) };
}

test('открытая форма следует за сужением окна и остаётся внутри мобильного экрана', t => {
    const s = stand(t);
    openGradePopPositioned(s.pop, s.anchor);
    assert.ok(Number.parseFloat(s.pop.style.left) > 1000);
    globalThis.window.innerWidth = 390;
    globalThis.window.innerHeight = 844;
    s.resize();
    assert.equal(s.pop.style.left, '10px');
    assert.ok(Number.parseFloat(s.pop.style.top) + s.pop.offsetHeight <= 834);
});

test('повторное открытие не накапливает подписки; закрытие снимает подписку', t => {
    const s = stand(t);
    openGradePopPositioned(s.pop, s.anchor);
    openGradePopPositioned(s.pop, s.anchor);
    assert.equal(s.listeners.size, 1);
    closeGradePop();
    assert.equal(s.listeners.size, 0);
    assert.equal(s.classes.has('open'), false);
});

test('центрированная модальная форма не получает координаты якорного поповера', t => {
    const s = stand(t);
    openGradePopPositioned(s.pop, s.anchor);
    s.classes.add('is-modal');
    const before = s.writes();
    s.resize();
    assert.equal(s.writes(), before);
});

test('исчезнувший якорь не оставляет открытую форму вне экрана', t => {
    const s = stand(t);
    openGradePopPositioned(s.pop, s.anchor);
    s.anchor.isConnected = false;
    globalThis.window.innerWidth = 390;
    s.resize();
    assert.equal(s.pop.style.left, '10px');
    assert.equal(s.pop.style.top, '10px');
    assert.equal(s.listeners.size, 1);
});

test('выравнивание по правому краю якоря: правая граница формы = правая граница кнопки', t => {
    const s = stand(t);
    openGradePopPositioned(s.pop, s.anchor, { alignEnd: true });
    // Якорь: left 1400, width 100 → правый край 1500; форма шириной 620 → left = 880.
    assert.equal(s.pop.style.left, '880px');
});

test('выравнивание по правому краю не выводит форму за экран и следует за сужением окна', t => {
    const s = stand(t);
    openGradePopPositioned(s.pop, s.anchor, { alignEnd: true });
    globalThis.window.innerWidth = 390;
    s.resize();
    assert.equal(s.pop.style.left, '10px');
});

test('без параметра форма по-прежнему центрируется на якоре', t => {
    const s = stand(t);
    openGradePopPositioned(s.pop, s.anchor);
    assert.equal(s.pop.style.left, '1140px'); // 1450 - 620 / 2
});

test('закрытие модальной формы проходит через её обработчик, а другая форма его не наследует', t => {
    const s = stand(t);
    let dismissals = 0;
    openGradePopModal(s.pop, () => { dismissals++; });
    requestGradePopClose();
    assert.equal(dismissals, 1);
    assert.equal(s.classes.has('open'), true);
    openGradePopPositioned(s.pop, s.anchor);
    requestGradePopClose();
    assert.equal(dismissals, 1);
    assert.equal(s.classes.has('open'), false);
});

test('якорная форма с обработчиком закрытия сохраняет форму до решения и возвращает фокус', t => {
    const s = stand(t);
    let focus = 0, dismissals = 0;
    s.anchor.focus = () => { focus++; };
    openGradePopPositioned(s.pop, s.anchor, { onDismiss: () => { dismissals++; }, restoreFocus: true });
    requestGradePopClose();
    assert.equal(dismissals, 1);
    assert.equal(s.classes.has('open'), true);
    assert.equal(focus, 0);
    closeGradePop();
    assert.equal(focus, 1);
});

test('дровер возвращает фокус только своему живому якорю', t => {
    const s = stand(t);
    let focus = 0;
    s.anchor.focus = () => { focus++; };
    globalThis.window.matchMedia = () => ({ matches: true });
    openGradePopDrawer(s.pop, undefined, s.anchor);
    requestGradePopClose();
    assert.equal(focus, 1);
    openGradePopDrawer(s.pop, undefined, s.anchor);
    s.anchor.isConnected = false;
    requestGradePopClose();
    assert.equal(focus, 1);
});
