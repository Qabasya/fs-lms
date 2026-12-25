import { fieldPickerHtml, openMultiPicker } from '../picker.js';
/* ══════════════════════════════════════════════════════════════════════
   «Управление ссылками» (этап 4.6): источники приглашений проведения — школа, класс, преподаватель — и их ссылки.
   Панель справа, открывается из «Настроек проведения» при включённой записи гостей по ссылкам школ.

   Одна строка = один источник: школа и число записанных, под ней ФИО (правится на месте) и скидка; справа «Скопировать»,
   выбор сеансов и меню «⋯» (перевыпустить, удалить запись). Аккордеона нет.

   Адрес ссылки приходит с сервера (хранится зашифрованным), поэтому «Скопировать» работает и после закрытия панели;
   у ссылки, выпущенной до хранения ключа, адрес пуст — её нужно перевыпустить.
   Класс определяется направлением основного варианта проведения и показывается текстом: выбрать его нельзя.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, toast, openCtxMenuRaw, closeCtxMenu, openGradePopDrawer, closeGradePop } from '../utils.js';
import { disabledReasonHtml } from './exam-row-filters.js';
import { sessionPickerLabel } from './exam-common.js';
import { confirmPopover } from '../../common/components/popconfirm.js';
import { copyToClipboard } from '../../common/utils.js';
import { icoCopy, icoX, icoCaret, icoCheck, icoActionMore, icoActionEdit } from '../../common/icons.js';
import { exactSchool, schoolKeyOf } from '../../common/school-suggest.js';
import { initSchoolSuggest } from '../../frontend/services/school-suggest.js';

/** Последствия перевыпуска — дословно из SPEC §6: человек должен понять, что произойдёт со старой ссылкой. */
export const REISSUE_TEXT = 'Старая ссылка перестанет работать сразу, уже открытые по ней формы потеряют доступ; '
    + 'оплаченные записи и действующие брони сохраняются; новую ссылку нужно отправить школе заново.';

/** Класс по направлению основного варианта: ЕГЭ — 11, ОГЭ — 9; без варианта направления нет. */
export function gradeOfDirection(direction) {
    return 'ege' === direction ? 11 : ('oge' === direction ? 9 : 0);
}

/** Допустимые скидки по ссылке (зеркало `ExamSourceDTO::DISCOUNT_STEPS`): 0 — полная цена, 100 — без оплаты. */
const DISCOUNT_STEPS = [0, 25, 50, 75, 100];

/** Подпись пункта скидки в списке выбора. */
function discountLabel(percent) {
    if (100 === percent) { return '100% — бесплатно'; }
    return 0 === percent ? 'Без скидки' : `Скидка ${percent}%`;
}

/** Плашка скидки в строке источника; у полной цены её нет. */
function discountChipHtml(percent) {
    const p = Number(percent) || 0;
    if (p <= 0) { return ''; }
    return `<span class="es-free">${100 === p ? 'без оплаты' : `скидка ${p}%`}</span>`;
}

/** Сеансы, на которые вообще можно записать: отменённые в выбор не попадают. */
function selectableSessions(sessions) {
    return (sessions || []).filter(s => 'cancelled' !== s.status);
}

/** Подпись кнопки выбора сеансов: «Все сеансы» или число отмеченных (только существующих). */
export function sessionsLabel(source, sessions) {
    const known = new Set(selectableSessions(sessions).map(s => Number(s.id)));
    const n = (source.session_ids || []).filter(id => known.has(Number(id))).length;
    return n ? `Сеансы: ${n}` : 'Все сеансы';
}

/**
 * Строка источника.
 *
 * @param {{id:number, school_name:string, teacher_name:string, grade:number, is_active:boolean, discount_percent?:number, has_link:boolean, url?:string, active_holds:number, registered?:number, session_ids?:number[]}} source
 * @param {Array<{id:number, status:string}>} [sessions] сеансы проведения (для подписи выбора сеансов)
 */
export function sourceRowHtml(source, sessions = []) {
    const copyReason = !source.has_link ? 'Ссылка создаётся…' : (!source.url ? 'Адрес этой ссылки не сохранён — перевыпустите её' : '');
    const link = source.has_link
        ? `<button type="button" class="prof-btn prof-btn-sm prof-btn-primary es-copy" data-src="copy" data-tooltip="Скопировать ссылку" data-tooltip-placement="anchor" ${source.url ? '' : 'disabled'}>${icoCopy(13)}<span>Скопировать</span></button>`
        : `<button type="button" class="prof-btn prof-btn-sm prof-btn-primary es-copy" data-src="copy" disabled>${icoCopy(13)}<span>Скопировать</span></button>`;
    const registered = Number(source.registered) || 0;

    return `<div class="exam-source${source.is_active ? '' : ' is-off'}" data-id="${source.id}">
        <div class="es-main">
            <div class="es-school">${esc(source.school_name)}${source.is_active ? '' : ' <span class="es-off">отключена</span>'} · <span class="es-count" title="Записано по этой ссылке (действующие записи)">Записано: <b>${registered}</b></span></div>
            <div class="es-teacher"><span class="es-teacher-name">${esc(source.teacher_name)}</span>
                <button type="button" class="es-edit" data-src="edit-teacher" data-tooltip="Изменить ФИО преподавателя" data-tooltip-placement="anchor" aria-label="Изменить ФИО преподавателя">${icoActionEdit(16)}</button>
                ${discountChipHtml(source.discount_percent)}${source.active_holds ? `<span class="es-holds">броней: ${source.active_holds}</span>` : ''}</div>
        </div>
        <div class="es-tools">
            ${disabledReasonHtml(link, copyReason)}
            <button type="button" class="prof-btn prof-btn-sm es-sessions" data-src="sessions" aria-label="Сеансы" aria-haspopup="dialog" aria-expanded="false" data-tooltip="На какие сеансы можно записаться по этой ссылке" data-tooltip-placement="anchor"><span>${esc(sessionsLabel(source, sessions))}</span>${icoCaret(12, 'es-caret')}</button>
            <button type="button" class="prof-icon-ghost" data-src="menu" aria-haspopup="menu" aria-expanded="false" aria-label="Действия со ссылкой" data-tooltip="Действия со ссылкой" data-tooltip-placement="anchor">${icoActionMore(19)}</button>
        </div>
    </div>`;
}

/**
 * Панель «Управление ссылками» поверх страницы. Закрытие крестиком, Esc или подложкой проверяет несохранённый ввод; `onBack` (если задан)
 * вызывается при «← К настройкам», чтобы вернуть форму настроек проведения.
 *
 * @param {{api: Function, event: {id:number, sessions?:Array}, grade: number, onBack?: Function}} o `grade` — 11/9 по направлению основного варианта, 0 — варианта нет.
 */
export function openSourcesDrawer(o) {
    const pop = document.getElementById('profGradePop');
    if (!pop) { return; }

    pop.innerHTML = `<div class="gp-form es-drawer">
        <div class="gp-form-head es-drawer-head">
            ${o.onBack ? '<button type="button" class="prof-btn prof-btn-sm" data-src="back">← К настройкам</button>' : ''}
            <div class="gp-title">Управление ссылками</div>
            <button type="button" class="prof-icon-ghost" data-src="close" aria-label="Закрыть">${icoX(18)}</button>
        </div>
        <div class="es-drawer-body" id="evSources"></div>
    </div>`;
    const body = pop.querySelector('#evSources');
    const close = pop.querySelector('[data-src="close"]');
    let confirming = false;
    const dismiss = async (anchor = close, next = closeGradePop) => {
        if (confirming || body.getAttribute('aria-busy') === 'true') return;
        const dirty = ['#srcSchool', '#srcTeacher', '.es-teacher-input'].some(selector => {
            const field = body.querySelector(selector);
            return field && field.value !== (field.defaultValue || '');
        }) || Number(body.querySelector('#srcDiscount')?.value || 0) !== 0;
        if (dirty) {
            confirming = true;
            try {
                if (!await confirmPopover(anchor, 'Закрыть без сохранения изменений?', 'Не сохранять', { danger: true })) return;
            } finally { confirming = false; }
        }
        if (body.isConnected) next();
    };
    close.addEventListener('click', () => dismiss());
    pop.querySelector('[data-src="back"]')?.addEventListener('click', e => dismiss(e.currentTarget, o.onBack));

    openGradePopDrawer(pop, dismiss, o.anchor);
    close.focus();
    renderSourcesSection(body, o);
}

/**
 * Содержимое панели: открытая запись, список ссылок и форма добавления школы.
 *
 * @param {HTMLElement} container
 * @param {{api: Function, event: {id:number, sessions?:Array}, grade: number}} o
 */
export function renderSourcesSection(container, o) {
    if (!container) { return; }
    const { api, event, grade } = o;
    const sessions = event.sessions || [];
    let sources = [];
    let busy = false;
    const issued = new Set(); // источники, которым ссылку уже пробовали выдать (без повторов при сбое)
    let open = { enabled: false, url: '' }; // открытая запись: гость сам выбирает класс по общему адресу страницы записи

    const draw = () => {
        if (!container.isConnected) return;
        container.innerHTML = `
            <label class="gp-field gp-field--check"><input type="checkbox" data-open="toggle" ${open.enabled ? 'checked' : ''}${grade ? '' : ' disabled'}>
                <span>Гости без ссылки школы выбирают класс на странице записи (отчётов школам по ним нет)</span></label>
            ${open.enabled ? `<div class="es-open"><code>${esc(open.url)}</code> <button type="button" class="prof-btn prof-btn-sm" data-open="copy">Скопировать</button></div>` : ''}
            <div class="gp-title">Ссылки для преподавателей</div>
            <div class="es-list">${sources.length
                ? sources.map(s => sourceRowHtml(s, sessions)).join('')
                : '<div class="es-empty">Ссылок пока нет.</div>'}</div>
            ${grade
                ? `<div class="es-add">
                    <span class="es-school-field"><input type="text" id="srcSchool" placeholder="Школа" maxlength="255" aria-label="Школа" autocomplete="off"></span>
                    <input type="text" id="srcTeacher" placeholder="ФИО преподавателя" maxlength="255" aria-label="ФИО преподавателя">
                    ${fieldPickerHtml(DISCOUNT_STEPS.map(p => ({ value: p, label: discountLabel(p) })), undefined, 'id="srcDiscount" aria-label="Скидка по ссылке" title="Скидка для учеников, пришедших по этой ссылке. 100% — запись без оплаты. Гость видит, что скидка действует из-за ссылки преподавателя"')}
                    <button type="button" class="prof-btn prof-btn-sm prof-btn-primary" data-src="add">Добавить</button>
                </div>`
                : '<div class="es-empty">Выберите основной вариант проведения: от него зависит класс.</div>'}`;
        wire();
    };

    const reload = async () => {
        try {
            const res = await api('getSources', { event_id: event.id });
            if (!container.isConnected) return;
            sources = res.sources || [];
            open = res.public || open;
            // Ссылка создаётся сама: у строки без неё (старые записи) выдаём её здесь, по одному разу за открытие панели.
            // Отозванную раньше ссылку молча не оживляем — её возвращает только осознанный «Перевыпустить» в меню.
            const missing = sources.filter(s => !s.has_link && !s.revoked && !issued.has(s.id));
            if (missing.length) {
                missing.forEach(s => issued.add(s.id));
                await Promise.all(missing.map(s => api('issueSourceLink', { source_id: s.id }).catch(() => null)));
                const again = await api('getSources', { event_id: event.id });
                sources = again.sources || sources;
            }
        } catch (err) {
            container.innerHTML = `<div class="gp-error">${esc(err.message)}</div>`;
            return;
        }
        draw();
    };

    const act = async (fn, okText) => {
        if (busy || !container.isConnected) return;
        busy = true;
        container.setAttribute('aria-busy', 'true');
        try {
            await fn();
            if (okText) { toast(okText); }
            await reload();
        } catch (err) {
            // Не перерисовывать незаписанные поля при ошибке валидации.
            const toggle = container.querySelector('[data-open="toggle"]');
            if (toggle) toggle.checked = open.enabled;
            toast(err.message, 'error');
        } finally { busy = false; container.removeAttribute('aria-busy'); }
    };

    /** Поля школы, которые saveSource требует при любой правке строки (меняется только то, что передано дополнительно). */
    const baseFields = source => ({
        event_id: event.id,
        source_id: source.id,
        version: source.version,
        school_name: source.school_name,
        school_key: source.school_key || '',
        grade: source.grade,
        teacher_name: source.teacher_name,
    });

    /* ФИО преподавателя правится на месте: ссылка и ключ остаются прежними. Enter — сохранить, Esc — отмена. */
    function editTeacher(row, id) {
        const source = sources.find(x => x.id === id);
        const box = row.querySelector('.es-teacher');
        if (!source || !box || box.querySelector('input')) { return; }

        box.classList.add('is-editing');
        box.innerHTML = `<input type="text" class="es-teacher-input" maxlength="255" aria-label="ФИО преподавателя" value="${esc(source.teacher_name)}">
            <button type="button" class="es-icon es-icon--ok" data-src="teacher-save" data-tooltip="Сохранить" data-tooltip-placement="anchor" aria-label="Сохранить">${icoCheck(16)}</button>
            <button type="button" class="es-icon es-icon--no" data-src="teacher-cancel" data-tooltip="Отмена" data-tooltip-placement="anchor" aria-label="Отмена">${icoX(14)}</button>`;
        const input = box.querySelector('input');
        input.focus();
        input.select();

        const save = () => act(() => api('saveSource', { ...baseFields(source), teacher_name: input.value }), 'ФИО преподавателя изменено');
        box.querySelector('[data-src="teacher-save"]').addEventListener('click', save);
        const cancel = () => {
            draw();
            container.querySelector(`.exam-source[data-id="${id}"] [data-src="edit-teacher"]`)?.focus();
        };
        box.querySelector('[data-src="teacher-cancel"]').addEventListener('click', cancel);
        input.addEventListener('keydown', (e) => {
            if ('Enter' === e.key) { e.preventDefault(); save(); }
            if ('Escape' === e.key) { e.preventDefault(); e.stopPropagation(); cancel(); }
        });
    }

    /* Выбор сеансов ссылки: меню как у выбора учеников доп. занятия (prof-ctx-menu): первая строка «Все»,
       у каждого сеанса справа флажок; сохраняется при закрытии. «Все» (или ничего) — доступны все сеансы. */
    function pickSessions(btn, source) {
        const list = selectableSessions(sessions);
        if (!list.length) { toast('Сеансов пока нет', 'error'); return; }

        const chosen = [...new Set((source.session_ids || []).map(Number))].filter(id => list.some(s => Number(s.id) === id));
        const options = list.map(s => ({ value: s.id, label: sessionPickerLabel(s) }));
        openMultiPicker(btn, options, chosen.length ? chosen : options.map(option => option.value), values => {
            const checked = values.map(Number);
            const next = checked.length === list.length ? [] : checked.sort((a, b) => a - b);
            if (next.join(',') === chosen.sort((a, b) => a - b).join(',')) { return; }
            act(() => api('saveSource', { ...baseFields(source), session_ids_set: 1, session_ids: next }), next.length ? 'Сеансы ссылки сохранены' : 'Ограничение сеансов снято');
        }, { alignRight: true });
    }

    /* Меню «⋯»: вниз и влево от кнопки, при нехватке места внизу — вверх и влево. */
    function openRowMenu(btn, source) {
        const id = source.id;
        const blocked = (Number(source.registered) || 0) > 0 || (Number(source.active_holds) || 0) > 0;
        const items = [];
        if (source.has_link || source.revoked) { items.push('<button type="button" class="ctx-item prof-compact-option" role="menuitem" data-act="reissue">Перевыпустить ссылку</button>'); }
        if (!source.is_active) { items.push('<button type="button" class="ctx-item prof-compact-option" role="menuitem" data-act="enable">Включить ссылку</button>'); }
        items.push(blocked
            ? '<button type="button" class="ctx-item prof-compact-option is-disabled" role="menuitem" aria-disabled="true" data-act="blocked" data-tooltip="По ссылке есть записи — удалить её нельзя">Удалить запись</button>'
            : '<button type="button" class="ctx-item prof-compact-option danger" role="menuitem" data-act="delete">Удалить запись</button>');
        const menu = openCtxMenuRaw(items.join(''), btn, () => {
            btn.setAttribute('aria-expanded', 'false');
            menu.removeAttribute('role');
            menu.removeAttribute('aria-label');
            if (btn.isConnected && menu.contains(document.activeElement)) btn.focus();
        }, { alignRight: true, flip: true });
        if (!menu) return;
        btn.setAttribute('aria-expanded', 'true');
        menu.setAttribute('role', 'menu');
        menu.setAttribute('aria-label', 'Действия со ссылкой');
        const choices = [...menu.querySelectorAll('button')];
        choices.forEach((choice, index) => {
            choice.tabIndex = -1;
            choice.addEventListener('keydown', e => {
                if (e.key === 'Tab') { closeCtxMenu(); return; }
                const next = { ArrowDown: (index + 1) % choices.length, ArrowUp: (index + choices.length - 1) % choices.length, Home: 0, End: choices.length - 1 }[e.key];
                if (next === undefined) return;
                e.preventDefault();
                choices[next].focus();
            });
        });
        choices[0]?.focus();

        const bind = (name, handler) => {
            document.querySelector(`#profCtxMenu [data-act="${name}"]`)?.addEventListener('click', () => { closeCtxMenu(); handler(); });
        };
        bind('reissue', async () => {
            if (!await confirmPopover(btn, REISSUE_TEXT, 'Перевыпустить')) { return; }
            await act(async () => { await api('reissueSourceLink', { source_id: id }); }, 'Ссылка перевыпущена');
        });
        bind('enable', () => act(() => api('toggleSource', { source_id: id, active: 1 }), 'Ссылка включена'));
        bind('delete', async () => {
            const text = `Запись «${source.school_name}», преподаватель ${source.teacher_name}, будет удалена вместе со ссылкой без возможности восстановления. Удаление предназначено для тестовых ссылок.`;
            if (!await confirmPopover(btn, text, 'Удалить', { danger: true })) { return; }
            await act(async () => { await api('deleteSource', { source_id: id }); }, 'Запись удалена');
        });
    }

    function wire() {
        // Подсказки справочника — тот же выпадающий список, что в форме заявки (apply). Вписать школу вручную можно всегда.
        const schoolInput = container.querySelector('#srcSchool');
        initSchoolSuggest(schoolInput);

        container.querySelector('[data-open="toggle"]')?.addEventListener('change', e => act(
            async () => { open = (await api('setPublicRegistration', { event_id: event.id, enabled: e.target.checked ? 1 : 0 })).public; },
            e.target.checked ? 'Открытая запись включена' : 'Открытая запись выключена'
        ));
        container.querySelector('[data-open="copy"]')?.addEventListener('click', async () => {
            const copied = await copyToClipboard(open.url);
            toast(copied ? 'Адрес скопирован' : 'Не удалось скопировать', copied ? 'ok' : 'error');
        });

        container.querySelector('[data-src="add"]')?.addEventListener('click', () => act(async () => {
            // Из справочника — название и ключ; свободный ввод — только название (ключа нет, школы не объединяются по похожей строке).
            const typed = schoolInput.value;
            const known = exactSchool(typed);
            await api('saveSource', {
                event_id: event.id,
                school_name: known || typed,
                school_key: known ? schoolKeyOf(known) : '',
                teacher_name: container.querySelector('#srcTeacher').value,
                discount_percent: Number(container.querySelector('#srcDiscount').value) || 0,
                grade,
            });
        }, 'Источник добавлен'));

        container.querySelectorAll('.exam-source').forEach(row => {
            const id = Number(row.dataset.id);
            const source = sources.find(x => x.id === id);
            if (!source) { return; }
            row.querySelector('[data-src="copy"]')?.addEventListener('click', async () => {
                const copied = await copyToClipboard(source.url);
                toast(copied ? 'Ссылка скопирована' : 'Не удалось скопировать', copied ? 'ok' : 'error');
            });
            row.querySelector('[data-src="sessions"]')?.addEventListener('click', e => pickSessions(e.currentTarget, source));
            row.querySelector('[data-src="menu"]')?.addEventListener('click', e => openRowMenu(e.currentTarget, source));
            row.querySelector('[data-src="edit-teacher"]')?.addEventListener('click', () => editTeacher(row, id));
        });
    }

    container.innerHTML = '<div class="es-empty">Загрузка…</div>';
    reload();
}
