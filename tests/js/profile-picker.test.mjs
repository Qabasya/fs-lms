import assert from 'node:assert/strict';
import test from 'node:test';

import { installCtxMenu } from './ctx-menu-stub.mjs';

/* Пикеры кабинета (picker.js): единый вид выбора из списка и порядок пунктов. */

globalThis.window = { fsProfile: { groups: [], avatars: {} } };
const { groupPickerBtnHtml, openGroupPicker, openOptionPicker, optionPickerBtnHtml, fieldPickerHtml, setFieldPickerOptions, initFieldPickers } = await import('../../src/js/profile/picker.js');

const anchor = { getBoundingClientRect: () => ({ left: 10, right: 210, top: 10, bottom: 40, width: 200 }) };
const groups = [
    { id: 1, name: 'КОГЭ-1', subject: 'Информатика', subject_key: 'inf' },
    { id: 2, name: 'КОГЭ-2', subject: 'Информатика', subject_key: 'inf' },
];

test('невыбранная группа показывается без чипа и лишнего разделителя', () => {
    const empty = groupPickerBtnHtml({ id: 0, name: 'Выберите группу', subject: '' }, 'group');
    assert.doesNotMatch(empty, /kp-chip|chip-c0/);
    assert.match(empty, /<span class="kp-txt">Выберите группу<\/span>/);
    const selected = groupPickerBtnHtml(groups[0], 'group');
    assert.match(selected, /kp-chip/);
    assert.match(selected, /<span class="kp-txt">КОГЭ-1<\/span>/);
    assert.doesNotMatch(selected, / · Информатика/);
});

test('общая группа доступна в списке преподавателя', () => {
    const menu = installCtxMenu();
    openGroupPicker(anchor, [...groups, { id: 3, name: 'Общая', subject: 'Информатика', is_shared: true }], 0, () => {});
    assert.deepEqual(menu.values(), ['1', '2', '3']);
});

test('«Все группы» с first: true стоит самым первым пунктом, группы идут следом', () => {
    const menu = installCtxMenu();

    openGroupPicker(anchor, groups, 0, () => {}, [{ v: '0', label: 'Все группы', chip: '∀', first: true }]);

    assert.deepEqual(menu.values(), ['0', '1', '2']);
    assert.equal(menu.labels()[0], 'Все группы');
    assert.deepEqual(menu.active(), ['0'], 'выбранный пункт отмечен');
});

test('служебный пункт без first остаётся в конце списка (КТП: «Индивидуальные занятия»)', () => {
    const menu = installCtxMenu();

    openGroupPicker(anchor, groups, 1, () => {}, [{ v: '-1', label: 'Индивидуальные занятия', chip: 'Инд' }]);

    assert.deepEqual(menu.values(), ['1', '2', '-1']);
});

test('выбор группы зовёт onPick с числом, текущая группа — не зовёт', () => {
    const menu = installCtxMenu();
    const picked = [];

    openGroupPicker(anchor, groups, 1, (id) => picked.push(id), [{ v: '0', label: 'Все группы', chip: '∀', first: true }]);
    menu.pick('1');
    menu.pick('2');
    menu.pick('0');

    assert.deepEqual(picked, [2, 0]);
});

test('выбор из списка значений: пустое значение — полноценный пункт, onPick только при смене', () => {
    const menu = installCtxMenu();
    const picked = [];
    const options = [{ value: '', label: 'Все типы работ' }, { value: 'practice', label: 'Практика' }];

    openOptionPicker(anchor, options, '', (value) => picked.push(value));

    assert.deepEqual(menu.values(), ['', 'practice']);
    assert.deepEqual(menu.active(), [''], 'текущее значение отмечено');
    menu.pick('');
    menu.pick('practice');
    assert.deepEqual(picked, ['practice']);
});

test('кнопка выбора из списка — тот же kp-btn, что у группы, с подписью и названием для скринридера', () => {
    const html = optionPickerBtnHtml('Все <типы>', 'wkTypeBtn', 'Тип работы');

    assert.match(html, /<button type="button" class="kp-btn" id="wkTypeBtn" aria-label="Тип работы" aria-haspopup="listbox" aria-expanded="false">/);
    assert.match(html, /<span class="kp-txt">Все &lt;типы&gt;<\/span>/);
    assert.match(html, /kp-caret/);
});

test('без якоря меню не открывается', () => {
    const menu = installCtxMenu();

    openOptionPicker(null, [{ value: 'a', label: 'A' }], '', () => {});

    assert.equal(menu.isOpen(), false);
});

test('самостоятельный курс обозначен отдельно и сохраняет настоящий ID группы для отчётов', () => {
    const menu = installCtxMenu();
    const picked = [];
    openGroupPicker(anchor, [...groups, { id: 8, name: 'Python', subject_key: 'inf', self_paced_course_id: 77 }], 1, id => picked.push(id));
    assert.deepEqual(menu.labels(), ['КОГЭ-1', 'КОГЭ-2', 'Курс: Python']);
    menu.pick('8');
    assert.deepEqual(picked, [8]);
});

test('пикер формы сохраняет выбранное значение, экранирует подписи и поддерживает disabled', () => {
    const html = fieldPickerHtml([{ value: 0, label: 'Все' }, { value: 42, label: 'Курс "А" <B>' }], 42, 'id="course" disabled');
    assert.match(html, /class="kp-btn kp-field-picker /);
    assert.match(html, /value="42" id="course" disabled/);
    assert.match(html, /Курс &quot;А&quot; &lt;B&gt;<\/span>/);
    assert.doesNotMatch(html, /<select\b/);
});

test('обновление списков сохраняет значение и подпись, включая пустой вариант', () => {
    const label = { textContent: '' };
    const btn = { dataset: {}, value: '', querySelector: () => label };
    const options = [{ value: '', label: 'Все сеансы' }, { value: 2, label: 'Сеанс 2' }];
    setFieldPickerOptions(btn, options, 2);
    assert.equal(btn.value, '2');
    assert.equal(label.textContent, 'Сеанс 2');
    assert.deepEqual(JSON.parse(btn.dataset.fieldPicker), [{ value: '', label: 'Все сеансы' }, { value: '2', label: 'Сеанс 2' }]);
    setFieldPickerOptions(btn, options, 99);
    assert.equal(btn.value, '');
    assert.equal(label.textContent, 'Все сеансы');
});

test('выбор из пикера формы отправляет change только при смене; устаревшие и заблокированные списки игнорируются', () => {
    const menu = installCtxMenu();
    const handlers = {};
    document.addEventListener = (name, cb) => { handlers[name] = cb; };
    const changes = [];
    const label = { textContent: '' };
    const btn = {
        ...anchor, dataset: {}, value: '', isConnected: true, disabled: false,
        querySelector: () => label, setAttribute() {}, removeAttribute() {}, focus() {},
        dispatchEvent: event => { changes.push([event.type, btn.value]); },
    };
    const click = () => handlers.click({ target: { closest: () => btn } });
    const options = [{ value: '', label: 'Все' }, { value: 2, label: 'Второй' }];
    setFieldPickerOptions(btn, options);
    initFieldPickers();
    click();
    menu.pick('');
    assert.deepEqual(changes, []);
    click();
    menu.pick('2');
    assert.deepEqual(changes, [['change', '2']]);
    assert.equal(label.textContent, 'Второй');
    click();
    setFieldPickerOptions(btn, [{ value: '3', label: 'Третий' }]);
    menu.pick('');
    assert.equal(btn.value, '3');
    btn.disabled = true;
    click();
    assert.equal(menu.isOpen(), false);
    assert.equal(changes.length, 1);
});

test('повторное подключение пикеров и демонтаж не дублируют обработчики', () => {
    const bindings = new Set();
    const root = {
        addEventListener(type, handler) { bindings.add(handler); },
        removeEventListener(type, handler) { bindings.delete(handler); },
    };
    const cleanup = initFieldPickers(root);
    for (let i = 0; i < 5; i++) assert.equal(initFieldPickers(root), cleanup);
    assert.equal(bindings.size, 2);
    cleanup();
    assert.equal(bindings.size, 0);
    const next = initFieldPickers(root);
    cleanup();
    assert.equal(bindings.size, 2);
    next();
    assert.equal(bindings.size, 0);
});

test('общая кнопка экранирует подписи и атрибуты, пустой ростер не показывает стрелку', async () => {
    const { studentPickerBtnHtml, pickerButtonHtml } = await import('../../src/js/profile/picker.js');
    const empty = studentPickerBtnHtml(null, [], 'student');
    assert.match(empty, /id="student"[^>]* disabled/);
    assert.doesNotMatch(empty, /kp-caret/);
    const title = 'Длинное название '.repeat(20) + '<А & Б>';
    const html = pickerButtonHtml(title, { id: 'test" onclick="bad', ariaLabel: '"Выбор"' });
    assert.match(html, /&lt;А &amp; Б&gt;/);
    assert.match(html, /aria-label="&quot;Выбор&quot;"/);
    assert.doesNotMatch(html, / onclick="bad/);
});

test('загрузка поля учитывает последний запрос, повтор после ошибки и демонтаж', async () => {
    const { beginFieldPickerLoad } = await import('../../src/js/profile/picker.js');
    const label = {};
    const attrs = new Map();
    const button = {
        disabled: false, isConnected: true, dataset: {},
        querySelector: () => label,
        setAttribute: (key, value) => attrs.set(key, value),
        removeAttribute: key => attrs.delete(key),
    };
    const handlers = {};
    const cleanup = initFieldPickers({
        addEventListener(name, fn) { handlers[name] = fn; },
        removeEventListener(name) { delete handlers[name]; },
    });
    let finish;
    const retry = () => { finish = beginFieldPickerLoad(button, retry); };
    const stale = beginFieldPickerLoad(button, retry);
    retry();
    assert.equal(button.disabled, true);
    assert.equal(attrs.get('aria-busy'), 'true');
    finish([], '', 'Ошибка');
    assert.equal(button.disabled, false);
    assert.equal(attrs.get('aria-invalid'), 'true');
    assert.match(label.textContent, /Повторить/);
    handlers.click({ target: { closest: () => button } });
    assert.equal(button.disabled, true);
    finish([{ value: 0, label: 'Без кабинета' }]);
    stale([{ value: 12, label: 'Старый кабинет' }]);
    assert.equal(button.value, '0');
    assert.equal(button.disabled, false);
    assert.equal(attrs.size, 0);
    retry();
    button.isConnected = false;
    finish([{ value: 5, label: 'Удалённое поле' }]);
    assert.notEqual(button.value, '5');
    cleanup();
});

test('стрелка открывает список, Escape возвращает фокус, Enter выбирает один раз', () => {
    const menu = installCtxMenu();
    const attrs = new Map([['aria-haspopup', 'listbox']]);
    const picks = [];
    const button = {
        ...anchor, isConnected: true,
        setAttribute: (key, value) => attrs.set(key, value),
        getAttribute: key => attrs.get(key),
        removeAttribute: key => attrs.delete(key),
        focus() { document.activeElement = this; },
        click() { openOptionPicker(this, [{ value: '1', label: 'А' }, { value: '2', label: 'Б' }], '2', v => picks.push(v)); },
    };
    const handlers = {};
    const cleanup = initFieldPickers({
        addEventListener(name, fn) { handlers[name] = fn; },
        removeEventListener(name) { delete handlers[name]; },
    });
    handlers.keydown({ target: { closest: () => button }, key: 'ArrowDown', preventDefault() {} });
    assert.equal(attrs.get('aria-expanded'), 'true');
    assert.equal(document.activeElement.dataset.v, '2');
    menu.key('Home');
    assert.equal(document.activeElement.dataset.v, '1');
    menu.key('Escape');
    assert.equal(document.activeElement, button);
    assert.equal(attrs.get('aria-expanded'), 'false');
    assert.equal(attrs.has('aria-controls'), false);
    assert.deepEqual(picks, []);
    button.click();
    menu.key('ArrowUp');
    menu.key('Enter');
    assert.deepEqual(picks, ['1']);
    assert.equal(document.activeElement, button);
    cleanup();
});
