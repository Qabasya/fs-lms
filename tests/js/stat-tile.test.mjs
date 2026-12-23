import test from 'node:test';
import assert from 'node:assert/strict';
import { renderStatTile } from '../../src/js/profile/components/stat-tile.js';
import { homeTile } from '../../src/js/profile/home-customization.js';

test('общая плитка показателя сохраняет ссылку, иконку и оформление без тогла', () => {
    const html = homeTile('Мои работы', 12, 'primary', 'book', '/profile/?screen=works', { note: 'Текст', urgent: true });
    assert.match(html, /<a class="prof-stat-tile is-link is-urgent"/);
    assert.match(html, /st-ico--primary/);
    assert.match(html, /class="st-val">12/);
    assert.match(html, /class="st-delta">Текст/);
    assert.doesNotMatch(html, /fs-toggle/);
});

test('та же плитка с тоглом не вкладывает интерактивный элемент в ссылку и экранирует данные', () => {
    const html = renderStatTile({ label: '<Модуль>', value: 'Включён', href: '/other',
        toggle: { id: 'm', label: '<Модуль>', checked: true, disabled: true } });
    assert.match(html, /<div class="prof-stat-tile prof-stat-tile--toggle"/);
    assert.match(html, /class="fs-toggle is-readonly"/);
    assert.match(html, /role="switch".*aria-label="&lt;Модуль&gt;".*checked disabled/);
    assert.match(html, /<label class="fs-toggle-switch" for="m">/);
    assert.doesNotMatch(html, /<a |<Модуль>/);
});
