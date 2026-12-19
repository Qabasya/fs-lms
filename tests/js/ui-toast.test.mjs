import { test } from 'node:test';
import assert from 'node:assert/strict';
import { showSlotToast } from '../../src/js/common/components/toast.js';

function slot() {
    const label = {};
    const classes = new Set();
    return {
        label, classes,
        setAttribute(name, value) { this[name] = value; },
        querySelector(selector) { return selector === 'span' ? label : null; },
        classList: {
            toggle(name, on) { if (on) classes.add(name); else classes.delete(name); },
            add(name) { classes.add(name); },
            remove(name) { classes.delete(name); },
        },
    };
}

test('повторный тост заменяет ошибку и таймер только своего контейнера', t => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const first = slot();
    const second = slot();
    showSlotToast(first, 'Ошибка', { type: 'error' });
    assert.equal(first.role, 'alert');
    assert.ok(first.classes.has('is-error'));
    showSlotToast(second, 'Второй');
    t.mock.timers.tick(1000);
    showSlotToast(first, '<b>Готово</b>');
    assert.equal(first.label.textContent, '<b>Готово</b>');
    assert.equal(first.role, 'status');
    assert.ok(!first.classes.has('is-error'));
    t.mock.timers.tick(1000);
    assert.ok(first.classes.has('show'));
    assert.ok(!second.classes.has('show'));
    t.mock.timers.tick(1000);
    assert.ok(!first.classes.has('show'));
});
