import test from 'node:test';
import assert from 'node:assert/strict';
import { actionBarHtml, updateActionBar } from '../../src/js/profile/manage/action-bar.js';

test('ActionBar renders only supplied commands with a live selection count and clear action', () => {
    const html = actionBarHtml(3, [{ label: '<Удалить>', danger: true, attrs: 'data-delete' }], 'data-clear');
    assert.match(html, /Выбрано: 3/);
    assert.match(html, /data-visible="1"/);
    assert.match(html, /fs-text-danger/);
    assert.match(html, /&lt;Удалить&gt;/);
    assert.match(html, /data-clear/);
    assert.doesNotMatch(html, /<Удалить>| inert/);
    assert.match(actionBarHtml(0, [], 'data-clear'), /data-visible="0".* inert/);
});

test('selection zero hides the shared ActionBar from pointer and keyboard interaction', () => {
    const count = {};
    const bar = { dataset: {}, querySelector: () => count };
    updateActionBar(bar, 2);
    assert.equal(bar.inert, false);
    assert.equal(count.textContent, 'Выбрано: 2');
    updateActionBar(bar, 0);
    assert.equal(bar.inert, true);
    assert.equal(bar.dataset.visible, '0');
});
