import { fieldPickerHtml } from './picker.js';
/* ══════════════════════════════════════════════════════════════════════
   Активность группы — три вкладки на одном экране:

   • «Лента событий» — журнал обучения (fs_lms_learning_events), срез работы
     учеников: сдачи работ, попытки контрольных, их оценки. Постранично.
   • «Действия с курсом» — тот же журнал, срез программы группы: назначение
     курса, темы, расписание. Срезы задаёт сервер (Inc\Enums\Log\ActivityFeed).
   • «Решения задач» — история попыток занятия тремя блоками: задания урока,
     задачи работ и контрольные. Задания и работы приходят из task_attempts
     (у работ ключ `work:{id}` — строка submissions при пересдаче
     перезаписывается, поэтому историю копит именно она), контрольные — из
     assessment_attempts, где каждая попытка изначально отдельная запись.

   Источник: window.fsProfile.activity:{events,program,attempts} + groups.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, emptyState, fmtDateTime, fmtDate, fmtNum, plural, toast } from './utils.js';
import { icoCheck, icoCross, icoJournal } from '../common/icons.js';
import { createApi, apiReadEpoch } from './api.js';
import { openGroupPicker, groupPickerBtnHtml } from './picker.js';

/** Статус попытки контрольной, когда балла ещё нет. */
const EXAM_STATUS = {
    in_progress: 'идёт',
    submitted:   'на проверке',
    expired:     'истекла',
    graded:      'оценена',
};

/** Человекочитаемые названия событий журнала обучения. */
const EVENT_LABELS = {
    'learning.attempt_started':   'Начата попытка',
    'learning.attempt_submitted': 'Отправлена попытка',
    'learning.attempt_graded':    'Оценена попытка',
    'learning.attempt_expired':   'Истекла попытка',
    'learning.submission_made':   'Сдана работа',
    'learning.submission_graded': 'Оценена работа',
    'learning.submission_returned': 'Работа возвращена на доработку',
    'learning.schedule_changed':  'Изменено расписание',
    'learning.course_assigned':   'Назначен курс',
    'learning.lesson_added':      'Добавлена тема',
    'learning.lesson_removed':    'Удалена тема',
    'learning.extra_works_changed': 'Изменены доп. работы',
    'learning.lesson_published':  'Тема открыта',
    'learning.lesson_hidden':     'Тема скрыта',
    'learning.lesson_opened':     'Открыт урок',
    'learning.recording_opened':  'Открыта запись',
    'learning.page_viewed':       'Открыта страница',
};

/**
 * События, у которых есть «сама сущность» — работа или попытка контрольной: по клику
 * открывается её экран проверки. entity_type события → source_type экрана проверки.
 * Начало попытки не в списке: сдавать там ещё нечего.
 */
const WORK_SOURCE = {
    'learning.submission_made':     'submission',
    'learning.submission_graded':   'submission',
    'learning.submission_returned': 'submission',
    'learning.attempt_submitted':   'attempt',
    'learning.attempt_graded':      'attempt',
    'learning.attempt_expired':     'attempt',
};

/** Вкладки-ленты журнала: ключ = параметр `feed` запроса. */
const FEEDS = {
    events: { title: 'Лента событий',     empty: 'По этой группе событий пока нет.' },
    works:  { title: 'Лента событий',     empty: 'Работ и контрольных по этой группе пока нет.' },
    opens:  { title: 'Лента событий',     empty: 'Открытий уроков, записей и страниц по этой группе пока нет.' },
    course: { title: 'Действия с курсом', empty: 'С курсом группы пока ничего не делали.' },
};

/** Фильтры вкладки «Лента событий»: ключ = параметр `feed` запроса. */
const EVENT_FILTERS = [
    { key: 'events', label: 'Всё' },
    { key: 'works',  label: 'Работы и контрольные' },
    { key: 'opens',  label: 'Открытия' },
];

let root = null;
/** Заглушка пикера, пока группа не выбрана (как «Все группы» в «Работах»). */
const NO_GROUP = { id: 0, name: 'Группа', subject: '' };

let state = null;
let apiEvents = null;
let apiProgram = null;
let apiAttempts = null;
let openWorkReviewCb = null;

/** @param {{ openWorkReview?: (sourceType: string, sourceId: number) => void }} [opts] */
export function renderActivity(r, opts = {}) {
    root = r;
    openWorkReviewCb = typeof opts.openWorkReview === 'function' ? opts.openWorkReview : null;
    const p = window.fsProfile || {};
    const cfg = p.activity || null;

    state = {
        groups:  Array.isArray(p.groups) ? p.groups : [],
        cfg,
        groupId: (p.groups && p.groups[0]) ? p.groups[0].id : null,
        tab:     'events',
        eventsFilter: 'events', // фильтр вкладки «Лента событий»
        feeds:   {},     // feed → { events, total, page }
        lessons: null,   // строки программы для селекта занятий
        lessonId: null,
        attempts: null,  // { steps }
        loading: false,
        version: 0,
        readEpoch: apiReadEpoch(),
        attemptsLoaded: false,
    };

    if (!state.groups.length || !cfg) {
        root.innerHTML = emptyState('prof-activity', icoJournal(34), 'Нет групп', 'За вами пока не закреплены группы.');
        return;
    }

    apiEvents   = createApi(cfg.events, { share: ['getEvents'] });
    apiProgram  = createApi(cfg.program, { share: ['getProgram'] });
    apiAttempts = createApi(cfg.attempts, { share: ['getAttempts'] });

    loadTab();
}

/* ── Загрузка ─────────────────────────────────────────────────────────── */

/** Each group/tab/filter/lesson change invalidates both success and failure of older requests. */
function invalidateView() {
    state.version++;
    state.loading = false;
}

/** Revisit after a mutation: do not show feed/attempt data from the previous epoch. */
function resetAfterMutation() {
    if (!state || state.readEpoch === apiReadEpoch()) return false;
    invalidateView();
    state.readEpoch = apiReadEpoch();
    state.feeds = {};
    state.lessons = null;
    state.lessonId = null;
    state.attempts = null;
    state.attemptsLoaded = false;
    return true;
}

export function refreshActivityIfChanged() {
    if (state?.cfg && state.groups.length && resetAfterMutation()) loadTab();
}

function viewRequest() {
    const owner = state;
    const version = ++state.version;
    return () => state === owner && state.version === version;
}

async function loadTab() {
    resetAfterMutation();
    const current = viewRequest();
    const gid = state.groupId;
    const feed = feedKey();
    state.loading = false;
    render('<div class="rev-loading">Загрузка…</div>');
    try {
        if (FEEDS[state.tab]) {
            const data = await apiEvents('getEvents', { group_id: gid, feed, page: 1 });
            if (!current()) return;
            state.feeds[feed] = data;
        } else {
            const program = await apiProgram('getProgram', { group_id: gid, compact: 1 });
            if (!current()) return;
            state.lessons = (program || []).map(entry => ({
                id: entry.row?.id,
                date: entry.row?.scheduledAt || '',
                topic: entry.topic || 'Без темы',
            })).filter(l => l.id);
            state.lessonId = pickDefaultLesson();
            state.attempts = null;
            state.attemptsLoaded = false;
            if (state.lessonId) {
                // Keep the lesson picker usable while its report is loading.
                await loadAttempts(state.lessonId);
                return;
            }
            state.attemptsLoaded = true;
        }
    } catch (e) {
        if (current()) render(`<div class="rev-empty">${esc(e.message)}</div><button type="button" class="prof-btn prof-btn-sm" data-retry-tab>Повторить</button>`);
        return;
    }
    if (current()) render();
}

/** Последнее занятие с датой в прошлом, иначе первое. */
function pickDefaultLesson() {
    if (!state.lessons.length) return null;
    const now = new Date().toISOString().slice(0, 19).replace('T', ' ');
    const past = state.lessons.filter(l => l.date && l.date <= now);
    return past.length ? past[past.length - 1].id : state.lessons[0].id;
}

function feedKey() { return 'events' === state.tab ? state.eventsFilter : state.tab; }

async function loadMoreEvents() {
    if (resetAfterMutation()) { loadTab(); return; }
    const key = feedKey();
    const feed = state.feeds[key];
    if (state.loading || !feed) return;
    const current = viewRequest();
    const gid = state.groupId;
    state.loading = true;
    try {
        const next = await apiEvents('getEvents', { group_id: gid, feed: key, page: feed.page + 1 });
        if (!current()) return;
        state.feeds[key] = { events: feed.events.concat(next.events || []), total: next.total, page: next.page };
    } catch (e) {
        if (current()) toast(e.message, 'error');
    } finally {
        if (current()) {
            state.loading = false;
            render();
        }
    }
}

async function loadAttempts(lessonId) {
    if (resetAfterMutation()) { loadTab(); return; }
    const current = viewRequest();
    state.lessonId = lessonId;
    state.attempts = null;
    state.attemptsLoaded = false;
    render(attemptsBody('<div class="rev-loading">Загрузка…</div>'));
    try {
        const data = await apiAttempts('getAttempts', { group_lesson_id: lessonId });
        if (!current()) return;
        state.attempts = data;
        state.attemptsLoaded = true;
        render();
    } catch (e) {
        if (current()) render(attemptsBody(`<div class="rev-empty">${esc(e.message)}</div><button type="button" class="prof-btn prof-btn-sm" data-retry-attempts>Повторить</button>`));
    }
}

/* ── Render ───────────────────────────────────────────────────────────── */

function group() { return state.groups.find(g => g.id === state.groupId) || state.groups[0]; }

function render(inner) {
    const g = group();
    const body = inner ?? (FEEDS[state.tab] ? eventsBody() : attemptsBody());
    const tab  = (key, label) =>
        `<button type="button" class="${key === state.tab ? 'on' : ''}" data-tab="${key}">${label}</button>`;

    root.innerHTML = `
    <div class="prof-activity">
        <div class="act-head">
            ${groupPickerBtnHtml(g || NO_GROUP, 'actGroupBtn')}
            <div class="prof-seg" role="tablist" aria-label="Раздел активности">
                ${tab('events', FEEDS.events.title)}
                ${tab('attempts', 'Решения задач')}
                ${tab('course', FEEDS.course.title)}
            </div>
        </div>
        <div class="prof-swap">${body}</div>
    </div>`;

    wire();
}

function eventsBody() {
    const feed = FEEDS[feedKey()];
    const data = state.feeds[feedKey()];
    const filters = 'events' === state.tab
        ? `<div class="prof-seg act-filters" role="group" aria-label="Фильтр ленты">${EVENT_FILTERS.map(f =>
            `<button type="button" class="${f.key === state.eventsFilter ? 'on' : ''}" data-filter="${f.key}">${esc(f.label)}</button>`).join('')}</div>`
        : '';
    if (!data || !data.events.length) {
        return `<div class="prof-card">${filters}<div class="rev-empty">${esc(feed.empty)}</div></div>`;
    }

    const shown = data.events.length;
    const more  = shown < data.total
        ? `<button class="prof-btn prof-btn-sm act-more" data-act="more">Показать ещё (${data.total - shown})</button>`
        : '';

    return `
    <div class="prof-card">
        <div class="prof-card-head">
            <h3>${esc(feed.title)}</h3>
            <span class="ch-sub">${shown} из ${data.total}</span>
        </div>
        ${filters}
        <div class="act-feed">${FEED_HEAD}${data.events.map(eventRow).join('')}</div>
        ${more}
    </div>`;
}

function eventRow(e) {
    const label = EVENT_LABELS[e.action] || e.action;
    const actor = e.actor ? esc(e.actor) : 'система';
    const text  = `${label}${e.detail ? `: ${e.detail}` : ''}`;
    const inner = `
        <span class="act-event-label" data-tooltip-placement="anchor" data-tooltip="${esc(text)}">${esc(text)}</span>
        <span class="act-event-actor">${actor}</span>
        <time class="act-event-time">${esc(fmtDateTime(e.created_at))}</time>`;

    // Работа или попытка → вся строка ведёт на экран её проверки.
    const srcType = WORK_SOURCE[e.action];
    const srcId   = Number(e.entity_id);
    if (openWorkReviewCb && srcType && srcType === e.entity_type && srcId > 0) {
        return `<button type="button" class="act-event act-event--link" data-src-type="${srcType}" data-src-id="${srcId}" data-tooltip-placement="anchor" data-tooltip="Открыть работу">${inner}</button>`;
    }

    return `<div class="act-event">${inner}</div>`;
}

const FEED_HEAD = '<div class="act-event act-event--head"><span>Действие</span><span>Кто</span><span class="act-event-time">Когда</span></div>';

function attemptsBody(override = null) {
    if (!state.lessons || !state.lessons.length) {
        return `<div class="prof-card"><div class="rev-empty">В программе группы нет занятий.</div></div>`;
    }

    const options = state.lessons.map(l => ({ value: l.id, label: (l.date ? fmtDate(l.date) + ' · ' : '') + l.topic }));

    const report = state.attempts ?? { steps: [], works: [], exams: [] };
    const blocks = [
        section('Задания урока', report.steps, stepCard),
        section('Работы', report.works, workCard),
        section('Контрольные', report.exams, examCard),
    ].filter(Boolean).join('');

    return `
    <div class="prof-card">
        <div class="prof-card-head">
            <h3>Решения задач</h3>
            ${fieldPickerHtml(options, state.lessonId, 'id="actLesson" aria-label="Занятие"', 'act-lesson-select')}
        </div>
        <div class="act-steps">${override ?? (blocks || '<div class="rev-empty">По этому занятию решений пока нет.</div>')}</div>
    </div>`;
}

/** Блок отчёта; пустые блоки не показываем — занятие редко содержит всё сразу. */
function section(title, rows, cardFn) {
    if (!rows || !rows.length) { return ''; }
    return `<div class="act-section"><div class="act-section-title">${esc(title)}</div>${rows.map(cardFn).join('')}</div>`;
}

function stepCard(step) {
    return taskCard(step, esc(step.task_title));
}

/** Задача работы: в заголовке — работа, чтобы одинаковые задачи не сливались. */
function workCard(work) {
    return taskCard(work, `${esc(work.work_title)} · ${esc(work.task_title)}`);
}

function taskCard(row, titleHtml) {
    return `
    <div class="act-step">
        <div class="act-step-head">
            <span class="act-step-title">${titleHtml}</span>
            <span class="act-step-stat">решили ${row.solved} из ${row.total}</span>
        </div>
        <div class="act-step-rows">${row.students.map(studentRow).join('')}</div>
    </div>`;
}

/** Контрольная: вместо «решили» — сколько учеников пересдавало. */
function examCard(exam) {
    const retakes = exam.retakes
        ? `${exam.retakes} ${plural(exam.retakes, 'пересдача', 'пересдачи', 'пересдач')}`
        : 'без пересдач';

    return `
    <div class="act-step">
        <div class="act-step-head">
            <span class="act-step-title">${esc(exam.title)}</span>
            <span class="act-step-stat">${exam.total} уч. · ${esc(retakes)}</span>
        </div>
        <div class="act-step-rows">${exam.students.map(examStudentRow).join('')}</div>
    </div>`;
}

function examStudentRow(student) {
    const best = null !== student.best_score && undefined !== student.best_score
        ? `${fmtNum(student.best_score)}${null != student.max_score ? '/' + fmtNum(student.max_score) : ''}`
        : '—';

    return `
    <div class="act-student">
        <div class="act-student-name">${esc(student.name)}</div>
        <div class="act-student-tries">${student.tries} ${plural(student.tries, 'попытка', 'попытки', 'попыток')}</div>
        <div class="act-attempts">
            <span class="act-best">лучший ${esc(best)}</span>
            ${student.attempts.map(examAttemptChip).join('')}
        </div>
    </div>`;
}

/** Чип попытки контрольной: балл + статус (оценена / на проверке / истекла). */
function examAttemptChip(attempt) {
    const score = null !== attempt.score && undefined !== attempt.score
        ? `${fmtNum(attempt.score)}/${fmtNum(attempt.max_score)}`
        : EXAM_STATUS[attempt.status] || attempt.status;

    return `
    <span class="act-attempt is-neutral" tabindex="0" data-tooltip-placement="anchor" data-tooltip="${esc(fmtDateTime(attempt.created_at))}">
        <span class="act-attempt-n">#${attempt.number} ${esc(score)}</span>
    </span>`;
}

function studentRow(student) {
    const chips = student.attempts.map(attemptChip).join('');

    return `
    <div class="act-student">
        <div class="act-student-name">${esc(student.name)}</div>
        <div class="act-student-tries">${student.tries} ${plural(student.tries, 'попытка', 'попытки', 'попыток')}</div>
        <div class="act-attempts">${chips}</div>
    </div>`;
}

/* Код — необязательное доп.поле у Code/FileCode (see TaskTemplate::
   hasCodeField()): чип попытки компактный, полный код в проверку не входит —
   показываем меткой «код» и подсказкой при наведении (тултип поддерживает
   переводы строк). */
function attemptChip(attempt) {
    const correct = true === attempt.correct;
    const mark    = correct ? icoCheck(12) : icoCross(10);
    const score   = null !== attempt.score && undefined !== attempt.score
        ? ` ${fmtNum(attempt.score)}/${fmtNum(attempt.max_score)}`
        : '';
    const hasCode = !! attempt.code;
    const title   = hasCode
        ? `${fmtDateTime(attempt.created_at)}\n\nКод:\n${attempt.code}`
        : fmtDateTime(attempt.created_at);

    return `
    <span class="act-attempt${correct ? ' is-ok' : ' is-err'}" tabindex="0" data-tooltip-placement="anchor" data-tooltip="${esc(title)}">
        ${mark}<span class="act-attempt-n">#${attempt.number}${score}</span>
        ${hasCode ? '<span class="act-attempt-code">код</span>' : ''}
    </span>`;
}

/* ── Interactions ─────────────────────────────────────────────────────── */

function wire() {
    const btn = root.querySelector('#actGroupBtn');
    if (btn) {
        btn.addEventListener('click', () => openGroupPicker(btn, state.groups, state.groupId, id => {
            if (state.groupId === id) return;
            invalidateView();
            state.groupId = id;
            state.feeds   = {};
            state.lessons = null;
            state.lessonId = null;
            state.attempts = null;
            state.attemptsLoaded = false;
            loadTab();
        }));
    }

    root.querySelectorAll('[data-tab]').forEach(tab => tab.addEventListener('click', () => {
        if (tab.dataset.tab === state.tab) { refreshActivityIfChanged(); return; }
        resetAfterMutation();
        invalidateView();
        state.tab = tab.dataset.tab;
        // Данные вкладки могли не грузиться ни разу — тогда тянем, иначе рисуем из состояния.
        const loaded = FEEDS[state.tab] ? state.feeds[feedKey()] : state.attemptsLoaded;
        if (loaded) { render(); } else if (!FEEDS[state.tab] && state.lessons && state.lessonId) { loadAttempts(state.lessonId); } else { loadTab(); }
    }));

    root.querySelectorAll('[data-filter]').forEach(btn => btn.addEventListener('click', () => {
        if (btn.dataset.filter === state.eventsFilter) { refreshActivityIfChanged(); return; }
        resetAfterMutation();
        invalidateView();
        state.eventsFilter = btn.dataset.filter;
        if (state.feeds[feedKey()]) { render(); } else { loadTab(); }
    }));

    root.querySelectorAll('.act-event--link').forEach(row => row.addEventListener('click', () => {
        if (openWorkReviewCb) { openWorkReviewCb(row.dataset.srcType, +row.dataset.srcId); }
    }));

    const more = root.querySelector('[data-act="more"]');
    if (more) { more.addEventListener('click', loadMoreEvents); }

    const select = root.querySelector('#actLesson');
    if (select) { select.addEventListener('change', () => loadAttempts(+select.value)); }
    root.querySelector('[data-retry-tab]')?.addEventListener('click', loadTab);
    root.querySelector('[data-retry-attempts]')?.addEventListener('click', () => loadAttempts(state.lessonId));
}
