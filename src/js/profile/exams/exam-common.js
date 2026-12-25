/* ══════════════════════════════════════════════════════════════════════
   Общее для экранов экзаменов сотрудника (этап 4): конфиг, выбранный предмет,
   пикер предмета, пустые состояния, пилюля статуса, чистые помощники времени.
   Сеть — только через createApi(window.fsProfile.exams) в самих экранах.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, emptyState, toast, fmtDate, plural } from '../utils.js';
import { DOW_JS } from '../constants.js';
import { ajaxErrorText } from '../../common/utils.js';
import { subjectPickerBtnHtml, openSubjectPicker } from '../picker.js';
import { icoCalendarBoard } from '../../common/icons.js';

/** Подпись локального сеанса для всех пикеров. Количество записей или мест — только там, где оно нужно. */
export function sessionPickerLabel(session, count = '') {
    const date = session.date || '';
    const weekday = DOW_JS[new Date(`${date}T00:00:00Z`).getUTCDay()] || '';
    const room = String(session.room_name || '').trim() || 'Кабинет не указан';
    const when = [fmtDate(date), session.time_start].filter(Boolean).join(', ');
    const parts = [weekday, room, when].filter(Boolean);
    if (count === 'registered' && session.registered != null) {
        parts.push(`${session.registered} ${plural(session.registered, 'запись', 'записи', 'записей')}`);
    } else if (count === 'free' && session.free != null) {
        parts.push(`${session.free} ${plural(session.free, 'место', 'места', 'мест')}`);
    }
    return parts.join(' · ');
}

/** Ширина, до которой кабинет считается телефоном: перетаскивания нет, сеанс добавляется кнопкой. */
export const PHONE_MAX_WIDTH = 720;

let subjectKey = '';

/** Блок конфига экзаменов сотрудника (`window.fsProfile.exams`) или null. */
export function examConfig() {
    return (window.fsProfile && window.fsProfile.exams) || null;
}

/** Предметы, по которым сотрудник вправе назначать экзамены: `[{key, name}]`. */
export function examSubjects() {
    const cfg = examConfig();
    return (cfg && Array.isArray(cfg.subjects)) ? cfg.subjects : [];
}

/** Выбранный предмет; если выбранного нет среди доступных — первый из них (пустая строка, если предметов нет). */
export function currentSubject() {
    const subjects = examSubjects();
    if (!subjects.some(s => s.key === subjectKey)) { subjectKey = subjects.length ? subjects[0].key : ''; }
    return subjectKey;
}

export function setCurrentSubject(key) {
    subjectKey = key;
}

/**
 * Выбор предмета скрыт, если предмет один (SPEC §2): нечего выбирать.
 * Экраны кабинета смонтированы одновременно, поэтому `btnId` у каждого экрана свой: общий id отдавал бы клик чужому экрану.
 */
export function subjectPickerHtml(subjects, current, btnId) {
    if (!subjects || subjects.length < 2) { return ''; }
    const subject = subjects.find(s => s.key === current) || subjects[0];
    return `<div class="prof-ktp-pick"><span class="kp-label">Предмет</span>${subjectPickerBtnHtml(subject, btnId)}</div>`;
}

/** Вешает меню выбора предмета на кнопку из subjectPickerHtml(); onPick получает ключ (только при смене). */
export function wireSubjectPicker(btnId, subjects, current, onPick) {
    const btn = document.getElementById(btnId);
    if (btn) { btn.onclick = () => openSubjectPicker(btn, subjects, current, onPick); }
}

/** Нет предметов, по которым можно назначить экзамен. */
export function noSubjectsHtml() {
    return emptyState('prof-ktp', icoCalendarBoard(34), 'Нет предметов', 'Нет предметов, по которым можно назначить экзамен.');
}

/** Пилюля статуса проведения: опубликовано — зелёная, черновик — синяя, остальное — серая. */
export function statusPillHtml(status, label) {
    const cls = 'published' === status ? 'prof-state-now' : ('draft' === status ? 'prof-state-soon' : 'prof-state-done');
    return `<span class="prof-state-pill ${cls}">${esc(label)}</span>`;
}

/**
 * Последнее добавленное проведение из списка фильтра — выбирается по умолчанию во всех списках «Проведение» (зимой новое проведение
 * сразу открыто первым). Идентификаторы растут по порядку создания, поэтому берётся наибольший.
 *
 * @param {Array<{id:number}>} events
 * @returns {number} 0 — проведений нет.
 */
export function newestEventId(events) {
    return (events || []).reduce((max, e) => Math.max(max, Number(e.id) || 0), 0);
}

/** Телефонная ширина: сеанс добавляется кнопкой, перетаскивание не включается. */
export function isPhone() {
    return window.matchMedia(`(max-width: ${PHONE_MAX_WIDTH}px)`).matches;
}

/**
 * Время окончания: «10:00» + 235 минут → «13:55». Через полночь переходит на следующие сутки (по модулю 24 ч);
 * сеансы заканчиваются в тот же день, но функция не должна выдавать «25:10».
 *
 * @param {string} start    «HH:MM».
 * @param {number} minutes  Длительность, мин.
 * @returns {string} «HH:MM» или пустая строка, если время не разобралось.
 */
export function endTime(start, minutes) {
    const match = /^(\d{1,2}):(\d{2})$/.exec(String(start || ''));
    if (!match || !Number.isFinite(minutes)) { return ''; }
    const total = (Number(match[1]) * 60 + Number(match[2]) + minutes) % (24 * 60);
    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`;
}

/** «2026-03-02 09:00:00» → «2026-03-02T09:00» (значение `datetime-local`); пусто остаётся пустым. */
export function toDateTimeLocal(value) {
    return value ? String(value).slice(0, 16).replace(' ', 'T') : '';
}

/** Сеансы дня по дате `Y-m-d`: сеансы проведения, сгруппированные для ячейки календаря, по времени начала. */
export function sessionsByDate(sessions) {
    const byDate = {};
    (sessions || []).forEach(s => { (byDate[s.date] = byDate[s.date] || []).push(s); });
    Object.values(byDate).forEach(list => list.sort((a, b) => String(a.time_start).localeCompare(String(b.time_start))));
    return byDate;
}

/**
 * Попадает ли дата в период проведения (включительно). Выходные не исключаются: экзамен может идти в субботу.
 *
 * @param {string} date `Y-m-d`.
 * @param {{period_from:string, period_to:string}|null} event
 */
export function inPeriod(date, event) {
    return !!event && date >= event.period_from && date <= event.period_to;
}

/**
 * Проверка формы проведения до отправки (дублирует серверную, не заменяет).
 *
 * @param {{title:string, period_from:string, period_to:string, registration_opens_at:string, registration_closes_at:string}} v
 * @returns {Object<string, string>} Ошибки по имени поля; пусто — ошибок нет.
 */
export function validateEventForm(v) {
    const errors = {};
    if (!String(v.title || '').trim()) { errors.title = 'Укажите название проведения.'; }
    if (!v.period_from || !v.period_to) {
        errors.period_from = 'Укажите даты проведения.';
    } else if (v.period_from > v.period_to) {
        errors.period_from = 'Дата начала позже даты окончания.';
    }
    if (v.registration_opens_at && v.registration_closes_at && v.registration_opens_at > v.registration_closes_at) {
        errors.registration_opens_at = 'Открытие записи позже её закрытия.';
    }
    return errors;
}


/* ── Утверждение работ (8.5): общее для «Проведения экзамена» и «Результатов» ───────────────── */

/** Цвет пилюли состояния работы: нет работы — красный, готова к утверждению — жёлтый, утверждена / результат выдан — зелёный. */
const RESULT_PILL = { none: 'prof-state-err', ready: 'prof-state-wait', approved: 'prof-state-now' };

/** Пилюля состояния работы (`result_status`, подпись приходит с сервера); остальные состояния — прежняя нейтральная «скоро». */
export function resultStatusPillHtml(status, label, audience, sent) {
    const pill = 'approved' === status && 'guest' === audience && !sent ? 'prof-state-wait' : (RESULT_PILL[status] || 'prof-state-soon');
    return `<span class="prof-state-pill ${pill}">${esc(label)}</span>`;
}

/** Причины, по которым строку нельзя отметить для утверждения: ключ — `result_status`/признак строки. */
const APPROVAL_BLOCKED = {
    guest: 'Гостю утверждение не требуется',
    approved: 'Уже утверждена',
    pending_review: 'Проверка не завершена',
    none: 'Работа не сдана',
};

/**
 * Можно ли утвердить строку и почему нет.
 *
 * @param {{audience: string, result_status: string}} row Строка доски сеанса или списка результатов.
 * @returns {string} Пустая строка — строку можно выбрать; иначе подсказка для неактивного чекбокса.
 */
export function approvalBlockReason(row) {
    if ('guest' === row.audience) { return APPROVAL_BLOCKED.guest; }
    return 'ready' === row.result_status ? '' : (APPROVAL_BLOCKED[row.result_status] || APPROVAL_BLOCKED.none);
}

/** Строки, которые утверждению подлежат. */
export function approvableRows(rows) {
    return (rows || []).filter(r => '' === approvalBlockReason(r) && r.attempt_id);
}

/** Подпись кнопки подтверждения: ничего не выбрано — «Утвердить все», иначе «Утвердить выбранные (N)». */
export function approveButtonLabel(selectedCount) {
    return selectedCount > 0 ? `Утвердить выбранные (${selectedCount})` : 'Утвердить все';
}

/**
 * Элементы запроса массового утверждения: выбранные строки, а при пустом выборе — все готовые.
 *
 * @param {Array} rows
 * @param {Set<number>} selected ID попыток.
 * @returns {Array<{attempt_id:number, result_version:number}>}
 */
export function approvalItems(rows, selected) {
    const ready = approvableRows(rows);
    const chosen = selected.size ? ready.filter(r => selected.has(r.attempt_id)) : ready;
    return chosen.map(r => ({ attempt_id: r.attempt_id, result_version: r.result_version }));
}

/** Текст итога массового утверждения для тоста. */
export function approvalSummaryText(result) {
    return `Утверждено: ${result.approved}. Пропущено: ${(result.skipped || []).length}.`;
}

/** Список пропущенных с причинами (HTML) или пустая строка; имена подставляет вызывающий по `attempt_id`. */
export function skippedListHtml(skipped, nameOf) {
    if (!skipped || !skipped.length) { return ''; }
    return `<div class="sc-notice exam-notice"><ul class="exam-skipped">${skipped.map(x =>
        `<li>${esc(nameOf(x.attempt_id) || ('Работа №' + x.attempt_id))} — ${esc(x.reason_label)}</li>`).join('')}</ul></div>`;
}


/* ── Выгрузка и печать списка участников (8.9): только при обоих экспортных правах ─────────── */

/** Кнопки «CSV» и «Печать списка»; без права `canExportPii` не рисуются (сервер всё равно проверит оба права). */
export function exportButtonsHtml() {
    const cfg = examConfig();
    if (!cfg || !cfg.canExportPii) { return ''; }
    return '<button type="button" class="prof-btn prof-btn-sm" data-export="csv">CSV</button>'
        + '<button type="button" class="prof-btn prof-btn-sm" data-export="print">Печать списка</button>';
}

/**
 * Вешает кнопки выгрузки внутри `container`.
 *
 * @param {HTMLElement} container
 * @param {Function} api createApi(...)
 * @param {() => Object} params Выборка: `{ session_id }` или `{ participation_ids: [...] }`.
 * @param {{csv: string, print: string}} [actions] Имена действий api; по умолчанию — участники.
 */
export function wireExportButtons(container, api, params, actions = { csv: 'exportParticipants', print: 'printList' }) {
    container.querySelector('[data-export="csv"]')?.addEventListener('click', async () => {
        try {
            const { url } = await api(actions.csv, params());
            window.location.assign(url);
        } catch (err) { toast(ajaxErrorText(err, 'Не удалось выгрузить список'), 'error'); }
    });
    container.querySelector('[data-export="print"]')?.addEventListener('click', async () => {
        try {
            const { rows } = await api(actions.print, params());
            printList(rows);
        } catch (err) { toast(ajaxErrorText(err, 'Не удалось подготовить список'), 'error'); }
    });
}

/** Печать списка: лист вставляется в страницу, остальной кабинет на печати скрыт стилями; после печати лист убирается. */
export function printList(rows) {
    const sheet = document.createElement('div');
    sheet.className = 'exam-print-sheet';
    const withWorkId = rows.some(row => row.participation_id);
    sheet.innerHTML = `<table class="exam-print-table">
        <thead><tr>${withWorkId ? '<th>ID работы</th>' : ''}<th>ФИО</th><th>Источник</th><th>Сеанс</th></tr></thead>
        <tbody>${rows.map(r => `<tr>${withWorkId ? `<td>${esc(r.participation_id ?? '')}</td>` : ''}<td>${esc(r.name)}</td><td>${esc(r.source)}</td><td>${esc(r.session)}</td></tr>`).join('')}</tbody>
    </table>`;
    document.body.appendChild(sheet);
    document.body.classList.add('is-printing-exam');
    const cleanup = () => {
        sheet.remove();
        document.body.classList.remove('is-printing-exam');
        window.removeEventListener('afterprint', cleanup);
    };
    window.addEventListener('afterprint', cleanup);
    window.print();
}

/**
 * Пункты меню выбора места за компьютером: места от 1 до вместимости сеанса, кроме занятых другими;
 * своё место (если есть) отмечено, над ним — «Снять место».
 *
 * @param {number} capacity Вместимость сеанса
 * @param {Array<number|null|undefined>} taken Места, занятые другими записями сеанса
 * @param {number|null} current Место этой записи
 * @returns {{v: string, label: string, active: boolean}[]}
 */
export function seatOptions(capacity, taken, current) {
    const busy = new Set(taken.filter(Boolean));
    const items = [];
    for (let n = 1; n <= capacity; n++) {
        if (!busy.has(n)) { items.push({ v: String(n), label: `Место ${n}`, active: n === current }); }
    }
    return current ? [{ v: '0', label: 'Снять место', active: false }, ...items] : items;
}


/** Причины недоступности показываются рядом с выбором варианта. */
export function variantAvailabilityHtml(unavailable = []) {
    if (!unavailable.length) return '';
    return unavailable.map(v => `<div class="gp-warn"><strong>${esc(v.title)}</strong>: ${esc(v.reason)}</div>`).join('');
}
