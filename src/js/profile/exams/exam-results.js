import { disabledReasonHtml } from './exam-row-filters.js';
import { actionBarHtml, updateActionBar } from '../manage/action-bar.js';
import { fieldPickerHtml } from '../picker.js';
/* ══════════════════════════════════════════════════════════════════════
   Раздел «Результаты» (этап 8.7): работы проведений предмета с фильтрами и очередью проверки.
   Разметка — существующая: prof-seg (статус), prof-card (панели), prof-state-pill; работы — таблица exam-results-table.
   По умолчанию открывается «Все» работы. Клик по строке открывает экран проверки (`exam-results` — экран возврата).
   Отчёты школам и работы — две отдельные карточки: в режиме выбора строки таблицы становятся выбираемыми целиком.
   В сегменте «Готовы к утверждению» работает то же массовое утверждение, что и на доске сеанса (общие функции — exam-common.js).
   Сеть — createApi(window.fsProfile.exams). Права и список проведений решает сервер.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, toast, emptyState, fmtDate, plural } from '../utils.js';
import { ajaxErrorText } from '../../common/utils.js';
import { icoAlert } from '../../common/icons.js';
import { createApi } from '../api.js';
import {
    examConfig, examSubjects, currentSubject, setCurrentSubject, subjectPickerHtml, wireSubjectPicker, noSubjectsHtml,
    approvalBlockReason, approvableRows, approvalItems, approvalSummaryText, skippedListHtml, exportButtonsHtml, wireExportButtons,
    newestEventId, resultStatusPillHtml, sessionPickerLabel,
} from './exam-common.js';
import { scoreText } from './exam-conduct.js';
import { confirmPopover } from '../../common/components/popconfirm.js';
import { renderRowActions, rowActionAnchor } from '../../common/components/row-actions.js';
import { copyToClipboard } from '../../common/utils.js';

const SEGMENTS = [
    { key: 'all', label: 'Все' },
    { key: 'pending_review', label: 'На проверке' },
    { key: 'ready', label: 'Готовы к утверждению' },
    { key: 'approved', label: 'Утверждены' },
];

const AUDIENCES = [
    { key: 'all', label: 'Все' },
    { key: 'student', label: 'Ученики' },
    { key: 'guest', label: 'Гости' },
];

const EMPTY_TEXT = {
    pending_review: 'Работ, ожидающих проверки, нет.',
    ready: 'Работ, готовых к утверждению, нет.',
    approved: 'Утверждённых работ пока нет.',
    all: 'Работ пока нет.',
};

let root = null;
let api = null;
let handlers = {};
let data = null;
let selecting = false;
let selected = new Set();
let approving = false;
let lastSkipped = [];
// Школьные отчёты (этап 12.2.8): режим выбора строк («Создать отчёт») и панель отчётов выбранного проведения.
let reports = null; // { reports, blocked, sources } — только когда выбрано проведение и есть право ShareExamResults
let reporting = false;
let reportPicked = new Set();
let reportForm = false;
let editingReport = 0;
// group_id — группа наших учеников, source_id — источник гостей, school — школа (все); при смене проведения сбрасываются.
const query = { event_id: 0, session_id: 0, status: 'all', audience: 'all', source_id: 0, group_id: 0, school: '' };
// По умолчанию выбрано последнее добавленное проведение; после выбора «Все проведения» вручную оно не возвращается (до смены предмета).
let eventDefaulted = false;

// Сортировка таблицы на клиенте: ключ колонки и направление (1 — по возрастанию); пустой ключ — порядок сервера.
const SORTABLE = { name: 'ФИО', audience: 'Участник', school: 'Школа', session: 'Сеанс', score: 'Балл' };
let sort = { key: '', dir: 1 };

export function renderExamResults(r, h = {}) {
    root = r;
    handlers = h;
    const cfg = examConfig();
    if (!cfg) {
        root.innerHTML = emptyState('prof-ktp', icoAlert(30), 'Данные экзаменов недоступны', '', true);
        return;
    }
    if (!examSubjects().length) {
        root.innerHTML = noSubjectsHtml();
        return;
    }
    api = createApi(cfg);
    selecting = false;
    selected = new Set();
    resetReporting();
    load();
}

async function load() {
    try {
        data = await api('getResults', { subject_key: currentSubject(), ...query });
        if (!eventDefaulted) {
            eventDefaulted = true;
            const newest = newestEventId(data.filters.events);
            if (newest && !query.event_id) {
                query.event_id = newest;
                data = await api('getResults', { subject_key: currentSubject(), ...query });
            }
        }
    } catch (err) {
        data = null;
        root.innerHTML = emptyState('prof-ktp', icoAlert(30), 'Не удалось загрузить результаты', ajaxErrorText(err, 'Ошибка загрузки'), true);
        return;
    }
    await loadReports();
    render();
}

function canShare() {
    return Boolean(examConfig()?.canShareResults);
}

function resetReporting() {
    reporting = false;
    reportPicked = new Set();
    reportForm = false;
    editingReport = 0;
}

/** Отчёты нужны только при выбранном проведении: состав и причины отказа считаются по одному проведению. */
async function loadReports() {
    reports = null;
    if (!canShare() || !(query.event_id > 0)) { return; }
    try {
        reports = await api('getReports', { event_id: query.event_id });
    } catch (err) {
        toast(ajaxErrorText(err, 'Не удалось загрузить отчёты'), 'error');
    }
}

function filterOptions(list, valueKey, labelKey, allLabel) {
    return [{ value: 0, label: allLabel }, ...list.map(x => ({ value: x[valueKey], label: x[labelKey] }))];
}

function schoolOptions(schools) {
    return [{ value: '', label: 'Все школы' }, ...schools.map(s => ({ value: s, label: s }))];
}

/** Значение колонки для сортировки: строка или число; null — пусто (такие строки всегда внизу). */
function sortValue(r, key) {
    switch (key) {
        case 'audience': return 'student' === r.audience ? 'Наш ученик' : 'Гость';
        case 'session': return r.session_date ? `${r.session_date} ${r.session_time}` : null;
        case 'score': return r.score ? Number(r.score.primary) : null;
        default: return r[key] ? String(r[key]) : null;
    }
}

/** Строки таблицы в выбранном порядке; пустое значение («—») всегда внизу, независимо от направления. */
function sortedItems() {
    if (!sort.key) { return data.items; }
    return [...data.items].sort((a, b) => {
        const x = sortValue(a, sort.key);
        const y = sortValue(b, sort.key);
        if (x === y) { return 0; }
        if (null === x) { return 1; }
        if (null === y) { return -1; }
        return sort.dir * ('number' === typeof x ? x - y : x.localeCompare(y, 'ru'));
    });
}

function sortHeaderHtml(key) {
    const on = sort.key === key;
    const arrow = on ? (1 === sort.dir ? ' ↑' : ' ↓') : '';
    return `<th aria-sort="${on ? (sort.dir === 1 ? 'ascending' : 'descending') : 'none'}"><button type="button" class="exam-sort${on ? ' on' : ''}" data-sort="${key}" aria-label="Сортировать: ${esc(SORTABLE[key])}">${esc(SORTABLE[key])}${arrow}</button></th>`;
}

function render() {
    const f = data.filters;
    const sessions = f.sessions.map(x => ({ id: x.id, label: sessionPickerLabel(x) }));
    root.innerHTML = `
        <div class="exam-results">
            ${subjectPickerHtml(examSubjects(), currentSubject(), 'examResultsSubjectBtn')}
            <div class="prof-seg exam-results-segs" role="tablist">${SEGMENTS.map(s =>
                `<button type="button" role="tab" aria-selected="${query.status === s.key}" class="${query.status === s.key ? 'on' : ''}" data-status="${s.key}">${esc(s.label)}</button>`).join('')}</div>
            <div class="exam-results-filters">
                ${fieldPickerHtml(filterOptions(f.events, 'id', 'title', 'Все проведения'), query.event_id, 'data-filter="event_id" aria-label="Проведение"')}
                ${sessions.length ? `${fieldPickerHtml(filterOptions(sessions, 'id', 'label', 'Все сеансы'), query.session_id, 'data-filter="session_id" aria-label="Сеанс"')}` : ''}
                <div class="prof-seg" role="group" aria-label="Участники">${AUDIENCES.map(a =>
                    `<button type="button" class="${query.audience === a.key ? 'on' : ''}" data-audience="${a.key}">${esc(a.label)}</button>`).join('')}</div>
                ${'guest' !== query.audience && f.groups.length ? `${fieldPickerHtml(filterOptions(f.groups, 'id', 'label', 'Все группы'), query.group_id, 'data-filter="group_id" aria-label="Группа"')}` : ''}
                ${f.schools.length ? `${fieldPickerHtml(schoolOptions(f.schools), query.school, 'data-filter="school" aria-label="Школа"')}` : ''}
                ${'student' !== query.audience && f.sources.length ? `${fieldPickerHtml(filterOptions(f.sources, 'id', 'label', 'Все источники'), query.source_id, 'data-filter="source_id" aria-label="Источник"')}` : ''}
            </div>
            ${toolbar()}
            ${reportsPanel()}
            ${skippedListHtml(lastSkipped, id => data.items.find(r => r.attempt_id === id)?.name)}
            ${resultsTableHtml()}
        </div>`;
    wire();
}

/** Утверждение (в сегменте «Готовы») и выгрузка выбранной выборки (CSV, печать — при обоих экспортных правах). */
function toolbar() {
    const approval = approvalToolbar();
    const exports = data.items.length ? exportButtonsHtml() : '';
    const report = reportToolbar();
    return approval || exports || report ? `<div class="exam-conduct-toolbar">${report}${approval}${exports}</div>` : '';
}

/** «Создать отчёт»: только при праве и выбранном проведении; без проведения — неактивная кнопка с подсказкой. */
function reportToolbar() {
    if (!canShare()) { return ''; }
    if (!reports) {
        return disabledReasonHtml('<button type="button" class="prof-btn prof-btn-sm" disabled>Создать отчёт</button>', 'Выберите проведение, чтобы собрать отчёт');
    }
    if (!reporting) { return '<button type="button" class="prof-btn prof-btn-sm" data-report="start">Создать отчёт</button>'; }
    return `<button type="button" class="prof-btn prof-btn-sm prof-btn-primary" data-report="next"${editingReport ? ' hidden' : ''}>Создать отчёт (${reportPicked.size})</button>
        <button type="button" class="prof-btn prof-btn-sm" data-report="cancel">${editingReport ? 'Готово' : 'Отмена'}</button>`;
}

const REPORT_STATE = { active: 'действует', revoked: 'отозван', expired: 'истёк' };

/** Форма нового отчёта и список отчётов проведения: ссылка, отзыв, изменение состава. */
function reportsPanel() {
    if (!reports) { return ''; }
    const form = reportForm ? `<div class="gp-form gp-exam exam-report-form">
            <div class="gp-title">Новый отчёт</div>
            <label class="gp-field"><span>Название</span><input type="text" id="repTitle" maxlength="255" placeholder="Например, Школа № 5, 11 класс"></label>
            <label class="gp-field"><span>Получатель</span>${fieldPickerHtml([{ value: 0, label: 'Без получателя' }, ...reports.sources.map(s => ({ value: s.id, label: s.label }))], 0, 'id="repSource" aria-label="Получатель"')}</label>
            <label class="gp-field"><span>Срок, дней</span><input type="number" id="repDays" min="1" max="90" value="90"></label>
            <div class="gp-error" id="repError" role="alert" hidden></div>
            <div class="gp-row gp-form-actions">
                <button type="button" class="prof-btn prof-btn-sm" data-report="close-form">Назад к выбору</button>
                <button type="button" class="prof-btn prof-btn-sm prof-btn-primary" data-report="save">Создать отчёт (${reportPicked.size})</button>
            </div>
        </div>` : '';
    if (!reports.reports.length && !form) { return ''; }
    const rows = reports.reports.map(r => `<div class="pr-row exam-report-row" data-report-id="${r.id}" data-version="${r.version}">
            <div class="pr-info">
                <div class="pr-name">${esc(r.title)}</div>
                <div class="pr-sub">${r.participation_ids.length} уч. · ${REPORT_STATE[r.state] || ''}${'active' === r.state ? ` до ${esc(fmtDate(r.expires_at.slice(0, 10)))}` : ''}</div>
            </div>
            ${'active' === r.state ? renderRowActions([
                { label: 'Изменить состав', icon: 'edit', 'data-report-act': 'edit' },
                { label: r.url || !r.link_issued ? 'Скопировать ссылку' : 'Скопировать ссылку (новая)', 'data-report-act': 'copy' },
                { label: 'Отозвать', class: 'fs-text-danger', 'data-report-act': 'revoke' },
            ], { variant: 'icons' }) : ''}
        </div>`).join('');
    return `<div class="exam-reports prof-card">
        <div class="exam-panel-head"><div class="exam-panel-title">Отчёты школам</div></div>
        ${form}${rows ? `<div class="pr-list">${rows}</div>` : ''}
    </div>`;
}

function approvalToolbar() {
    if ('ready' !== query.status || (!approvableRows(data.items).length && !selecting)) { return ''; }
    if (!selecting) {
        return '<button type="button" class="prof-btn prof-btn-sm" data-approve="start">Утвердить работы</button>';
    }
    return `<button type="button" class="prof-btn prof-btn-sm" data-approve="all"${selected.size ? ' hidden' : ''}>Утвердить все</button>
        <button type="button" class="prof-btn prof-btn-sm" data-approve="cancel">Отмена</button>
        ${actionBarHtml(selected.size, [{ label: 'Утвердить', primary: true, attrs: 'data-approve="confirm"' }], 'data-approve="clear"', 'data-approve-bar')}`;
}

/** Карточка «Работы»: таблица участников выбранной выборки; пустая выборка — подсказка вместо пустой таблицы. */
function resultsTableHtml() {
    if (!data.items.length) {
        return `<div class="prof-card exam-results-card"><div class="exam-conduct-empty">${esc(EMPTY_TEXT[query.status])}</div></div>`;
    }
    const checking = reporting || selecting;
    return `<div class="prof-card exam-results-card">
        <div class="exam-panel-head"><div class="exam-panel-title">Работы</div><div class="exam-panel-sub">${data.items.length} ${plural(data.items.length, 'работа', 'работы', 'работ')}</div></div>
        <div class="exam-grid-scroll"><table class="exam-results-table">
            <thead><tr>${checking ? `<th class="exam-results-check">${selectAllHtml()}</th>` : ''}${sortHeaderHtml('name')}${sortHeaderHtml('audience')}${sortHeaderHtml('school')}${sortHeaderHtml('session')}${sortHeaderHtml('score')}<th>Статус</th>${checking ? '' : '<th class="exam-results-actions">Действия</th>'}</tr></thead>
            <tbody>${sortedItems().map(rowHtml).join('')}</tbody>
        </table></div>
    </div>`;
}

/** «Выбрать всех» в заголовке таблицы при создании отчёта; при изменении состава готового отчёта каждая галочка сохраняется отдельно, массовый выбор там не нужен. */
function selectAllHtml() {
    return reporting && !editingReport ? '<input type="checkbox" class="exam-report-all" aria-label="Выбрать всех">' : '';
}

/** Доступные для выбора галочки отчёта (заблокированные причиной не считаются). */
function reportBoxes() {
    return [...root.querySelectorAll('.exam-report-check:not(:disabled)')];
}

/** Состояние «Выбрать всех» по галочкам строк: все — отмечена, часть — неопределённое. */
function syncSelectAll() {
    const all = root.querySelector('.exam-report-all');
    if (!all) { return; }
    const boxes = reportBoxes();
    const checked = boxes.filter(b => b.checked).length;
    all.checked = boxes.length > 0 && checked === boxes.length;
    all.indeterminate = checked > 0 && checked < boxes.length;
    all.disabled = 0 === boxes.length;
}

function rowHtml(r) {
    const reason = approvalBlockReason(r);
    const blocked = reporting ? (reports.blocked[r.participation_id] || '') : '';
    const inReport = editingReport && reportById(editingReport)?.participation_ids.includes(r.participation_id);
    const check = reporting
        ? disabledReasonHtml(`<input type="checkbox" class="exam-report-check" data-participation="${r.participation_id}" aria-label="Включить в отчёт"${blocked && !inReport ? ' disabled' : (reportPicked.has(r.participation_id) ? ' checked' : '')}>`, blocked && !inReport ? blocked : '')
        : (selecting
            ? disabledReasonHtml(`<input type="checkbox" class="exam-conduct-check" data-attempt="${r.attempt_id}" aria-label="Выбрать работу"${reason ? ' disabled' : (selected.has(r.attempt_id) ? ' checked' : '')}>`, reason)
            : '');
    const when = r.session_date ? `${esc(fmtDate(r.session_date))} · ${esc(r.session_time)}` : '—';
    const off = (reporting && blocked && !inReport) || (selecting && reason);
    return `<tr class="exam-results-row${off ? ' is-off' : ''}" data-attempt="${r.attempt_id}"${reporting || selecting ? '' : ` data-src-type="attempt" data-src-id="${r.attempt_id}"`} tabindex="0">
        ${check ? `<td class="exam-results-check">${check}</td>` : (reporting || selecting ? '<td class="exam-results-check"></td>' : '')}
        <td class="exam-results-name">${esc(r.name)}${0 === query.event_id ? `<span class="exam-results-sub">${esc(r.event_title)}</span>` : ''}</td>
        <td>${'student' === r.audience ? 'Наш ученик' : 'Гость'}</td>
        <td>${r.school ? esc(r.school) : '—'}</td>
        <td>${when}</td>
        <td class="exam-results-score">${r.score ? scoreText(r.score) : '—'}</td>
        <td>${resultStatusPillHtml(r.result_status, r.result_status_label, r.audience, r.result_sent)}</td>
        ${reporting || selecting ? '' : `<td class="exam-results-actions">${renderRowActions([{ label: 'Открыть работу', icon: 'view' }], { variant: 'icons' })}</td>`}
    </tr>`;
}

function wire() {
    wireSubjectPicker('examResultsSubjectBtn', examSubjects(), currentSubject(), key => {
        setCurrentSubject(key);
        Object.assign(query, { event_id: 0, session_id: 0, source_id: 0, group_id: 0, school: '' });
        eventDefaulted = false;
        load();
    });
    root.querySelectorAll('[data-status]').forEach(btn => btn.addEventListener('click', () => {
        query.status = btn.dataset.status;
        selecting = false;
        selected = new Set();
        lastSkipped = [];
        load();
    }));
    root.querySelectorAll('[data-audience]').forEach(btn => btn.addEventListener('click', () => {
        query.audience = btn.dataset.audience;
        // Фильтр, который для выбранных участников скрыт, не должен действовать молча: группа — только у учеников, источник — у гостей.
        if ('guest' === query.audience) { query.group_id = 0; }
        if ('student' === query.audience) { query.source_id = 0; }
        load();
    }));
    root.querySelectorAll('[data-filter]').forEach(sel => sel.addEventListener('change', () => {
        const key = sel.dataset.filter;
        query[key] = 'school' === key ? sel.value : Number(sel.value);
        // Смена проведения сбрасывает фильтры, зависящие от него.
        if ('event_id' === key) { Object.assign(query, { session_id: 0, source_id: 0, group_id: 0, school: '' }); }
        load();
    }));
    root.querySelectorAll('[data-sort]').forEach(btn => btn.addEventListener('click', () => {
        const key = btn.dataset.sort;
        sort = sort.key === key ? { key, dir: -sort.dir } : { key, dir: 1 };
        render();
    }));

    wireExportButtons(root, api, () => ({ participation_ids: data.items.map(r => r.participation_id) }));
    root.querySelector('[data-approve="start"]')?.addEventListener('click', () => { selecting = true; selected = new Set(); render(); });
    root.querySelector('[data-approve="cancel"]')?.addEventListener('click', () => { selecting = false; selected = new Set(); render(); });
    root.querySelector('[data-approve="confirm"]')?.addEventListener('click', approveSelected);
    root.querySelector('[data-approve="all"]')?.addEventListener('click', approveSelected);
    root.querySelector('[data-approve="clear"]')?.addEventListener('click', () => {
        selected.clear();
        root.querySelectorAll('.exam-conduct-check:checked').forEach(box => { box.checked = false; box.dispatchEvent(new Event('change', { bubbles: true })); });
        root.querySelector('[data-approve="all"]')?.focus();
    });
    wireReports();

    root.querySelectorAll('.exam-results-row').forEach(row => {
        // В режиме выбора (отчёт, утверждение) строка целиком переключает свою галочку, а не открывает работу.
        const act = () => {
            const box = row.querySelector('input[type="checkbox"]');
            if (!box) { handlers.openWorkReview?.('attempt', Number(row.dataset.attempt)); return; }
            if (!box.disabled) {
                box.checked = !box.checked;
                box.dispatchEvent(new Event('change', { bubbles: true }));
            }
        };
        row.addEventListener('click', e => { if (!e.target.closest('input, .exam-disabled-reason')) { act(); } });
        row.addEventListener('keydown', e => {
            if (e.target.closest('input, button, .exam-disabled-reason')) { return; } // интерактивные элементы работают самостоятельно
            if ('Enter' === e.key || (' ' === e.key && row.querySelector('input[type="checkbox"]'))) { e.preventDefault(); act(); }
        });
    });
    root.querySelectorAll('.exam-conduct-check').forEach(box => box.addEventListener('change', () => {
        const id = Number(box.dataset.attempt);
        if (box.checked) { selected.add(id); } else { selected.delete(id); }
        updateActionBar(root.querySelector('[data-approve-bar]'), selected.size);
        const all = root.querySelector('[data-approve="all"]');
        if (all) all.hidden = selected.size > 0;
    }));
}

function reportById(id) {
    return reports?.reports.find(r => r.id === id);
}

/** Действия отчётов: режим выбора, форма, создание, ссылка, отзыв, изменение состава. */
function wireReports() {
    root.querySelector('[data-report="start"]')?.addEventListener('click', () => { reporting = true; reportPicked = new Set(); editingReport = 0; render(); });
    root.querySelector('[data-report="cancel"]')?.addEventListener('click', () => { resetReporting(); load(); });
    root.querySelector('[data-report="next"]')?.addEventListener('click', () => {
        if (!reportPicked.size) { toast('Выберите хотя бы одного участника', 'error'); return; }
        reportForm = true;
        render();
    });
    root.querySelector('[data-report="close-form"]')?.addEventListener('click', () => { reportForm = false; render(); });
    root.querySelector('[data-report="save"]')?.addEventListener('click', saveReport);

    root.querySelectorAll('.exam-report-check').forEach(box => box.addEventListener('change', () => changeReportSelection(box)));
    root.querySelector('.exam-report-all')?.addEventListener('change', e => {
        reportBoxes().forEach(box => {
            box.checked = e.target.checked;
            if (box.checked) { reportPicked.add(Number(box.dataset.participation)); } else { reportPicked.delete(Number(box.dataset.participation)); }
        });
        const next = root.querySelector('[data-report="next"]');
        if (next) { next.textContent = `Создать отчёт (${reportPicked.size})`; }
        syncSelectAll();
    });
    syncSelectAll();

    root.querySelectorAll('.exam-report-row').forEach(row => {
        const id = Number(row.dataset.reportId);
        row.querySelector('[data-report-act="copy"]')?.addEventListener('click', async event => {
            const report = reportById(id);
            // Ссылка хранится: копируем действующую, ничего не перевыпуская (старые ссылки без сохранённого ключа — выдача заново).
            if (report?.url) {
                toast(await copyToClipboard(report.url) ? 'Ссылка скопирована. Передайте её школе.' : 'Не удалось скопировать ссылку', 'ok');
                return;
            }
            if (report?.link_issued && !await confirmPopover(rowActionAnchor(event.currentTarget), 'Прежняя ссылка перестанет работать.', 'Перевыпустить')) { return; }
            try {
                const { url } = await api('issueReportLink', { report_id: id });
                toast(await copyToClipboard(url) ? 'Ссылка скопирована. Передайте её школе.' : 'Не удалось скопировать ссылку', 'ok');
                await load();
            } catch (err) { toast(ajaxErrorText(err, 'Не удалось выдать ссылку'), 'error'); }
        });
        row.querySelector('[data-report-act="revoke"]')?.addEventListener('click', async event => {
            if (!await confirmPopover(rowActionAnchor(event.currentTarget), 'Ссылка на отчёт перестанет работать, школа потеряет доступ.', 'Отозвать', { danger: true })) { return; }
            try {
                await api('revokeReportLink', { report_id: id, version: reportById(id).version });
                toast('Отчёт отозван');
                await load();
            } catch (err) { toast(ajaxErrorText(err, 'Не удалось отозвать отчёт'), 'error'); await load(); }
        });
        row.querySelector('[data-report-act="edit"]')?.addEventListener('click', () => {
            reporting = true;
            editingReport = id;
            reportPicked = new Set(reportById(id).participation_ids);
            render();
        });
    });
}

/** В режиме «Изменить состав» каждое переключение сразу сохраняется (с версией отчёта); при создании — только копится выбор. */
async function changeReportSelection(box) {
    const participationId = Number(box.dataset.participation);
    if (!editingReport) {
        if (box.checked) { reportPicked.add(participationId); } else { reportPicked.delete(participationId); }
        const next = root.querySelector('[data-report="next"]');
        if (next) { next.textContent = `Создать отчёт (${reportPicked.size})`; }
        syncSelectAll();
        return;
    }
    try {
        reports = await api(box.checked ? 'addReportMember' : 'removeReportMember', {
            report_id: editingReport, participation_id: participationId, version: reportById(editingReport).version,
        });
        if (box.checked) { reportPicked.add(participationId); } else { reportPicked.delete(participationId); }
    } catch (err) {
        box.checked = !box.checked;
        toast(ajaxErrorText(err, 'Не удалось изменить состав'), 'error');
        await loadReports();
        render();
    }
}

/** Выдаёт ссылку только что созданного отчёта и копирует её (как ссылки на запись): школе остаётся её передать. */
async function copyIssuedLink(reportId) {
    try {
        const { url } = await api('issueReportLink', { report_id: reportId });
        const copied = await copyToClipboard(url);
        toast(copied ? 'Отчёт создан, ссылка скопирована. Передайте её школе.' : 'Отчёт создан. Ссылку скопируйте кнопкой в списке.', copied ? 'ok' : 'error');
        await load();
    } catch (err) {
        toast(ajaxErrorText(err, 'Отчёт создан, но ссылку выдать не удалось'), 'error');
    }
}

async function saveReport() {
    const error = root.querySelector('#repError');
    try {
        const source = Number(root.querySelector('#repSource').value);
        reports = await api('saveReport', {
            event_id: query.event_id,
            title: root.querySelector('#repTitle').value,
            participation_ids: [...reportPicked],
            recipient_source_id: source || '',
            days: root.querySelector('#repDays').value,
        });
        const reportId = reports.report_id;
        resetReporting();
        render();
        await copyIssuedLink(reportId);
    } catch (err) {
        error.hidden = false;
        error.textContent = ajaxErrorText(err, 'Не удалось создать отчёт');
    }
}

async function approveSelected(event) {
    const anchor = event.currentTarget;
    if (approving || anchor.disabled || (anchor.dataset.approve === 'all' && selected.size)) return;
    const items = approvalItems(data.items, selected);
    if (!items.length) { toast('Нет работ, готовых к утверждению', 'error'); return; }
    approving = true;
    anchor.disabled = true;
    try {
        if (!await confirmPopover(anchor, `Утвердить работы (${items.length})?`, 'Утвердить')) return;
        const result = await api('approveAttempts', { items });
        toast(approvalSummaryText(result));
        lastSkipped = result.skipped || [];
        selecting = false;
        selected = new Set();
        await load();
    } catch (err) {
        toast(ajaxErrorText(err, 'Не удалось утвердить работы'), 'error');
    } finally { approving = false; anchor.disabled = false; }
}
