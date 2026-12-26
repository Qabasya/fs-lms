import { test } from 'node:test';
import assert from 'node:assert/strict';
import { TooltipComponent, cursorTooltipPosition, anchorTooltipPosition } from '../../src/js/common/components/tooltip.js';

function fixture() {
    const eventTarget = () => ({
        handlers: new Map(),
        addEventListener(type, fn) { this.handlers.set(type, fn); },
        removeEventListener(type, fn) { if (this.handlers.get(type) === fn) this.handlers.delete(type); },
    });
    const coords = new Map();
    let observer;
    function element() {
        const attrs = new Map();
        const classes = new Set();
        return {
            attrs, classes, children: [], isConnected: true, offsetWidth: 180, offsetHeight: 30,
            getAttribute(key) { return attrs.get(key) ?? null; },
            setAttribute(key, value) { attrs.set(key, value); },
            removeAttribute(key) { attrs.delete(key); },
            hasAttribute(key) { return attrs.has(key); },
            classList: { add(...names) { names.forEach(name => classes.add(name)); }, remove(name) { classes.delete(name); } },
            contains(target) { return target === this; },
            appendChild(child) { this.children.push(child); child.parent = this; },
            remove() { this.parent.children = this.parent.children.filter(child => child !== this); },
            querySelector() { return null; },
            closest(selector) { return selector.includes('[data-tooltip]') ? this : null; },
            getBoundingClientRect() { return { left: 30, top: 20, bottom: 40, width: 40 }; },
        };
    }
    const doc = {
        ...eventTarget(), body: element(), head: element(), contains: () => true,
        documentElement: { clientWidth: 800, clientHeight: 600 },
        defaultView: { ...eventTarget(), MutationObserver: class {
            constructor(fn) { observer = fn; }
            observe() {} disconnect() {}
        } },
        createElement(tag) {
            const el = element();
            if (tag === 'style') el.sheet = { insertRule() {}, cssRules: [{ style: { setProperty(key, value) { coords.set(key, value); } } }] };
            return el;
        },
    };
    function trigger(text, cursor = false) {
        const el = element();
        el.setAttribute('data-tooltip', text);
        el.setAttribute('aria-describedby', 'existing');
        if (cursor) el.setAttribute('data-tooltip-placement', 'cursor');
        return el;
    }
    return {
        doc, coords, trigger, mutation: () => observer(),
        get tip() { return doc.body.children[0]; },
        dispatch(type, el, event = {}) { doc.handlers.get(type)({ target: el, clientX: 100, clientY: 100, ...event }); },
    };
}

test('one portal and delegated lifecycle; text and ARIA survive repeated initialization', () => {
    const f = fixture();
    for (let i = 0; i < 5; i++) TooltipComponent.init(f.doc);
    assert.equal(f.doc.body.children.length, 1);
    assert.equal(f.doc.head.children.length, 1);
    const a = f.trigger('<b>текст</b>');
    f.dispatch('focusin', a);
    assert.equal(f.tip.textContent, '<b>текст</b>');
    assert.equal(f.tip.getAttribute('role'), 'tooltip');
    assert.equal(a.getAttribute('aria-describedby'), `existing ${f.tip.id}`);
    const b = f.trigger('Другой', true);
    f.dispatch('pointerover', b);
    assert.equal(a.getAttribute('aria-describedby'), 'existing');
    assert.equal(a.classes.has('is-tooltip-open'), false);
    assert.equal(b.classes.has('is-tooltip-open'), true);
    assert.equal(f.coords.get('left'), '112px');
    f.dispatch('pointermove', b, { clientX: 790, clientY: 590 });
    assert.equal(f.coords.get('left'), '598px');
    assert.equal(f.coords.get('top'), '548px');
    f.dispatch('keydown', b, { key: 'Enter', preventDefault() { assert.fail('Enter must not be captured'); } });
    assert.equal(f.tip.hidden, false);
    f.dispatch('keydown', b, { key: 'Escape' });
    assert.equal(f.tip.hidden, true);
    f.dispatch('pointermove', b);
    assert.equal(f.tip.hidden, true);
    f.dispatch('pointerout', b);
    b.setAttribute('data-tooltip', 'Обновлённый');
    f.dispatch('focusin', b);
    assert.equal(f.tip.textContent, 'Обновлённый');
    assert.equal(f.coords.get('top'), '46px');
    f.dispatch('focusout', b);
    assert.equal(f.tip.hidden, true);
    TooltipComponent.destroy(f.doc);
    assert.equal(f.doc.handlers.size, 0);
    assert.equal(f.doc.defaultView.handlers.size, 0);
    assert.equal(f.doc.body.children.length, 0);
    assert.equal(f.doc.head.children.length, 0);
});

test('scroll, touch, removal and positioning at viewport boundaries', () => {
    const f = fixture();
    TooltipComponent.init(f.doc);
    const a = f.trigger('Подсказка');
    f.dispatch('pointerover', a, { pointerType: 'touch' });
    assert.equal(f.tip.hidden, true);
    f.dispatch('pointerover', a);
    f.dispatch('scroll', a);
    assert.equal(f.tip.hidden, true);
    f.dispatch('pointerout', a);
    f.dispatch('pointerover', a);
    a.isConnected = false;
    f.mutation();
    assert.equal(f.tip.hidden, true);
    assert.deepEqual(cursorTooltipPosition(790, 590, 180, 30, 800, 600), { left: 598, top: 548 });
    assert.deepEqual(anchorTooltipPosition({ left: 790, top: 590, bottom: 610, width: 30 }, 180, 30, 800, 600), { left: 610, top: 554 });
    TooltipComponent.destroy(f.doc);
});


test('icon-only table actions reuse the shared tooltip and retain an accessible name', () => {
    const f = fixture();
    TooltipComponent.init(f.doc);
    const action = f.trigger('');
    action.removeAttribute('data-tooltip');
    action.setAttribute('title', 'Удалить');
    action.textContent = '';
    action.closest = selector => selector.includes('.prof-app') ||
        (selector.includes('[data-tooltip]') && action.hasAttribute('data-tooltip')) ? action : null;
    f.dispatch('focusin', action);
    assert.equal(f.tip.textContent, 'Удалить');
    assert.equal(action.hasAttribute('title'), false);
    assert.equal(action.getAttribute('aria-label'), 'Удалить');
    f.dispatch('focusout', action);
    assert.equal(f.tip.hidden, true);
    TooltipComponent.destroy(f.doc);
});
