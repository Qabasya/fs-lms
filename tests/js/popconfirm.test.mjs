import test from 'node:test';
import assert from 'node:assert/strict';
import { openPopconfirmPanel, closePopconfirmWithin } from '../../src/js/common/components/popconfirm.js';

function setup() {
    const saved = { window: globalThis.window, document: globalThis.document, MutationObserver: globalThis.MutationObserver };
    const body = {};
    const document = Object.assign(new EventTarget(), { body, activeElement: body, documentElement: { clientWidth: 800, clientHeight: 600 } });
    globalThis.document = document;
    globalThis.window = new EventTarget();
    let observe;
    globalThis.MutationObserver = class { constructor(cb) { observe = cb; } observe() {} disconnect() {} };
    const anchor = {
        isConnected: true, disabled: false, contains: target => target === anchor,
        getBoundingClientRect: () => ({ top: 560, bottom: 590, left: 740, right: 775 }),
        focus() { document.activeElement = anchor; },
    };
    const panel = Object.assign(new EventTarget(), {
        open: false, style: {}, offsetWidth: 300, offsetHeight: 120,
        setAttribute() {}, removeAttribute() {}, matches() { return this.open; },
        showPopover() { this.open = true; }, hidePopover() { this.open = false; },
        contains: target => target === panel,
        focus() { document.activeElement = panel; },
    });
    const restore = () => Object.assign(globalThis, saved);
    return { anchor, panel, document, detach() { anchor.isConnected = false; observe(); }, restore };
}

test('anchored confirmation flips at the viewport edge and returns focus on cancel', () => {
    const f = setup();
    try {
        let result;
        const handle = openPopconfirmPanel(f.anchor, f.panel, { focus: f.panel, onClose: value => { result = value; } });
        assert.equal(f.panel.style.top, '436px');
        assert.equal(f.panel.style.left, '475px');
        assert.equal(f.document.activeElement, f.panel);
        assert.equal(handle.close(false), true);
        assert.equal(result, false);
        assert.equal(f.document.activeElement, f.anchor);
        assert.equal(f.panel.open, false);
    } finally { f.restore(); }
});

test('busy confirmation cannot be dismissed or replaced, and may be closed on success', () => {
    const f = setup();
    try {
        let count = 0;
        const handle = openPopconfirmPanel(f.anchor, f.panel, { manual: true, canClose: () => false, onClose: () => count++ });
        assert.equal(handle.close(false), false);
        assert.equal(openPopconfirmPanel(f.anchor, f.panel), null);
        assert.equal(handle.close(true, true), true);
        assert.equal(handle.close(false), true);
        assert.equal(count, 1);
    } finally { f.restore(); }
});

test('route teardown cancels detached forms even if a request is pending', () => {
    const f = setup();
    try {
        let result;
        openPopconfirmPanel(f.anchor, f.panel, { manual: true, canClose: () => false, onClose: value => { result = value; } });
        closePopconfirmWithin({ contains: node => node === f.anchor });
        assert.equal(result, false);
        assert.equal(f.panel.open, false);
        openPopconfirmPanel(f.anchor, f.panel, { onClose: value => { result = value; } });
        f.detach();
        assert.equal(f.panel.open, false);
    } finally { f.restore(); }
});
