/* Пикер направления/группы/ученика (kp-btn с чипом + контекстное меню) — общий
   паттерн T12.8, используется в журнале, КТП и сводке. Раньше разметка и меню
   были продублированы в каждом экране. Любой другой выбор из списка — тот же вид:
   optionPickerBtnHtml + openOptionPicker (без чипа). Родной select в кабинете не нужен. */

import { esc, shortName, chipBg, chipHtml, avatarUrl, groupSubjectKey, openCtxMenu, openCtxMenuRaw, closeCtxMenu } from './utils.js';
import { icoCaret } from '../common/icons.js';

const CARET = icoCaret(12, 'kp-caret');

/** Shared trigger. Only trusted renderers supply chip and attrs, the label is plain text. */
export function pickerButtonHtml(label, { id, chip = '', ariaLabel = '', disabled = false, className = '', attrs = '', popup = 'listbox' } = {}) {
    const classes = className ? 'kp-btn ' + className : 'kp-btn';
    const attributes = [
        id && `id="${esc(id)}"`,
        ariaLabel && `aria-label="${esc(ariaLabel)}"`,
        `aria-haspopup="${esc(popup)}" aria-expanded="false"`,
        disabled && 'disabled',
        attrs,
    ].filter(Boolean).join(' ');
    return `<button type="button" class="${esc(classes)}" ${attributes}>
        ${chip}<span class="kp-txt">${esc(label)}</span>
        ${disabled ? '' : CARET}
    </button>`;
}

/** Цвет чипа группы: по её предмету; группы вне сайдбара (офис) — по subject_key из ответа. */
function groupChipBg(group) {
    return chipBg(group.subject_key || groupSubjectKey(group.id));
}

/** Кнопка выбора направления (предмета): чип цвета предмета + название. */
export function subjectPickerBtnHtml(subject, btnId) {
    return pickerButtonHtml(subject.name, { id: btnId, chip: chipHtml('kp-chip', subject.key, subject.name) });
}

/** Меню выбора направления; onPick получает ключ предмета (только при смене). */
export function openSubjectPicker(anchor, subjects, currentKey, onPick) {
    if (!anchor) return;
    openCtxMenu(
        anchor,
        subjects.map(s => ({
            v: s.key,
            label: s.name,
            active: s.key === currentKey,
            swatchClass: chipBg(s.key),
            swatchImg: avatarUrl(s.key),
            chip: shortName(s.name),
        })),
        v => { if (v !== currentKey) onPick(v); }
    );
}

/** Кнопка выбора группы (чип с цветом группы и название). */
export function groupPickerBtnHtml(group, btnId) {
    const chip = Number(group.id) ? chipHtml('kp-chip', group.subject_key || groupSubjectKey(group.id), group.name, group.id, group.avatar) : '';
    return pickerButtonHtml(group.name, { id: btnId, chip });
}

/**
 * Кнопка выбора из короткого списка значений (тип работы, статус, кабинет…): тот же `kp-btn`,
 * что у выбора группы, но без чипа. Родной select в кабинете не используется (src/js/CLAUDE.md).
 *
 * @param {string} text      Подпись выбранного значения
 * @param {string} btnId     id кнопки (по нему экран вешает клик)
 * @param {string} [ariaLabel] Название выбора для скринридера («Тип работы»)
 */
export function optionPickerBtnHtml(text, btnId, ariaLabel = '') {
    return pickerButtonHtml(text, { id: btnId, ariaLabel });
}

/**
 * Меню выбора из списка значений под якорем; onPick получает `value` (только при смене).
 * Пустая строка — полноценное значение («Все типы»).
 *
 * @param {HTMLElement}                          anchor
 * @param {Array<{value: string, label: string}>} options
 * @param {string}                               currentValue
 * @param {(value: string) => void}              onPick
 */
export function openOptionPicker(anchor, options, currentValue, onPick, opts = {}) {
    if (!anchor) return;
    openCtxMenu(
        anchor,
        options.map(o => ({ v: o.value, label: o.label, active: o.value === currentValue })),
        v => { if (v !== currentValue) onPick(v); },
        opts
    );
}

/** Checkbox popover. Selection is reported on close as string values in option order. */
export function openMultiPicker(anchor, options, selected, onPick, opts = {}) {
    if (!anchor || anchor.disabled || retryPickerLoad(anchor) || !options.length) return;
    const chosen = new Set(Array.from(selected, String));
    const row = (label, attrs) => `<label class="ctx-item ctx-item--multi"><span class="ctx-lbl">${esc(label)}</span><input type="checkbox" ${attrs}></label>`;
    const html = row('Все', 'data-multi-all') + options.map(({ value, label }) =>
        row(label, `data-multi-option value="${esc(value)}" ${chosen.has(String(value)) ? 'checked' : ''}`)
    ).join('');

    const menu = openCtxMenuRaw(html, anchor, () => {
        menu.removeEventListener('change', change);
        menu.removeEventListener('keydown', keydown);
        menu.removeAttribute('role');
        menu.removeAttribute('aria-label');
        anchor.removeAttribute('aria-controls');
        anchor.setAttribute('aria-expanded', 'false');
        if (!anchor.isConnected) return;
        if (menu.contains(document.activeElement)) anchor.focus();
        onPick(checks.filter(check => check.checked).map(check => check.value));
    }, { scroll: options.length > 12, ...opts });
    if (!menu) return;

    const all = menu.querySelector('[data-multi-all]');
    const checks = [...menu.querySelectorAll('[data-multi-option]')];
    const syncAll = () => {
        all.checked = checks.every(check => check.checked);
        all.indeterminate = !all.checked && checks.some(check => check.checked);
    };
    const change = e => {
        if (e.target === all) checks.forEach(check => { check.checked = all.checked; });
        syncAll();
    };
    const keydown = e => {
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            closeCtxMenu();
        } else if (e.key === 'Tab' && e.target === (e.shiftKey ? all : checks.at(-1))) {
            closeCtxMenu();
        }
    };
    menu.setAttribute('role', 'dialog');
    menu.setAttribute('aria-label', anchor.getAttribute('aria-label') || anchor.textContent.trim());
    anchor.setAttribute('aria-controls', 'profCtxMenu');
    anchor.setAttribute('aria-expanded', 'true');
    menu.addEventListener('change', change);
    menu.addEventListener('keydown', keydown);
    syncAll();
    all.focus();
}

/** Кнопка выбора ученика; без ростера — задизейблена. */
export function studentPickerBtnHtml(student, roster, btnId) {
    const hasRoster = roster && roster.length;
    return pickerButtonHtml(student ? student.name : '— нет активных учеников —', { id: btnId, disabled: !hasRoster });
}

/**
 * Меню выбора группы под якорем; onPick получает числовой id (только при смене).
 * extra — доп. псевдо-пункты; каждый: {v, label, swatch, chip, first?}. По умолчанию добавляются
 * в конец списка (НБ-9: «Индивидуальные занятия», sentinel-id -1); с `first: true` встают в самое
 * начало — так стоит «Все группы» (фильтр «Работ»): сначала «все», потом конкретные группы.
 */
export function openGroupPicker(anchor, groups, currentId, onPick, extra = []) {
    if (!anchor) return;
    const items = groups.map(g => ({
        v: String(g.id),
        label: g.self_paced_course_id ? `Курс: ${g.name}` : g.name,
        active: g.id === currentId,
        swatchClass: groupChipBg(g),
        swatchImg: avatarUrl(g.subject_key || groupSubjectKey(g.id), g.id, g.avatar),
        chip: shortName(g.name),
    }));
    const extraItem = e => {
        const { first, ...item } = e;
        return { ...item, active: String(e.v) === String(currentId) };
    };
    items.unshift(...extra.filter(e => e.first).map(extraItem));
    items.push(...extra.filter(e => !e.first).map(extraItem));
    openCtxMenu(
        anchor,
        items,
        v => {
            const id = parseInt(v, 10);
            if (id !== currentId) onPick(id);
        }
    );
}

/** Меню выбора ученика из ростера; onPick получает person_id (только при смене). */
export function openStudentPicker(anchor, roster, currentId, onPick) {
    if (!anchor || !roster.length) return;
    openCtxMenu(
        anchor,
        roster.map(s => ({
            v: String(s.person_id),
            label: s.name,
            active: s.person_id === currentId,
        })),
        v => {
            const id = parseInt(v, 10);
            if (id !== currentId) onPick(id);
        }
    );
}

/** Picker with a form-like value and change event, including dynamically loaded options. */
function fieldPickerModel(options, value) {
    const items = options.map(o => ({ value: String(o.value), label: String(o.label) }));
    const current = items.find(o => o.value === String(value)) || items[0] || { value: '', label: '—' };
    return { items, current };
}

/** attrs contains only caller-controlled markup (id, name, data-* and aria-label). */
export function fieldPickerHtml(options, value, attrs = '', className = '') {
    const { items, current } = fieldPickerModel(options, value);
    return pickerButtonHtml(current.label, {
        className: `kp-field-picker ${className}`,
        attrs: `data-field-picker="${esc(JSON.stringify(items))}" value="${esc(current.value)}" ${attrs}`,
    });
}

/** Refresh options without emitting change, just as replacing a native list did. */
export function setFieldPickerOptions(button, options, value) {
    const { items, current } = fieldPickerModel(options, value);
    button.dataset.fieldPicker = JSON.stringify(items);
    button.value = current.value;
    button.querySelector('.kp-txt').textContent = current.label;
}

const pendingLoads = new WeakMap();

/** The last connected request owns the trigger state. Call finish(label, error) before applying data. */
export function beginPickerLoad(button, retry) {
    const previous = pendingLoads.get(button);
    const request = { disabled: previous?.disabled ?? button.disabled };
    pendingLoads.set(button, request);
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.removeAttribute('aria-invalid');
    button.removeAttribute('aria-description');
    const text = button.querySelector('.kp-txt');
    text.textContent = 'Загрузка…';
    return (label, error = '') => {
        if (pendingLoads.get(button) !== request || !button.isConnected || request.retry) return false;
        button.removeAttribute('aria-busy');
        button.disabled = request.disabled;
        if (error) {
            request.retry = retry;
            button.setAttribute('aria-invalid', 'true');
            button.setAttribute('aria-description', error + '. Нажмите, чтобы повторить');
            text.textContent = error + ' · Повторить';
            return false;
        }
        pendingLoads.delete(button);
        text.textContent = label;
        return true;
    };
}

function retryPickerLoad(button) {
    const retry = pendingLoads.get(button)?.retry;
    retry?.();
    return Boolean(retry);
}

/** Load the options and value of a single-choice field. */
export function beginFieldPickerLoad(button, retry) {
    setFieldPickerOptions(button, [{ value: '', label: 'Загрузка…' }]);
    const finish = beginPickerLoad(button, retry);
    return (options, value, error = '') => {
        if (finish('', error)) setFieldPickerOptions(button, options, value);
    };
}

const fieldPickerBindings = new WeakMap();

/** One delegated handler covers rerendered screens and dynamically opened forms. */
export function initFieldPickers(root = document) {
    if (fieldPickerBindings.has(root)) return fieldPickerBindings.get(root);
    const open = button => {
        if (!button || button.disabled || retryPickerLoad(button)) return;
        const serialized = button.dataset.fieldPicker;
        const options = JSON.parse(serialized);
        if (!options.length) return;
        openOptionPicker(button, options, button.value, value => {
            if (!button.isConnected || button.disabled || button.dataset.fieldPicker !== serialized) return;
            button.value = value;
            button.querySelector('.kp-txt').textContent = options.find(o => o.value === value).label;
            button.dispatchEvent(new Event('change', { bubbles: true }));
        }, { keyboard: true });
    };
    const findButton = event => event.target.closest?.('button[data-field-picker]');
    const click = event => open(findButton(event));
    const keydown = event => {
        if (event.defaultPrevented || !['ArrowDown', 'ArrowUp'].includes(event.key)) return;
        const button = event.target.closest?.('button.kp-btn[aria-haspopup]');
        if (!button || button.disabled || button.getAttribute('aria-expanded') === 'true') return;
        event.preventDefault();
        button.click();
    };
    root.addEventListener('click', click);
    root.addEventListener('keydown', keydown);
    const destroy = () => {
        if (fieldPickerBindings.get(root) !== destroy) return;
        root.removeEventListener('click', click);
        root.removeEventListener('keydown', keydown);
        fieldPickerBindings.delete(root);
    };
    fieldPickerBindings.set(root, destroy);
    return destroy;
}
