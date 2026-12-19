import { test } from 'node:test';
import assert from 'node:assert/strict';
import { BADGE_COLORS, BadgeComponent, renderBadge } from '../../src/js/common/components/badge.js';
import { fsBadge } from '../../src/js/admin/modules/ui-helpers.js';

test('badge renderers share a plain-text safe contract', () => {
    assert.equal(fsBadge, renderBadge);
    assert.equal(renderBadge('A & B < C', 'blue'), '<span class="fs-badge is-blue">A &amp; B &lt; C</span>');
    assert.equal(renderBadge('x', 'red" onclick="bad()'), '<span class="fs-badge is-gray">x</span>');
    for (const color of BADGE_COLORS) assert.match(renderBadge('0', color), new RegExp(`is-${color}`));
});

test('changing badge state removes every other variant but preserves custom classes', () => {
    const classes = new Set(['fs-badge', 'is-purple', 'custom']);
    const el = {
        text(value) { this.value = value; return this; },
        removeClass(value) { value.split(' ').forEach(c => classes.delete(c)); return this; },
        addClass(value) { classes.add(value); return this; },
    };
    BadgeComponent.update(el, 'Готово', 'green');
    assert.deepEqual([...classes], ['fs-badge', 'custom', 'is-green']);
    BadgeComponent.update(el, '—', 'invalid');
    assert.deepEqual([...classes], ['fs-badge', 'custom', 'is-gray']);
    assert.equal(el.value, '—');
});
