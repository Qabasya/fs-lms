import test from 'node:test';
import assert from 'node:assert/strict';
import { bindDrawerBackdrop } from '../../src/js/profile/manage/drawer.js';

function fixture() {
    const dialog = Object.assign(new EventTarget(), {
        open: true,
        classList: { contains: name => name === 'is-drawer' },
        getBoundingClientRect: () => ({ left: 700, right: 1000, top: 0, bottom: 800 }),
        close() { this.open = false; },
    });
    function event(type, x) {
        dialog.dispatchEvent(Object.assign(new Event(type), { button: 0, clientX: x, clientY: 200 }));
    }
    return { dialog, event };
}

test('drawer backdrop allows a click outside but not inside or a drag starting inside', () => {
    const { dialog, event } = fixture();
    let closed = 0;
    const unbind = bindDrawerBackdrop(dialog, () => closed++);
    event('pointerdown', 750);
    event('click', 750);
    event('pointerdown', 750);
    event('click', 500);
    assert.equal(closed, 0);
    event('pointerdown', 500);
    event('click', 500);
    assert.equal(closed, 1);
    unbind();
    event('pointerdown', 500);
    event('click', 500);
    assert.equal(closed, 1);
});

test('backdrop delegates closing to the form guard rather than forcing it shut', () => {
    const { dialog, event } = fixture();
    let busy = true;
    bindDrawerBackdrop(dialog, () => { if (!busy) dialog.close(); });
    event('pointerdown', 400);
    event('click', 400);
    assert.equal(dialog.open, true);
    busy = false;
    event('pointerdown', 400);
    event('click', 400);
    assert.equal(dialog.open, false);
});
