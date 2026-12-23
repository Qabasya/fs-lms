import test from 'node:test';
import assert from 'node:assert/strict';
import { tableHtml } from '../../src/js/common/components/table.js';
import { selectPickerModel } from '../../src/js/profile/manage/legacy-select-picker.js';
import { wrapLegacyTables } from '../../src/js/profile/manage/table.js';

test('table columns identify checkbox, ID and date on both header and body', () => {
    const html = tableHtml({ label: 'Таблица', columns: [{ label: 'Выбор', key: 'id', selection: true }, { label: 'ID', key: 'id', identifier: true }, { label: 'Дата', key: 'date', date: true }], rows: [{ id: 12345678, date: '22.12.2026 15:00:00' }] });
    for (const cls of ['check-column', 'column-identifier', 'column-date']) assert.equal(html.match(new RegExp(`class="${cls}"`, 'g')).length, 2);
    assert.match(html, /class="column-identifier">12345678/);
});

test('legacy application table drops WP widths while other tables retain meaningful widths', t => {
    const old = globalThis.document;
    t.after(() => { globalThis.document = old; });
    const cell = (textContent, cls) => { const classes = new Set(cls); return { textContent, classList: Object.assign(classes, { remove: key => classes.delete(key), contains: key => classes.has(key) }) }; };
    const cells = [cell('ФИО', ['tw-15', 'column-title']), cell('Действия', ['tw-7'])];
    const wrapper = { setAttribute() {}, append(table) { this.table = table; } };
    globalThis.document = { createElement: () => wrapper };
    const table = { dataset: {}, querySelectorAll: () => cells, before(el) { assert.equal(el, wrapper); } };
    const surface = { querySelectorAll: () => [table] };
    wrapLegacyTables(surface, 'Ученики', 'tab-2');
    assert.ok(cells[0].classList.has('tw-15'));
    assert.ok(cells[1].classList.has('column-actions'));
    assert.ok(!cells[1].classList.has('tw-7'));
    wrapLegacyTables(surface, 'Заявки', 'tab-1');
    assert.ok(!cells[0].classList.has('tw-15'));
    assert.ok(cells[0].classList.has('column-title'));
    assert.equal(table.dataset.directoryKind, 'tab-1');
    assert.equal(wrapper.table, table);
});

test('select bridge respects disabled choices, selected legacy values and readonly state', () => {
    const disabledGroup = { tagName: 'OPTGROUP', disabled: true };
    const options = [
        { value: '1', textContent: '  Кабинет 1 ', disabled: false },
        { value: '2', textContent: 'Старый кабинет', disabled: true },
        { value: '3', textContent: 'Другой кабинет', disabled: false, parentElement: disabledGroup },
    ];
    const select = { value: '2', options, selectedOptions: [options[1]], disabled: true };
    assert.deepEqual(selectPickerModel(select), { options: [{ value: '1', label: 'Кабинет 1' }], value: '2', label: 'Старый кабинет', disabled: true });
});
