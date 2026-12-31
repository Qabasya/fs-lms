/* ══════════════════════════════════════════════════════════════════════
   Экран «Работы» (D3, .docs/Tasks.md) — один список работ прошедших занятий
   групп преподавателя. Сортировка: «По выдаче» (занятия от новых к старым,
   как раньше) или «Новые сдачи» (сверху работы со свежими сдачами учеников).

   Список грузится порциями: первые работы сразу, следующие — когда нижний край
   списка подходит к экрану. Фильтры — группа, тип работы и быстрый статус
   («Все / Ждут проверки / Есть несдавшие») — считает сервер, иначе порция после
   клиентского фильтра оказывалась бы неполной.

   Шаг 1 — список работ; шаг 2 — ученики выбранной работы: сдавший открывается на
   экран проверки (D2), не сдавшему можно «Засчитать» (максимальный балл).
   Экзамены и контрольные в этот список не входят.

   Источник: window.fsProfile.{groups, works:{nonce,actions}}.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, emptyState, fmtDate, toast } from './utils.js';
import { icoInbox } from '../common/icons.js';
import { createApi } from './api.js';
import { groupPickerBtnHtml, openGroupPicker, optionPickerBtnHtml, openOptionPicker } from './picker.js';
import { badgeHtml, workCardHtml } from './work-card.js';
import { confirmPopover } from '../common/components/popconfirm.js';
import { readNav, saveNav } from './nav-state.js';

/** Быстрый фильтр списка: ключ = параметр `status` запроса (PassedWorksService::STATUS_*). */
const STATUS_FILTERS = [
    { key: '', label: 'Все' },
    { key: 'pending', label: 'Ждут проверки' },
    { key: 'missing', label: 'Есть несдавшие' },
];

/** Сортировка списка: ключ = параметр `sort` запроса (PassedWorksService::SORT_*). */
const SORT_OPTIONS = [
    { key: '', label: 'По выдаче' },
    { key: 'submissions', label: 'Новые сдачи' },
];

/** Тип работы: значение = Inc\Enums\Course\WorkType. */
const WORK_TYPE_OPTIONS = [
    { value: '', label: 'Все типы работ' },
    { value: 'practice', label: 'Практика' },
    { value: 'independent', label: 'Самостоятельная работа' },
    { value: 'homework', label: 'Домашняя работа' },
    { value: 'survey', label: 'Опрос' },
];

/** Статусы сдачи, при которых работа ждёт проверки (PassedWorksService::pendingStatuses). */
const PENDING_STATUSES = ['submitted', 'pending_review'];

let root = null;
let api = null;
let openWorkReviewCb = null;
let observer = null;

let state = null;
let listRequest = 0;
let studentsRequest = 0;

/** @param {{ openWorkReview?: (sourceType: string, sourceId: number) => void }} [opts] */
export function renderWorks(r, opts = {}) {
    root = r;
    openWorkReviewCb = typeof opts.openWorkReview === 'function' ? opts.openWorkReview : null;
    const p = window.fsProfile || {};
    // Фильтры из адреса (nav-state.js): «Назад» из экрана проверки возвращает к тем же фильтрам.
    const nav = readNav('works');
    state = {
        groups:       Array.isArray(p.groups) ? p.groups : [],
        cfg:          p.works || null,
        autoSelect: undefined === nav.g,
        filterGroupId: Number(nav.g) || 0, // 0 = группа не выбрана
        filterType:   WORK_TYPE_OPTIONS.some((o) => o.value && o.value === nav.t) ? nav.t : '',
        filterStatus: STATUS_FILTERS.some((s) => s.key && s.key === nav.s) ? nav.s : '',
        sortBy:       SORT_OPTIONS.some((o) => o.key && o.key === nav.o) ? nav.o : '',
        items:        [],    // загруженные порции, новые сверху
        next:         null,  // метка продолжения; null — список закончился
        loaded:       false, // первая порция получена (или не получилась)
        loading:      false,
        error:        '',
        pendingTotal: null,  // сколько сдач ждут проверки (число у фильтра)
        selected:     null,  // выбранная работа (шаг 2)
        students:     null,
        refreshing:   false,
        refreshError: false,
        listUpdatedAt: null,
        studentsUpdatedAt: null,
        scrollTop:    0,
    };
    // Кеш чтения отключён (решение 2026-11): экраны всегда читают свежие данные с сервера.
    api = createApi(state.cfg);
    if (!state.cfg) { root.innerHTML = empty('Проверка недоступна', 'Экран «Работы» не настроен.'); return; }
    if (opts.deferLoad) return;

    if (state.autoSelect && p.dashboard) {
        const current = state;
        const dashboard = createApi(p.dashboard);
        dashboard('getDashboard').then(data => {
            if (state !== current || !current.autoSelect) { return; }
            const live = (data.today || []).find(item => item.state === 'now' && item.end && current.groups.some(g => Number(g.id) === Number(item.group_id)));
            if (live) { current.filterGroupId = Number(live.group_id); current.filterType = 'independent'; }
        }).catch(() => {}).finally(() => { if (state === current && current.autoSelect) { current.autoSelect = false; loadFirstPage(); } });
    } else {
        loadFirstPage();
    }
}

export function pausePassedWorks() {
    ++listRequest;
    ++studentsRequest;
    observer?.disconnect();
    if (state) state = { ...state, autoSelect: false, loading: false, refreshing: false };
}

/**
 * Открывает список с быстрым фильтром по статусу (ссылка с главной «Работы без проверки»).
 *
 * @param {string} status '' | 'pending' | 'missing'
 */
export function applyWorksStatus(status) {
    if (!state || !state.cfg) { return; }
    const key = STATUS_FILTERS.some((s) => s.key === status) ? status : '';
    if (key === state.filterStatus && !state.selected) { return; }
    state.autoSelect = false;
    state.filterStatus = key;
    loadFirstPage();
}

/** Переход с главной: группа и тип не должны наследоваться от прежнего фильтра. */
export function openWorksFor(groupId, status = 'pending', type = '', sort = '') {
    if (!state?.cfg) return;
    const g = state.groups.find(group => Number(group.id) === Number(groupId));
    if (!g) { toast('Группа недоступна', 'error'); return; }
    state.autoSelect = false;
    state.filterGroupId = Number(g.id);
    state.filterType = WORK_TYPE_OPTIONS.some(o => o.value === type) ? type : '';
    state.filterStatus = STATUS_FILTERS.some(o => o.key === status) ? status : '';
    state.sortBy = SORT_OPTIONS.some(o => o.key === sort) ? sort : '';
    state.pendingTotal = null;
    loadFirstPage();
}

/* ── Data ─────────────────────────────────────────────────────────────── */
function rowKey(it) { return `${it.group_lesson_id}:${it.work_id}`; }

/** Первая порция под текущие фильтры: прежний список и выбранная работа сбрасываются. */
async function loadFirstPage() {
    const requestId = ++listRequest;
    ++studentsRequest;
    state.items = [];
    state.next = null;
    state.loaded = false;
    state.loading = state.filterGroupId > 0;
    state.error = '';
    state.refreshError = false;
    state.listUpdatedAt = null;
    state.selected = null;
    state.students = null;
    if (!state.filterGroupId) { state.loaded = true; render(); return; }
    render();
    await fetchPage('', requestId);
}

/** Следующая порция (по метке из прошлой). */
async function loadMore() {
    if (state.loading || state.refreshing || !state.next) { return; }
    const requestId = ++listRequest;
    state.loading = true;
    state.error = '';
    renderListArea();
    await fetchPage(state.next, requestId);
}

async function fetchPage(cursor, requestId, replacing = false) {
    try {
        const page = await api('getPassedWorks', {
            group_id: state.filterGroupId,
            type:     state.filterType,
            status:   state.filterStatus,
            sort:     state.sortBy,
            cursor,
        });
        if (requestId !== listRequest) { return; }
        if (replacing) { state.items = []; state.next = null; }
        // Данные могли сместиться между порциями (новое занятие, зачёт): повторов в списке не держим.
        const known = new Set(state.items.map(rowKey));
        state.items.push(...(page.items || []).filter((it) => !known.has(rowKey(it))));
        state.next = page.next || null;
        if (null !== page.pending_total && undefined !== page.pending_total) { state.pendingTotal = page.pending_total; }
        if (!cursor) state.listUpdatedAt = new Date();
    } catch (e) {
        if (requestId !== listRequest) { return; }
        // Явный отказ сервера может означать отзыв доступа. Старые данные не показываем.
        if (replacing && e.status && e.status < 500) {
            state.items = []; state.next = null; state.pendingTotal = null; state.listUpdatedAt = null;
        }
        state.error = e.message || 'Не удалось загрузить список работ.';
        state.refreshError = replacing;
        if (state.refreshing) { toast(state.error, 'error'); }
    }
    state.loading = false;
    state.loaded = true;
    if (cursor) { renderListArea(); } else { render(); }
}

/** Ученики выбранной работы; `keep` — перечитать на месте, не уходя с экрана и не теряя прокрутку. */
async function loadStudents(item, keep = false) {
    const requestId = ++studentsRequest;
    if (!keep) {
        state.scrollTop = scrollPosition();
        state.selected = item;
        state.students = null;
        state.studentsUpdatedAt = null;
        render();
        setScrollPosition(0);
    }
    try {
        const students = await api('getPassedStudents', { group_lesson_id: item.group_lesson_id, work_id: item.work_id });
        if (requestId !== studentsRequest) { return; }
        state.students = students;
        state.studentsUpdatedAt = new Date();
        patchSelected(students);
    } catch (e) {
        if (requestId !== studentsRequest) { return; }
        if (!keep || (e.status && e.status < 500)) { state.students = []; state.studentsUpdatedAt = null; }
        toast(e.message || 'Не удалось загрузить учеников.', 'error');
    }
    render();
}

/** Счётчики выбранной работы в списке — по свежему составу учеников (список заново не грузим). */
function patchSelected(students) {
    const it = state.selected;
    if (!it) { return; }
    const submitted = students.filter((st) => st.all_answers_submitted ?? Boolean(st.submission_id)).length;
    it.total = students.length;
    it.submitted = submitted;
    it.missing = students.length - submitted;
    it.pending = students.filter((st) => PENDING_STATUSES.includes(st.status)).length;
}

/** «Обновить»: перезагрузка списка с первой порции либо учеников открытой работы. */
async function refresh() {
    if (state.refreshing || state.loading || (state.selected && state.students === null) || !state.filterGroupId) { return; }
    const current = state;
    const top = scrollPosition();
    const selection = state.selected;
    const request = selection ? studentsRequest + 1 : listRequest + 1;
    state.refreshing = true;
    state.error = '';
    state.refreshError = false;
    render(); // «Обновление…» сразу, не дожидаясь ответа сервера
    try {
        if (state.selected) { await loadStudents(state.selected, true); }
        else { await fetchPage('', ++listRequest, true); }
    } finally {
        if (state === current) {
            state.refreshing = false;
            render();
            if (state.selected === selection && request === (selection ? studentsRequest : listRequest)) setScrollPosition(top);
        }
    }
}

function refreshButtonHtml() {
    const updated = state.selected ? state.studentsUpdatedAt : state.listUpdatedAt;
    const disabled = state.refreshing || state.loading || (state.selected && state.students === null) || !state.filterGroupId;
    return `<div class="wk-refresh-control"><button type="button" class="prof-btn prof-btn-sm wk-refresh" data-refresh${disabled ? ' disabled' : ''}>${state.refreshing ? 'Обновление…' : 'Обновить'}</button>${updated ? `<span class="wk-refresh-time" role="status">Обновлено: ${esc(updated.toLocaleTimeString('ru-RU'))}</span>` : ''}</div>`;
}

/* ── Scroll ───────────────────────────────────────────────────────────── */
/** Прокручивается секция экрана кабинета, а не окно. */
function scroller() { return root && typeof root.closest === 'function' ? root.closest('.prof-screen') : null; }
function scrollPosition() { return scroller()?.scrollTop || 0; }
function setScrollPosition(top) { const el = scroller(); if (el) { el.scrollTop = top; } }

/* ── Render ───────────────────────────────────────────────────────────── */
function render() {
    observer?.disconnect();
    saveNav('works', { g: state.filterGroupId, t: state.filterType, s: state.filterStatus, o: state.sortBy });
    root.innerHTML = `
    <div class="prof-works">
        <div class="prof-swap">${state.selected ? stepTwoHtml() : stepOneHtml()}</div>
    </div>`;

    if (state.selected) { wireStepTwo(); } else { wireStepOne(); }
}

/** Только область списка: подгрузка новой порции не пересобирает фильтры и не сдвигает прокрутку. */
function renderListArea() {
    const area = root.querySelector('#wkListArea');
    if (!area) { return; }
    observer?.disconnect();
    area.innerHTML = listAreaHtml();
    wireListArea();
}

function stepOneHtml() {
    return `${filtersHtml()}<div id="wkListArea">${listAreaHtml()}</div>`;
}

function filtersHtml() {
    const g = state.groups.find((x) => x.id === state.filterGroupId);
    const statuses = STATUS_FILTERS.map((s) => {
        const badge = 'pending' === s.key && state.pendingTotal ? `<span class="wk-badge">${state.pendingTotal}</span>` : '';
        return `<button type="button" class="${s.key === state.filterStatus ? 'on' : ''}" data-status="${s.key}">${esc(s.label)}${badge}</button>`;
    }).join('');

    const type = WORK_TYPE_OPTIONS.find((o) => o.value === state.filterType) || WORK_TYPE_OPTIONS[0];
    const sort = SORT_OPTIONS.map((o) =>
        `<button type="button" class="${o.key === state.sortBy ? 'on' : ''}" data-sort="${o.key}">${esc(o.label)}</button>`).join('');
    return `<div class="wk-filters">
        <div class="wk-filter">
            ${groupPickerBtnHtml(g || { id: 0, name: 'Выберите группу или курс', subject: '' }, 'wkGroupBtn')}
        </div>
        <div class="wk-filter">
            ${optionPickerBtnHtml(type.label, 'wkTypeBtn', 'Тип работы')}
        </div>
        <div class="prof-seg" role="group" aria-label="Сортировка работ">${sort}</div>
        <div class="prof-seg" role="group" aria-label="Статус работ">${statuses}</div>
        ${refreshButtonHtml()}
    </div>`;
}

/** Работы, подходящие под быстрый статус: после зачёта счётчики меняются на месте, и строка может перестать подходить. */
function visibleItems() {
    return state.items.filter((it) => 'pending' === state.filterStatus ? it.pending > 0 : 'missing' === state.filterStatus ? it.missing > 0 : true);
}

function listAreaHtml() {
    if (!state.filterGroupId) { return emptyState('wk-empty-wrap', icoInbox(34), 'Выберите группу', 'После выбора группы здесь появятся её работы.'); }
    if (!state.loaded && state.loading) {
        return '<div class="wk-loading">Загрузка…</div>';
    }

    const items = visibleItems();
    if (!items.length && !state.next) {
        return state.error
            ? `<div class="wk-loading">${esc(state.error)}<br><button type="button" class="prof-btn prof-btn-sm" data-more>Повторить</button></div>`
            : emptyState('wk-empty-wrap', icoInbox(34), emptyTitle(), emptyText());
    }

    let tail = '';
    if (state.loading) {
        tail = '<div class="wk-loading">Загрузка…</div>';
    } else if (state.error) {
        tail = `<div class="wk-more">${esc(state.error)} <button type="button" class="prof-btn prof-btn-sm" data-more>Повторить</button></div>`;
    } else if (state.next) {
        // Кнопка одновременно «метка» для подгрузки по прокрутке и ручной путь, если прокрутка недоступна.
        tail = '<div class="wk-more"><button type="button" class="prof-btn prof-btn-sm" data-more>Показать ещё</button></div>';
    }

    return `<div class="wk-list">${items.map(itemRow).join('')}</div>${tail}`;
}

function emptyTitle() {
    return 'pending' === state.filterStatus ? 'Работ на проверку нет'
        : 'missing' === state.filterStatus ? 'Несдавших нет'
        : 'Работ нет';
}

function emptyText() {
    return 'pending' === state.filterStatus ? 'Все сдачи проверены.'
        : 'missing' === state.filterStatus ? 'Все ученики сдали эти работы.'
        : 'Работ в прошедших занятиях пока нет.';
}

/* Работа занятия: тип, название, группа · тема, сколько сдали и сколько ждёт проверки, дата занятия. */
function itemRow(it) {
    const pending = it.pending ? `<span class="wk-row-pending">на проверке ${it.pending}</span>` : '';
    return `<div class="wk-row" data-key="${esc(rowKey(it))}">
        <span class="wk-type">${badgeHtml(it.badge)}</span>
        <span class="wk-row-title" data-tooltip-placement="anchor" data-tooltip="${esc(it.title)}">${esc(it.title)}<span class="wk-row-sub">${esc([it.group_name, it.topic].filter(Boolean).join(' · '))}</span></span>
        <span class="wk-row-stats"><span>сдали ${it.submitted} из ${it.total}</span>${pending}</span>
        <span class="wk-row-date">${esc(fmtDate(it.date))}</span>
        <button type="button" class="prof-btn prof-btn-sm">Открыть</button>
    </div>`;
}

function stepTwoHtml() {
    const it = state.selected;
    const sub = [it.group_name, it.topic, fmtDate(it.date)].filter(Boolean).join(' · ');
    const head = `<div class="wk-step-head">
        <button type="button" class="wk-back">‹ К списку работ</button>
        <div class="wk-step-title">${esc(it.title)}<span class="wk-row-sub">${esc(sub)}</span></div>
        ${refreshButtonHtml()}
    </div>`;

    if (null === state.students) {
        return head + '<div class="wk-loading">Загрузка…</div>';
    }

    return head + studentsHtml();
}

/* Ученики работы. Сдавший — обычная карточка сдачи (открывается; его сдача приоритетнее зачёта),
   не сдавший — «Засчитать» (максимальный балл). Несдавшим сразу всем — кнопка над списком. */
function studentsHtml() {
    const students = state.students;
    if (!students.length) {
        return '<div class="wk-empty-wrap"><div class="prof-ktp-empty"><p>В группе нет активных учеников.</p></div></div>';
    }

    const missing = students.filter((st) => !st.submission_id);
    const all = missing.length > 1 && missing.every(st => st.can_write !== false)
        ? `<div class="wk-credit-all"><button type="button" class="prof-btn prof-btn-sm prof-btn-primary" data-credit-all>Засчитать всем несдавшим (${missing.length})</button></div>`
        : '';

    return `${all}<div class="wk-sub-list">${students.map(studentCard).join('')}</div>`;
}

function studentCard(st) {
    const parts = st.lesson_results || [];
    // По выдаче открыта конкретная дата. «Новые сдачи» показывает одну общую сдачу с обеими датами.
    const results = state.sortBy === 'submissions' ? parts : parts.filter(r => r.group_lesson_id === state.selected.group_lesson_id);
    if (st.submission_id || results.length) {
        return workCardHtml({
            title:      st.student_name,
            badge:      state.selected.badge,
            subtitle:   st.submission_id ? studentSubtitle(st) : 'Нет сдачи',
            marks:      results.at(-1)?.marks || st.marks,
            lessonResults: results,
            date:       st.submitted_at,
            duration:   st.duration_sec,
            sourceType: 'submission',
            sourceId:   st.submission_id,
            rowClass:   'wk-sub-row',
            // Засчитано вручную — можно отменить зачёт; настоящую сдачу ученика только открывают.
            action:     st.can_write === false ? '' : st.credited ? `<button type="button" class="prof-btn prof-btn-sm" data-uncredit="${st.student_person_id}">Отменить зачёт</button>`
                : (!st.submission_id ? creditButton(st) : ''),
        });
    }
    return `<div class="wcard wcard--static wk-credit-row">
            <span class="wcard-type">${badgeHtml(state.selected.badge)}</span>
            <div class="wcard-main"><span class="wcard-title">${esc(st.student_name)}</span><span class="wcard-sub">Нет сдачи</span></div>
            ${creditButton(st)}
        </div>`;
}

function creditButton(st) {
    if (st.can_write === false) return '';
    return `<button type="button" class="prof-btn prof-btn-sm" data-credit="${st.student_person_id}">Засчитать</button>`;
}

/** Подпись под ФИО по статусу сдачи (оценка, «на проверке», зачёт…). */
function studentSubtitle(st) {
    const score = null === st.score ? '' : `${st.score} из ${st.max_score}`;
    if (st.credited) { return score ? `Засчитано · ${score}` : 'Засчитано'; }
    if (PENDING_STATUSES.includes(st.status)) { return st.all_answers_submitted === false ? 'В процессе · есть задания на проверке' : 'На проверке'; }
    if ('returned' === st.status) { return 'Возвращена на доработку'; }
    if ('assigned' === st.status) { return score ? `В процессе · ${score}` : 'Начата, не сдана'; }
    return score && st.lesson_results?.length ? `Баллы за всю работу ${score}` : score;
}

/** «Засчитать» одному или всем несдавшим: подтверждение → зачёт → перечитать учеников. */
async function creditStudents(personIds, anchor) {
    const item = state.selected;
    const ok = await confirmPopover(anchor,
        'За каждое задание работы будет выставлен максимальный балл. Если ученик уже сдал работу, его сдача останется как есть.',
        'Засчитать', {
            run: async () => {
                const res = await api('creditWork', { group_lesson_id: item.group_lesson_id, work_id: item.work_id, person_ids: personIds });
                toast(res.credited ? 'Работа засчитана' : 'Засчитывать нечего');
            },
        });
    if (ok && state.selected === item && anchor.isConnected) loadStudents(item, true);
}

/** «Отменить зачёт» у одного ученика: работа снова числится несданной. */
async function uncreditStudent(personId, anchor) {
    const item = state.selected;
    const ok = await confirmPopover(anchor, 'Зачёт будет снят, ученик снова станет несдавшим эту работу.', 'Отменить зачёт', {
        danger: true,
        run: async () => {
            await api('uncreditWork', { group_lesson_id: item.group_lesson_id, work_id: item.work_id, person_id: personId });
            toast('Зачёт снят');
        },
    });
    if (ok && state.selected === item && anchor.isConnected) loadStudents(item, true);
}

/* ── Wiring ───────────────────────────────────────────────────────────── */
function wireStepOne() {
    root.querySelector('[data-refresh]')?.addEventListener('click', refresh);
    const gBtn = root.querySelector('#wkGroupBtn');
    if (gBtn) {
        gBtn.addEventListener('click', () => {
            openGroupPicker(gBtn, state.groups, state.filterGroupId, (id) => {
                state.filterGroupId = id;
                loadFirstPage();
            }, [ { v: '0', label: 'Выберите группу', chip: '—', first: true } ]);
        });
    }

    const typeBtn = root.querySelector('#wkTypeBtn');
    if (typeBtn) {
        typeBtn.addEventListener('click', () => {
            openOptionPicker(typeBtn, WORK_TYPE_OPTIONS, state.filterType, (value) => {
                state.filterType = value;
                loadFirstPage();
            });
        });
    }

    root.querySelectorAll('[data-status]').forEach((btn) =>
        btn.addEventListener('click', () => {
            if (btn.dataset.status !== state.filterStatus) { state.filterStatus = btn.dataset.status; loadFirstPage(); }
        }));

    root.querySelectorAll('[data-sort]').forEach((btn) =>
        btn.addEventListener('click', () => {
            if (btn.dataset.sort !== state.sortBy) { state.sortBy = btn.dataset.sort; loadFirstPage(); }
        }));

    wireListArea();
}

/** Строки списка и «метка» подгрузки: элементы пересоздаются при каждой порции, поэтому вешаем заново. */
function wireListArea() {
    root.querySelectorAll('.wk-row[data-key]').forEach((el) =>
        el.addEventListener('click', () => {
            const item = state.items.find((it) => rowKey(it) === el.dataset.key);
            if (item) { loadStudents(item); }
        }));

    const more = root.querySelector('[data-more]');
    if (!more) { return; }
    more.addEventListener('click', () => {
        if (state.refreshing) return;
        if (state.refreshError) { refresh(); return; }
        if (state.error && !state.items.length) { loadFirstPage(); return; }
        state.error = '';
        loadMore();
    });
    // Подгрузка по прокрутке: кнопка у нижнего края списка нажимается сама. После ошибки — только вручную.
    if (typeof IntersectionObserver === 'function' && !state.error && !state.refreshing) {
        observer = new IntersectionObserver((entries) => {
            if (entries.some((e) => e.isIntersecting)) { loadMore(); }
        }, { rootMargin: '300px' });
        observer.observe(more);
    }
}

function wireStepTwo() {
    root.querySelector('[data-refresh]')?.addEventListener('click', refresh);
    const back = root.querySelector('.wk-back');
    if (back) {
        back.addEventListener('click', () => {
            ++studentsRequest;
            state.selected = null;
            state.students = null;
            render();
            setScrollPosition(state.scrollTop);
        });
    }

    root.querySelectorAll('.wk-sub-row[data-src-id]').forEach((el) => {
        el.addEventListener('click', () => {
            if (openWorkReviewCb) { openWorkReviewCb(el.dataset.srcType, +el.dataset.srcId); }
        });
    });

    root.querySelectorAll('[data-credit]').forEach((btn) =>
        btn.addEventListener('click', () => creditStudents([+btn.dataset.credit], btn)));
    root.querySelectorAll('[data-uncredit]').forEach((btn) =>
        btn.addEventListener('click', (e) => { e.stopPropagation(); uncreditStudent(+btn.dataset.uncredit, btn); }));
    root.querySelector('[data-credit-all]')?.addEventListener('click', event => creditStudents([], event.currentTarget));
}

/* ── Helpers ──────────────────────────────────────────────────────────── */
function empty(title, text) {
    return emptyState('prof-works', icoInbox(34), title, text);
}
