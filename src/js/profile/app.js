import { TooltipComponent } from '../common/components/tooltip.js';
import { initFieldPickers } from './picker.js';
import { canHideMenu, orderedMenu, menuItemHtml, wireMenuEditor } from './menu-customization.js';
import { persistHomeLayout } from './home-layout-preferences.js';
import { createApi } from './api.js';
import { getChildId } from './learner-child.js';
import { esc, shortName, chipBg, chipHtml, subjectColorClass, closeGradePop, closeCtxMenu, openCtxMenuRaw, toast } from './utils.js';
import { icoHome, icoUsers, icoJournal, icoDocCheck, icoInbox, icoSwap, icoCalendarBoard, icoBook, icoStar, icoClock, icoCaret, icoGear, icoLogout, icoPencil } from '../common/icons.js';
import { renderRanking } from './ranking.js';
import { renderDashboard, enterDashboardCustomize } from './dashboard.js';
import { renderJournal, setJournalGroup } from './journal.js';
import { renderGroups, setGroupsGroup } from './groups.js';
import { renderSummary, openSummaryFor } from './summary.js';
import { renderWorks, openWorksFor } from './works.js';
import { renderWorkReview, openWorkReview, getReturnTo } from './work-review.js';
import { renderSubstitutions } from './substitutions.js';
import { renderKTP, selectKtpGroup } from './ktp.js';
import { renderActivity } from './activity.js';
import { renderLearnerHome, enterHomeCustomize, renderLearnerLessons, renderLearnerGrades, renderLearnerAttendance } from './learner.js';
import { renderLearnerExams, openLearnerExam } from './exams/learner-exams.js';
import { showExamSignupNotice } from './exams/exam-signup-notice.js';
import { renderExamPlan } from './exams/exam-plan.js';
import { renderExamConduct, openExamConductFor } from './exams/exam-conduct.js';
import { renderExamResults } from './exams/exam-results.js';
import { renderExamStats } from './exams/exam-stats.js';
import { renderExamPayments } from './exams/exam-payments.js';
import { renderExamReview, openExamReview } from './exams/exam-review.js';
import { initNotifications, syncPinned } from './notifications.js';
import { initSegmented } from './segmented.js';
import { initNewTabLinks } from './new-tab.js';
import { initScrollChrome, resetScrollChrome } from './scroll-chrome.js';
import { initLiveBanner } from './live-banner.js';
import { navParamsExcept } from './nav-state.js';
import { initTrialBanner } from './trial-banner.js';
import { renderTeacherCourses, openTeacherCourse } from './teacher-courses.js';

/* Экраны ученика и родителя одни и те же, а ключ несёт роль: student-grades / parent-grades
   (виден в адресе ?screen=). Реестры ниже получают оба набора из одного описания. */
const LEARNER_PREFIXES = ['student', 'parent'];
const LEARNER_SCREEN_RE = /^(?:learner|student|parent)-(home|lessons|exams|grades|attendance|ranking)$/;

function forLearnerRoles(byScreen) {
    const out = {};
    LEARNER_PREFIXES.forEach((prefix) => {
        Object.entries(byScreen).forEach(([name, value]) => { out[`${prefix}-${name}`] = value; });
    });
    return out;
}

/* Ссылка могла прийти с любым префиксом (старое уведомление `learner-*`, письмо ученику,
   открытое родителем): приводим её к экрану роли вошедшего. */
function canonicalScreen(wanted) {
    const m = LEARNER_SCREEN_RE.exec(wanted || '');
    return m ? learnerScreen(m[1]) : wanted;
}

/* Ключ экрана ученика/родителя по его имени (`exams` → student-exams / parent-exams) для вошедшей роли. */
function learnerScreen(name) {
    return `${cfg.readOnly ? 'parent' : 'student'}-${name}`;
}

/* ── Screen registry: key → renderer ─────────────────────────────────── */
const SCREENS = {
    dashboard:            (root) => renderDashboard(root, {
        openJournalFor,
        openKtp: (gid, date) => {
            if (!cfg.screens.includes('ktp')) return;
            go('ktp');
            selectKtpGroup(gid, date);
        },
        openWorks: (gid) => {
            if (!cfg.screens.includes('works')) return;
            go('works');
            openWorksFor(gid);
        },
        // Сеанс экзамена с «Главной» ведёт в «Проведение экзамена» этого сеанса (4.7); без права экранов экзаменов нет.
        ...(cfg.screens.includes('exam-conduct') ? { openExamConduct: (sid) => { openExamConductFor(sid); go('exam-conduct'); } } : {}),
        ...summaryLink(),
    }),
    groups:               (root) => renderGroups(root, { openJournal: openJournalFor, ...summaryLink() }),
    journal:              (root) => renderJournal(root, summaryLink()),
    works:                (root) => renderWorks(root, { openWorkReview: openWorkReviewFrom('works') }),
    summary:              (root) => renderSummary(root, { openWorkReview: openWorkReviewFrom('summary') }),
    substitutions:        (root) => renderSubstitutions(root),
    ktp:                  (root) => renderKTP(root),
    activity:             (root) => renderActivity(root, { openWorkReview: openWorkReviewFrom('activity') }),
    'teacher-courses':    renderTeacherCourses,
    ranking:              (root) => renderRanking(root, summaryLink()),
    // «Рейтинг» ученика (родителю экран не выдаётся, LearnerScreen::Ranking): тот же рендер,
    // но своё состояние в адресе (student-ranking_*) и без «Сводки» (summaryLink пуст у ученика).
    'student-ranking':    (root) => renderRanking(root, summaryLink(), 'student-ranking'),
    ...forLearnerRoles({
        home:       (root) => renderLearnerHome(root, { openExam: openLearnerExamFrom }),
        lessons:    renderLearnerLessons,
        exams:      (root) => renderLearnerExams(root, { openReview: openExamReviewFrom }),
        grades:     renderLearnerGrades,
        attendance: renderLearnerAttendance,
    }),
    'exam-conduct':       (root) => renderExamConduct(root, { openWorkReview: openWorkReviewFrom('exam-conduct') }),
    'exam-stats':         (root) => renderExamStats(root, { openWorkReview: openWorkReviewFrom('exam-stats') }),
    'exam-plan':          renderExamPlan,
    'exam-results':       (root) => renderExamResults(root, { openWorkReview: openWorkReviewFrom('exam-results') }),
    'exam-payments':      renderExamPayments,
};

const TOPBAR = {
    dashboard:            { title: 'Главная' },
    ranking:              { title: 'Рейтинг учеников' },
    'student-ranking':    { title: 'Рейтинг' },
    groups:               { title: 'Группы' },
    journal:              { title: 'Журнал' },
    works:                { title: 'Работы' },
    summary:              { title: 'Сводка по ученику' },
    'work-review':        { title: 'Проверка работы' },
    'exam-review':        { title: 'Результаты экзамена' },
    substitutions:        { title: 'Замены' },
    ktp:                  { title: 'КТП и расписание' },
    activity:             { title: 'Активность' },
    'teacher-courses':    { title: 'Мои курсы' },
    ...forLearnerRoles({
        home:       { title: 'Главная' },
        lessons:    { title: 'Мои курсы' },
        exams:      { title: 'Мои экзамены' },
        grades:     { title: 'Мои оценки' },
        attendance: { title: 'Посещаемость' },
    }),
    'exam-conduct':       { title: 'Проведение экзамена' },
    'exam-stats':         { title: 'Статистика' },
    'exam-plan':          { title: 'Назначить экзамен' },
    'exam-results':       { title: 'Результаты' },
    'exam-payments':      { title: 'Оплаты гостей' },
};

const NAV_ICONS = {
    dashboard:            icoHome(19),
    ranking:              icoStar(19),
    'student-ranking':    icoStar(19),
    groups:               icoUsers(19),
    journal:              icoJournal(19),
    works:                icoInbox(19),
    summary:              icoDocCheck(19),
    substitutions:        icoSwap(19),
    ktp:                  icoCalendarBoard(19),
    activity:             icoClock(19),
    ...forLearnerRoles({
        home:       icoHome(19),
        lessons:    icoBook(19),
        exams:      icoCalendarBoard(19),
        grades:     icoStar(19),
        attendance: icoCalendarBoard(19),
    }),
    'exam-conduct':       icoUsers(19),
    'exam-stats':         icoDocCheck(19),
    'exam-plan':          icoCalendarBoard(19),
    'exam-results':       icoStar(19),
    'exam-payments':      icoInbox(19),
};

const ROLE_LABELS = {
    lms_teacher:       'Преподаватель',
    lms_methodist:      'Методист',
    lms_office:        'Администратор',
    lms_student:       'Ученик',
    lms_parent:        'Родитель',
};

let cfg;
let menuEditing = false;
let menuLayout = {menuOrder: [], menuHidden: []};

function commitMenu(patch) {
    Object.assign(menuLayout, patch);
    persistHomeLayout(patch);
    rebuildSidebar();
}

function rebuildSidebar() {
    buildSidebar();
    wireSidebar();
    const active = document.querySelector('.prof-screen.active')?.dataset.screen;
    document.querySelectorAll('.prof-nav-item[data-go]').forEach(node => node.classList.toggle('active', node.dataset.go === active));
}


/* #15-C: свёрнутость секций сайдбара + фильтр «Мои курсы» (module-level, как
   mod.collapsed в course-builder.js — флаг переживает re-render buildSidebar()). */
/* «Мои группы» и «Мои курсы» есть только у преподавателей/методистов/админов
   (у учеников и родителей секций нет) — у них по умолчанию свёрнуты. */
const sidebarState = { navCollapsed: false, examsCollapsed: true, groupsCollapsed: true, coursesCollapsed: true, courseFilter: '', groupFilter: '' };

/* Свёрнутость секций сайдбара переживает перезагрузку: хранится только булевы флаги секций, фильтр курсов не запоминается. */
const SECTIONS_KEY = 'fsProfileSections';
const SECTION_FLAGS = ['navCollapsed', 'examsCollapsed', 'groupsCollapsed', 'coursesCollapsed'];

function restoreSections() {
    try {
        const saved = JSON.parse(localStorage.getItem(SECTIONS_KEY) || '{}') || {};
        SECTION_FLAGS.forEach(key => { if ('boolean' === typeof saved[key]) { sidebarState[key] = saved[key]; } });
    } catch { /* браузер без хранилища — остаются значения по умолчанию */ }
}

function saveSections() {
    try {
        localStorage.setItem(SECTIONS_KEY, JSON.stringify(Object.fromEntries(SECTION_FLAGS.map(key => [key, sidebarState[key]]))));
    } catch { /* приватный режим — без памяти */ }
}
const COURSE_SEARCH_THRESHOLD = 6;

/* ── Routing ─────────────────────────────────────────────────────────── */
/* На мобильном сайдбар — off-canvas поверх контента (_layout.scss):
   после любого перехода закрываем его, иначе он заслоняет выбранный экран.
   Только body-класс, localStorage не трогаем (это навигация, не выбор юзера). */
function closeMenuOnMobile() {
    if (window.matchMedia('(max-width: 720px)').matches) {
        document.body.classList.add('prof-menu-off');
    }
}

/* Адрес отражает текущий экран. `course`/`gid` и `submission` живут только на своих
   экранах: обычный переход очищает их, а ссылка на конкретную сдачу оставляет
   `screen=<parent>&submission=ID`, чтобы перезагрузка открыла ту же проверку. */
function syncUrl(screen, extra) {
    if (!cfg.screens.includes(screen)) return;
    const url = new URL(window.location.href);
    url.searchParams.set('screen', screen);
    url.searchParams.delete('course');
    url.searchParams.delete('gid');
    url.searchParams.delete('pid');
    url.searchParams.delete('date');
    url.searchParams.delete('submission');
    url.searchParams.delete('attempt');
    navParamsExcept(screen).forEach(name => url.searchParams.delete(name)); // состояние чужих экранов (nav-state.js)
    Object.entries(extra || {}).forEach(([k, v]) => url.searchParams.set(k, v));
    window.history.replaceState(window.history.state, '', url);
}

/* Открытие экрана учеником/родителем — в ленту «Активность» преподавателя. Без ожидания и без ошибок:
   сбой записи не должен мешать навигации. */
function trackScreen(screen) {
    const block = cfg.learner?.activity;
    const m = LEARNER_SCREEN_RE.exec(screen);
    if (!block || !m) { return; }

    const childId = getChildId();
    createApi(block, { passive: ['log'] })('log', Object.assign({ type: 'page', page: m[1] }, childId ? { student_person_id: childId } : {}))
        .catch(() => {});
}

function go(screen) {
    const home = screen === 'student-home' ? document.querySelector('.prof-screen[data-screen="student-home"]') : null;
    if (home?.dataset.mounted && !home.classList.contains('active')) renderLearnerHome(home);
    mountScreen(screen);
    trackScreen(screen);
    syncUrl(screen);
    document.querySelectorAll('.prof-screen').forEach(s =>
        s.classList.toggle('active', s.dataset.screen === screen));
    document.querySelectorAll('.prof-nav-item[data-go]').forEach(n =>
        n.classList.toggle('active', n.dataset.go === screen));
    if ('teacher-courses' !== screen) {
        document.querySelectorAll('.prof-course-item.active').forEach(el => el.classList.remove('active'));
    }
    setTopbar(screen);
    closeMenuOnMobile();
    const act = document.querySelector(`.prof-screen[data-screen="${screen}"]`);
    if (act) act.scrollTop = 0;
    resetScrollChrome();
    syncPinned();
}

function setTopbar(screen, override) {
    const t = override || TOPBAR[screen] || { title: '' };
    const title = document.getElementById('profTbTitle');
    if (title) title.textContent = t.title;
}

/* D2/D3: деталь работы открывается программно (не в cfg.screens/сайдбаре) —
   из Сводки и из «Работ» (D3). `from` — экран, на который вернёт «‹ Назад». */
function openWorkReviewFrom(from) {
    return (sourceType, sourceId) => {
        syncUrl(from, 'submission' === sourceType ? { submission: sourceId } : ('attempt' === sourceType ? { attempt: sourceId } : {}));
        openWorkReview(sourceType, sourceId, from);
        go('work-review');
    };
}

/* 5.5: клик по экзамену в расписании «Главной» — карточка этого проведения в «Моих экзаменах». */
function openLearnerExamFrom(eventId) {
    go(learnerScreen('exams'));
    openLearnerExam(eventId);
}

/* 7.4: разбор экзамена — тоже программный экран (не в cfg.screens): из карточки «Мои экзамены»,
   кнопкой «Результаты» или по заданию в перечне (anchor — прокрутка к нему). */
function openExamReviewFrom(eventId, anchor) {
    openExamReview(eventId, anchor);
    go('exam-review');
}

/** Положительное целое из параметра адреса; всё прочее («1e2», «0x10», «1.5», пусто) — null. */
function positiveIdParam(raw) {
    const id = Number(raw);
    return /^\d+$/.test(raw || '') && Number.isSafeInteger(id) && id >= 1 ? id : null;
}

/** Read a submission deep-link without trusting malformed query parameters. */
export function submissionDeepLink(params, screens) {
    const from = params.get('screen');
    const sourceId = positiveIdParam(params.get('submission'));
    if (null === sourceId || !['works', 'summary', 'activity'].includes(from) || !screens.includes(from)) {
        return null;
    }
    return { from, sourceId };
}

/** Работа экзамена по ссылке `?screen=exam-results&attempt=ID` (новая вкладка из таблицы результатов). */
export function attemptDeepLink(params, screens) {
    const from = params.get('screen');
    const sourceId = positiveIdParam(params.get('attempt'));
    if (null === sourceId || !['exam-results', 'exam-conduct', 'exam-stats'].includes(from) || !screens.includes(from)) {
        return null;
    }
    return { from, sourceId };
}

/* Tasks.md п. 3: «Сводка» конкретного ученика — из карточки в «Группах» и
   из имени в журнале. Только там, где экран сводки есть (преподаватель/офис). */
function summaryLink() {
    if (!cfg.screens.includes('summary')) return {};
    return {
        openSummary: (gid, pid) => {
            go('summary');
            openSummaryFor(gid, pid);
        },
    };
}

function openJournalFor(gid, date = '') {
    const groups = cfg.groups || [];
    const g = groups.find(x => String(x.id) === String(gid));
    if (!g) { toast('Группа недоступна', 'error'); return; }
    document.querySelectorAll('.prof-group-item').forEach(el =>
        el.classList.toggle('active', String(el.dataset.grp) === String(gid)));
    go('journal');
    setTopbar('journal', { title: g ? `${g.name} · ${g.subject}` : 'Журнал' });
    if (g) setJournalGroup(g.id, date);
}

/* D10: клик по группе в сайдбаре открывает экран «Группы» (ростер), не журнал. */
function openGroupsFor(gid) {
    const groups = cfg.groups || [];
    const g = groups.find(x => String(x.id) === String(gid)) || groups[0];
    document.querySelectorAll('.prof-group-item').forEach(el =>
        el.classList.toggle('active', String(el.dataset.grp) === String(gid)));
    go('groups');
    if (g) syncUrl('groups', { gid: g.id });
    setTopbar('groups', { title: g ? `${g.name} · ${g.subject}` : 'Группы' });
    if (g) setGroupsGroup(g.id);
}

function wireGroupItems() {
    document.querySelectorAll('.prof-group-item').forEach(el =>
        el.addEventListener('click', () => openGroupsFor(el.dataset.grp)));
}

function groupItemsHtml() {
    const q = sidebarState.groupFilter.trim().toLowerCase();
    const groups = (cfg.groups || []).filter(g => `${g.name} ${g.subject || ''}`.toLowerCase().includes(q));
    if (!groups.length) { return '<div class="prof-side-empty">Ничего не найдено.</div>'; }
    return groups.map(g => `
        <div class="prof-group-item ${subjectColorClass(g.subject_key)}" data-grp="${g.id}">
            ${chipHtml('prof-group-chip', g.subject_key || g.subject, g.name, g.id, g.avatar)}
            <div class="prof-group-meta">
                <div class="prof-group-name">${esc(g.name)}</div>
                <div class="prof-group-sub">${esc(g.subject)}</div>
            </div>
        </div>`).join('');
}

function wireCourseItems() {
    document.querySelectorAll('.prof-course-item').forEach(el =>
        el.addEventListener('click', () => openCoursePage(el.dataset.course)));
}

/* Tasks.md З4: клик по курсу в сайдбаре открывает страницу курса (модули и
   уроки, как у ученика, без прогресса) — урок оттуда открывается в плеере. */
function openCoursePage(courseId) {
    document.querySelectorAll('.prof-course-item').forEach(el =>
        el.classList.toggle('active', String(el.dataset.course) === String(courseId)));
    go('teacher-courses');
    openTeacherCourse(courseId);
}

/* #15-C: заголовок секции сайдбара со стрелкой сворачивания. */
function sectionHeader(label, stateKey) {
    const collapsed = sidebarState[stateKey];
    return `<div class="prof-nav-label prof-nav-label--toggle" data-toggle-section="${stateKey}" role="button" tabindex="0" aria-expanded="${!collapsed}">
        ${esc(label)}
        <span class="pnl-caret${collapsed ? ' collapsed' : ''}">
            ${icoCaret(10)}
        </span>
    </div>`;
}

/* Тело секции рендерится всегда: свёртка — класс на .prof-fold, чтобы
   список уезжал анимацией, а не пропадал при пересборке сайдбара. */
function sectionBody(stateKey, html) {
    return `<div class="prof-fold${sidebarState[stateKey] ? '' : ' is-open'}" data-section-body="${stateKey}">
        <div class="prof-fold-inner">${html}</div>
    </div>`;
}

function filteredCourses() {
    const q = sidebarState.courseFilter.trim().toLowerCase();
    const list = cfg.coursesTaught || [];
    if (!q) { return list; }
    return list.filter(c => c.title.toLowerCase().includes(q));
}

function courseItemsHtml() {
    const list = filteredCourses();
    if (!list.length) { return '<div class="prof-side-empty">Ничего не найдено.</div>'; }
    return list.map(c => `
        <div class="prof-course-item ${subjectColorClass(c.subject_key)}" data-course="${c.id}">
            ${chipHtml('prof-group-chip', c.subject_key, c.title, null, c.avatar)}
            <div class="prof-group-meta">
                <div class="prof-group-name">${esc(c.title)}</div>
            </div>
        </div>`).join('');
}

/* ── Sidebar (built from role config) ────────────────────────────────── */
function buildSidebar() {
    const nav = document.getElementById('profNav');

    let html = sectionHeader('Меню', 'navCollapsed');
    html += sectionBody('navCollapsed', `<div data-menu-block="main">${orderedMenu(cfg.nav, menuLayout, menuEditing, canHideMenu(cfg.role))
        .map(item => menuItemHtml(item, NAV_ICONS[item.key] || '', menuEditing, canHideMenu(cfg.role))).join('')}</div>`);

    if (cfg.screens.includes('groups') && cfg.groups && cfg.groups.length) {
        html += sectionHeader('Мои группы', 'groupsCollapsed');
        const search = cfg.groups.length > COURSE_SEARCH_THRESHOLD
            ? `<div class="prof-side-search"><input type="text" id="profGroupFilter" placeholder="Поиск группы…" value="${esc(sidebarState.groupFilter)}"></div>`
            : '';
        html += sectionBody('groupsCollapsed', `${search}<div id="profGroupsList">${groupItemsHtml()}</div>`);
    }

    if (cfg.coursesTaught && cfg.coursesTaught.length) {
        html += sectionHeader('Мои курсы', 'coursesCollapsed');
        const search = cfg.coursesTaught.length > COURSE_SEARCH_THRESHOLD
            ? `<div class="prof-side-search">
                    <input type="text" id="profCourseFilter" placeholder="Поиск курса…" value="${esc(sidebarState.courseFilter)}">
                </div>`
            : '';
        html += sectionBody('coursesCollapsed', `${search}<div id="profCoursesList">${courseItemsHtml()}</div>`);
    }
    // «Мои экзамены» сотрудника: своя секция последней в сайдбаре (после групп и курсов); пункты приходят по праву (cfg.examNav), без пунктов секции нет.
    if (cfg.examNav && cfg.examNav.length) {
        html += sectionHeader('Мои экзамены', 'examsCollapsed');
        html += sectionBody('examsCollapsed', `<div data-menu-block="exams">${orderedMenu(cfg.examNav, menuLayout, menuEditing, canHideMenu(cfg.role))
            .map(item => menuItemHtml(item, NAV_ICONS[item.key] || '', menuEditing, canHideMenu(cfg.role))).join('')}</div>`);
    }

    if (nav) nav.innerHTML = html;

    const user = document.getElementById('profUser');
    if (user) {
        const u = cfg.user || { name: '', initials: '' };
        // Роль показываем всем, кроме ученика/родителя (им — только имя).
        const hideRole = ['lms_student', 'lms_parent'].includes(cfg.role);
        const roleLabel = hideRole ? '' : (ROLE_LABELS[cfg.role] || 'Пользователь');
        user.innerHTML = `
            <div class="su-meta">
                <div class="su-name">${esc(u.name)}</div>
                ${roleLabel ? `<div class="su-role">${esc(roleLabel)}</div>` : ''}
            </div>
            <button class="prof-icon-ghost" id="profUserGear" title="Настройки">
                ${icoGear(18)}
            </button>`;
    }
}

/* ── Stage (sections + screen mount) ─────────────────────────────────── */
function buildStage() {
    const stage = document.getElementById('profStage');
    if (!stage) return;
    // work-review (D2) — не в cfg.screens (открывается только программно из
    // Сводки/«Работ»), но секция в DOM нужна всегда, наравне с остальными.
    stage.innerHTML = cfg.screens.map((key, i) =>
        `<section class="prof-screen ${i === 0 ? 'active' : ''}" data-screen="${esc(key)}"></section>`).join('')
        + '<section class="prof-screen" data-screen="work-review"></section>'
        + '<section class="prof-screen" data-screen="exam-review"></section>';
}

function mountScreen(key) {
    if (!cfg.screens.includes(key)) return;
    const root = document.querySelector(`.prof-screen[data-screen="${key}"]`);
    if (!root || root.dataset.mounted || !SCREENS[key]) return;
    root.dataset.mounted = 'true';
    SCREENS[key](root);
}

function mountScreens() {
    const examReviewRoot = document.querySelector('.prof-screen[data-screen="exam-review"]');
    if (examReviewRoot) { renderExamReview(examReviewRoot, { onBack: () => go(learnerScreen('exams')) }); }

    const wrRoot = document.querySelector('.prof-screen[data-screen="work-review"]');
    if (wrRoot) {
        renderWorkReview(wrRoot, {
            onBack: () => go(getReturnTo()),
            // ФИО сдавшего — в шапку; деталь грузится асинхронно, ученик мог уже уйти с экрана.
            onLoaded: (d) => {
                if (!d.student_name || !wrRoot.classList.contains('active')) return;
                setTopbar('work-review', { title: d.student_name });
            },
        });
    }
}

/* ── Меню пользователя (шестерёнка) — dropdown вверх с «Выход» ────────── */
function openUserMenu(anchor) {
    // Кастомизация доступна у всех ролей, у которых уже есть главная кабинета.
    const homeKey = cfg.screens.find(key => key.endsWith('-home')) || (cfg.screens.includes('dashboard') ? 'dashboard' : '');
    const customize = homeKey ? `
        <div class="ctx-item" data-user-act="customize">
            ${icoPencil(16)}
            Кастомизация
        </div>` : '';
    const html = `${customize}
        <div class="ctx-item danger" data-user-act="logout">
            ${icoLogout(16)}
            Выход
        </div>`;
    openCtxMenuRaw(html, anchor, null, { up: true });
    const menu = document.getElementById('profCtxMenu');
    if (!menu) return;
    menu.querySelector('[data-user-act="customize"]')?.addEventListener('click', () => {
        closeCtxMenu();
        go(homeKey);
        menuEditing = true;
        sidebarState.navCollapsed = false;
        sidebarState.examsCollapsed = false;
        rebuildSidebar();
        if (homeKey === 'dashboard') enterDashboardCustomize();
        else enterHomeCustomize();
    });
    const item = menu.querySelector('[data-user-act="logout"]');
    if (item) item.addEventListener('click', () => {
        closeCtxMenu();
        const url = cfg.logoutUrl || (window.fsProfile && window.fsProfile.logoutUrl);
        if (url) window.location.href = url;
    });
}

/* ── Wiring ──────────────────────────────────────────────────────────── */
function wireSidebar() {
    wireMenuEditor(document.getElementById('profNav'), {layout: menuLayout, editing: menuEditing, mayHide: canHideMenu(cfg.role), commit: commitMenu});
    document.querySelectorAll('.prof-nav-item[data-go]').forEach(n =>
        n.addEventListener('click', () => { if (!menuEditing) go(n.dataset.go); }));
    wireGroupItems();
    wireCourseItems();

    document.querySelectorAll('[data-toggle-section]').forEach(el => {
        const toggle = () => {
            const key       = el.dataset.toggleSection;
            const collapsed = !sidebarState[key];
            sidebarState[key] = collapsed;
            saveSections();
            el.setAttribute('aria-expanded', String(!collapsed));
            el.querySelector('.pnl-caret')?.classList.toggle('collapsed', collapsed);
            document.querySelector(`[data-section-body="${key}"]`)?.classList.toggle('is-open', !collapsed);
        };
        el.addEventListener('click', toggle);
        el.addEventListener('keydown', e => {
            if ('Enter' === e.key || ' ' === e.key) { e.preventDefault(); toggle(); }
        });
    });

    const groupFilter = document.getElementById('profGroupFilter');
    if (groupFilter) {
        groupFilter.addEventListener('input', () => {
            sidebarState.groupFilter = groupFilter.value;
            const list = document.getElementById('profGroupsList');
            if (list) { list.innerHTML = groupItemsHtml(); wireGroupItems(); }
        });
    }

    const courseFilter = document.getElementById('profCourseFilter');
    if (courseFilter) {
        courseFilter.addEventListener('input', () => {
            sidebarState.courseFilter = courseFilter.value;
            // Обновляем только список курсов — иначе поиск теряет фокус на каждый символ.
            const list = document.getElementById('profCoursesList');
            if (list) { list.innerHTML = courseItemsHtml(); wireCourseItems(); }
        });
    }

    const gear = document.getElementById('profUserGear');
    if (gear) gear.addEventListener('click', () => openUserMenu(gear));

}

function wire() {
    wireSidebar();
    const backdrop = document.getElementById('profCtxBackdrop');
    // Открытое меню (в т.ч. поверх модалки или панели) закрывается первым: панель под ним остаётся.
    const menuOpen = () => document.getElementById('profCtxMenu')?.classList.contains('open');
    if (backdrop) backdrop.addEventListener('click', () => { if (menuOpen()) { closeCtxMenu(); return; } closeGradePop(); closeCtxMenu(); });
    // Меню поверх панели/модалки: клик в любое место вне меню закрывает его (подложка лежит под панелью и клик не получает).
    document.addEventListener('pointerdown', e => {
        if (menuOpen() && !e.target.closest('#profCtxMenu') && !e.target.closest('#profCtxBackdrop')) { closeCtxMenu(); }
    }, true);
    document.addEventListener('keydown', e => {
        if (e.key !== 'Escape') { return; }
        if (menuOpen()) { closeCtxMenu(); return; }
        closeGradePop();
        closeCtxMenu();
    });
}

function defaultConfig() {
    // Fallback для standalone-предпросмотра дизайна без бэкенда.
    return {
        role: 'lms_teacher',
        readOnly: false,
        user: { name: 'Преподаватель', initials: 'ПР' },
        nav: [
            { key: 'dashboard', label: 'Главная' },
            { key: 'journal', label: 'Журнал' },
            { key: 'ktp', label: 'КТП и расписание' },
        ],
        screens: ['dashboard', 'journal', 'ktp'],
    };
}

/* ── Сворачивание сайдбара (зеркало плеера: body-класс + localStorage) ── */
const MENU_KEY = 'fsProfileMenuOff';

function initCollapse() {
    // На мобильном (сайдбар — off-canvas, см. _layout.scss) без сохранённого
    // выбора меню по умолчанию скрыто, на десктопе — открыто.
    let off = window.matchMedia('(max-width: 720px)').matches;
    try {
        const stored = localStorage.getItem(MENU_KEY);
        if (stored !== null) { off = '1' === stored; }
    } catch { /* private mode */ }
    document.body.classList.toggle('prof-menu-off', off);

    // Анимацию включаем после первичной отрисовки — без «проигрывания» на загрузке.
    requestAnimationFrame(() =>
        requestAnimationFrame(() => document.body.classList.add('prof-anim')));

    const toggle = () => {
        const now = !document.body.classList.contains('prof-menu-off');
        document.body.classList.toggle('prof-menu-off', now);
        try { localStorage.setItem(MENU_KEY, now ? '1' : '0'); } catch { /* private mode */ }
    };
    document.getElementById('profCollapse')?.addEventListener('click', toggle);
    document.getElementById('profMenuOn')?.addEventListener('click', toggle);
}

export function initProfile() {
    restoreSections();
    cfg = window.fsProfile || defaultConfig();
    if (!cfg.screens || !cfg.screens.length) cfg = defaultConfig();

    menuLayout = {menuOrder: [...(cfg.homeLayout?.layout?.menuOrder || [])], menuHidden: canHideMenu(cfg.role) ? [...(cfg.homeLayout?.layout?.menuHidden || [])] : []};
    document.addEventListener('fs-profile-menu-done', () => { menuEditing = false; rebuildSidebar(); });
    document.addEventListener('fs-profile-menu-reset', () => commitMenu({menuOrder: [], menuHidden: []}));
    buildSidebar();
    buildStage();
    initScrollChrome();
    mountScreens();
    wire();
    initNotifications();
    initLiveBanner();
    initTrialBanner();
    initCollapse();
    initSegmented();
    initFieldPickers();
    TooltipComponent.init();
    initNewTabLinks();

    // Deep-link на экран: /profile/?screen=student-lessons (ссылки из плеера курса, T14.13).
    // С gid (?screen=groups&gid=2) — открыть «Группы» на конкретной группе, как клик
    // по группе в сайдбаре (ссылки из сайдбара предпросмотра курса).
    const params = new URLSearchParams(window.location.search);
    showExamSignupNotice(window.location, window.history, toast);
    const wanted = canonicalScreen(params.get('screen'));
    const gid = params.get('gid');
    const pid = params.get('pid');
    const course = params.get('course');
    const submissionLink = submissionDeepLink(params, cfg.screens);
    const attemptLink = attemptDeepLink(params, cfg.screens);
    if ('summary' === wanted && gid && pid && cfg.screens.includes('summary')) {
        // Сводка ученика в новой вкладке (ссылка из «Групп», журнала и «Главной»).
        go('summary');
        openSummaryFor(gid, pid);
    } else if ('ktp' === wanted && gid && cfg.screens.includes('ktp')) {
        // Уведомление преподавателю («не прикреплена запись»): КТП этой группы.
        go('ktp');
        selectKtpGroup(gid, params.get('date') || '');
    } else if ('journal' === wanted && gid && cfg.screens.includes('journal')) {
        openJournalFor(gid, params.get('date') || '');
    } else if ('works' === wanted && gid && !submissionLink && cfg.screens.includes('works')) {
        go('works');
        openWorksFor(gid);
    } else if (gid && (!wanted || wanted === 'groups') && cfg.screens.includes('groups')) {
        openGroupsFor(gid);
    } else if (submissionLink) {
        openWorkReviewFrom(submissionLink.from)('submission', submissionLink.sourceId);
    } else if (attemptLink) {
        openWorkReviewFrom(attemptLink.from)('attempt', attemptLink.sourceId);
    } else if ('teacher-courses' === wanted && course && cfg.screens.includes(wanted)) {
        // «К курсу» из плеера урока (Tasks.md З4) — страница этого курса.
        openCoursePage(course);
    } else if (learnerScreen('exams') === wanted && params.get('event') && cfg.screens.includes(wanted)) {
        // Уведомление об экзамене: карточка этого проведения (9.1.4).
        go(wanted);
        openLearnerExam(params.get('event'));
    } else if ('exam-conduct' === wanted && params.get('session') && cfg.screens.includes(wanted)) {
        // Уведомление сотруднику: доска этого сеанса (9.1.4).
        go(wanted);
        openExamConductFor(params.get('session'));
    } else {
        go(wanted && cfg.screens.includes(wanted) ? wanted : cfg.screens[0]);
    }
}
