/* ══════════════════════════════════════════════════════════════════════
   Экраны учащегося/родителя — реальные данные через AJAX (Эпик 7).
   Источник: window.fsProfile.learner:{nonce,actions}. Один endpoint getProfile
   отдаёт всё; родитель переключает ребёнка (fsProfile.children). Read-only.
   ══════════════════════════════════════════════════════════════════════ */

import { persistHomeLayout } from './home-layout-preferences.js';
import { defaultTileIds, pinnedHomeworkTiles, tileCatalog } from './learner-home-tiles.js';
import { homeTile, arrowsHtml, tilesHtml, editBarHtml, wireHomeEditor } from './home-customization.js';
import { esc, toast, fmtDayMonth, fmtDate, emptyState, chipBg, chipHtml, chipText, chipSoft, scheduleTone, shortName, todayIso, roomLabel } from './utils.js';
import { toggleVisible, applyProgress } from '../common/utils.js';
import { icoBook, icoCalendar, icoCheck, icoAlert, icoSearch, icoChevronRight, icoChevronDown, icoClock, icoHome, icoLock } from '../common/icons.js';
import { createApi, apiReadEpoch } from './api.js';
import { workCardHtml, workChipHtml, workStatusText } from './work-card.js';
import { learnerLayout, learnerFlat } from './program-window.js';
import { courseTabsShell, syncCourseTabs } from './course-tabs.js';
import { courseKey, isCourseOffer, canStartCourse, initialCourseKey, latestAvailableLesson, previewLessons, createCourseStarter } from './learner-course-state.js';
import { isParent, getChildId, childBar, childPickHtml, wireChild, onChildChange } from './learner-child.js';
import { initSchedule, todayRowsHtml, scheduleCardHtml } from './schedule-view.js';
import { compactSegmentHtml, bindCompactSegment } from './segmented.js';

// Экраны ученика и родителя одни: ключ несёт роль (student-* / parent-*), рендер общий.
const RENDERERS = {};
['student', 'parent'].forEach((prefix) => {
    RENDERERS[`${prefix}-home`]       = renderHome;
    RENDERERS[`${prefix}-lessons`]    = renderLessons;
    RENDERERS[`${prefix}-grades`]     = renderGrades;
    RENDERERS[`${prefix}-attendance`] = renderAttendance;
});

let api = null;
let apiConfig = null;
let dataPromise = null;
let dataScope = null;
let dataEpoch = -1;
let dataPending = false;
let dataVersion = 0;
let homeRefreshBound = false;
const SCREEN_TITLES = { home: 'Главная', lessons: 'Мои курсы', grades: 'Мои оценки', attendance: 'Посещаемость' };
const screenTitle = key => SCREEN_TITLES[key.split('-').at(-1)] || key;
let lastReturnRefresh = -Infinity;
const screenRequests = new WeakMap();
const renderedVersions = new WeakMap();
let openExamCb = () => {}; // клик по экзамену в расписании → «Мои экзамены»

function cfg() { return window.fsProfile?.learner || null; }
function profileScope() {
    const p = window.fsProfile || {};
    return JSON.stringify([p.user?.id, p.role, p.readOnly, p.subjectPersonId, cfg()?.nonce, getChildId()]);
}

function invalidateProfile() {
    dataPromise = null;
    dataPending = false;
    dataVersion++;
}

function load(force = false, supersede = false, visit = null) {
    const c = cfg();
    if (!c) return Promise.reject(new Error('Профиль недоступен'));
    if (apiConfig !== c) {
        apiConfig = c;
        api = createApi(c, { passive: ['visitProfile'] });
        invalidateProfile();
    }
    const child = getChildId();
    const epoch = apiReadEpoch();
    const scope = profileScope();
    if (dataScope !== scope || dataEpoch !== epoch) invalidateProfile();
    if (!dataPromise || (force && (!dataPending || supersede))) {
        dataScope = scope;
        dataEpoch = epoch;
        dataPending = true;
        const version = ++dataVersion;
        const params = child ? { student_person_id: child } : {};
        // Только реальный новый запрос, а не повторное использование профиля.
        // Визит захватывает ребёнка в момент навигации; фоновое чтение не логируется.
        const inlineVisit = visit?.nonce && c.actions?.visitProfile ? visit : null;
        if (inlineVisit) {
            params.activity_page = inlineVisit.page;
            params.activity_security = inlineVisit.nonce;
            inlineVisit.sent = true;
        }
        dataPromise = api(inlineVisit ? 'visitProfile' : 'getProfile', params).then(data => {
            if (inlineVisit && data?.activity_recorded !== true) inlineVisit.log();
            if (version === dataVersion) dataPending = false;
            return data;
        }, error => {
            // При отказе загрузки отдельная best-effort запись сохраняет прежнюю семантику.
            // Сервер дедуплицирует события, если пакет уже успел записаться.
            inlineVisit?.log();
            // Отказ не остаётся закешированным и не сбрасывает более свежий запрос.
            if (version === dataVersion) {
                dataPending = false;
                dataPromise = null;
            }
            throw error;
        });
    }
    return dataPromise;
}

async function screen(root, renderer, title, force = false, visit = null) {
    const request = (screenRequests.get(root) || 0) + 1;
    screenRequests.set(root, request);
    renderedVersions.delete(root);
    if (!cfg()) { root.innerHTML = emptyHtml(title, 'Данные профиля недоступны.'); return; }
    root.innerHTML = `<div class="prof-dash">${childBar()}<div class="rev-loading">Загрузка…</div></div>`;
    wireChild(root);
    const scope = profileScope();
    const promise = load(force, false, visit);
    const version = dataVersion;
    const epoch = apiReadEpoch();
    const current = () => screenRequests.get(root) === request && scope === profileScope();
    try {
        const data = await promise;
        if (!current()) return;
        if (version !== dataVersion || epoch !== apiReadEpoch()) {
            // Пока экран ждал, профиль был обновлён или произошла запись.
            if (dataPromise || epoch !== apiReadEpoch()) screen(root, renderer, title);
            return;
        }
        renderer(root, data);
        renderedVersions.set(root, version);
    } catch (e) {
        if (!current() || version !== dataVersion) return;
        if (epoch !== apiReadEpoch()) { screen(root, renderer, title); return; }
        root.innerHTML = `<div class="prof-dash">${childBar()}${emptyHtml(title, e.message)}<button type="button" class="prof-btn prof-btn-sm" data-profile-retry>Повторить</button></div>`;
        wireChild(root);
        root.querySelector('[data-profile-retry]')?.addEventListener('click', () => screen(root, renderer, title, true));
    }
}

function rerenderAll() {
    document.querySelectorAll('.prof-screen[data-screen^="student-"], .prof-screen[data-screen^="parent-"]').forEach(sec => {
        const r = RENDERERS[sec.dataset.screen];
        if (r && (sec.dataset.mounted || sec.classList.contains('active'))) screen(sec, r, screenTitle(sec.dataset.screen));
    });
}

/** Mounted siblings are refreshed on the next visit, using the same latest profile. */
export function refreshMountedLearner(root, key, visit = null) {
    const renderer = RENDERERS[key];
    if (!renderer) return;
    if (key.endsWith('-home') && !homeEdit) {
        screen(root, renderer, 'Главная', true, visit);
    } else if (renderedVersions.get(root) !== dataVersion || dataEpoch !== apiReadEpoch() || dataScope !== profileScope() || !dataPromise) {
        screen(root, renderer, screenTitle(key), false, visit);
    }
}

function bindReturnRefresh() {
    if (homeRefreshBound) return;
    homeRefreshBound = true;
    const hidden = () => {
        lastReturnRefresh = -Infinity;
        invalidateProfile();
    };
    const refresh = () => {
        if (document.visibilityState === 'hidden' || homeEdit) return;
        const active = document.querySelector('.prof-screen.active[data-screen^="student-"], .prof-screen.active[data-screen^="parent-"]');
        const renderer = RENDERERS[active?.dataset?.screen];
        if (!renderer || performance.now() - lastReturnRefresh < 150) return;
        lastReturnRefresh = performance.now();
        screen(active, renderer, screenTitle(active.dataset.screen), true);
    };
    window.addEventListener('pagehide', hidden);
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') hidden();
        else refresh();
    });
}

export function renderLearnerHome(root, { openExam, visit } = {}) {
    if (typeof openExam === 'function') { openExamCb = openExam; }
    bindReturnRefresh();
    screen(root, renderHome, 'Главная', !homeEdit, visit);
}
export function renderLearnerLessons(root, visit)    { bindReturnRefresh(); screen(root, renderLessons, 'Мои курсы', false, visit); }
export function renderLearnerGrades(root, visit)     { bindReturnRefresh(); screen(root, renderGrades, 'Мои оценки', false, visit); }
export function renderLearnerAttendance(root, visit) { bindReturnRefresh(); screen(root, renderAttendance, 'Посещаемость', false, visit); }

/* ── Child switcher (parent): общий для экранов learner-* — learner-child.js ── */
onChildChange(() => {
    invalidateProfile();
    homeCourseKey = '';
    scState = null;
    scCourses = [];
    scRenderEpoch++;
    rerenderAll();
});

/* ── Home ─────────────────────────────────────────────────────────────── */
/** Имя в приветствии: у родителя — его собственное «Имя Отчество» (в аккаунте имя хранится как «Фамилия Имя Отчество»). */
/** Ученику — имя, родителю — имя и отчество; без привязанного Person — прежний разбор display name «Фамилия Имя [Отчество]». */
function greetingName() {
    const u    = window.fsProfile?.user || {};
    const own  = u.name || '';
    const tail = own.trim().split(/\s+/).filter(Boolean).slice(1).join(' ');
    if (isParent()) {
        return [u.firstName, u.middleName].filter(Boolean).join(' ') || tail || own || 'родитель';
    }
    return u.firstName || tail || own || 'ученик';
}

/** Приветствие в шапке главной: «Привет, Имя» ученику, «Здравствуйте, Имя Отчество» родителю; в день рождения — поздравление. */
export function greetingHtml() {
    const name = greetingName();
    if (window.fsProfile?.user?.birthdayToday) {
        return `<h1><span class="prof-hello-name">🎉 С днём рождения, ${esc(name)}! 🎉</span></h1>`;
    }
    const hello = isParent() ? 'Здравствуйте,' : 'Привет,';
    return `<h1>${hello}<span class="prof-hello-name"> ${esc(name)}</span></h1>`;
}

/* ── «Кастомизация» главной: порядок секций и набор плиток (до шести) — настройка смотрящего, хранится на сервере ── */
const DEFAULT_SECTIONS = ['tiles', 'schedule', 'deadlines'];
const studentSections = ['tiles', 'deadlines', 'schedule'];
let homeEdit = false;   // режим «Кастомизация»
let homeLayout = null;  // { sections: string[], tiles: string[]|null } — раскладка смотрящего

/** Меню пользователя → «Кастомизация»: включает режим и перерисовывает главную. */
export function enterHomeCustomize() {
    homeEdit = true;
    rerenderAll();
}

function layoutOf(d) {
    homeLayout ??= {
        sections: [...(d.home_layout?.sections || (isParent() ? DEFAULT_SECTIONS : studentSections))],
        tiles: Array.isArray(d.home_layout?.tiles) ? [...d.home_layout.tiles] : null,
    };
    if (!isParent() && homeLayout.tiles) homeLayout.tiles = pinnedHomeworkTiles(homeLayout.tiles);
    return homeLayout;
}

/** Сохраняет раскладку; сбой не ломает экран — тост. */
function saveLayout() {
    if (!api) { return; }
    persistHomeLayout(homeLayout);
}

function deadlinesSectionHtml(d) {
    if (!isParent()) {
        const works = d.works || [];
        return `<section class="prof-card" data-home-section="deadlines">
            <div class="prof-card-head"><h3>Работы</h3></div>
            ${works.map(work => `<a class="prof-work-item prof-lesson-go is-clickable" href="${esc(work.player_url)}">
                <div class="prof-work-ico att">${icoBook(18)}</div>
                <div class="prof-work-main"><div class="prof-work-title">${esc(work.title || work.topic)}</div>
                <div class="prof-work-sub">${[work.kind, work.subject, work.topic !== work.title && work.topic, `Осталось ${work.remaining} из ${work.total}`].filter(Boolean).map(esc).join(' · ')}</div></div>
            </a>`).join('') || empty('Все работы выполнены или пока не заданы.')}
        </section>`;
    }
    return `<div class="prof-card" data-home-section="deadlines">
        <div class="prof-card-head"><h3>Дедлайны</h3>${homeEdit ? arrowsHtml() : ''}</div>
        <div>
            ${d.deadlines.map(dlRow).join('')}
            ${d.deadlines.length ? '' : empty('Пока пусто.')}
        </div>
    </div>`;
}

let homeCourseKey = '';

function mountHomeCourses(root, courses) {
    const card = root.querySelector('[data-home-courses]');
    if (!card) return;
    const enrolled = courses.filter(course => !isCourseOffer(course));
    const selected = enrolled.find(course => courseKey(course) === homeCourseKey) || enrolled[0];
    const tabs = enrolled.map(course => {
        const active = course === selected;
        return `<button type="button" class="${active ? 'on' : ''}" aria-pressed="${active}" data-tooltip-placement="anchor" data-tooltip="${esc(course.title)}" data-course-key="${esc(courseKey(course))}">${esc(course.title)}</button>`;
    }).join('');
    const lesson = latestAvailableLesson(selected);
    card.innerHTML = `<div class="prof-card-head"><h3>Мои курсы</h3>${tabs ? `<div class="prof-seg ch-act">${tabs}</div>${compactSegmentHtml('Выбрать курс', selected.title)}` : ''}</div>
        ${lesson ? `<a class="sc-row open click prof-home-course-row sc-subject-row ${scheduleTone('group', selected.subject_key)}" href="${esc(lesson.player_url)}">
            <span class="sc-num">${esc(lesson.num)}</span>${scLessonText(lesson)}
            <span class="sc-go">Открыть →</span></a>` : empty(selected ? 'Пока нет доступных уроков.' : 'Пока нет курсов.')}`;
    const compact = card.querySelector('.prof-compact-seg');
    if (compact) bindCompactSegment(card.querySelector('.prof-seg'), compact);
    card.querySelectorAll('[data-course-key]').forEach(button => button.addEventListener('click', () => {
        const fromMenu = document.activeElement === compact;
        homeCourseKey = button.dataset.courseKey;
        mountHomeCourses(root, courses);
        card.querySelector(fromMenu ? '.prof-compact-seg' : '[aria-pressed="true"]')?.focus();
    }));
}

function renderHome(root, d) {
    const who = { parent: isParent() };
    const layout = layoutOf(d);
    const sections = {
        tiles: tilesHtml(tileCatalog(d, who), defaultTileIds(d, who), layout, homeEdit, true, !who.parent),
        schedule: scheduleCardHtml('data-home-section="schedule"'),
        deadlines: deadlinesSectionHtml(d),
    };
    root.innerHTML = `
    <div class="prof-dash">
        ${childBar(false)}
        ${examLockBanner(d)}
        <div class="prof-dash-hello">
            ${greetingHtml()}
            <p>${d.groups.map(g => esc(g.name) + ' · ' + esc(g.subject)).join(' · ') || 'Нет активных групп'}</p>
            ${childPickHtml()}
        </div>
        ${homeEdit ? editBarHtml(!who.parent) : ''}
        <div class="prof-dash-grid2${homeEdit ? ' is-editing' : ''}">${who.parent ? layout.sections.map(id => sections[id] || '').join('') : `${sections.tiles}
            <div class="prof-home-columns">${sections.deadlines}${sections.schedule}
                <section class="prof-card" data-home-courses></section></div>`}</div>
    </div>`;
    wireChild(root);
    mountSchedule(root, d);
    if (!who.parent) mountHomeCourses(root, d.courses || []);
    if (homeEdit) {
        wireHomeEditor(root, { layout, catalog: tileCatalog(d, who), defaultTiles: defaultTileIds(d, who), defaultSections: who.parent ? DEFAULT_SECTIONS : studentSections,
            fixedSections: !who.parent, save: saveLayout, redraw: () => renderHome(root, d), done: () => { homeEdit = false; renderHome(root, d); } });
    }
}

/* ── Мои курсы (дизайн Student Courses) ───────────────────────────────────
   Явное разделение курсов: вкладки курсов → карточка выбранного курса (прогресс,
   «Продолжить») → программа по модулям (раскрытие, поиск). Данные — d.courses
   (LearnerService::buildCourses). Состояние (активный курс/раскрытие/поиск) —
   scState, переживает re-render экрана. ── */
let scState = null;
let scRoot = null;
let scCourses = [];
let scRenderEpoch = 0;
async function reloadAfterMutation() {
    let promise = load(true, true);
    for (;;) {
        const version = dataVersion;
        const epoch = apiReadEpoch();
        const data = await promise;
        if (version === dataVersion && epoch === apiReadEpoch()) return data;
        promise = load();
    }
}

const scStarter = createCourseStarter({
    start: courseId => api('startCourse', { course_id: courseId }),
    reload: reloadAfterMutation,
    select: key => { scState = { active: key, expand: {}, query: '' }; },
    render: profile => { renderLessons(scRoot, profile); renderedVersions.set(scRoot, dataVersion); },
    current: () => scState?.active,
});
let scExamLock = null; // активная запирающая контрольная (см. examLockBanner / scRenderHero)

function scPlural(n, forms) {
    const a = n % 10, b = n % 100;
    if (a === 1 && b !== 11) { return forms[0]; }
    if (a >= 2 && a <= 4 && (b < 12 || b > 14)) { return forms[1]; }
    return forms[2];
}
const SC_PILL = {
    done:      '<span class="sc-pill done">пройден</span>',
    available: '<span class="sc-pill open">доступен</span>',
    locked:    '<span class="sc-pill lock">закрыт</span>',
};

function renderLessons(root, d) {
    scRoot = root;
    scRenderEpoch++;
    const courses = Array.isArray(d.courses) ? d.courses : [];
    scCourses = courses;
    scExamLock = d.exam_lock || null;
    root.innerHTML = `
    <div class="prof-dash sc">
        ${childBar()}
        ${examLockBanner(d)}
        <div class="prof-dash-hello">
            <h1>Мои курсы</h1>
            ${courses.length ? `<p>${courses.length} ${scPlural(courses.length, ['курс', 'курса', 'курсов'])}</p>` : ''}
        </div>
        ${courses.length ? `
            ${courseTabsShell('scTabs')}
            <div class="prof-card sc-hero" id="scHero"></div>
            <div class="prof-card">
                <div class="prof-card-head sc-prog-head">
                    <div><h3>Программа курса</h3><span class="ch-sub" id="scProgSub"></span></div>
                    <div class="sc-search" id="scSearchWrap">
                        ${icoSearch(14)}
                        <input type="text" id="scSearch" placeholder="Поиск по урокам">
                    </div>
                    <button class="prof-btn prof-btn-sm" id="scExpand"></button>
                </div>
                <div id="scProgBody"></div>
            </div>
        ` : emptyCard('Активных курсов пока нет.')}
    </div>`;
    wireChild(root);
    if (!courses.length) { return; }

    const wanted = Number(new URLSearchParams(window.location.search).get('group'));
    const initial = initialCourseKey(courses, scState?.active, wanted);
    if (!scState || scState.active !== initial) {
        scState = { active: initial, expand: {}, query: '' };
    }
    scRenderAll(courses);

    document.getElementById('scSearch').addEventListener('input', (e) => {
        scState.query = e.target.value;
        scRenderProgram(courses);
    });
}

const scCourse = (courses) => courses.find(c => courseKey(c) === scState.active) || courses[0];

function scRenderAll(courses) { scRenderTabs(courses); scRenderHero(courses); scRenderProgram(courses); }

function scRenderTabs(courses) {
    const wrap = document.getElementById('scTabs');
    wrap.innerHTML = courses.map(c => {
        const pct = c.total ? Math.round(c.passed / c.total * 100) : 0;
        const sub = isCourseOffer(c) ? 'Можно приступить' : c.not_started
            ? (c.open ? 'свободное прохождение' : (c.start ? 'старт ' + fmtDayMonth(c.start) : 'скоро'))
            : `${c.code ? esc(c.code) + ' · ' : ''}${c.passed} из ${c.total} ${scPlural(c.total, ['урок', 'урока', 'уроков'])}`;
        return `<button class="sc-tab ${scheduleTone('group', c.subject_key)}${courseKey(c) === scState.active ? ' on' : ''}" data-key="${esc(courseKey(c))}">
            ${chipHtml('sc-chip', c.subject_key, c.title, c.id, c.avatar)}
            <span class="sc-tb"><span class="sc-tname">${esc(c.title)}</span><span class="sc-tsub">${esc(sub)}</span></span>
            <span class="sc-tbar"><span class="${chipBg(c.subject_key)}" data-progress="${pct}"></span></span>
        </button>`;
    }).join('');
    wrap.querySelectorAll('.sc-tab').forEach(b => b.addEventListener('click', () => {
        scState.active = b.dataset.key;
        scState.query = '';
        scRenderAll(courses);
    }));
    applyProgress(wrap);
    syncCourseTabs(wrap);
}

function scRenderHero(courses) {
    const c = scCourse(courses);
    const pct = c.total ? Math.round(c.passed / c.total * 100) : 0;

    let actions;
    if (scExamLock) {
        // Контент недоступен не по дате, а потому что идёт контрольная.
        actions = `<a class="prof-btn prof-btn-primary sc-hbtn" href="${esc(scExamLock.url)}">${scExamLock.is_exam ? 'Вернуться к экзамену' : 'Вернуться к контрольной'}</a>
            <div class="sc-hint">курс недоступен, пока идёт ${examLockKind(scExamLock)}</div>`;
    } else if (c.access_paused) {
        actions = '<span class="prof-btn sc-hbtn sc-dis">Доступ приостановлен</span><div class="sc-hint">Ваш прогресс сохранён</div>';
    } else if (isCourseOffer(c)) {
        const canStart = canStartCourse(c, { parent: isParent(), examLock: scExamLock });
        actions = `${isParent() ? '' : `<button type="button" class="prof-btn prof-btn-primary sc-hbtn" data-start-course ${!canStart || scStarter.isBusy() ? 'disabled' : ''}>${scStarter.isBusy() ? 'Записываем…' : 'Приступить'}</button>`}
            <div class="sc-hint">${isParent() ? 'Ученик может начать курс в своём кабинете' : canStart ? 'Самостоятельное прохождение' : 'Сейчас запись недоступна'}</div>
            <div class="sc-hint" data-start-error role="alert"></div>`;
    } else if (c.not_started) {
        actions = `<span class="prof-btn sc-hbtn sc-dis">Старт ${c.start ? fmtDayMonth(c.start) : 'скоро'}</span>
            <div class="sc-hint">курс откроется после первого занятия</div>`;
    } else if (c.continue_url) {
        actions = `<a class="prof-btn prof-btn-primary sc-hbtn sc-subject-action ${scheduleTone('group', c.subject_key)}" href="${esc(c.continue_url)}">Продолжить · урок ${c.continue_num}</a>
            <div class="sc-hint">продолжить с текущего урока</div>`;
    } else {
        actions = `<span class="prof-btn sc-hbtn sc-dis">${pct === 100 ? 'Курс пройден' : 'Нет доступных уроков'}</span>`;
    }
    // Открытый курс (Эпик 15): вместо дат — пометка о свободном прохождении.
    const meta = [c.open ? 'Свободное прохождение — весь курс доступен сразу' : '', c.teacher, c.room]
        .filter(Boolean).map(esc).join('<span class="sc-sep">·</span>');

    document.getElementById('scHero').innerHTML = `
        <div class="sc-hero-top">
            <div class="sc-hinfo">
                ${c.code ? `<span class="sc-code ${chipSoft(c.subject_key)}">${esc(c.code)}</span>` : ''}
                <div class="sc-htitle">${esc(c.title)}</div>
                ${c.description ? `<p class="sc-hmeta">${esc(c.description)}</p>` : ''}
                ${meta ? `<div class="sc-hmeta">${meta}</div>` : ''}
                ${isCourseOffer(c) ? `<div class="sc-hmeta">${c.total} ${scPlural(c.total, ['урок', 'урока', 'уроков'])}</div>` : `<div class="sc-hprog">
                    <div class="sc-hpl">
                        <span class="sc-hpt">Пройдено ${c.passed} из ${c.total} ${scPlural(c.total, ['урока', 'уроков', 'уроков'])}</span>
                        <span class="sc-hpct ${chipText(c.subject_key)}">${pct}%</span>
                    </div>
                    <div class="sc-hpbar"><span class="${chipBg(c.subject_key)}" data-progress="${pct}"></span></div>
                </div>`}
            </div>
            <div class="sc-hact">${actions}</div>
        </div>`;
    const hero = document.getElementById('scHero');
    applyProgress(hero);
    hero.querySelector('[data-start-course]')?.addEventListener('click', async (event) => {
        const button = event.currentTarget;
        if (!canStartCourse(c, { parent: isParent(), examLock: scExamLock }) || scStarter.isBusy()) { return; }
        const contextRoot = scRoot;
        const epoch = scRenderEpoch;
        const child = getChildId();
        const isCurrent = () => contextRoot === scRoot && contextRoot.isConnected && epoch === scRenderEpoch && child === getChildId()
            && (!contextRoot.matches('.prof-screen') || contextRoot.classList.contains('active'));
        button.disabled = true;
        button.textContent = 'Записываем…';
        try {
            await scStarter.run(c, { parent: isParent(), examLock: scExamLock, isCurrent });
        } catch (error) {
            if (isCurrent() && courseKey(scCourse(courses)) === courseKey(c)) {
                const errorBox = hero.querySelector('[data-start-error]');
                if (errorBox) { errorBox.textContent = error.message || 'Не удалось начать курс. Попробуйте ещё раз.'; }
            }
        } finally {
            const currentButton = document.getElementById('scHero')?.querySelector('[data-start-course]');
            if (currentButton && scCourses.length) {
                currentButton.disabled = !canStartCourse(scCourse(scCourses), { parent: isParent(), examLock: scExamLock });
                currentButton.textContent = 'Приступить';
            }
        }
    });
}

function scLessonText(l) {
    const sub = [l.date ? fmtDayMonth(l.date) : '', l.room].filter(Boolean).map(esc).join(' · ');
    return `<span class="sc-lb"><span class="sc-ltitle">${esc(l.title)}</span>${sub ? `<span class="sc-lsub">${sub}</span>` : ''}</span>`;
}

function scRowHtml(l, subjectKey) {
    const clickable = 'locked' !== l.status && !!l.player_url;
    const cls = `sc-row sc-subject-row ${scheduleTone('group', subjectKey)} ` + ({ done: 'done', available: 'open', locked: 'lock' }[l.status] || 'lock') + (clickable ? ' click' : '');
    return `<div class="${cls}"${clickable ? ` data-url="${esc(l.player_url)}"` : ''}>
        <span class="sc-num">${l.num}</span>
        ${scLessonText(l)}
        ${clickable ? `<span class="sc-go">${l.status === 'done' ? 'Пересмотреть' : 'Открыть'} →</span>` : ''}
        ${SC_PILL[l.status] || ''}
    </div>`;
}

/* Раскрыт модуль с доступным сейчас уроком; пройденные свёрнуты. Если доступных
   нет (курс пройден), раскрывается верхний — он же самый свежий. */
function scDefaultOpen(cId, mi, hasOpen, fallback) {
    const ov = (scState.expand[cId] || {})[mi];
    if (ov !== undefined) { return ov; }
    return hasOpen || fallback;
}

function scRenderProgram(courses) {
    const c = scCourse(courses);
    const body = document.getElementById('scProgBody');
    const q = scState.query.trim().toLowerCase();
    const match = (l) => !q || l.title.toLowerCase().includes(q) || String(l.num) === q;

    const modCount = c.modules ? c.modules.length : 0;
    document.getElementById('scProgSub').textContent =
        `${c.total} ${scPlural(c.total, ['урок', 'урока', 'уроков'])}` +
        (modCount ? ` · ${modCount} ${scPlural(modCount, ['модуль', 'модуля', 'модулей'])}` : '');

    const searchWrap = document.getElementById('scSearchWrap');
    const expandBtn = document.getElementById('scExpand');

    if (isCourseOffer(c)) {
        toggleVisible(searchWrap, true);
        toggleVisible(expandBtn, false);
        const modules = c.modules || [{ name: '', lessons: c.lessons || [] }];
        body.innerHTML = '<div class="sc-notice">Программа доступна для ознакомления. Уроки откроются после записи на курс.</div>' + modules.map((module, mi) => {
            const rows = previewLessons(module.lessons).filter(match);
            if (!rows.length) { return ''; }
            return `<div class="sc-mod open"><div class="sc-mhead static"><span class="sc-mnum">Модуль ${mi + 1}</span><span class="sc-mname">${esc(module.name)}</span></div>${rows.map(l => scRowHtml(l, c.subject_key)).join('')}</div>`;
        }).join('');
        return;
    }

    // Курс ещё не начался — превью модулей без раскрытия.
    if (c.not_started && c.modules) {
        toggleVisible( searchWrap, false );
        toggleVisible( expandBtn, false );
        body.innerHTML = `<div class="sc-notice">Курс стартует ${c.start ? '<b>' + esc(fmtDayMonth(c.start)) + '</b>' : 'скоро'}. Уроки откроются после первого занятия.</div>` +
            c.modules.map((m, mi) => `<div class="sc-mod">
                <div class="sc-mhead static">
                    <span class="sc-mnum">Модуль ${mi + 1}</span>
                    <span class="sc-mname">${esc(m.name)}</span>
                    <span class="sc-mcnt">${m.lessons.length} ${scPlural(m.lessons.length, ['урок', 'урока', 'уроков'])}</span>
                    <span class="sc-pill lock">закрыт</span>
                </div></div>`).join('');
        return;
    }
    toggleVisible( searchWrap, true );
    toggleVisible( expandBtn, Boolean( c.modules ) );

    // Плоский курс без модулей.
    if (!c.modules) {
        const rows = learnerFlat(c.lessons || []).filter(match);
        body.innerHTML = rows.map(l => scRowHtml(l, c.subject_key)).join('') || '<div class="sc-empty">Ничего не найдено.</div>';
        scBindRows(body);
        return;
    }

    // Модули.
    // Ученику — только разблокированные уроки, новые сверху (program-window.js);
    // счётчики модуля («N из M») считаются по всем урокам модуля.
    let mods = learnerLayout(c.modules).map((x, i) => ({
        ...x,
        first: 0 === i,
        done: x.m.lessons.filter(l => l.status === 'done').length,
        hasOpen: x.m.lessons.some(l => l.status === 'available'),
        found: x.rows.filter(match),
    }));
    const anyOpen = mods.some(x => x.hasOpen);
    if (q) { mods = mods.filter(x => x.found.length); }

    body.innerHTML = mods.map(({ m, mi, done, hasOpen, found, first, rows: unlockedRows }) => {
        const open = q ? true : scDefaultOpen(courseKey(c), mi, hasOpen, first && !anyOpen);
        const allDone = m.lessons.length > 0 && done === m.lessons.length;
        const rows = q ? found : unlockedRows;
        const pct = m.lessons.length ? Math.round(done / m.lessons.length * 100) : 0;
        return `<div class="sc-mod ${scheduleTone('group', c.subject_key)}${open ? ' open' : ''}${allDone ? ' done' : ''}" data-mi="${mi}">
            <div class="sc-mhead" role="button">
                <span class="sc-caret">${icoChevronRight(14)}</span>
                <span class="sc-mnum">Модуль ${mi + 1}</span>
                <span class="sc-mname">${esc(m.name)}</span>
                ${allDone ? '<span class="sc-mdone">✓</span>' : ''}
                <span class="sc-mcnt">${done} из ${m.lessons.length}</span>
                <span class="sc-mmini"><span class="${chipBg(c.subject_key)}" data-progress="${pct}"></span></span>
            </div>
            <div class="sc-mbody prof-fold"><div class="prof-fold-inner">${rows.map(l => scRowHtml(l, c.subject_key)).join('')}</div></div>
        </div>`;
    }).join('') || `<div class="sc-empty">${q ? 'Ничего не найдено.' : 'Открытых уроков пока нет.'}</div>`;

    body.querySelectorAll('.sc-mhead[role="button"]').forEach(h => h.addEventListener('click', () => {
        const mod = h.closest('.sc-mod');
        const mi = +mod.dataset.mi;
        const nowOpen = !mod.classList.contains('open');
        mod.classList.toggle('open', nowOpen);
        (scState.expand[courseKey(c)] = scState.expand[courseKey(c)] || {})[mi] = nowOpen;
        scSyncExpand(courses);
    }));
    scBindRows(body);
    applyProgress(body);
    scSyncExpand(courses);
}

function scBindRows(body) {
    body.querySelectorAll('.sc-row.click').forEach(r => r.addEventListener('click', () => {
        if (r.dataset.url) { window.location.href = r.dataset.url; }
    }));
}

function scSyncExpand(courses) {
    const c = scCourse(courses);
    const btn = document.getElementById('scExpand');
    if (!c.modules) { return; }
    const mods = [...document.querySelectorAll('#scProgBody .sc-mod')];
    const anyClosed = mods.some(m => !m.classList.contains('open'));
    btn.textContent = anyClosed ? 'Развернуть все' : 'Свернуть все';
    btn.onclick = () => {
        const exp = (scState.expand[courseKey(c)] = scState.expand[courseKey(c)] || {});
        // Классом, а не перерисовкой — чтобы модули раскрылись/свернулись анимацией.
        mods.forEach(m => { exp[+m.dataset.mi] = anyClosed; m.classList.toggle('open', anyClosed); });
        scSyncExpand(courses);
    };
}

/* ── Grades: работы по занятиям ─────────────────────────────────────────
   Занятие — строка-аккордеон (группа · дата · тема · чипы результатов), внутри
   карточки работ той же вёрстки, что у преподавателя (work-card.js). Клик по
   карточке — сама работа: шаг плеера или страница контрольной. */
function renderGrades(root, d) {
    const groups = gradesByLesson(d.grades || []);
    root.innerHTML = `
    <div class="prof-dash">
        ${childBar()}
        <div class="prof-dash-hello"><h1>Мои оценки</h1><p>Работы и контрольные по занятиям.</p></div>
        <div class="prof-card">
            <div class="prof-card-head"><h3>Занятия</h3><span class="ch-sub">${groups.length}</span></div>
            <div>${groups.length ? groups.map(gradeLessonHtml).join('') : empty('Оценок пока нет.')}</div>
        </div>
    </div>`;
    wireChild(root);
    root.querySelectorAll('.lrn-grade-head').forEach((head) => {
        head.addEventListener('click', () => {
            const open = head.closest('.lrn-grade').classList.toggle('is-open');
            head.setAttribute('aria-expanded', String(open));
        });
    });
}

/** Работы по занятиям: свежие занятия сверху, работы вне занятия — отдельной группой в конце. */
function gradesByLesson(grades) {
    const map = new Map();
    grades.forEach((g) => {
        const key = g.group_lesson_id || 0;
        if (!map.has(key)) {
            map.set(key, {
                topic:      key ? (g.lesson_topic || '—') : 'Работы вне занятий',
                date:       g.lesson_date || '',
                group_name: g.group_name || '',
                works:      [],
            });
        }
        map.get(key).works.push(g);
    });
    // Внутри занятия — последняя сдача сверху; несданное ДЗ — по сроку.
    const when = (w) => String(w.submitted_at || w.graded_at || w.due_at || '');
    const groups = [...map.entries()].map(([key, g]) => ({ ...g, key }));
    groups.forEach((g) => g.works.sort((a, b) => when(b).localeCompare(when(a))));
    groups.sort((a, b) => (!a.key - !b.key) || String(b.date).localeCompare(String(a.date)));
    return groups;
}

function gradeLessonHtml(g) {
    const cards = g.works.map((w) => workCardHtml({
        title:    w.title,
        badge:    w.badge,
        marks:    w.marks,
        lessonResults: w.lesson_result ? [w.lesson_result] : [],
        subtitle: workStatusText(w),
        date:     w.submitted_at,
        duration: w.duration_sec,
        url:      w.url,
        rowClass: 'sum-work-card',
    })).join('');

    return `<div class="lrn-grade">
        <button type="button" class="lrn-grade-head lrn-row" aria-expanded="false">
            <span class="lrn-chev">${icoChevronDown(16)}</span>
            <span class="lrn-group" data-tooltip-placement="anchor" data-tooltip="${esc(g.group_name)}">${esc(g.group_name)}</span>
            <span class="lrn-date">${g.date ? esc(fmtDate(g.date)) : '—'}</span>
            <span class="lrn-topic" data-tooltip-placement="anchor" data-tooltip="${esc(g.topic)}">${esc(g.topic)}</span>
            <span class="sum-works">${g.works.map((w) => workChipHtml(w)).join('')}</span>
        </button>
        <div class="prof-fold lrn-grade-body"><div class="prof-fold-inner"><div class="wk-sub-list">${cards}</div></div></div>
    </div>`;
}

/* ── Attendance ───────────────────────────────────────────────────────── */
function renderAttendance(root, d) {
    const a = d.attendance;
    root.innerHTML = `
    <div class="prof-dash">
        ${childBar()}
        <div class="prof-dash-hello"><h1>Посещаемость</h1></div>
        <div class="prof-stat-tiles prof-stat-tiles--learner prof-stat-tiles--attendance">
            ${homeTile('Посещаемость', a.percent === null ? '—' : a.percent + '%', 'success', 'check')}
            ${homeTile('Присутствовал', String(a.present), 'primary', 'cal')}
            ${homeTile('Пропущено', String(a.total - a.present), 'danger', 'alert')}
        </div>
        <div class="prof-card">
            <div class="prof-card-head"><h3>По занятиям</h3></div>
            <div>${a.rows.length ? a.rows.map(attRow).join('') : empty('Отметок пока нет.')}</div>
        </div>
    </div>`;
    wireChild(root);
}

/* ── Rows ─────────────────────────────────────────────────────────────── */
/** #14: пометка аудитории «· Название» (пусто, если аудитория не задана). */
function roomTag(l) {
    return roomLabel(l.room) ? ` · ${esc(roomLabel(l.room))}` : '';
}

/** Имя преподавателя занятия (полностью, с учётом замены — Эпик 5). */
function teacherTag(l) {
    return l.teacher ? ` · ${esc(l.teacher)}` : '';
}

/** Расписание главной: Сегодня / Неделя / Месяц (общий механизм с главной преподавателя). */
function mountSchedule(root, d) {
    const body = root.querySelector('#profSchedBody');
    // Занятия группы + сеансы экзаменов ученика (в `upcoming` они лежат вместе с ближайшими занятиями).
    const exams = (d.upcoming || []).filter((l) => 'exam' === l.kind);
    const items = [...(d.lessons || []).filter((l) => l.scheduled_at), ...exams];
    const today = todayIso();

    initSchedule({
        toggle:    root.querySelector('#profSchedToggle'),
        body,
        items,
        todayHtml: () => {
            const rows = items.filter((l) => l.date === today).sort((a, b) => a.start.localeCompare(b.start));
            return rows.length ? todayRowsHtml(rows, schedRow) : empty('Сегодня занятий нет.');
        },
        cardHtml:  schedCard,
    });

    // Идущее занятие открывает только урок; трансляция — в баннере шапки (live-banner.js).
    // Делегирование на контейнере — расписание перерисовывается при смене режима и листании.
    body.addEventListener('click', (e) => { openExamRow(e.target); });
    // Экзамен в расписании — кнопка: открывается с клавиатуры (Enter/пробел) так же, как по клику.
    body.addEventListener('keydown', (e) => {
        if ((e.key === 'Enter' || e.key === ' ') && openExamRow(e.target)) { e.preventDefault(); }
    });
}

/** Строка или карточка экзамена в расписании открывает карточку проведения (родителю — ту же, без кнопок запуска). */
function openExamRow(target) {
    const row = target.closest('[data-exam-event]');
    if (!row) { return false; }
    openExamCb(Number(row.dataset.examEvent));
    return true;
}

/** Экзамен в расписании «Сегодня»: пометка «Экзамен», время начала–конца, личный дедлайн идущей попытки. */
function examSchedRow(l) {
    const until = l.deadline ? ` <span class="prof-sub-tag warn">до ${esc(l.deadline)}</span>` : '';
    return `<div class="prof-lesson-row" role="button" tabindex="0" data-exam-event="${Number(l.event_id)}">
        <div class="prof-lesson-time"><div class="lt-start">${esc(l.start || '')}</div><div class="lt-end">${fmtDayMonth(l.date)}</div></div>
        <div class="prof-lesson-bar ${scheduleTone('exam', l.subject_key)}"></div>
        <div class="prof-lesson-body">
            <div class="prof-lesson-grp">${esc(l.topic || '—')} <span class="prof-sub-tag">${esc(l.group_name || 'Экзамен')}</span>${until}</div>
            <div class="prof-lesson-topic">${esc(l.start || '')}–${esc(l.end || '')}${roomTag(l)}</div>
        </div>
    </div>`;
}

/** Карточка занятия в «Неделе» и «Месяце»: время, группа, кабинет, преподаватель, тема; ведёт в урок. */
function schedCard(it, cls) {
    if (it.kind === 'exam') {
        return `<div class="${cls} lcard ${scheduleTone('exam', it.subject_key)}" role="button" tabindex="0" data-exam-event="${Number(it.event_id)}">
            <div class="lc-row"><span class="lc-time">${esc(it.start || '')}</span><span class="lc-grp">${esc(it.topic || 'Экзамен')}</span>${roomLabel(it.room) ? `<span class="lc-room">${esc(roomLabel(it.room))}</span>` : ''}</div>
            <div class="lc-row lc-teacher"><span class="prof-sub-tag">Экзамен</span>${it.deadline ? `<span class="prof-sub-tag warn">до ${esc(it.deadline)}</span>` : ''}</div>
        </div>`;
    }
    const inner = `
        <div class="lc-row">
            <span class="lc-time">${esc(it.start)}</span>
            <span class="lc-grp">${esc(it.group_name)}</span>
            ${roomLabel(it.room) ? `<span class="lc-room">${esc(roomLabel(it.room))}</span>` : ''}
        </div>
        ${it.teacher || it.kind === 'individual' ? `<div class="lc-row lc-teacher"><span class="lc-name">${esc(it.teacher || '')}</span>${it.kind === 'individual' ? '<span class="prof-sub-tag indi">инд.</span>' : ''}</div>` : ''}
        <div class="lc-topic" data-tooltip-placement="anchor" data-tooltip="${esc(it.topic || '')}">${it.topic ? esc(it.topic) : '<em>Тема не назначена</em>'}</div>`;
    const tone = scheduleTone(it.kind, it.subject_key);
    const classes = `${cls} lcard${(it.no_topic ?? (!it.topic && it.kind !== 'individual')) ? ' no-topic' : ''}${tone ? ' ' + tone : ''}${it.live ? ' is-now' : ''}`;

    if (it.player_url) {
        return `<a class="${classes}" href="${esc(it.player_url)}">${inner}</a>`;
    }
    if (it.live && it.stream_url) {
        return `<a class="${classes}" href="${esc(it.stream_url)}" target="_blank" rel="noopener">${inner}</a>`;
    }
    return `<div class="${classes}">${inner}</div>`;
}

function schedRow(l) {
    if (l.kind === 'exam') { return examSchedRow(l); }
    const inner = `
        <div class="prof-lesson-time"><div class="lt-start">${esc(l.start || '')}</div><div class="lt-end">${esc(l.end || fmtDayMonth(l.date))}</div></div>
        <div class="prof-lesson-bar${(l.no_topic ?? (!l.topic && l.kind !== 'individual')) ? ' no-topic' : ''} ${scheduleTone(l.kind, l.subject_key)}"></div>
        <div class="prof-lesson-body">
            <div class="prof-lesson-grp">${esc(l.group_name)}${l.kind === 'individual' ? ' <span class="prof-sub-tag indi">инд.</span>' : ''}</div>
            <div class="prof-lesson-topic">${l.topic ? esc(l.topic) : '<em>Тема не назначена</em>'}${roomTag(l)}${teacherTag(l)}</div>
        </div>${l.live ? '<div class="prof-lesson-state"><span class="prof-state-pill prof-state-now">Идёт сейчас</span></div>' : ''}`;
    const now = l.live ? ' is-now' : '';
    if (!l.player_url && l.live && l.stream_url) {
        return `<a class="prof-lesson-row prof-lesson-go${now}" href="${esc(l.stream_url)}" target="_blank" rel="noopener">${inner}</a>`;
    }
    // #3: клик по занятию в расписании ведёт прямо в плеер курса — даже если урок
    // ещё заблокирован по времени (там ученика встретит экран ожидания + таймер).
    // Занятие без контента (нет player_url) остаётся некликабельной строкой.
    if (l.player_url) {
        return `<a class="prof-lesson-row prof-lesson-go${now}" href="${esc(l.player_url)}">${inner}</a>`;
    }
    return `<div class="prof-lesson-row${now}">${inner}</div>`;
}

// Название запирающей работы: официальный экзамен (`is_exam`) — не «контрольная».
function examLockKind(lock) {
    return lock.is_exam ? 'экзамен' : 'контрольная';
}

// Баннер «идёт контрольная/экзамен»: весь контент кабинета недоступен, пока активна
// запирающая попытка (ExamLockService). Явно объясняет причину (а не «по дате»)
// и ведёт обратно на работу, чтобы её завершить.
function examLockBanner(d) {
    if (!d.exam_lock) { return ''; }
    return `<a class="prof-exam-lock" href="${esc(d.exam_lock.url)}">
        <span class="prof-exam-lock__ico">${icoLock(20)}</span>
        <span class="prof-exam-lock__body">
            <span class="prof-exam-lock__title">Идёт ${examLockKind(d.exam_lock)} «${esc(d.exam_lock.title)}»</span>
            <span class="prof-exam-lock__sub">Курс недоступен, пока вы её не завершите. Нажмите, чтобы вернуться к работе.</span>
        </span>
        ${icoChevronRight(18)}
    </a>`;
}

function dlRow(d) {
    // T12.2 (D13): прошедший дедлайн не скрываем — решать можно, помечаем «Просрочено».
    // Части соединяем через « · » с фильтром пустых — иначе при пустом названии
    // группы строка начиналась с висячей точки «· …».
    const when = d.overdue
        ? `<span class="prof-dl-overdue">Просрочено</span> ${fmtDateTime(d.due_at)}`
        : `до ${fmtDateTime(d.due_at)}`;
    // Сданная, но не полностью верная работа: сколько заданий ещё не решено.
    const left = d.remaining ? `Осталось: ${d.remaining} из ${d.total}` : '';
    const sub = [ esc(d.group_name), when, left ].filter(Boolean).join(' · ');
    const inner = `
        <div class="prof-work-ico att">${icoClock(18)}</div>
        <div class="prof-work-main"><div class="prof-work-title">${esc(d.topic || 'Домашнее задание')}</div><div class="prof-work-sub">${sub}</div></div>`;
    // Bug 2: клик по дедлайну ведёт прямо к нужной работе в плеере урока
    // (?step=<ключ>); без player_url (урок без контента) — некликабельная строка.
    if (d.player_url) {
        return `<a class="prof-work-item prof-lesson-go is-clickable${d.overdue ? ' overdue' : ''}" href="${esc(d.player_url)}">${inner}</a>`;
    }
    return `<div class="prof-work-item${d.overdue ? ' overdue' : ''}">${inner}</div>`;
}

/* Строка занятия — те же колонки, что в «Моих оценках»: отметка · группа · дата ·
   тема · работы. Ширины фиксированы, поэтому текст строк стоит друг под другом. */
function attRow(r) {
    const works = (r.works || []).length
        ? (r.works || []).map((w) => (w.url ? workChipHtml(w, `href="${esc(w.url)}"`, 'a') : workChipHtml(w))).join('')
        : '<span class="sum-works-empty">Работ нет</span>';
    return `<div class="lrn-row">
        <span class="prof-att-mark ${r.present ? 'p' : 'a'}" data-tooltip-placement="anchor" data-tooltip="${r.present ? 'Присутствовал' : 'Отсутствовал'}">${r.present ? 'Был' : 'Н'}</span>
        <span class="lrn-group" data-tooltip-placement="anchor" data-tooltip="${esc(r.group_name || '')}">${esc(r.group_name || '')}</span>
        <span class="lrn-date">${r.date ? esc(fmtDate(r.date)) : '—'}</span>
        <span class="lrn-topic" data-tooltip-placement="anchor" data-tooltip="${esc(r.topic || '')}">${esc(r.topic || '—')}</span>
        <span class="sum-works">${works}</span>
    </div>`;
}

/* ── Helpers ──────────────────────────────────────────────────────────── */
function fmtDateTime(s) { if (!s) return ''; return fmtDate(s) + ' ' + String(s).slice(11, 16); }
function empty(t) { return `<div class="rev-empty">${esc(t)}</div>`; }
function emptyCard(t) { return `<div class="prof-card"><div class="prof-card-empty">${esc(t)}</div></div>`; }

function emptyHtml(title, text) {
    return emptyState('prof-dash', icoHome(34), title, text);
}
