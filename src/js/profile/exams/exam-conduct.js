import { actionBarHtml, updateActionBar } from '../manage/action-bar.js';
import { renderStatTile } from '../components/stat-tile.js';
import { fieldPickerHtml, optionPickerBtnHtml } from '../picker.js';
/* ══════════════════════════════════════════════════════════════════════
   Экран «Проведение экзамена» (этап 8.1–8.2): доска сеанса — кто записан, кто начал, кто сдал, кто не явился, сколько осталось.
   Разметка — существующая: prof-seg (переключатель сеансов), prof-stat-tile (плитки), pr-row (участники), prof-state-pill, ctx-меню,
   поповер prof-grade-pop + gp-form (формы действий). Сеть — createApi(window.fsProfile.exams).

   Автообновление — повтор запроса раз в 30 с, пока экран на странице и вкладка видима; между запросами «остаток»
   уменьшается таймером от `seconds_left`. Перезагрузка страницы ничего не продлевает: дедлайн хранится на сервере.
   Права и список действий строки решает сервер (`actions`); клиент только рисует.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, toast, emptyState, openCtxMenu, openGradePopPositioned, closeGradePop, fmtDate } from '../utils.js';
import { ajaxErrorText } from '../../common/utils.js';
import { icoCalendarBoard, icoAlert } from '../../common/icons.js';
import { confirmPopover } from '../../common/components/popconfirm.js';
import { renderRowActions, rowActionAnchor } from '../../common/components/row-actions.js';
import { createApi } from '../api.js';
import { bindPhoneMask } from '../../common/input-masks.js';
import { examConfig, examSubjects, subjectPickerHtml, wireSubjectPicker, approvalBlockReason, approvableRows, approvalItems, approvalSummaryText, skippedListHtml, exportButtonsHtml, wireExportButtons, resultStatusPillHtml, seatOptions, sessionPickerLabel } from './exam-common.js';
import { openMoveSessionForm, openCancelSessionForm } from './exam-session-actions.js';
import { disabledReasonHtml, audienceSegHtml, searchHtml, groupSelectHtml, schoolSelectHtml, rowMatches, pruneView, UNREGISTERED } from './exam-row-filters.js';

const REFRESH_MS = 30000;
const TICK_MS = 1000;
const MIN_EXTENSION = 1;
const MAX_EXTENSION = 120;
const DEFAULT_EXTENSION = 10;

const ACTION_LABELS = {
    cancel: 'Отменить запись',
    delete_registration: 'Удалить запись',
    transfer: 'Назначить другой сеанс',
    extend: 'Продлить',
    arrival: 'Отметить приход',
    seat: 'Отметить место',
    assign_variant: 'Назначить вариант',
    open_work: 'Открыть работу',
    confirm_guest: 'Запись подтверждена',
    admit: 'Отозвать ссылку входа',
    entry_link: 'Выдать ссылку на вход',
    result_link: 'Скопировать ссылку результата',
    revoke_result_link: 'Отозвать ссылку результата',
    anonymize: 'Удалить данные гостя',
    delete_guest: 'Удалить заявку полностью (тест)',
    mark_entry_passed: 'Отметить: ссылка входа передана',
    mark_result_passed: 'Отметить: ссылка результата передана',
};

/** Оплата гостя → пилюля `prof-state-*` (оплачено — активная, ожидание — «скоро», остальное — нейтральная). */
const PAYMENT_PILL = { paid: 'prof-state-now', pending: 'prof-state-soon', accepted_manually: 'prof-state-soon' };


/** Промежуточные этапы прохождения — жёлтые, неявка — красная. */
const PROGRESS_PILL = {
    not_started: 'prof-state-wait',
    in_progress: 'prof-state-wait',
    submitted: 'prof-state-wait',
    missed: 'prof-state-err',
};

export function progressPillHtml(status, label) {
    return `<span class="prof-state-pill ${PROGRESS_PILL[status] || 'prof-state-done'}">${esc(label)}</span>`;
}

let requestedSessionId = 0;
const ALL_SESSIONS_LABEL = 'Все сеансы';
const ALL_SESSIONS_VALUE = 'all';

let handlers = {};
let root = null;
let api = null;
let board = null;
let sessionId = 0;
// Фильтры списка (как в «Результатах»): кого показывать, поиск по ФИО, группа учеников, школа гостей. Работают на клиенте по строкам доски.
const view = { audience: 'all', search: '', group: '', school: '', result: 'all' };
let unregistered = []; // ученики направления без записи: показываются, пока в фильтре групп выбран пункт «Незаписавшиеся»
let allSessions = false; // режим «Все сеансы»: список участников всего проведения; sessionId остаётся опорным сеансом
let pendingDate = ''; // день сеанса до смены предмета: сервер ищет у нового предмета сеанс на тот же день
let chosenSubject = ''; // предмет, выбранный переключателем; пусто — экран сам выбирает ближайший сеанс
let fetchedAt = 0;
let selecting = false;
let selected = new Set();
let approving = false;
let lastSkipped = [];
let refreshTimer = 0;
let tickTimer = 0;

/** Сеанс, который попросили открыть (с «Главной»); экран читает его при отрисовке. */
export function openExamConductFor(id) {
    requestedSessionId = Number(id) || 0;
}

export function requestedConductSession() {
    return requestedSessionId;
}

export function renderExamConduct(r, h = {}) {
    stopTimers();
    root = r;
    handlers = h;
    const cfg = examConfig();
    if (!cfg) {
        root.innerHTML = emptyState('prof-ktp', icoAlert(30), 'Данные экзаменов недоступны', '', true);
        return;
    }
    api = createApi(cfg);
    board = null;
    unregistered = [];
    pendingDate = '';
    sessionId = requestedSessionId;
    requestedSessionId = 0;
    // По умолчанию — «Все сеансы»; ссылка на конкретный сеанс (уведомление) открывает именно его.
    allSessions = 0 === sessionId;
    resetFilters();
    chosenSubject = '';
    resetSelection();
    root.innerHTML = '<div class="exam-conduct-loading">Загрузка…</div>';
    load();
    startTimers();
}

/* ── Данные ───────────────────────────────────────────────────────────── */
async function load() {
    const request = api;
    try {
        const all = allSessions ? 1 : 0;
        const params = sessionId ? { session_id: sessionId, all } : (chosenSubject ? { subject_key: chosenSubject, all, ...(pendingDate ? { date: pendingDate } : {}) } : { all });
        pendingDate = '';
        const data = await request('getConduct', params);
        if (request !== api) return;
        board = data.board || null;
    } catch (err) {
        if (request !== api) return;
        board = null;
        root.innerHTML = emptyState('prof-ktp', icoAlert(30), 'Не удалось загрузить сеанс', ajaxErrorText(err, 'Ошибка загрузки'), true);
        return;
    }
    if (board) {
        sessionId = board.session.id;
        if (board.can_manage_event === false && UNREGISTERED === view.group) view.group = '';
        allSessions = !!board.all; // при смене предмета режим («Все сеансы» или сеанс того же дня) решает сервер
        Object.assign(view, pruneView(view, board.rows));
    }
    fetchedAt = Date.now();
    await loadUnregistered();
    if (request === api) render();
}

/** Режим «Незаписавшиеся»: в фильтре групп выбран соответствующий пункт. */
function unregisteredMode() {
    return view.result === 'all' && board?.can_manage_event !== false && UNREGISTERED === view.group;
}

/** Список незаписавшихся учеников направления; вне режима не запрашивается. */
async function loadUnregistered() {
    if (!unregisteredMode() || !board) { return; }
    const request = api;
    try {
        const data = await request('getUnregistered', { session_id: board.session.id });
        if (request === api) unregistered = data.rows || [];
    } catch (err) {
        if (request !== api) return;
        unregistered = [];
        view.group = '';
        toast(ajaxErrorText(err, 'Не удалось загрузить незаписавшихся'), 'error');
    }
}

/** Незаписавшиеся под поиском по ФИО. */
function visibleUnregistered() {
    return unregistered.filter(r => rowMatches({ audience: 'student', name: r.name, group: '' }, { audience: 'student', search: view.search, group: '', school: '' }));
}

/** Ответ действия — свежая доска: перерисовываем без повторного запроса. */
function applyBoard(data) {
    board = data.board;
    allSessions = !!board.all;
    if (board.can_manage_event === false && UNREGISTERED === view.group) view.group = '';
    sessionId = board.session.id;
    fetchedAt = Date.now();
    render();
}

async function act(action, params, okText) {
    const request = api;
    try {
        const data = await request(action, Object.assign({ session_id: sessionId, all: allSessions ? 1 : 0 }, params));
        if (request !== api) return false;
        applyBoard(data);
        if (okText) { toast(okText); }
        return true;
    } catch (err) {
        toast(ajaxErrorText(err, 'Не удалось выполнить действие'), 'error');
        return false;
    }
}

function resetFilters() {
    Object.assign(view, { audience: 'all', search: '', group: '', school: '', result: 'all' });
}

/** Строки доски под фильтрами списка. */
function visibleRows() {
    return board.rows.filter(r => rowMatches(r, view) && matchesConductResult(r, view.result));
}

export function matchesConductResult(row, result) {
    return result === 'all' || row.result_status === result;
}

function reviewFiltersHtml() {
    const tabs = [
        ['all', 'Участники'], ['pending_review', 'На проверку'],
        ['ready', 'Готовы к утверждению'], ['approved', 'Утверждены'],
    ];
    return `<div class="prof-seg exam-results-segs" role="tablist" aria-label="Этап работы">${tabs.map(([key, label]) =>
        `<button type="button" role="tab" aria-selected="${view.result === key}" class="${view.result === key ? 'on' : ''}" data-result-view="${key}">${label}</button>`).join('')}</div>`;
}

/** Фильтры списка и панель действий — в одну строку: фильтры слева, кнопки справа. */
function controlsHtml() {
    const filters = filtersHtml();
    const actions = toolbar();
    return filters || actions ? `<div class="exam-conduct-controls">${filters}${actions}</div>` : '';
}

function filtersHtml() {
    if (!board.rows.length && !unregisteredMode()) { return ''; }
    return `<div class="exam-results-filters exam-conduct-filters">
        ${audienceSegHtml(view.audience)}
        ${searchHtml(view.audience, view.search, 'examConductSearch', true)}
        ${groupSelectHtml(board.rows, view.audience, view.group, board.can_manage_event !== false && view.result === 'all')}
        ${schoolSelectHtml(board.rows, view.audience, view.school)}
    </div>`;
}

function resetSelection() {
    selecting = false;
    selected = new Set();
    lastSkipped = [];
}

/* ── Таймеры ──────────────────────────────────────────────────────────── */
function stopTimers() {
    window.clearInterval(refreshTimer);
    window.clearInterval(tickTimer);
    refreshTimer = 0;
    tickTimer = 0;
}

/** Экран «Проведение» сейчас на виду (экраны кабинета смонтированы все сразу, видим один). */
function screenActive() {
    return !!root?.closest('.prof-screen')?.classList.contains('active');
}

function startTimers() {
    refreshTimer = window.setInterval(() => {
        if (!root || !root.isConnected) { stopTimers(); return; }
        if (document.hidden || !board || !screenActive()) { return; }
        load();
    }, REFRESH_MS);
    tickTimer = window.setInterval(() => {
        if (!root || !root.isConnected) { stopTimers(); return; }
        tick();
    }, TICK_MS);
}

/** «Остаток» идёт от значения сервера: клиент часов не доверяет и от своего времени дедлайн не считает. */
function tick() {
    const elapsed = Math.floor((Date.now() - fetchedAt) / 1000);
    root.querySelectorAll('[data-left]').forEach(el => {
        el.textContent = fmtLeft(Math.max(0, Number(el.dataset.left) - elapsed));
    });
}

export function fmtLeft(total) {
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = total % 60;
    const pad = n => String(n).padStart(2, '0');
    return h > 0 ? `${h}:${pad(m)}:${pad(s)}` : `${pad(m)}:${pad(s)}`;
}

/* ── Отрисовка ────────────────────────────────────────────────────────── */
function render() {
    if (!board) {
        // С выбранным предметом переключатель остаётся: иначе из предмета без экзаменов не вернуться.
        root.innerHTML = `<div class="exam-conduct">${subjectSwitcher()}${emptyState('prof-ktp', icoCalendarBoard(34), 'Экзамены не назначены.', 'Назначьте экзамен в разделе «Назначить экзамен».')}</div>`;
        wireSubject();
        return;
    }
    const s = board.session;
    // Поиск — на каждом нажатии и при автообновлении доска перерисовывается целиком: возвращаем фокус и каретку.
    const search = root.querySelector('#examConductSearch');
    const keepFocus = search && document.activeElement === search ? search.selectionStart : null;
    root.innerHTML = `
        <div class="exam-conduct">
            <div class="exam-conduct-nav">${subjectSwitcher()}${eventSwitcher()}${sessionSwitcher()}</div>
            <div class="exam-conduct-head">
                <div class="exam-conduct-titlebar">
                    <h2 class="exam-conduct-title">${esc(s.event_title)}</h2>
                    ${sessionMenuAllowed(s) && !allSessions ? '<button type="button" class="prof-btn prof-btn-sm prof-btn-ghost" data-session-menu aria-label="Действия с сеансом">⋯</button>' : ''}
                </div>
                <div class="exam-conduct-sub">${allSessions
                    ? `${ALL_SESSIONS_LABEL} · записано ${board.tiles.registered}`
                    : `${esc(fmtDate(s.date))} · ${esc(s.time_start)}–${esc(s.time_end)}${s.room_name ? ` · ${esc(s.room_name)}` : ''} · занято ${s.occupied} из ${s.capacity}`}</div>
            </div>
            ${reviewFiltersHtml()}
            ${controlsHtml()}
            ${unregisteredMode() || view.result !== 'all' ? '' : tilesHtml(tilesOf(visibleRows()))}
            ${board.warnings.map(w => `<div class="sc-notice exam-notice">${esc(w)}</div>`).join('')}
            ${skippedListHtml(lastSkipped, id => board.rows.find(r => r.attempt_id === id)?.name)}
            ${unregisteredMode() ? unregisteredListHtml() : ''}
            ${unregisteredMode() ? '' : board.rows.length
                ? (visibleRows().length
                    ? `<div class="pr-list">${visibleRows().map(rowHtml).join('')}</div>`
                    : `<div class="exam-conduct-empty">${view.result === 'all' ? 'Никого не найдено.' : 'Нет работ в выбранном статусе.'}</div>`)
                : view.result === 'all' && (board.holds || []).length ? '' : `<div class="exam-conduct-empty">${allSessions ? 'На экзамен пока никто не записан.' : 'На этот сеанс пока никто не записан.'}</div>`}
            ${view.result === 'all' && !unregisteredMode() && (board.holds || []).length ? `<div class="exam-conduct-subtitle">Ожидают оплаты</div><div class="pr-list">${board.holds.map(holdRowHtml).join('')}</div>` : ''}
        </div>`;
    wire();
    if (null !== keepFocus) {
        const field = root.querySelector('#examConductSearch');
        field?.focus();
        field?.setSelectionRange(keepFocus, keepFocus);
    }
}

/** Строки незаписавшихся: ФИО и группа, без действий. */
function unregisteredListHtml() {
    const rows = visibleUnregistered();
    if (!rows.length) { return '<div class="exam-conduct-empty">Незаписавшихся учеников нет.</div>'; }
    return `<div class="pr-list">${rows.map(r => `<div class="pr-row exam-conduct-row">
        <div class="pr-info"><div class="pr-name">${esc(r.name)}</div><div class="pr-sub">${esc(r.group)}</div></div>
        <span class="prof-state-pill prof-state-soon">Не записан</span>
    </div>`).join('')}</div>`;
}

/** Перенос и отмена — пока сеанс открыт и ни одна попытка не начата. */
function sessionMenuAllowed(s) {
    return board?.can_manage_event !== false && 'open' === s.status && !s.is_locked;
}

/** Панель действий над списком: утверждение работ и выгрузка (CSV, печать — только при обоих экспортных правах). */
function toolbar() {
    const unreg = unregisteredMode();
    const approval = unreg ? '' : approvalToolbar();
    const exports = (unreg ? visibleUnregistered().length : visibleRows().length) ? exportButtonsHtml() : '';
    const guest = view.result === 'all' ? participantButtonHtml() : '';
    if (!approval && !exports && !guest) { return ''; }
    return `<div class="exam-conduct-toolbar">${guest}${approval}${exports}</div>`;
}

/** «Добавить участника» (ученик или гость): пока сеанс открыт; вкладка «Гость» — только с правом на гостей и при наличии источника. Решает сервер. */
function participantButtonHtml() {
    const cfg = examConfig();
    if (allSessions || !cfg || 'open' !== board.session.status) { return ''; }
    return '<button type="button" class="prof-btn prof-btn-sm" data-add-participant>Добавить участника</button>';
}

/** Можно ли добавлять гостей: право и хотя бы один источник заявки. */
function canAddGuest() {
    const cfg = examConfig();
    return !!cfg && !!cfg.canManageGuests && !!(board.sources || []).length;
}

/** Панель массового утверждения: кнопка входа в режим выбора или «Отмена» и кнопка подтверждения. */
function approvalToolbar() {
    if (!approvableRows(visibleRows()).length && !selecting) { return ''; }
    if (!selecting) {
        return '<button type="button" class="prof-btn prof-btn-sm" data-approve="start">Утвердить работы</button>';
    }
    return `<button type="button" class="prof-btn prof-btn-sm" data-approve="all"${selected.size ? ' hidden' : ''}>Утвердить все</button>
        <button type="button" class="prof-btn prof-btn-sm" data-approve="cancel">Отмена</button>
        ${actionBarHtml(selected.size, [{ label: 'Утвердить', primary: true, attrs: 'data-approve="confirm"' }], 'data-approve="clear"', 'data-approve-bar')}`;
}

/** Переключатель предмета: показывается, когда у сотрудника больше одного предмета (как на экранах «Назначить», «Результаты»). */
function subjectSwitcher() {
    const current = chosenSubject || board?.event?.subject_key || '';
    return subjectPickerHtml(examSubjects(), current, 'examConductSubjectBtn');
}

function wireSubject() {
    const current = chosenSubject || board?.event?.subject_key || '';
    wireSubjectPicker('examConductSubjectBtn', examSubjects(), current, key => {
        // Выбранный сеанс переживает смену предмета: сервер найдёт у нового предмета сеанс на тот же день.
        pendingDate = allSessions || !board ? '' : board.session.date;
        chosenSubject = key;
        sessionId = 0;
        allSessions = view.result === 'all';
        resetSelection();
        load();
    });
}

/** Переключатель проведения: показывается, когда у предмета их больше одного; выбор открывает ближайший сеанс выбранного. */
function eventSwitcher() {
    const events = board.events || [];
    if (events.length < 2) { return ''; }
    return `<div class="exam-conduct-event"><span class="kp-label">Проведение</span>
        ${fieldPickerHtml(events.map(e => ({ value: e.session_id, label: e.title })), events.find(e => e.id === board.event.id)?.session_id, 'data-event aria-label="Проведение"')}</div>`;
}

/** Подпись выбора сеанса на доске включает число действующих записей. */
export function sessionLabel(x) {
    return sessionPickerLabel(x, 'registered');
}

/** Выбор сеанса — кнопка `kp-btn` как у предмета, без чипа; меню открывает wire(). */
function sessionSwitcher() {
    if (board.sessions.length < 2) { return ''; }
    const current = board.sessions.find(x => x.id === sessionId) || board.sessions[0];
    const text = allSessions ? ALL_SESSIONS_LABEL : sessionLabel(current);
    return `<div class="prof-ktp-pick exam-conduct-sessions"><span class="kp-label">Сеанс</span>${optionPickerBtnHtml(text, 'examConductSessionBtn', 'Сеанс')}</div>`;
}

/** Показатели плиток по строкам под фильтрами; правила подсчёта — как у `ExamConductViewService::tiles()` (отменённые записи не считаются). */
function tilesOf(rows) {
    const t = { registered: 0, started: 0, submitted: 0, missed: 0, pending: 0 };
    rows.filter(r => 'cancelled' !== r.registration_status).forEach(r => {
        t.registered++;
        if ('missed' === r.progress) { t.missed++; }
        if ('in_progress' === r.progress || 'submitted' === r.progress) { t.started++; }
        if ('submitted' === r.progress) { t.submitted++; }
        if ('pending_review' === r.result_status) { t.pending++; }
    });
    return t;
}

function tilesHtml(t) {
    const tile = (label, value) => renderStatTile({ label, value });
    return `<div class="prof-stat-tiles exam-conduct-tiles">
        ${tile('Записано', t.registered)}${tile('Начали', t.started)}${tile('Сдали', t.submitted)}${tile('Не явились', t.missed)}${tile('Ожидают проверки', t.pending)}
    </div>`;
}

/** Бейдж сеанса строки в режиме «Все сеансы»: день недели, кабинет, дата, время; по клику открывается этот сеанс. У гостя стоит в одной строке с пилюлями. */
function sessionBadgeHtml(r) {
    return allSessions && r.session
        ? `<button type="button" class="exam-conduct-session-badge" data-pick-session="${r.session.id}" data-tooltip-placement="anchor" data-tooltip="Открыть этот сеанс">${esc(sessionPickerLabel(board.sessions.find(s => s.id === r.session.id) || r.session))}</button>`
        : '';
}

function rowHtml(r) {
    const left = null !== r.seconds_left
        ? `<span class="exam-conduct-left" data-left="${r.seconds_left}">${fmtLeft(r.seconds_left)}</span>`
        : '';
    const passed = [r.entry_link_passed, r.result_link_passed].filter(Boolean).map(esc).join(' · ');
    const arrived = r.arrived_at ? `<span class="exam-conduct-arrived" title="Приход отмечен">приход ${esc(r.arrived_at.slice(11, 16))}</span>` : '';
    const seat = r.seat_no ? `<span class="exam-conduct-arrived" title="Место за компьютером">место ${r.seat_no}</span>` : '';
    const cancelled = 'cancelled' === r.registration_status;
    const pill = cancelled
        ? '<span class="prof-state-pill prof-state-done">Запись отменена</span>'
        : progressPillHtml(r.progress, r.progress_label);
    const result = 'none' === r.result_status ? '' : resultStatusPillHtml(r.result_status, r.result_status_label, r.audience, r.result_sent);
    const stamp = 'guest' !== r.audience ? sessionBadgeHtml(r) : '';
    const score = r.score ? `<span class="exam-conduct-score">${scoreText(r.score)}</span>` : '';

    return `<div class="pr-row exam-conduct-row${cancelled ? ' is-off' : ''}" data-reg="${r.registration_id}">
        ${selecting ? checkboxHtml(r) : ''}
        <div class="pr-info">
            <div class="pr-name">${esc(r.name)}</div>
            <div class="pr-sub">ID работы ${esc(r.participation_id)} · ${esc(r.audience_label)}${r.source ? ` · ${esc(r.source)}` : ''} ${r.variant_number ? ` · Вариант ${esc(r.variant_number)}` : ''} ${arrived} ${seat}</div>
            ${stamp}
            ${'guest' === r.audience ? guestPillsHtml(r) : ''}
            ${passed ? `<div class="pr-sub">${passed}</div>` : ''}
        </div>
        ${score}${left}${pill}${result}
        ${'guest' === r.audience ? guestLinkButtonHtml(r) : ''}
        ${conductActionsHtml(r, Boolean(examConfig()?.canAnonymizeGuests))}
    </div>`;
}

/**
 * Кнопка выдачи ссылки прямо в строке гостя (то же действие, что в меню «⋯»): ссылка входа — допущенному, ссылка результата — сдавшему.
 * Выдача ссылки входа допускает гостя к экзамену.
 */
function guestLinkButtonHtml(r) {
    if (r.actions.includes('entry_link')) {
        // Выданная ссылка копируется и перевыпускается из меню «⋯»; кнопка нужна, только пока ссылки нет.
        if (r.entry_link_url) { return ''; }
        return `<button type="button" class="prof-btn prof-btn-sm" data-link="entry_link">${r.entry_link_issued ? 'Перевыпустить ссылку' : 'Выдать ссылку'}</button>`;
    }
    if (r.actions.includes('result_link')) {
        return `<button type="button" class="prof-btn prof-btn-sm" data-link="result_link">${r.result_link_issued ? 'Перевыпустить ссылку результата' : 'Выдать ссылку результата'}</button>`;
    }
    return '';
}

/** У гостя независимые состояния, а не одна «галочка»: подтверждение записи сотрудником и оплата — отдельными пилюлями. */
function guestPillsHtml(r) {
    // Отметка сотрудника относится к действующей записи: у отменённой бейдж не показываем.
    const confirmed = r.staff_confirmed_at && 'cancelled' !== r.registration_status
        ? '<span class="prof-state-pill prof-state-now">Подтверждено</span>'
        : '';
    const pay = r.payment
        ? `<span class="prof-state-pill ${PAYMENT_PILL[r.payment.state] || 'prof-state-done'}">${r.payment.state === 'accepted_manually' ? '' : 'Оплата: '}${esc(r.payment.label)}</span>`
        : '<span class="prof-state-pill prof-state-done">Оплата: —</span>';

    return `<div class="exam-guest-pills">${sessionBadgeHtml(r)}${confirmed}${pay}</div>`;
}

/** Гости с бронью без записи: «Место удерживается до …» и ссылка на оплату (11a.7.7). Не строки доски: записи и попытки у них ещё нет. */
function holdRowHtml(h) {
    return `<div class="pr-row exam-conduct-row exam-hold-row" data-app="${h.application_id}">
        <div class="pr-info">
            <div class="pr-name">${esc(h.name)}</div>
            <div class="pr-sub">Гость${h.on_site ? ' · добавлен на месте' : ''} · Место удерживается до ${esc(h.hold_until)}</div>
        </div>
        <span class="prof-state-pill prof-state-soon">Ожидает оплаты</span>
        ${(h.actions || []).includes('copy_pay_link') && examConfig()?.canManageGuests ? '<button type="button" class="prof-btn prof-btn-sm" data-copy-pay>Скопировать ссылку на оплату</button>' : ''}
        ${(h.actions || []).includes('accept_free') && examConfig()?.canManageGuests ? '<button type="button" class="prof-btn prof-btn-sm" data-accept-free>Принять без оплаты</button>' : ''}
    </div>`;
}

/** Чекбокс режима выбора: у неготовых работ неактивен, причина — в подсказке. */
function checkboxHtml(r) {
    const reason = approvalBlockReason(r);
    const input = `<input type="checkbox" class="exam-conduct-check" data-attempt="${r.attempt_id || ''}" aria-label="Выбрать работу"
        ${reason ? 'disabled' : (selected.has(r.attempt_id) ? 'checked' : '')}>`;
    return disabledReasonHtml(input, reason);
}

/** «37 / 56 · 84» для ЕГЭ, «15 / 19 · оценка 4» для ОГЭ; при незавершённой проверке вторичного балла нет. */
export function scoreText(sc) {
    const base = `${sc.primary} / ${sc.primary_max}`;
    if (sc.pending) { return `${esc(base)} · проверка не завершена`; }
    if (null !== sc.secondary) { return `${esc(base)} · ${sc.secondary}`; }
    if (null !== sc.grade) { return `${esc(base)} · оценка ${sc.grade}`; }
    return esc(base);
}

/** Массовое утверждение: отправляет выбранные (или все готовые), показывает итог и закрывает режим выбора. */
async function approveSelected(event) {
    const anchor = event.currentTarget;
    const request = api;
    if (approving || anchor.disabled || (anchor.dataset.approve === 'all' && selected.size)) return;
    const items = approvalItems(visibleRows(), selected);
    if (!items.length) { toast('Нет работ, готовых к утверждению', 'error'); return; }
    approving = true;
    anchor.disabled = true;
    try {
        if (!await confirmPopover(anchor, `Утвердить работы (${items.length})?`, 'Утвердить')) return;
        if (request !== api) return;
        const result = await request('approveAttempts', { session_id: sessionId, all: allSessions ? 1 : 0, items });
        if (request !== api) return;
        toast(approvalSummaryText(result));
        lastSkipped = result.skipped || [];
        selecting = false;
        selected = new Set();
        applyBoard(result);
    } catch (err) {
        toast(ajaxErrorText(err, 'Не удалось утвердить работы'), 'error');
    } finally { approving = false; anchor.disabled = false; }
}

/** Выборка выгрузки и печати: текущие фильтры — только показанные строки; без фильтров — весь сеанс. */
function exportParams() {
    if (unregisteredMode()) {
        const rows = visibleUnregistered();
        return { session_id: board.session.id, person_ids: rows.length === unregistered.length ? [] : rows.map(r => r.person_id) };
    }
    const rows = visibleRows();
    const params = { session_id: sessionId, all: allSessions ? 1 : 0 };
    if (rows.length !== board.rows.length) { params.registration_ids = rows.map(r => r.registration_id); }
    return params;
}

/* ── Действия ─────────────────────────────────────────────────────────── */
function wire() {
    wireSubject();
    root.querySelectorAll('[data-result-view]').forEach(button => button.addEventListener('click', () => {
        view.result = button.dataset.resultView;
        if (view.group === UNREGISTERED) view.group = '';
        resetSelection();
        if (allSessions && view.result !== 'all') {
            allSessions = false;
            load();
        } else render();
    }));
    root.querySelectorAll('.exam-conduct-filters [data-audience]').forEach(btn => btn.addEventListener('click', () => {
        view.audience = btn.dataset.audience;
        Object.assign(view, { group: '', school: '' });
        render();
    }));
    root.querySelector('#examConductSearch')?.addEventListener('input', e => { view.search = e.target.value; render(); });
    root.querySelectorAll('.exam-conduct-filters [data-view]').forEach(sel => sel.addEventListener('change', async () => {
        view[sel.dataset.view] = sel.value;
        resetSelection();
        await loadUnregistered();
        render();
    }));
    root.querySelector('[data-event]')?.addEventListener('change', e => {
        sessionId = Number(e.target.value);
        allSessions = view.result === 'all';
        resetSelection();
        load();
    });
    root.querySelectorAll('[data-pick-session]').forEach(badge => badge.addEventListener('click', () => {
        allSessions = false;
        sessionId = Number(badge.dataset.pickSession);
        resetSelection();
        load();
    }));
    const sessionBtn = root.querySelector('#examConductSessionBtn');
    if (sessionBtn) {
        sessionBtn.onclick = () => openCtxMenu(
            sessionBtn,
            (board.can_all === false || view.result !== 'all' ? [] : [{ v: ALL_SESSIONS_VALUE, label: ALL_SESSIONS_LABEL, active: allSessions }])
                .concat(board.sessions.map(x => ({ v: String(x.id), label: sessionLabel(x), active: !allSessions && x.id === sessionId }))),
            v => {
                const all = ALL_SESSIONS_VALUE === v;
                if (all ? allSessions : (!allSessions && Number(v) === sessionId)) { return; }
                allSessions = all;
                if (!all) { sessionId = Number(v); }
                resetSelection();
                load();
            }
        );
    }
    wireExportButtons(root, api, exportParams, unregisteredMode()
        ? { csv: 'exportUnregistered', print: 'printUnregistered' }
        : { csv: 'exportParticipants', print: 'printList' });
    root.querySelector('[data-approve="start"]')?.addEventListener('click', () => { selecting = true; selected = new Set(); render(); });
    root.querySelector('[data-approve="cancel"]')?.addEventListener('click', () => { selecting = false; selected = new Set(); render(); });
    root.querySelector('[data-approve="confirm"]')?.addEventListener('click', approveSelected);
    root.querySelector('[data-approve="all"]')?.addEventListener('click', approveSelected);
    root.querySelector('[data-approve="clear"]')?.addEventListener('click', () => {
        selected.clear();
        root.querySelectorAll('.exam-conduct-check:checked').forEach(box => { box.checked = false; box.dispatchEvent(new Event('change', { bubbles: true })); });
        root.querySelector('[data-approve="all"]')?.focus();
    });
    root.querySelectorAll('.exam-conduct-check').forEach(box => box.addEventListener('change', () => {
        const id = Number(box.dataset.attempt);
        if (box.checked) { selected.add(id); } else { selected.delete(id); }
        updateActionBar(root.querySelector('[data-approve-bar]'), selected.size);
        const all = root.querySelector('[data-approve="all"]');
        if (all) all.hidden = selected.size > 0;
    }));
    root.querySelectorAll('.exam-hold-row [data-copy-pay]').forEach(btn => btn.addEventListener('click', async () => {
        const applicationId = Number(btn.closest('.exam-hold-row').dataset.app);
        try {
            const r = await api('issuePayLink', { application_id: applicationId });
            try {
                await navigator.clipboard.writeText(r.pay_url);
                toast('Ссылка на оплату скопирована. Прежняя перестала работать.');
            } catch {
                const pop = document.getElementById('profGradePop');
                if (pop) { showLinkPop(pop, 'Ссылка на оплату', 'Передайте гостю ссылку — она показана один раз.', 'Ссылка на оплату', r.pay_url); openGradePopPositioned(pop, btn); }
            }
        } catch (err) {
            toast(ajaxErrorText(err, 'Не удалось выдать ссылку'), 'error');
        }
    }));
    root.querySelectorAll('.exam-hold-row [data-accept-free]').forEach(btn => btn.addEventListener('click', () => {
        const applicationId = Number(btn.closest('.exam-hold-row').dataset.app);
        const hold = (board.holds || []).find(h => h.application_id === applicationId);
        openReasonForm(btn, {
            title: 'Принять без оплаты',
            submit: 'Принять',
            confirm: `Принять ${hold ? hold.name : 'гостя'} без оплаты? Запись будет подтверждена, платить не потребуется.`,
            run: reason => act('acceptHold', { application_id: applicationId, reason }, 'Гость принят без оплаты'),
        });
    }));
    root.querySelector('[data-add-participant]')?.addEventListener('click', e => openParticipantForm(e.currentTarget));
    root.querySelector('[data-session-menu]')?.addEventListener('click', e => {
        const s = Object.assign({ date: board.session.date, time_start: board.session.time_start }, board.session);
        const ctx = { api, anchor: e.currentTarget, session: s, rooms: board.rooms, onDone: () => { load(); } };
        openCtxMenu(e.currentTarget, [{ v: 'move', label: 'Перенести сеанс' }, { v: 'cancel', label: 'Отменить сеанс' }],
            v => ('move' === v ? openMoveSessionForm(ctx) : openCancelSessionForm(ctx)), { alignRight: true });
    });
    root.querySelectorAll('.exam-conduct-row [data-link]').forEach(btn => btn.addEventListener('click', () => {
        const row = board.rows.find(r => r.registration_id === Number(btn.closest('.exam-conduct-row').dataset.reg));
        if (!row) { return; }
        if ('entry_link' === btn.dataset.link && btn.hasAttribute('data-copy-stored') && row.entry_link_url) {
            copyStoredLink(row.entry_link_url, btn);
            return;
        }
        runAction(btn.dataset.link, row, btn);
    }));
    root.querySelectorAll('.exam-conduct-row [data-row-action]').forEach(btn => btn.addEventListener('click', () => {
        const row = board.rows.find(r => r.registration_id === Number(btn.closest('.exam-conduct-row').dataset.reg));
        if (row) runAction(btn.dataset.rowAction, row, rowActionAnchor(btn));
    }));
}

export function conductActionsHtml(row, canAnonymize = false) {
    const actions = row.actions.filter(action => !['anonymize', 'delete_guest'].includes(action) || canAnonymize);
    const commands = actions.map(action => ({
        label: actionLabel(action, row),
        icon: action === 'open_work' ? 'view' : ['delete_registration', 'delete_guest'].includes(action) ? 'delete' : undefined,
        class: ['anonymize', 'delete_guest', 'delete_registration'].includes(action) ? 'fs-text-danger' : '',
        'data-row-action': action,
    }));
    if (row.entry_link_url && actions.includes('entry_link')) {
        commands.unshift({ label: 'Скопировать ссылку', 'data-row-action': 'copy_entry_link' });
    }
    return renderRowActions(commands, { variant: 'icons' });
}

function actionLabel(action, row) {
    if ('arrival' === action && row.arrived_at) { return 'Снять отметку прихода'; }
    if ('seat' === action && row.seat_no) { return 'Изменить место'; }
    if ('confirm_guest' === action && row.staff_confirmed_at) { return 'Снять подтверждение записи'; }
    if ('entry_link' === action && row.entry_link_issued) { return 'Перевыпустить ссылку на вход'; }
    if ('mark_entry_passed' === action && row.entry_link_passed) { return 'Снять отметку: ссылка входа передана'; }
    if ('mark_result_passed' === action && row.result_link_passed) { return 'Снять отметку: ссылка результата передана'; }
    if ('result_link' === action && row.result_link_issued) { return 'Скопировать ссылку результата (выдать новую)'; }
    return ACTION_LABELS[action];
}

/** Копирует уже выданную ссылку входа без перевыпуска; при сбое буфера — окно для ручного копирования. */
async function copyStoredLink(url, anchor) {
    try {
        await navigator.clipboard.writeText(url);
        toast('Ссылка скопирована. Передайте её участнику.');
    } catch {
        const pop = document.getElementById('profGradePop');
        if (pop) {
            showLinkPop(pop, 'Ссылка на вход', 'Скопируйте ссылку и передайте её участнику.', 'Ссылка на вход', url);
            openGradePopPositioned(pop, anchor);
        }
    }
}

/** Ссылка гостя (вход или результат) отдаётся один раз: копируется в буфер; при сбое буфера — показывается в окне для ручного копирования. */
async function issueGuestLink(row, anchor, { apiKey, issued, title, label }) {
    if (issued && !await confirmPopover(anchor, 'Прежняя ссылка перестанет работать.', 'Перевыпустить')) { return; }
    try {
        const r = await api(apiKey, { participation_id: row.participation_id });
        try {
            await navigator.clipboard.writeText(r.url);
            toast('Ссылка скопирована. Передайте её участнику.');
        } catch {
            const pop = document.getElementById('profGradePop');
            if (pop) {
                showLinkPop(pop, title, 'Скопируйте ссылку и передайте её участнику.', label, r.url);
                openGradePopPositioned(pop, anchor);
            }
        }
        load();
    } catch (err) {
        toast(ajaxErrorText(err, 'Не удалось выдать ссылку'), 'error');
    }
}

/** Убирает отменённую запись ученика из списка (подтверждение — запись не вернуть). */
async function deleteRegistration(row, anchor) {
    if (!await confirmPopover(anchor, `Удалить отменённую запись: ${row.name}? Вернуть её будет нельзя.`, 'Удалить', { danger: true })) { return; }
    act('deleteRegistration', { registration_id: row.registration_id }, 'Запись удалена');
}

/** Отметка «ссылка передана»: поставить или, если уже стоит, снять (на случай ошибочного нажатия). */
function toggleLinkPassed(row, purpose, passedLabel) {
    act('markLinkPassed', { participation_id: row.participation_id, purpose, passed: passedLabel ? 0 : 1 }, passedLabel ? 'Отметка снята' : 'Отмечено');
}

function runAction(action, row, anchor) {
    switch (action) {
        case 'cancel': openReasonForm(anchor, { title: 'Отменить запись', submit: 'Отменить запись', confirm: `Отменить запись: ${row.name}?`, run: reason => act('cancelRegistration', { registration_id: row.registration_id, reason }, 'Запись отменена') }); break;
        case 'delete_registration': deleteRegistration(row, anchor); break;
        case 'transfer': openTransferForm(anchor, row); break;
        case 'extend': openExtendForm(anchor, row); break;
        // Меню из пункта меню: openCtxMenu закрывает себя после колбэка и закрыл бы только что открытое меню мест.
        case 'seat': setTimeout(() => openSeatMenu(anchor, row), 0); break;
        case 'assign_variant': setTimeout(() => {
            const items = (row.variant_options || []).map(v => ({v: String(v.id), label: `Вариант ${v.number}`, active: Number(v.id) === Number(row.variant_assessment_id)}));
            openCtxMenu(anchor, items, value => act('assignPaperVariant', {registration_id: row.registration_id, registration_session_id: row.session?.id ?? sessionId, assessment_id: Number(value)}, 'Вариант назначен'), {alignRight:true});
        }, 0); break;
        case 'arrival': act('markArrival', { registration_id: row.registration_id, arrived: row.arrived_at ? 0 : 1 }); break;
        case 'confirm_guest': act('confirmGuest', { participation_id: row.participation_id, confirmed: row.staff_confirmed_at ? 0 : 1 }, row.staff_confirmed_at ? 'Подтверждение снято' : 'Запись подтверждена'); break;
        case 'admit': act('admitGuest', { participation_id: row.participation_id, admitted: 0 }, 'Ссылка входа отозвана'); break;
        case 'copy_entry_link': copyStoredLink(row.entry_link_url, anchor); break;
        case 'entry_link': issueGuestLink(row, anchor, { apiKey: 'issueEntryLink', issued: row.entry_link_issued, title: 'Ссылка на вход', label: 'Ссылка на вход' }); break;
        case 'result_link': issueGuestLink(row, anchor, { apiKey: 'issueResultLink', issued: row.result_link_issued, title: 'Ссылка результата', label: 'Ссылка результата' }); break;
        case 'anonymize': openReasonForm(anchor, {
            title: 'Удалить данные гостя', submit: 'Удалить',
            confirm: `Удалить данные гостя ${row.name}? ФИО и контакты будут стёрты, ссылки перестанут работать. Отменить нельзя.`,
            run: reason => act('anonymizeGuest', { participant_id: row.participant_id, reason }, 'Данные гостя удалены'),
        }); break;
        case 'delete_guest':
            confirmPopover(anchor,
                `Удалить гостя ${row.name} полностью? Заявка, запись, ключи и строки журнала будут стёрты без следа (для тестовых заявок). Если гость уже начинал работу, оплачивал или есть в отчёте школы — удаление будет отклонено.`,
                'Удалить', { danger: true }
            ).then(ok => { if (ok) { act('deleteGuest', { participant_id: row.participant_id }, 'Заявка удалена'); } });
            break;
        case 'mark_entry_passed': toggleLinkPassed(row, 'entry', row.entry_link_passed); break;
        case 'mark_result_passed': toggleLinkPassed(row, 'result', row.result_link_passed); break;
        case 'revoke_result_link': act('revokeResultLink', { participation_id: row.participation_id }, 'Ссылка результата отозвана'); break;
        case 'open_work': handlers.openWorkReview?.('attempt', row.attempt_id); break;
        default: break;
    }
}

/** Поповер с полем причины; `fields` — HTML дополнительных полей перед причиной. */
function openPop(anchor, { title, fieldsHtml = '', submit, onSubmit, confirmation = '', danger = false }) {
    const pop = document.getElementById('profGradePop');
    if (!pop) { return; }
    pop.innerHTML = `<div class="gp-form gp-exam">
        <div class="gp-title">${esc(title)}</div>
        ${fieldsHtml}
        <label class="gp-field gp-field--top"><span>Причина</span><textarea id="ecReason" rows="3" maxlength="500"></textarea></label>
        <div class="gp-error" id="ecError" role="alert" hidden></div>
        <p class="gp-warn" data-ec="warning" hidden>${esc(confirmation)}</p>
        <div class="gp-row gp-form-actions">
            <button type="button" class="prof-btn prof-btn-sm" data-ec="cancel">Закрыть</button>
            <button type="button" class="prof-btn prof-btn-sm prof-btn-primary" data-ec="ok">${esc(confirmation ? 'Продолжить' : submit)}</button>
        </div>
    </div>`;
    const $ = sel => pop.querySelector(sel);
    const showError = text => { const box = $('#ecError'); box.hidden = false; box.textContent = text; };
    const cancel = $('[data-ec="cancel"]');
    const ok = $('[data-ec="ok"]');
    const reasonInput = $('#ecReason');
    let confirming = false;
    function setConfirming(value) {
        confirming = value;
        $('[data-ec="warning"]').hidden = !value;
        reasonInput.readOnly = value;
        cancel.textContent = value ? 'Назад' : 'Закрыть';
        ok.textContent = value || !confirmation ? submit : 'Продолжить';
        ok.classList.toggle('prof-btn-danger', value && danger);
        ok.classList.toggle('prof-btn-primary', !(value && danger));
    }
    cancel.addEventListener('click', () => {
        if (confirming) { setConfirming(false); reasonInput.focus(); }
        else closeGradePop();
    });
    ok.addEventListener('click', async () => {
        if (ok.disabled) return;
        const reason = reasonInput.value.trim();
        if (!reason) { showError('Укажите причину.'); return; }
        $('#ecError').hidden = true;
        if (confirmation && !confirming) { setConfirming(true); return; }
        ok.disabled = cancel.disabled = true;
        try {
            const err = await onSubmit(reason, $);
            if (!ok.isConnected) return;
            if (false === err) return;
            if (err) showError(err);
            else closeGradePop();
        } catch (err) {
            if (ok.isConnected) showError(err.message);
        } finally {
            ok.disabled = cancel.disabled = false;
        }
    });
    openGradePopPositioned(pop, anchor);
}

function openReasonForm(anchor, o) {
    openPop(anchor, {
        title: o.title,
        submit: o.submit,
        confirmation: o.confirm,
        danger: o.submit === 'Удалить' || o.submit === 'Отменить запись',
        onSubmit: async reason => {
            return await o.run(reason) ? '' : false;
        },
    });
}

/** Меню мест сеанса записи: от 1 до вместимости, занятые другими не предлагаются; «Снять место» — у посаженного. */
function openSeatMenu(anchor, row) {
    const own = row.session || board.session; // в «Все сеансы» у строки свой сеанс, иначе сеанс доски
    const taken = board.rows
        .filter(r => r.registration_id !== row.registration_id && (r.session?.id ?? board.session.id) === own.id)
        .map(r => r.seat_no);
    const items = seatOptions(own.capacity, taken, row.seat_no);
    if (!items.length) { toast('Свободных мест в кабинете нет', 'error'); return; }
    openCtxMenu(anchor, items, v => act('setSeat', { registration_id: row.registration_id, seat_no: Number(v) }, '0' === v ? 'Место снято' : `Место ${v}`), { alignRight: true });
}

function openTransferForm(anchor, row) {
    const options = board.sessions.filter(x => x.id !== (row.session?.id ?? sessionId) && x.free > 0 && 'open' === x.status && !x.is_past);
    openPop(anchor, {
        title: 'Назначить другой сеанс',
        submit: 'Перенести',
        fieldsHtml: options.length
            ? `<label class="gp-field"><span>Сеанс</span>${fieldPickerHtml(options.map(x => ({ value: x.id, label: sessionPickerLabel(x, 'free') })), undefined, 'id="ecTarget" aria-label="Сеанс"')}</label>`
            : '<div class="gp-warn">Нет другого сеанса со свободным местом.</div>',
        onSubmit: async (reason, $) => {
            const target = $('#ecTarget');
            if (!target) { return 'Нет другого сеанса со свободным местом.'; }
            return await act('transferRegistration', { registration_id: row.registration_id, target_session_id: target.value, reason }, 'Запись перенесена') ? '' : false;
        },
    });
}

function openExtendForm(anchor, row) {
    openPop(anchor, {
        title: 'Продлить попытку',
        submit: 'Продлить',
        fieldsHtml: `<label class="gp-field"><span>Минут</span><input type="number" id="ecMinutes" min="${MIN_EXTENSION}" max="${MAX_EXTENSION}" value="${DEFAULT_EXTENSION}"></label>`,
        onSubmit: async (reason, $) => {
            const minutes = Number($('#ecMinutes').value);
            if (!Number.isInteger(minutes) || minutes < MIN_EXTENSION || minutes > MAX_EXTENSION) {
                return `Продлить можно на срок от ${MIN_EXTENSION} до ${MAX_EXTENSION} минут.`;
            }
            const ok = await act('extendAttempt', { attempt_id: row.attempt_id, minutes, reason }, 'Попытка продлена');
            return ok ? '' : 'Не удалось продлить попытку.';
        },
    });
}

/* ── Добавить участника: ученик или гость ─────────────────────────────── */

/** Один диалог на двоих: вкладка «Ученик» записывает ученика насильно, «Гость» — прежняя форма гостя на месте. */
function openParticipantForm(anchor) {
    const pop = document.getElementById('profGradePop');
    if (!pop) { return; }
    const tabs = [['student', 'Ученик'], ...(canAddGuest() ? [['guest', 'Гость']] : [])];
    // Кнопка стоит у правого края панели: форма выравнивается по её правой границе и раскрывается влево.
    // Ширина известна только после отрисовки содержимого, поэтому позиция пересчитывается после каждой.
    const place = () => openGradePopPositioned(pop, anchor, { alignEnd: true });
    const draw = kind => {
        pop.innerHTML = `<div class="gp-form gp-exam">
            <div class="gp-title">Добавить участника</div>
            ${tabs.length > 1 ? `<div class="prof-seg" role="group" aria-label="Кого добавить">${tabs.map(([key, label]) =>
        `<button type="button" class="${kind === key ? 'on' : ''}" data-kind="${key}">${label}</button>`).join('')}</div>` : ''}
            <div id="ecParticipantBody"></div>
        </div>`;
        pop.querySelectorAll('[data-kind]').forEach(btn => btn.addEventListener('click', () => draw(btn.dataset.kind)));
        const body = pop.querySelector('#ecParticipantBody');
        if ('guest' === kind) { renderGuestTab(pop, body); } else { renderStudentTab(pop, body, place); }
        place();
    };
    draw('student');
}

/** Экстренный подбор всех активных учеников, включая неявку и запись на другой сеанс. */
async function renderStudentTab(pop, body, place) {
    const requestKey = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()) + Math.random();
    body.innerHTML = '<div class="gp-warn">Загрузка списка…</div>';
    let rows = [];
    try {
        rows = (await api('getUnregistered', { session_id: sessionId, for_admission: 1 })).rows || [];
    } catch (err) {
        body.innerHTML = `<div class="gp-error" role="alert">${esc(ajaxErrorText(err, 'Не удалось загрузить список учеников'))}</div>`;
        place();
        return;
    }
    let chosen = null;
    body.innerHTML = `<form id="ecStudentForm">
        <label class="gp-field gp-field--top"><span>Ученик</span><input type="search" id="ecStudentSearch" placeholder="Начните вводить фамилию" autocomplete="off"></label>
        <div class="exam-student-list" id="ecStudentList"></div>
        <div class="gp-error" id="ecStudentError" role="alert" hidden></div>
        <div class="gp-row">
            <button type="submit" class="prof-btn prof-btn-sm prof-btn-primary" id="ecStudentSubmit" disabled>Добавить</button>
            <button type="button" class="prof-btn prof-btn-sm" data-ec="cancel">Закрыть</button>
        </div>
    </form>`;
    const search = body.querySelector('#ecStudentSearch');
    const list = body.querySelector('#ecStudentList');
    const submit = body.querySelector('#ecStudentSubmit');
    const errorBox = body.querySelector('#ecStudentError');
    const drawList = () => {
        const q = search.value.trim().toLowerCase();
        const found = rows.filter(r => !q || r.name.toLowerCase().includes(q)).slice(0, 8);
        list.innerHTML = found.length
            ? found.map(r => `<button type="button" class="exam-student-row${chosen === r.person_id ? ' on' : ''}" data-pid="${r.person_id}">${esc(r.name)}${r.group ? ` <span class="exam-student-meta">${esc(r.group)}</span>` : ''}</button>`).join('')
            : '<div class="exam-student-meta">Никого не найдено</div>';
        list.querySelectorAll('[data-pid]').forEach(btn => btn.addEventListener('click', () => {
            chosen = Number(btn.dataset.pid);
            submit.disabled = false;
            drawList();
        }));
    };
    search.addEventListener('input', drawList);
    drawList();
    body.querySelector('[data-ec="cancel"]').addEventListener('click', closeGradePop);
    place();
    body.querySelector('#ecStudentForm').addEventListener('submit', async ev => {
        ev.preventDefault();
        if (null === chosen) { return; }
        errorBox.hidden = true;
        submit.disabled = true;
        try {
            applyBoard(await api('addStudent', { session_id: sessionId, all: allSessions ? 1 : 0, person_id: chosen, request_key: requestKey }));
            closeGradePop();
            toast('Ученик записан на сеанс');
        } catch (err) {
            submit.disabled = false;
            errorBox.hidden = false;
            errorBox.textContent = ajaxErrorText(err, 'Не удалось записать ученика');
        }
    });
}

/* ── Гость на месте (11a.7) ───────────────────────────────────────────── */

/** Сначала форма, потом (при похожем госте) подтверждение, в конце — ссылка на оплату один раз. Оплата — только по ссылке. */
function renderGuestTab(pop, body) {
    const requestKey = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()) + Math.random();
    const field = (name, label, required = false) => 'phone' === name
        ? `<label class="gp-field"><span>${label}</span><input type="tel" name="${name}" inputmode="tel" autocomplete="off" placeholder="+7 (___) ___-__-__"${required ? ' required' : ''}></label>`
        : `<label class="gp-field"><span>${label}</span><input type="text" name="${name}" maxlength="100"${required ? ' required' : ''}></label>`;
    body.innerHTML = `<form id="ecGuestForm">
        <label class="gp-field"><span>Источник</span>${fieldPickerHtml(board.sources.map(x => ({ value: x.id, label: x.label })), undefined, 'name="source_id" aria-label="Источник"')}</label>
        ${field('last_name', 'Фамилия', true)}${field('first_name', 'Имя', true)}${field('middle_name', 'Отчество')}${field('phone', 'Телефон')}${field('messenger', 'Мессенджер')}
        <label class="gp-field gp-field--check gp-field--line"><input type="checkbox" name="consents[]" value="pd_processing" checked><span>Согласие на обработку персональных данных получено</span></label>
        <label class="gp-field gp-field--check gp-field--line"><input type="checkbox" name="consents[]" value="pd_transfer" checked><span>Согласие на передачу результата школе получено</span></label>
        <div class="gp-error" id="ecGuestError" role="alert" hidden></div>
        <div class="gp-row">
            <button type="submit" class="prof-btn prof-btn-sm prof-btn-primary">Добавить</button>
            <button type="button" class="prof-btn prof-btn-sm" data-ec="cancel">Закрыть</button>
        </div>
    </form>`;
    const form = pop.querySelector('#ecGuestForm');
    const errorBox = pop.querySelector('#ecGuestError');
    bindPhoneMask(form.querySelector('[name="phone"]'));
    const showError = text => { errorBox.hidden = false; errorBox.textContent = text; };
    pop.querySelector('[data-ec="cancel"]').addEventListener('click', closeGradePop);
    let confirmed = 0;
    form.addEventListener('submit', async ev => {
        ev.preventDefault();
        errorBox.hidden = true;
        // Телефон — ровно 11 цифр (маска +7 (999) 000-00-00), как на публичных формах.
        const phoneDigits = String(form.elements.phone.value).replace(/\D/g, '');
        if ('7' === phoneDigits && '+7 (' === form.elements.phone.value) { form.elements.phone.value = ''; }
        else if (phoneDigits && 11 !== phoneDigits.length) { showError('Укажите телефон полностью: 11 цифр.'); return; }
        const data = new FormData(form);
        data.set('source_id', form.querySelector('[name="source_id"]').value);
        const params = { session_id: sessionId, request_key: requestKey, confirmed };
        data.forEach((v, k) => { if ('consents[]' !== k) { params[k] = v; } });
        params.consents = data.getAll('consents[]');
        try {
            const r = await api('addGuest', params);
            if ('needs_confirmation' === r.status) {
                confirmed = 1;
                const names = (r.candidates || []).map(c => esc(c.name || 'похожий гость')).join(', ');
                showError(`Уже есть похожий гость (${names}). Нажмите «Добавить» ещё раз, если это другой человек.`);
                return;
            }
            showGuestLink(pop, r);
            load();
        } catch (err) {
            showError(ajaxErrorText(err, 'Не удалось добавить гостя'));
        }
    });
}

/** Ссылка на оплату показывается один раз; потерянную можно выпустить заново из строки гостя. */
function showGuestLink(pop, r) {
    const note = `Место удерживается ${r.seconds_left ? `ещё ${Math.ceil(r.seconds_left / 60)} мин` : 'недолго'}. Передайте ссылку на оплату — она показана один раз.`;
    showLinkPop(pop, 'Гость добавлен', note, 'Ссылка на оплату', r.pay_url);
}

/** Поповер со ссылкой, выделенной для копирования, и кнопкой «Скопировать». */
function showLinkPop(pop, title, note, label, url) {
    pop.innerHTML = `<div class="gp-form gp-exam">
        <div class="gp-title">${esc(title)}</div>
        <div class="gp-warn">${esc(note)}</div>
        <label class="gp-field gp-field--top"><span>${esc(label)}</span><input type="text" readonly value="${esc(url)}" id="ecLinkUrl"></label>
        <div class="gp-row">
            <button type="button" class="prof-btn prof-btn-sm prof-btn-primary" data-ec="copy">Скопировать ссылку</button>
            <button type="button" class="prof-btn prof-btn-sm" data-ec="cancel">Закрыть</button>
        </div>
    </div>`;
    const input = pop.querySelector('#ecLinkUrl');
    input.select();
    pop.querySelector('[data-ec="cancel"]').addEventListener('click', closeGradePop);
    pop.querySelector('[data-ec="copy"]').addEventListener('click', async () => {
        try { await navigator.clipboard.writeText(url); toast('Ссылка скопирована'); } catch { input.select(); }
    });
}
