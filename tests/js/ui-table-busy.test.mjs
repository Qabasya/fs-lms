import assert from 'node:assert/strict';
import test from 'node:test';
import { tableHtml } from '../../src/js/common/components/table.js';
import { beginBusy } from '../../src/js/common/components/busy.js';

test('table columns define headers, row headers and empty colspan; text and attribute values are escaped', () => {
    const columns = [{ key: 'name', label: '<Имя>', rowHeader: true }, { key: 'count', label: 'Число' },
        { label: 'Состояние', attrs: { 'data-state': '', onclick: 'bad()' }, render: () => '<strong>Готово</strong>' }];
    const options = { label: '"Список"', columns, rows: [{ name: '<script>', count: 0 }], rowAttrs: () => ({ 'data-id': '"123', onclick: 'bad()' }) };
    const html = tableHtml(options);
    assert.match(html, /aria-label="&quot;Список&quot;"/);
    assert.match(html, /<th scope="col">&lt;Имя&gt;<\/th>/);
    assert.match(html, /<tr data-id="&quot;123"><th scope="row">&lt;script&gt;<\/th><td>0<\/td><td data-state=""><strong>Готово<\/strong><\/td>/);
    assert.doesNotMatch(html, /onclick/);
    assert.match(tableHtml({ ...options, columns: columns.slice(0, 2), rows: [], empty: '<Пусто>' }), /colspan="2">&lt;Пусто&gt;/);
});

test('action columns have the same semantic class on header and cells, including empty tables', () => {
    const options = { label: 'Справочник', columns: [{ label: 'Название', key: 'name' },
        { label: 'Действия', actions: true, render: () => '<button>Изменить</button>' }], rows: [{ name: 'Кабинет' }] };
    assert.match(tableHtml(options), /<th scope="col" class="column-actions">Действия<\/th>/);
    assert.match(tableHtml(options), /<td class="column-actions"><button>Изменить<\/button><\/td>/);
    assert.match(tableHtml({ ...options, rows: [] }), /<th scope="col" class="column-actions">Действия<\/th>/);
    assert.match(tableHtml({ ...options, rows: [] }), /colspan="2"/);
});

test('busy lock preserves disabled/inert states, rejects duplicate start and supports independent surfaces', () => {
    const surface = () => ({ setAttribute(key, value) { this[key] = value; }, removeAttribute(key) { delete this[key]; } });
    const first = surface(), second = surface();
    const enabled = { disabled: false }, disabled = { disabled: true }, fields = { inert: false }, inert = { inert: true };
    const release = beginBusy(first, { controls: [enabled, disabled], inert: [fields, inert] });
    assert.equal(first['aria-busy'], 'true');
    assert.equal(enabled.disabled, true);
    assert.equal(fields.inert, true);
    assert.equal(beginBusy(first), null);
    const releaseSecond = beginBusy(second);
    release();
    assert.equal(enabled.disabled, false);
    assert.equal(disabled.disabled, true);
    assert.equal(fields.inert, false);
    assert.equal(inert.inert, true);
    assert.equal(first['aria-busy'], undefined);
    assert.equal(second['aria-busy'], 'true');
    const again = beginBusy(first);
    release();
    assert.equal(first['aria-busy'], 'true');
    again();
    releaseSecond();
});
