import { hasOpenPopconfirm } from '../common/components/popconfirm.js';
import { RowActions } from '../common/components/row-actions.js';
import { TooltipComponent } from '../common/components/tooltip.js';
import { initFieldPickers } from './picker.js';
import { canHideMenu, orderedMenu, menuItemHtml, wireMenuEditor } from './menu-customization.js';
import { persistHomeLayout } from './home-layout-preferences.js';
import { createApi } from './api.js';
import { getChildId } from './learner-child.js';
import { esc, shortName, chipBg, chipHtml, subjectColorClass, closeGradePop, requestGradePopClose, closeCtxMenu, openCtxMenuRaw, toast } from './utils.js';
import { icoHome, icoUsers, icoJournal, icoDocCheck, icoInbox, icoSwap, icoCalendarBoard, icoBook, icoStar, icoClock, icoCaret, icoGear, icoLogout, icoPencil } from '../common/icons.js';
import { renderDashboard, enterDashboardCustomize } from './dashboard.js';
import { renderJournal, setJournalGroup } from './journal.js';
import { renderGroups, setGroupsGroup, refreshGroupsIfChanged } from './groups.js';
import { renderSummary, openSummaryFor } from './summary.js';
import { renderWorks, openWorksFor } from './works.js';
import { renderActivity, refreshActivityIfChanged } from './activity.js';
import { renderLearnerHome, enterHomeCustomize, renderLearnerLessons, renderLearnerGrades, renderLearnerAttendance, refreshMountedLearner } from './learner.js';
import { showExamSignupNotice } from './exams/exam-signup-notice.js';
import { createLazyScreen } from './lazy-screen.js';
import { initNotifications, syncPinned } from './notifications.js';
import { initSegmented } from './segmented.js';
import { initNewTabLinks } from './new-tab.js';
import { initScrollChrome, resetScrollChrome } from './scroll-chrome.js';
import { initLiveBanner } from './live-banner.js';
import { navParamsExcept } from './nav-state.js';
import { initTrialBanner } from './trial-banner.js';
import { profileZones, resolveProfileRoute, zoneUrl, isProfileNavigation, manageSettingsLocation, manageLogsLocation, manageUsersLocation } from './zone-navigation.js';
import { renderManageHome } from './manage/home.js';
import { manageSidebarHtml } from './sidebar-menu.js';
import { mountManageLogs, mountManageSettings, mountManageUsers, mountManageOperational } from './manage/load-settings.js';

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
    'manage-print':       (root) => { cleanupManagePrint = mountManageOperational(root, zones.manage.print, 'print'); },
    'manage-home':        (root) => { cleanupManageHome = renderManageHome(root, zones.manage.settings); },
    'manage-users':       (root) => { cleanupManageUsers = mountManageUsers(root, { ...zones.manage.users, navigate: url => {
        if (url.href !== window.location.href) window.history.pushState(null, '', url);
        restoreProfileRoute();
    } }); },
    'manage-logs':        (root) => { cleanupManageLogs = mountManageLogs(root, zones.manage.logs); },
    'manage-settings':    (root) => { cleanupManageSettings = mountManageSettings(root, { ...zones.manage.settings, groups: { ...zones.manage.groups,
        learnGroups: cfg.screens.includes('groups') ? (cfg.groups || []).map(group => group.id) : [],
        navigate: url => {
            if (!canLeaveManage()) return;
            if (url.href !== window.location.href) window.history.pushState(null, '', url);
            restoreProfileRoute();
        },
    } }); },
    dashboard:            (root) => renderDashboard(root, {
        openJournalFor,
        openKtp: (gid, date) => {
            if (!cfg.screens.includes('ktp')) return;
            go('ktp', { gid, date });
        },
        openWorks: (gid) => {
            if (!cfg.screens.includes('works')) return;
            go('works');
            openWorksFor(gid);
        },
        // Сеанс экзамена с «Главной» ведёт в «Проведение экзамена» этого сеанса (4.7); без права экранов экзаменов нет.
        ...(cfg.screens.includes('exam-conduct') ? { openExamConduct: (sid) => { go('exam-conduct', { sessionId: sid }); } } : {}),
        ...summaryLink(),
    }),
    groups:               (root) => renderGroups(root, { openJournal: openJournalFor, ...summaryLink() }),
    journal:              (root) => renderJournal(root, { ...summaryLink(), onGroupSelected: (g) => {
        document.querySelectorAll('.prof-group-item').forEach(el => el.classList.toggle('active', Number(el.dataset.grp) === Number(g.id)));
        setTopbar('journal', { title: `${g.name} · ${g.subject}` });
    } }),
    works:                (root) => renderWorks(root, { openWorkReview: openWorkReviewFrom('works') }),
    summary:              (root) => renderSummary(root, { openWorkReview: openWorkReviewFrom('summary') }),
    activity:             (root) => renderActivity(root, { openWorkReview: openWorkReviewFrom('activity') }),
    ...forLearnerRoles({
        home:       (root, visit) => renderLearnerHome(root, { openExam: openLearnerExamFrom, visit }),
        lessons:    renderLearnerLessons,
        grades:     renderLearnerGrades,
        attendance: renderLearnerAttendance,
    }),
};

/* Heavy screens use the same persistent DOM as the eager screens. Route intents are
   delivered only after the winning navigation and module download. */
const LAZY_SCREENS = {
    ranking: createLazyScreen(() => import(/* webpackChunkName: "profile-ranking" */ './ranking.js'),
        (mod, root) => mod.renderRanking(root, summaryLink())),
    'student-ranking': createLazyScreen(() => import(/* webpackChunkName: "profile-ranking" */ './ranking.js'),
        (mod, root) => mod.renderRanking(root, summaryLink(), 'student-ranking')),
    substitutions: createLazyScreen(() => import(/* webpackChunkName: "profile-substitutions" */ './substitutions.js'),
        (mod, root) => mod.renderSubstitutions(root)),
    'teacher-courses': createLazyScreen(() => import(/* webpackChunkName: "profile-teacher-courses" */ './teacher-courses.js'),
        (mod, root, intent) => mod.renderTeacherCourses(root, intent?.courseId),
        (mod, root, intent) => { if (intent) mod.openTeacherCourse(intent.courseId); }),
    ktp: createLazyScreen(() => import(/* webpackChunkName: "profile-ktp" */ './ktp.js'),
        (mod, root, intent) => mod.renderKTP(root, intent),
        (mod, root, intent) => { if (intent) mod.selectKtpGroup(intent.gid, intent.date); }),
    'work-review': createLazyScreen(() => import(/* webpackChunkName: "profile-work-review" */ './work-review.js'),
        (mod, root, intent) => {
            mod.renderWorkReview(root, {
                onBack: () => go(mod.getReturnTo()),
                onLoaded: d => {
                    if (d.student_name && root.classList.contains('active')) setTopbar('work-review', { title: d.student_name });
                },
            });
            if (intent) mod.openWorkReview(intent.sourceType, intent.sourceId, intent.from);
        },
        (mod, root, intent) => { if (intent) mod.openWorkReview(intent.sourceType, intent.sourceId, intent.from); }),
    'exam-review': createLazyScreen(() => import(/* webpackChunkName: "profile-exam-review" */ './exams/exam-review.js'),
        (mod, root, intent) => {
            mod.renderExamReview(root, { onBack: () => go(learnerScreen('exams')) });
            if (intent) mod.openExamReview(intent.eventId, intent.anchor);
        },
        (mod, root, intent) => { if (intent) mod.openExamReview(intent.eventId, intent.anchor); }),
    ...forLearnerRoles({
        exams: createLazyScreen(() => import(/* webpackChunkName: "profile-learner-exams" */ './exams/learner-exams.js'),
            (mod, root, intent) => {
                if (intent) mod.openLearnerExam(intent.eventId);
                mod.renderLearnerExams(root, { openReview: openExamReviewFrom });
            },
            (mod, root, intent) => {
                if (intent) mod.openLearnerExam(intent.eventId);
                mod.resumeLearnerExams();
            }, mod => mod.pauseLearnerExams()),
    }),
    'exam-conduct': createLazyScreen(() => import(/* webpackChunkName: "profile-exam-conduct" */ './exams/exam-conduct.js'),
        (mod, root, intent) => {
            if (intent) mod.openExamConductFor(intent.sessionId);
            mod.renderExamConduct(root, { openWorkReview: openWorkReviewFrom('exam-conduct') });
        },
        (mod, root, intent) => {
            if (intent) {
                mod.openExamConductFor(intent.sessionId);
                mod.renderExamConduct(root, { openWorkReview: openWorkReviewFrom('exam-conduct') });
            } else mod.resumeExamConduct();
        }, mod => mod.pauseExamConduct()),
    'exam-plan': createLazyScreen(() => import(/* webpackChunkName: "profile-exam-plan" */ './exams/exam-plan.js'),
        (mod, root) => mod.renderExamPlan(root)),
    'exam-results': createLazyScreen(() => import(/* webpackChunkName: "profile-exam-results" */ './exams/exam-results.js'),
        (mod, root) => mod.renderExamResults(root, { openWorkReview: openWorkReviewFrom('exam-results') })),
    'exam-stats': createLazyScreen(() => import(/* webpackChunkName: "profile-exam-stats" */ './exams/exam-stats.js'),
        (mod, root) => mod.renderExamStats(root, { openWorkReview: openWorkReviewFrom('exam-stats') })),
    'exam-payments': createLazyScreen(() => import(/* webpackChunkName: "profile-exam-payments" */ './exams/exam-payments.js'),
        (mod, root) => mod.renderExamPayments(root)),
};

const TOPBAR = {
    'manage-print':       { title: 'Управление · Центр печати' },
    'manage-home':        { title: 'Управление · Консоль' },
    'manage-users':       { title: 'Управление · Пользователи' },
    'manage-logs':        { title: 'Управление · Журналы' },
    'manage-settings':    { title: 'Управление · Настройки' },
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
let zones;
let activeZone;
let cleanupManageSettings;
let cleanupManageLogs;
let cleanupManageUsers;
let cleanupManageHome;
let cleanupManagePrint;
const canLeaveManage = () => cleanupManageSettings?.canLeave?.() !== false && cleanupManageHome?.canLeave?.() !== false && cleanupManageUsers?.canLeave?.() !== false && cleanupManagePrint?.canLeave?.() !== false;
let lastProfileAddress;
let currentIntent;
let restoringRoute = false;
const zoneLocations = new Map();
const zonePositions = new Map();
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
        const stored = localStorage.getItem(profilePreferenceKey(SECTIONS_KEY, 'learn')) ?? localStorage.getItem(SECTIONS_KEY);
        const saved = JSON.parse(stored || '{}') || {};
        SECTION_FLAGS.forEach(key => { if ('boolean' === typeof saved[key]) { sidebarState[key] = saved[key]; } });
    } catch { /* браузер без хранилища — остаются значения по умолчанию */ }
}

function saveSections() {
    try {
        localStorage.setItem(profilePreferenceKey(SECTIONS_KEY, 'learn'), JSON.stringify(Object.fromEntries(SECTION_FLAGS.map(key => [key, sidebarState[key]]))));
    } catch { /* приватный режим — без памяти */ }
}
const COURSE_SEARCH_THRESHOLD = 6;

/* ── Routing ─────────────────────────────────────────────────────────── */
/* На мобильном сайдбар — off-canvas поверх контента (_layout.scss):
   после любого перехода закрываем его, иначе он заслоняет выбранный экран.
   Только body-класс, localStorage не трогаем (это навигация, не выбор юзера). */
function closeMenuOnMobile() {
    if (window.matchMedia('(max-width: 720px)').matches) {
        const sidebar = document.getElementById('profSidebar');
        const restoreFocus = sidebar?.contains(document.activeElement);
        setSidebarClosed(true);
        if (restoreFocus) document.getElementById('profMenuOn')?.focus();
    }
}

/* Адрес отражает текущий экран. `course`/`gid` и `submission` живут только на своих
   экранах: обычный переход очищает их, а ссылка на конкретную сдачу оставляет
   `screen=<parent>&submission=ID`, чтобы перезагрузка открыла ту же проверку. */
function syncUrl(screen, extra) {
    if (manageScreens().includes(screen)) {
        const url = zoneUrl(cfg.profileUrl || window.location.href, 'manage', screen);
        window.history.replaceState(window.history.state, '', url);
        return;
    }
    if (!cfg.screens.includes(screen)) return;
    const url = new URL(window.location.href);
    if (url.searchParams.get('zone') === 'manage') url.searchParams.delete('zone');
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
function learnerVisit(screen) {
    const block = cfg.learner?.activity;
    const m = LEARNER_SCREEN_RE.exec(screen);
    if (!block || !m) { return null; }

    const childId = getChildId();
    const params = Object.assign({ type: 'page', page: m[1] }, childId ? { student_person_id: childId } : {});
    return {
        page: m[1], nonce: cfg.learner?.actions?.visitProfile ? block.nonce : null, sent: false,
        log: () => createApi(block, { passive: ['log'] })('log', params).catch(() => {}),
    };
}

function go(screen, intent) {
    if (!cfg.screens.includes(screen) && !manageScreens().includes(screen)
        && !(screen === 'work-review' && (intent ? cfg.screens.includes(intent.from) : Boolean(cfg.review)))
        && !(screen === 'exam-review' && cfg.screens.includes(learnerScreen('exams')))) return;
    const zone = manageScreens().includes(screen) ? 'manage' : 'learn';
    if (!zones[zone]) return;
    const changingZone = Boolean(activeZone && zone !== activeZone);
    const previous = document.querySelector('.prof-screen.active');
    if (previous && previous.dataset.screen !== screen) LAZY_SCREENS[previous.dataset.screen]?.leave(previous);
    if (changingZone) {
        if (previous) zonePositions.set(activeZone, { node: previous, scrollTop: previous.scrollTop, focus: document.activeElement, intent: currentIntent });
        if (!restoringRoute) {
            zoneLocations.set(activeZone, window.location.href);
            window.history.pushState(null, '', zoneUrl(cfg.profileUrl || window.location.href, zone, screen));
        }
        closeCtxMenu();
        closeGradePop();
        TooltipComponent.hide();
        menuEditing = false;
    }
    if (screen !== 'manage-print' && previous?.dataset.screen === 'manage-print') {
        cleanupManagePrint?.();
        cleanupManagePrint = undefined;
        delete previous.dataset.mounted;
    }
    if (screen !== 'manage-home' && previous?.dataset.screen === 'manage-home') {
        cleanupManageHome?.();
        cleanupManageHome = undefined;
        delete previous.dataset.mounted;
    }
    if (screen !== 'manage-users' && previous?.dataset.screen === 'manage-users') {
        cleanupManageUsers?.();
        cleanupManageUsers = undefined;
        delete previous.dataset.mounted;
    }
    if (screen !== 'manage-logs' && previous?.dataset.screen === 'manage-logs') {
        cleanupManageLogs?.();
        cleanupManageLogs = undefined;
        delete previous.dataset.mounted;
    }
    if (screen !== 'manage-settings' && previous?.dataset.screen === 'manage-settings') {
        cleanupManageSettings?.();
        cleanupManageSettings = undefined;
        delete previous.dataset.mounted;
    }
    if (activeZone !== zone) {
        activeZone = zone;
        rebuildSidebar();
        restoreCollapse();
    }
    currentIntent = intent;
    const visit = learnerVisit(screen);
    if (!LAZY_SCREENS[screen]) mountScreen(screen, visit);
    if (visit && !visit.sent) visit.log();
    if (!restoringRoute) syncUrl(screen, screen === 'ktp' && intent ? { ktp_g: intent.gid, ktp_m: (intent.date || '').slice(0, 7) }
        : screen === 'teacher-courses' && intent ? { course: intent.courseId } : undefined);
    document.querySelectorAll('.prof-screen').forEach(s =>
        s.classList.toggle('active', s.dataset.screen === screen));
    document.querySelectorAll('.prof-nav-item[data-go]').forEach(n =>
        n.classList.toggle('active', n.dataset.go === screen));
    document.querySelectorAll('#profNav [data-manage-route]').forEach(link => {
        const current = link.dataset.manageRoute === screen;
        link.classList.toggle('active', current);
        if (current) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
    });
    if ('teacher-courses' !== screen) {
        document.querySelectorAll('.prof-course-item.active').forEach(el => el.classList.remove('active'));
    }
    setTopbar(screen);
    closeMenuOnMobile();
    const act = document.querySelector(`.prof-screen[data-screen="${screen}"]`);
    const position = changingZone ? zonePositions.get(zone) : null;
    if (act) act.scrollTop = position?.node === act ? position.scrollTop : 0;
    if (position?.node === act && act?.contains(position.focus)) position.focus.focus({ preventScroll: true });
    resetScrollChrome();
    syncPinned();
    if (act) LAZY_SCREENS[screen]?.activate(act, intent);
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
        if (!cfg.screens.includes(from)) return;
        syncUrl(from, 'submission' === sourceType ? { submission: sourceId } : ('attempt' === sourceType ? { attempt: sourceId } : {}));
        go('work-review', { sourceType, sourceId, from });
    };
}

/* 5.5: клик по экзамену в расписании «Главной» — карточка этого проведения в «Моих экзаменах». */
function openLearnerExamFrom(eventId) {
    go(learnerScreen('exams'), { eventId });
}

/* 7.4: разбор экзамена — тоже программный экран (не в cfg.screens): из карточки «Мои экзамены»,
   кнопкой «Результаты» или по заданию в перечне (anchor — прокрутка к нему). */
function openExamReviewFrom(eventId, anchor) {
    go('exam-review', { eventId, anchor });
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
    if (g) setGroupsGroup(g.id);
    go('groups');
    if (g) syncUrl('groups', { gid: g.id });
    setTopbar('groups', { title: g ? `${g.name} · ${g.subject}` : 'Группы' });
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
    go('teacher-courses', { courseId });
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
    const learn = activeZone === 'learn';
    const links = Object.entries(zones);
    const switcher = links.length < 2 ? '' : `<nav class="prof-zone-switch" aria-label="Пространство кабинета">
        ${links.map(([key, item]) => `<a href="${esc(zoneHref(key))}" data-profile-zone="${key}"${key === activeZone ? ' aria-current="page"' : ''}>${esc(item.label)}</a>`).join('')}
    </nav>`;
    if (nav) nav.innerHTML = switcher + (learn ? learnSidebarHtml() : manageSidebarHtml(zones.manage.nav));

    if (document.getElementById('profUserGear')) return;
    const user = document.getElementById('profUser');
    if (user) {
        const u = cfg.user || { name: '', initials: '' };
        const hideRole = ['lms_student', 'lms_parent'].includes(cfg.role);
        const roleLabel = hideRole ? '' : (ROLE_LABELS[cfg.role] || 'Пользователь');
        user.innerHTML = `
            <div class="su-meta">
                <div class="su-name">${esc(u.name)}</div>
                ${roleLabel ? `<div class="su-role">${esc(roleLabel)}</div>` : ''}
            </div>
            <button type="button" class="prof-icon-ghost" id="profUserGear" title="Настройки">
                ${icoGear(18)}
            </button>`;
    }
}

function learnSidebarHtml() {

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

    return html;
}

/* ── Stage (sections + screen mount) ─────────────────────────────────── */
function buildStage() {
    const stage = document.getElementById('profStage');
    if (!stage) return;
    // work-review (D2) — не в cfg.screens (открывается только программно из
    // Сводки/«Работ»), но секция в DOM нужна всегда, наравне с остальными.
    const screens = [...cfg.screens, ...manageScreens()];
    stage.innerHTML = screens.map(key =>
        `<section class="prof-screen" data-screen="${esc(key)}"></section>`).join('')
        + '<section class="prof-screen" data-screen="work-review"></section>'
        + '<section class="prof-screen" data-screen="exam-review"></section>';
}

function mountScreen(key, visit) {
    if (!cfg.screens.includes(key) && !manageScreens().includes(key)) return;
    const root = document.querySelector(`.prof-screen[data-screen="${key}"]`);
    if (!root || !SCREENS[key]) return;
    if (root.dataset.mounted) {
        if (!root.classList.contains('active')) {
            refreshMountedLearner(root, key, visit);
            if (key === 'activity') refreshActivityIfChanged();
            if (key === 'groups') refreshGroupsIfChanged();
        }
        if (key === 'manage-settings') cleanupManageSettings?.route?.(new URL(window.location.href));
        if (key === 'manage-users') cleanupManageUsers?.route?.(new URL(window.location.href));
        if (key === 'manage-logs') cleanupManageLogs?.route?.(new URL(window.location.href));
        return;
    }
    root.dataset.mounted = 'true';
    SCREENS[key](root, visit);
}

/* ── Меню пользователя (шестерёнка) — dropdown вверх с «Выход» ────────── */
function openUserMenu(anchor) {
    // Кастомизация доступна у всех ролей, у которых уже есть главная кабинета.
    const homeKey = activeZone === 'learn' ? (cfg.screens.find(key => key.endsWith('-home')) || (cfg.screens.includes('dashboard') ? 'dashboard' : '')) : '';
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
    document.querySelectorAll('[data-profile-zone]').forEach(link => link.addEventListener('click', event => {
        if (!isProfileNavigation(event)) return;
        event.preventDefault();
        const zone = link.dataset.profileZone;
        if (zone === activeZone) return;
        if (!canLeaveManage()) return;
        const href = zoneHref(zone);
        zoneLocations.set(activeZone, window.location.href);
        window.history.pushState(null, '', href);
        restoreProfileRoute();
        if (!document.activeElement?.closest('.prof-screen.active')) {
            const focus = document.body.classList.contains('prof-menu-off') ? document.getElementById('profMenuOn') : document.querySelector('.prof-zone-switch [aria-current]');
            focus?.focus({ preventScroll: true });
        }
    }));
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
    window.addEventListener('popstate', () => {
        if (!canLeaveManage() && lastProfileAddress) {
            window.history.pushState(null, '', lastProfileAddress);
            return;
        }
        restoreProfileRoute();
    });
    document.addEventListener('click', event => {
        const link = event.target.closest?.('[data-manage-route]');
        if (!link || !isProfileNavigation(event) || !manageScreens().includes(link.dataset.manageRoute)) return;
        event.preventDefault();
        if (window.location.href === link.href || !canLeaveManage()) return;
        window.history.pushState(null, '', link.href);
        restoreProfileRoute();
    });
    const backdrop = document.getElementById('profCtxBackdrop');
    // Открытое меню (в т.ч. поверх модалки или панели) закрывается первым: панель под ним остаётся.
    const menuOpen = () => document.getElementById('profCtxMenu')?.classList.contains('open');
    if (backdrop) backdrop.addEventListener('click', () => { if (menuOpen()) { closeCtxMenu(); return; } requestGradePopClose(); closeCtxMenu(); });
    // Меню поверх панели/модалки: клик в любое место вне меню закрывает его (подложка лежит под панелью и клик не получает).
    document.addEventListener('pointerdown', e => {
        if (menuOpen() && !e.target.closest('#profCtxMenu') && !e.target.closest('#profCtxBackdrop')) { closeCtxMenu(); }
    }, true);
    document.addEventListener('keydown', e => {
        if (e.key !== 'Escape' || e.defaultPrevented) { return; }
        if (menuOpen()) { e.preventDefault(); closeCtxMenu(); return; }
        if (hasOpenPopconfirm()) return; // Esc belongs to the topmost native popover.
        if (!document.getElementById('profGradePop')?.classList.contains('open')) {
            closeMenuOnMobile();
        } else {
            // Do not let the same Esc immediately dismiss a newly opened discard confirmation.
            e.preventDefault();
        }
        requestGradePopClose();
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

function profilePreferenceKey(name, zone) {
    const site = new URL(cfg.profileUrl || window.location.href).pathname;
    return `${name}:v1:${site}:${cfg.user?.id || 0}:${zone}`;
}

function setSidebarClosed(closed) {
    document.body.classList.toggle('prof-menu-off', closed);
    const sidebar = document.getElementById('profSidebar');
    if (sidebar) sidebar.inert = closed;
    document.getElementById('profMenuOn')?.setAttribute('aria-expanded', String(!closed));
}

function restoreCollapse() {
    let off = window.matchMedia('(max-width: 720px)').matches;
    try {
        const stored = localStorage.getItem(profilePreferenceKey(MENU_KEY, activeZone)) ?? (activeZone === 'learn' ? localStorage.getItem(MENU_KEY) : null);
        if (stored !== null) { off = '1' === stored; }
    } catch { /* private mode */ }
    setSidebarClosed(off);
}

function initCollapse() {
    restoreCollapse();
    // Анимацию включаем после первичной отрисовки — без «проигрывания» на загрузке.
    requestAnimationFrame(() =>
        requestAnimationFrame(() => document.body.classList.add('prof-anim')));

    const toggle = () => {
        const now = !document.body.classList.contains('prof-menu-off');
        setSidebarClosed(now);
        document.getElementById(now ? 'profMenuOn' : 'profCollapse')?.focus();
        try { localStorage.setItem(profilePreferenceKey(MENU_KEY, activeZone), now ? '1' : '0'); } catch { /* private mode */ }
    };
    document.getElementById('profCollapse')?.addEventListener('click', toggle);
    document.getElementById('profMenuOn')?.addEventListener('click', toggle);
}

function zoneHref(zone) {
    return zoneLocations.get(zone) || zoneUrl(cfg.profileUrl || window.location.href, zone, zones[zone].start).href;
}

function manageScreens() {
    return zones.manage ? (zones.manage.screens || ['manage-home']) : [];
}

function routeFromLocation(params) {
    return resolveProfileRoute(zones, cfg.screens, params.get('zone'), canonicalScreen(params.get('screen')));
}

export function initProfile() {
    cfg = { screens: [], nav: [], ...(window.fsProfile || defaultConfig()) };
    restoreSections();
    zones = profileZones(cfg);
    if (!Object.keys(zones).length) {
        document.getElementById('profStage')?.append('Для вашей учётной записи нет доступных разделов кабинета.');
        return;
    }
    activeZone = routeFromLocation(new URLSearchParams(window.location.search)).zone;

    menuLayout = {menuOrder: [...(cfg.homeLayout?.layout?.menuOrder || [])], menuHidden: canHideMenu(cfg.role) ? [...(cfg.homeLayout?.layout?.menuHidden || [])] : []};
    document.addEventListener('fs-profile-menu-done', () => { menuEditing = false; rebuildSidebar(); });
    document.addEventListener('fs-profile-menu-reset', () => commitMenu({menuOrder: [], menuHidden: []}));
    buildSidebar();
    buildStage();
    initScrollChrome();
    wire();
    initNotifications();
    initLiveBanner();
    initTrialBanner();
    initCollapse();
    initSegmented();
    initFieldPickers();
    RowActions.init();
    TooltipComponent.init();
    initNewTabLinks();

    showExamSignupNotice(window.location, window.history, toast);
    restoreProfileRoute();
}

function restoreProfileRoute() {
    const url = new URL(window.location.href);
    const params = new URLSearchParams(url.search);
    const route = routeFromLocation(params);
    const remembered = zoneLocations.get(route.zone) === url.href;
    if (!route.screen) return;
    if (route.zone === 'manage') {
        const canonical = zoneUrl(cfg.profileUrl || url.href, 'manage', route.screen, route.screen === 'manage-logs' ? manageLogsLocation(url) : route.screen === 'manage-users' ? manageUsersLocation(url) : manageSettingsLocation(url));
        if (url.href !== canonical.href) window.history.replaceState(window.history.state, '', canonical);
    } else {
        if (params.get('zone') === 'manage') {
            url.searchParams.delete('zone');
            toast('Раздел «Управление» недоступен', 'error');
        }
        url.searchParams.set('screen', route.screen);
        if (url.href !== window.location.href) window.history.replaceState(window.history.state, '', url);
    }

    restoringRoute = true;
    try {
        if (route.zone === 'manage') go(route.screen);
        else if (remembered) {
            const position = zonePositions.get(route.zone);
            go(position?.node.dataset.screen || route.screen, position?.node.dataset.mounted ? undefined : position?.intent);
        }
        else openLearnRoute(params, route.screen);
    } finally {
        restoringRoute = false;
        lastProfileAddress = window.location.href;
    }
}

function openLearnRoute(params, fallbackScreen) {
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
        go('ktp', { gid, date: params.get('date') || '' });
    } else if ('journal' === wanted && (gid || params.get('journal_g')) && cfg.screens.includes('journal')) {
        openJournalFor(gid || params.get('journal_g'), params.get('date') || params.get('journal_m') || '');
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
        go(wanted, { eventId: params.get('event') });
    } else if ('exam-conduct' === wanted && params.get('session') && cfg.screens.includes(wanted)) {
        // Уведомление сотруднику: доска этого сеанса (9.1.4).
        go(wanted, { sessionId: params.get('session') });
    } else {
        go(fallbackScreen);
    }
}
