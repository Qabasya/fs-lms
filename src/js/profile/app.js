import { hasOpenPopconfirm } from '../common/components/popconfirm.js';
import { RowActions } from '../common/components/row-actions.js';
import { TooltipComponent } from '../common/components/tooltip.js';
import { initFieldPickers, pickerButtonHtml, openOptionPicker } from './picker.js';
import { canHideMenu, orderedMenu, menuItemHtml, wireMenuEditor } from './menu-customization.js';
import { persistHomeLayout } from './home-layout-preferences.js';
import { createApi } from './api.js';
import { loadCourseBuilder } from './methodist/load-builder.js';
import { getChildId } from './learner-child.js';
import { esc, shortName, chipBg, chipHtml, subjectColorClass, closeGradePop, requestGradePopClose, closeCtxMenu, openCtxMenuRaw, toast } from './utils.js';
import { icoHome, icoUsers, icoJournal, icoDocCheck, icoInbox, icoSwap, icoCalendarBoard, icoBook, icoStar, icoClock, icoCaret, icoGear, icoLogout, icoPencil } from '../common/icons.js';
import { renderRanking } from './ranking.js';
import { renderDashboard, enterDashboardCustomize } from './dashboard.js';
import { renderJournal, setJournalGroup } from './journal.js';
import { renderGroups, setGroupsGroup } from './groups.js';
import { renderSummary, openSummaryFor } from './summary.js';
import { renderWorks, openWorksFor, pausePassedWorks } from './works.js';
import { renderGroupWorks, stopGroupWorks } from './group-works.js';
import { renderWorkReview, openWorkReview, closeWorkReview, getReturnTo } from './work-review.js';
import { renderSubstitutions } from './substitutions.js';
import { renderKTP, selectKtpGroup, selectKtpView, refreshKtpCalendar } from './ktp.js';
import { renderActivity, selectActivityGroup, stopActivity } from './activity.js';
import { renderLearnerHome, enterHomeCustomize, renderLearnerLessons, renderLearnerGrades, renderLearnerAttendance } from './learner.js';
import { renderLearnerExams, openLearnerExam } from './exams/learner-exams.js';
import { showExamSignupNotice } from './exams/exam-signup-notice.js';
import { renderExamPlan } from './exams/exam-plan.js';
import { renderExamConduct, openExamConductFor } from './exams/exam-conduct.js';
import { renderExamResults } from './exams/exam-results.js';
import { renderExamStats } from './exams/exam-stats.js';
import { renderExamVariants } from './methodist/exam-variants.js';
import { renderExamPayments } from './exams/exam-payments.js';
import { renderExamReview, openExamReview } from './exams/exam-review.js';
import { initNotifications, syncPinned } from './notifications.js';
import { initSegmented } from './segmented.js';
import { initNewTabLinks } from './new-tab.js';
import { initScrollChrome, resetScrollChrome } from './scroll-chrome.js';
import { createGroupLiveBanner, initLiveBanner } from './live-banner.js';
import { navParamsExcept } from './nav-state.js';
import { groupTabs, groupTabRoute, groupTabUrl, groupIdForRoute, teacherGroupRouteAllowed, groupSections } from './group-navigation.js';
import { scheduledEditorAddress } from './ktp/scheduled-lesson-editor.js';
import { initTrialBanner } from './trial-banner.js';
import { renderTeacherCourses, openTeacherCourse } from './teacher-courses.js';
import { profileZones, resolveProfileRoute, zoneScreens, zoneUrl, isProfileNavigation, manageSettingsLocation, manageLogsLocation, manageUsersLocation, scopeTeacherRequests } from './zone-navigation.js';
import { renderManageHome } from './manage/home.js';
import { manageSidebarHtml, manageSidebarActive, manageSection, manageSectionTabsHtml, methodistCourseListHtml, sidebarItemContent } from './sidebar-menu.js';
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
    'course-builder': root => { builder = loadCourseBuilder(root, zones.methodist, closeMenuOnMobile, () => { lastProfileAddress = window.location.href; }); },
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
            if (groupTabRoute(cfg, gid, 'schedule')) openGroupTab(gid, 'schedule', date);
            else { go('ktp'); selectKtpGroup(gid, date); }
        },
        openWorks: (gid) => {
            if (!cfg.screens.includes('works')) return;
            if (groupTabRoute(cfg, gid, 'works')) openGroupTab(gid, 'works', '', { pending: true });
            else { go('works'); openWorksFor(gid); }
        },
        // Сеанс экзамена с «Главной» ведёт в «Проведение экзамена» этого сеанса (4.7); без права экранов экзаменов нет.
        ...(cfg.screens.includes('exam-conduct') ? { openExamConduct: (sid) => { openExamConductFor(sid); go('exam-conduct'); } } : {}),
        ...summaryLink(),
    }),
    groups:               (root) => renderGroups(root, { openJournal: openJournalFor, ...summaryLink(), deferLoad: !!groupContext, ...(cfg.screens.includes('activity') ? { openActivity: gid => openGroupTab(gid, 'students', '', { activity: true }) } : {}) }),
    journal:              (root) => renderJournal(root, { ...summaryLink(), deferLoad: !!groupContext }),
    works:                (root) => renderWorks(root, { openWorkReview: openWorkReviewFrom('works'), deferLoad: !!groupContext }),
    summary:              (root) => renderSummary(root, { openWorkReview: openWorkReviewFrom('summary') }),
    substitutions:        (root) => renderSubstitutions(root),
    ktp: (root) => {
        if (activeZone === 'methodist') {
            const gid = new URLSearchParams(window.location.search).get('gid');
            renderKTP(root, { config: zones.methodist.planning, deferLoad: zones.methodist.planning.groups.some(group => String(group.id) === gid) });
        }
        else renderKTP(root, { config: { ...cfg, courses: zones.methodist ? null : cfg.courses }, openJournal: openJournalFor, onCalendar: groupLive?.onCalendar, deferLoad: !!groupContext });
    },
    activity:             (root) => renderActivity(root, { openWorkReview: openWorkReviewFrom('activity'), deferLoad: !!groupContext }),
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
    'exam-variants':      (root) => renderExamVariants(root, zones.methodist),
    'exam-stats':         (root) => renderExamStats(root, { openWorkReview: openWorkReviewFrom('exam-stats') }),
    'exam-plan':          renderExamPlan,
    'exam-results':       (root) => renderExamResults(root, { openWorkReview: openWorkReviewFrom('exam-results') }),
    'exam-payments':      renderExamPayments,
};

const TOPBAR = {
    'course-builder': { title: 'Конструктор курсов' },
    'exam-variants': { title: 'Варианты экзаменов' },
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
        lessons:    { title: 'Мои уроки' },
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
let baseProfile;
let zones;
let activeZone;
let builder;
let cleanupManageSettings;
let cleanupManageLogs;
let cleanupManageUsers;
let cleanupManageHome;
let cleanupManagePrint;
const canLeaveManage = () => cleanupManageSettings?.canLeave?.() !== false && cleanupManageHome?.canLeave?.() !== false && cleanupManageUsers?.canLeave?.() !== false && cleanupManagePrint?.canLeave?.() !== false;
let lastProfileAddress;
let groupContext = null, reviewGroup = null, groupLive;
const rememberedGroupTabs = new Map();
let restoringRoute = false;
const zoneLocations = new Map();
const zonePositions = new Map();
const methodistLocations = new Map();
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
    syncSidebarScreen(active);
}

function syncSidebarScreen(screen) {
    document.querySelectorAll('.prof-nav-item[data-go]').forEach(node => {
        const current = node.dataset.go === screen;
        node.classList.toggle('active', current);
        if (current) node.setAttribute('aria-current', 'page');
        else node.removeAttribute('aria-current');
    });
}


const sectionDefaults = { navCollapsed: false, examsCollapsed: true, groupsCollapsed: true, builderCollapsed: false, banksCollapsed: false };
const sidebarState = { ...sectionDefaults, groupFilter: '' };
const zoneGroupFilters = new Map();
const SECTIONS_KEY = 'fsProfileSections';
const SECTION_FLAGS = Object.keys(sectionDefaults);

function restoreSections(zone) {
    Object.assign(sidebarState, sectionDefaults, { groupsCollapsed: zone !== 'learn', groupFilter: zoneGroupFilters.get(zone) || '' });
    try {
        const stored = localStorage.getItem(profilePreferenceKey(SECTIONS_KEY, zone)) ?? (zone === 'learn' ? localStorage.getItem(SECTIONS_KEY) : null);
        const saved = JSON.parse(stored || '{}') || {};
        SECTION_FLAGS.forEach(key => { if ('boolean' === typeof saved[key]) { sidebarState[key] = saved[key]; } });
    } catch { /* браузер без хранилища — остаются значения по умолчанию */ }
}

function saveSections() {
    try {
        localStorage.setItem(profilePreferenceKey(SECTIONS_KEY, activeZone), JSON.stringify(Object.fromEntries(SECTION_FLAGS.map(key => [key, sidebarState[key]]))));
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
    if (screen === 'course-builder') return;
    if (screen.startsWith('manage-') && manageScreens().includes(screen)) {
        const url = zoneUrl(cfg.profileUrl || window.location.href, 'manage', screen);
        window.history.replaceState(window.history.state, '', url);
        return;
    }
    if (!zoneScreens(zones, cfg.screens, activeZone).includes(screen)) return;
    const url = new URL(window.location.href);
    if (activeZone !== 'learn') url.searchParams.set('zone', activeZone);
    else if (['manage', 'methodist'].includes(url.searchParams.get('zone'))) url.searchParams.delete('zone');
    url.searchParams.set('screen', screen);
    url.searchParams.delete('course');
    url.searchParams.delete('view');
    url.searchParams.delete('lesson');
    url.searchParams.delete('gid');
    url.searchParams.delete('group_tab');
    url.searchParams.delete('glid');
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

function go(screen, context = null, requestedZone = restoringRoute ? routeFromLocation(new URLSearchParams(window.location.search)).zone : activeZone) {
    const zone = ['work-review', 'exam-review'].includes(screen) ? requestedZone : resolveProfileRoute(zones, baseProfile.screens, zoneScreens(zones, baseProfile.screens, requestedZone).includes(screen) ? requestedZone : null, screen).zone;
    if (!zones[zone] || (!['work-review', 'exam-review'].includes(screen) && !zoneScreens(zones, cfg.screens, zone).includes(screen))) return;
    const enteringGroup = !!context && (groupContext?.group.id !== context.group.id || activeZone !== zone);
    groupContext = context;
    const changingZone = Boolean(activeZone && zone !== activeZone);
    const previous = document.querySelector('.prof-screen.active');
    if (previous?.dataset.screen === 'work-review' && (changingZone || screen !== 'work-review')) closeWorkReview();
    if (screen !== 'works' && screen !== 'work-review') stopGroupWorks();
    if (changingZone) {
        zoneGroupFilters.set(activeZone, sidebarState.groupFilter);
        stopGroupWorks();
        stopActivity();
        pausePassedWorks();
        if (previous) zonePositions.set(activeZone, { node: previous, scrollTop: previous.scrollTop, focus: document.activeElement });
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
        groupLive?.select(null);
        activeZone = zone;
        applyZoneConfig(zone);
        restoreSections(zone);
        rebuildSidebar();
        restoreCollapse();
    }
    const home = screen === 'student-home' ? document.querySelector('.prof-screen[data-screen="student-home"]') : null;
    if (home?.dataset.mounted && !home.classList.contains('active')) renderLearnerHome(home);
    mountScreen(screen);
    trackScreen(screen);
    if (!restoringRoute) syncUrl(screen, context ? { gid: context.group.id, group_tab: context.tab.key } : undefined);
    document.querySelectorAll('.prof-screen').forEach(s =>
        s.classList.toggle('active', s.dataset.screen === screen));
    if (screen === 'ktp' && !context) { selectKtpView(false); if (previous?.dataset.screen !== 'ktp') refreshKtpCalendar(); }
    syncSidebarScreen(screen);
    document.querySelectorAll('#profNav [data-manage-route]').forEach(link => {
        const current = activeZone === 'manage' && !context && manageSidebarActive(zones.manage.nav, link.dataset.manageRoute, screen);
        link.classList.toggle('active', current);
        if (current) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
    });
    if ('teacher-courses' !== screen) {
        document.querySelectorAll('.prof-course-item.active').forEach(el => el.classList.remove('active'));
    }
    if (activeZone === 'methodist' && previous?.dataset.screen !== screen) rebuildSidebar();
    setTopbar(screen, activeZone === 'methodist' && screen === 'ktp' ? { title: 'Программы групп' } : undefined);
    renderGroupTabs(context, enteringGroup, screen);
    closeMenuOnMobile();
    const act = document.querySelector(`.prof-screen[data-screen="${screen}"]`);
    const position = changingZone ? zonePositions.get(zone) : null;
    if (act) act.scrollTop = position?.node === act ? position.scrollTop : 0;
    if (position?.node === act && act?.contains(position.focus)) position.focus.focus({ preventScroll: true });
    resetScrollChrome();
    syncPinned();
}

function setTopbar(screen, override) {
    const t = override || TOPBAR[screen] || { title: '' };
    const title = document.getElementById('profTbTitle');
    if (title) title.textContent = t.title;
    document.querySelector('.prof-topbar')?.classList.remove('mc-topbar');
}

/* D2/D3: деталь работы открывается программно (не в cfg.screens/сайдбаре) —
   из Сводки и из «Работ» (D3). `from` — экран, на который вернёт «‹ Назад». */
function openWorkReviewFrom(from) {
    return (sourceType, sourceId) => {
        reviewGroup = groupContext?.tab.screen === from
            ? { ...groupContext, scrollTop: document.querySelector(`.prof-screen[data-screen="${from}"]`)?.scrollTop || 0 } : null;
        syncUrl(from, { ...(reviewGroup ? { gid: reviewGroup.group.id, group_tab: reviewGroup.tab.key } : {}), ...('submission' === sourceType ? { submission: sourceId } : ('attempt' === sourceType ? { attempt: sourceId } : {})) });
        go('work-review');
        openWorkReview(sourceType, sourceId, from);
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
    if (null === sourceId || !['exam-results', 'exam-conduct', 'exam-stats', 'activity'].includes(from) || !screens.includes(from)) {
        return null;
    }
    return { from, sourceId };
}

/* Tasks.md п. 3: «Сводка» конкретного ученика — из карточки в «Группах» и
   из имени в журнале. Только там, где экран сводки есть (преподаватель/офис). */
function summaryLink() {
    if (!cfg.screens.includes('summary') && !cfg.screens.includes('works')) return {};
    return {
        openSummary: (gid, pid) => {
            if (groupTabRoute(cfg, gid, 'works')) openGroupTab(gid, 'works', '', { mode: 'students', personId: pid });
            else { go('summary'); openSummaryFor(gid, pid); }
        },
    };
}

function openJournalFor(gid, date = '', glid = 0) {
    if (groupTabRoute(cfg, gid, 'journal')) return openGroupTab(gid, 'journal', date, { glid });
    const groups = cfg.groups || [];
    const g = groups.find(x => String(x.id) === String(gid));
    if (!g) { toast('Группа недоступна', 'error'); return; }
    document.querySelectorAll('.prof-group-item').forEach(el =>
        el.classList.toggle('active', String(el.dataset.grp) === String(gid)));
    go('journal');
    setTopbar('journal', { title: g ? `${g.name} · ${g.subject}` : 'Журнал' });
    if (g) setJournalGroup(g.id, date);
}

/* Group tabs are a navigation shell around the existing screens, not copies of them. */
function rememberedGroupContext(gid, scope = activeZone, key, requestedScreen) {
    const storageKey = profilePreferenceKey('fsProfileGroupTab:' + gid, scope);
    let remembered = rememberedGroupTabs.get(storageKey);
    try { remembered ||= sessionStorage.getItem(storageKey); } catch { /* storage unavailable */ }
    return groupTabRoute(cfg, gid, key, remembered, requestedScreen);
}

function renderGroupTabs(context, enteringGroup = false, screen = '') {
    const nav = document.getElementById('profGroupTabs');
    if (context && sidebarState.groupFilter && !`${context.group.name} ${context.group.subject || ''}`.toLowerCase().includes(sidebarState.groupFilter.trim().toLowerCase())) {
        sidebarState.groupFilter = '';
        const filter = document.getElementById('profGroupFilter');
        if (filter) filter.value = '';
        const list = document.getElementById('profGroupsList');
        if (list) { list.innerHTML = groupItemsHtml(); wireGroupItems(); }
    }
    document.querySelectorAll('.prof-screen').forEach(el => el.classList.toggle('prof-group-scoped', !!context && el.dataset.screen === context.tab.screen));
    document.querySelectorAll('.prof-group-item').forEach(el => {
        const active = !!context && String(el.dataset.grp) === String(context.group.id);
        el.classList.toggle('active', active);
        if (active) {
            el.setAttribute('aria-current', 'page');
            const target = rememberedGroupContext(context.group.id);
            if (target) el.href = groupTabUrl(cfg.profileUrl || window.location.href, activeZone, target).href;
        }
        else el.removeAttribute('aria-current');
    });
    if (!nav) return;
    if (enteringGroup && sidebarState.groupsCollapsed) setSidebarSection('groupsCollapsed', false);
    const scheduled = context && context.group.access_mode !== 'open' && groupTabRoute(cfg, context.group.id, 'schedule');
    groupLive?.select(scheduled ? context.group.id : null, context?.tab.screen === 'ktp');
    nav.hidden = !context;
    if (!context) {
        const section = activeZone === 'manage' ? manageSection(zones.manage.nav, screen) : null;
        nav.onclick = null;
        nav.hidden = !section;
        nav.innerHTML = section ? manageSectionTabsHtml(zones.manage.nav, screen) : '';
        if (section) {
            nav.setAttribute('aria-label', section.label);
            setTopbar(screen, { title: section.label });
        }
        return;
    }
    nav.setAttribute('aria-label', 'Разделы группы');
    setTopbar(context.tab.screen, { title: context.group.name + ' · ' + context.group.subject });
    nav.innerHTML = groupTabs(cfg, context.group.id).map(t => '<button type="button" class="prof-group-tab' + (t.key === context.tab.key ? ' active' : '') + '" data-group-tab="' + t.key + '"' + (t.key === context.tab.key ? ' aria-current="page"' : '') + '>' + t.label + '</button>').join('');
    nav.onclick = e => {
        const tab = e.target.closest('[data-group-tab]');
        if (tab && (tab.dataset.groupTab !== context.tab.key || context.tab.screen === 'activity')) {
            openGroupTab(context.group.id, tab.dataset.groupTab);
            nav.querySelector('[aria-current="page"]')?.focus({ preventScroll: true });
        }
    };
}

function openGroupTab(gid, key, date = '', opts = {}) {
    const scope = restoringRoute ? routeFromLocation(new URLSearchParams(window.location.search)).zone : activeZone;
    const storageKey = profilePreferenceKey('fsProfileGroupTab:' + gid, scope);
    const context = rememberedGroupContext(gid, scope, key, opts.activity ? 'activity' : undefined);
    if (!context) { toast('Группа или вкладка недоступна', 'error'); return; }
    const { group, tab } = context;
    rememberedGroupTabs.set(storageKey, tab.key);
    try { sessionStorage.setItem(storageKey, tab.key); } catch { /* storage unavailable */ }
    if (!restoringRoute && !opts.reuse && (groupContext?.group.id !== group.id || groupContext?.tab.screen !== tab.screen || groupContext?.tab.key !== tab.key)) {
        const url = groupTabUrl(cfg.profileUrl || window.location.href, scope, context);
        if (url.href !== window.location.href) window.history.pushState(null, '', url);
    }
    go(tab.screen, context, scope);
    const url = new URL(window.location.href);
    url.searchParams.set('zone', scope);
    url.searchParams.set('screen', tab.screen);
    url.searchParams.set('gid', group.id);
    url.searchParams.set('group_tab', tab.key);
    if (opts.glid && tab.key === 'journal') url.searchParams.set('glid', opts.glid);
    else url.searchParams.delete('glid');
    window.history.replaceState(window.history.state, '', url);
    if (!opts.reuse) {
        if (tab.screen === 'ktp') selectKtpGroup(group.id, date, tab.key === 'program', opts.ktpLesson);
        if (tab.screen === 'journal') setJournalGroup(group.id, date, opts.glid);
        if (tab.screen === 'groups') setGroupsGroup(group.id);
        if (tab.screen === 'activity') selectActivityGroup(group.id, () => openGroupTab(group.id, 'students'));
        if (tab.screen === 'works') {
            pausePassedWorks();
            const worksRoot = document.querySelector('.prof-screen[data-screen="works"]');
            const queue = opts.pending || opts.status || opts.sort;
            if (queue || !renderGroupWorks(worksRoot, group, { openWorkReview: openWorkReviewFrom('works'), mode: opts.mode, personId: opts.personId })) {
                stopGroupWorks();
                openWorksFor(group.id, opts.pending ? 'pending' : opts.status || '', opts.type || '', opts.sort || '');
            }
        }
    }
    lastProfileAddress = window.location.href;
}

function wireGroupItems() {
    document.querySelectorAll('.prof-group-item').forEach(el => {
        el.addEventListener('click', e => {
            if (!isProfileNavigation(e)) return;
            e.preventDefault();
            if (!canLeaveManage()) return;
            if (String(groupContext?.group.id) !== el.dataset.grp) openGroupTab(el.dataset.grp);
            else closeMenuOnMobile();
        });
    });
}

function groupItemsHtml() {
    const q = sidebarState.groupFilter.trim().toLowerCase();
    const groups = (cfg.groups || []).filter(g => `${g.name} ${g.subject || ''}`.toLowerCase().includes(q))
        .map(g => rememberedGroupContext(g.id)).filter(Boolean);
    if (!groups.length) return `<div class="prof-side-empty">${q ? 'Ничего не найдено.' : 'Нет назначенных групп.'}</div>`;
    const item = context => {
        const g = context.group;
        const current = String(groupContext?.group.id) === String(g.id);
        const href = groupTabUrl(cfg.profileUrl || window.location.href, activeZone, context).href;
        return `
        <a class="prof-group-item ${subjectColorClass(g.subject_key)}${current ? ' active' : ''}" data-grp="${g.id}" href="${esc(href)}"${current ? ' aria-current="page"' : ''} data-tooltip="${esc([g.name, g.subject].filter(Boolean).join(' · '))}">
            ${chipHtml('prof-group-chip', g.subject_key || g.subject, g.name, g.id, g.avatar)}
            <div class="prof-group-meta">
                <div class="prof-group-name">${esc(g.name)}</div>
                <div class="prof-group-sub">${esc(g.subject)}</div>
            </div>
        </a>`;
    };
    return groupSections(groups).map(section => `<div class="prof-nav-label">${esc(section.label)}</div>${section.groups.map(item).join('')}`).join('');
}

function openCoursePage(courseId) {
    document.querySelectorAll('.prof-course-item').forEach(el =>
        el.classList.toggle('active', String(el.dataset.course) === String(courseId)));
    go('teacher-courses');
    openTeacherCourse(courseId);
}

/* #15-C: заголовок секции сайдбара со стрелкой сворачивания. */
function sectionHeader(label, stateKey) {
    const collapsed = sidebarState[stateKey];
    return `<div class="prof-nav-label prof-nav-label--toggle" data-toggle-section="${stateKey}" role="button" tabindex="0" aria-expanded="${!collapsed}" aria-controls="prof-section-${stateKey}">
        ${esc(label)}
        <span class="pnl-caret${collapsed ? ' collapsed' : ''}">
            ${icoCaret(10)}
        </span>
    </div>`;
}

/* Тело секции рендерится всегда: свёртка — класс на .prof-fold, чтобы
   список уезжал анимацией, а не пропадал при пересборке сайдбара. */
function sectionBody(stateKey, html) {
    return `<div class="prof-fold${sidebarState[stateKey] ? '' : ' is-open'}" id="prof-section-${stateKey}" data-section-body="${stateKey}"${sidebarState[stateKey] ? ' inert' : ''}>
        <div class="prof-fold-inner">${html}</div>
    </div>`;
}

function setSidebarSection(key, collapsed) {
    sidebarState[key] = collapsed;
    saveSections();
    const header = document.querySelector(`[data-toggle-section="${key}"]`);
    header?.setAttribute('aria-expanded', String(!collapsed));
    header?.querySelector('.pnl-caret')?.classList.toggle('collapsed', collapsed);
    const body = document.querySelector(`[data-section-body="${key}"]`);
    if (body) {
        body.classList.toggle('is-open', !collapsed);
        body.inert = collapsed;
    }
}

/* ── Sidebar (built from role config) ────────────────────────────────── */
function buildSidebar() {
    const nav = document.getElementById('profNav');
    const learn = activeZone === 'learn';
    const methodistScreen = activeZone === 'methodist' ? (new URLSearchParams(window.location.search).get('screen') || 'course-builder') : '';
    const building = methodistScreen === 'course-builder';
    const canBuild = zones.methodist?.screens?.includes('course-builder');
    const exams = (zones.methodist?.nav || []).filter(item => item.key.startsWith('exam-'));
    const bankView = new URLSearchParams(window.location.search).get('view');
    const methodistLink = (item, view = '') => {
        const url = new URL(!view && methodistLocations.has(item.key) ? methodistLocations.get(item.key) : zoneUrl(cfg.profileUrl || window.location.href, 'methodist', item.key));
        if (view) url.searchParams.set('view', view);
        const active = item.key === methodistScreen && (!view || bankView === view);
        return `<a class="prof-nav-item${active ? ' active' : ''}" data-methodist-route="${esc(item.key)}"${view ? ` data-methodist-bank="${view}"` : ''} href="${esc(url.href)}"${active ? ' aria-current="page"' : ''}>${sidebarItemContent(item.label, item.key === 'ktp' ? icoCalendarBoard(18) : icoBook(18))}</a>`;
    };
    const switcher = Object.keys(zones).length < 2 ? '' : pickerButtonHtml(zones[activeZone].label, { id: 'profZonePicker', ariaLabel: 'Рабочая зона', className: 'kp-btn--quiet' });
    if (nav) nav.innerHTML = switcher + (learn ? learnSidebarHtml() : activeZone === 'methodist'
        ? (canBuild ? sectionHeader('Конструктор курсов', 'builderCollapsed') + sectionBody('builderCollapsed', '<div id="profBuilderList"></div>')
            + sectionHeader('Банки', 'banksCollapsed') + sectionBody('banksCollapsed',
                methodistLink({ key: 'course-builder', label: 'Банк уроков' }, 'lessons') + methodistLink({ key: 'course-builder', label: 'Банк работ и заданий' }, 'works')) : '')
            + zones.methodist.nav.filter(item => item.key === 'ktp').map(item => methodistLink(item)).join('')
            + (exams.length ? sectionHeader('Экзамены', 'examsCollapsed') + sectionBody('examsCollapsed', exams.map(item => methodistLink({ ...item, label: item.key === 'exam-variants' ? 'Варианты' : 'Статистика' })).join('')) : '')
        : manageSidebarHtml(zones.manage.nav) + groupSidebarHtml('Группы'));

    if (activeZone === 'methodist' && canBuild && !building) {
        const list = document.getElementById('profBuilderList');
        const base = cfg.profileUrl || window.location.href;
        if (list) {
            const load = () => {
                list.innerHTML = '<div class="prof-side-empty" role="status">Загрузка курсов…</div>' + methodistCourseListHtml([], base);
                createApi(zones.methodist.course)('getList').then(courses => {
                    if (list.isConnected) list.innerHTML = methodistCourseListHtml(courses, base);
                }).catch(() => {
                    if (!list.isConnected) return;
                    list.innerHTML = '<button type="button" class="prof-btn mc-side" data-retry-courses>Повторить загрузку</button>' + methodistCourseListHtml([], base);
                    list.querySelector('[data-retry-courses]').onclick = load;
                });
            };
            load();
        }
    }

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
    const items = orderedMenu(cfg.nav, menuLayout, menuEditing, canHideMenu(cfg.role));
    const teaching = !!zones.learn?.teaching;
    const renderItems = entries => entries.map(item => menuItemHtml(item, NAV_ICONS[item.key] || '', menuEditing, canHideMenu(cfg.role), entries.length > 1)).join('');
    let html = `<nav aria-label="Разделы обучения"><div class="prof-nav-label">Меню</div><div data-menu-block="main">${renderItems(teaching ? items.filter(item => item.key !== 'ranking') : items)}</div></nav>`;

    html += groupSidebarHtml('Мои группы');
    if (teaching) html += `<div data-menu-block="ranking">${renderItems(items.filter(item => item.key === 'ranking'))}</div>`;

    // «Мои экзамены» сотрудника: своя секция последней в сайдбаре (после групп и курсов); пункты приходят по праву (cfg.examNav), без пунктов секции нет.
    if (cfg.examNav && cfg.examNav.length) {
        html += sectionHeader('Мои экзамены', 'examsCollapsed');
        html += sectionBody('examsCollapsed', `<div data-menu-block="exams">${orderedMenu(cfg.examNav, menuLayout, menuEditing, canHideMenu(cfg.role))
            .map(item => menuItemHtml(item, NAV_ICONS[item.key] || '', menuEditing, canHideMenu(cfg.role))).join('')}</div>`);
    }

    return html;
}

function groupSidebarHtml(label) {
    if (!cfg.screens.includes('groups')) return '';
    const search = (cfg.groups || []).length > COURSE_SEARCH_THRESHOLD
        ? `<div class="prof-side-search"><input type="search" id="profGroupFilter" aria-label="Поиск группы" placeholder="Поиск группы…" value="${esc(sidebarState.groupFilter)}"></div>`
        : '';
    return sectionHeader(label, 'groupsCollapsed') + sectionBody('groupsCollapsed', `${search}<div id="profGroupsList">${groupItemsHtml()}</div>`);
}

/* ── Stage (sections + screen mount) ─────────────────────────────────── */
function buildStage() {
    const stage = document.getElementById('profStage');
    if (!stage) return;
    // work-review (D2) — не в cfg.screens (открывается только программно из
    // Сводки/«Работ»), но секция в DOM нужна всегда, наравне с остальными.
    const screens = [...new Set(Object.keys(zones).flatMap(zone => zoneScreens(zones, baseProfile.screens, zone)))];
    stage.insertAdjacentHTML('beforebegin', '<nav id="profGroupTabs" class="prof-group-tabs" aria-label="Разделы группы" hidden></nav>');
    stage.innerHTML = screens.map(key =>
        `<section class="prof-screen" data-screen="${esc(key)}"></section>`).join('')
        + '<section class="prof-screen" data-screen="work-review"></section>'
        + '<section class="prof-screen" data-screen="exam-review"></section>';
}

function mountScreen(key) {
    if (!zoneScreens(zones, cfg.screens, activeZone).includes(key)) return;
    const root = document.querySelector(`.prof-screen[data-screen="${key}"]`);
    if (!root || !SCREENS[key]) return;
    if (root.dataset.zone !== activeZone || (key === 'ktp' && activeZone === 'methodist' && restoringRoute)
        || (key === 'activity' && (restoringRoute || root.dataset.groupScoped !== String(!!groupContext)))) delete root.dataset.mounted;
    if (root.dataset.mounted) {
        if (key === 'manage-settings') cleanupManageSettings?.route?.(new URL(window.location.href));
        if (key === 'manage-users') cleanupManageUsers?.route?.(new URL(window.location.href));
        if (key === 'manage-logs') cleanupManageLogs?.route?.(new URL(window.location.href));
        return;
    }
    root.dataset.mounted = 'true';
    root.dataset.zone = activeZone;
    if (key === 'activity') root.dataset.groupScoped = String(!!groupContext);
    SCREENS[key](root);
}

function mountScreens() {
    const examReviewRoot = document.querySelector('.prof-screen[data-screen="exam-review"]');
    if (examReviewRoot) { renderExamReview(examReviewRoot, { onBack: () => go(learnerScreen('exams')) }); }

    const wrRoot = document.querySelector('.prof-screen[data-screen="work-review"]');
    if (wrRoot) {
        renderWorkReview(wrRoot, {
            onBack: () => {
                if (reviewGroup && getReturnTo() === reviewGroup.tab.screen) {
                    openGroupTab(reviewGroup.group.id, reviewGroup.tab.key, '', { reuse: true, activity: reviewGroup.tab.screen === 'activity' });
                    const screen = document.querySelector(`.prof-screen[data-screen="${reviewGroup.tab.screen}"]`);
                    if (screen) screen.scrollTop = reviewGroup.scrollTop;
                } else go(getReturnTo());
            },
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
async function switchZone(zone) {
    if (!zones[zone] || zone === activeZone || !canLeaveManage()) return;
    if (activeZone === 'methodist' && builder && !await builder.canLeave()) return;
    const href = zoneHref(zone);
    zoneLocations.set(activeZone, window.location.href);
    window.history.pushState(null, '', href);
    restoreProfileRoute();
    if (!document.activeElement?.closest('.prof-screen.active')) {
        const focus = document.getElementById(document.body.classList.contains('prof-menu-off') ? 'profMenuOn' : 'profZonePicker');
        focus?.focus({ preventScroll: true });
    }
}

function wireSidebar() {
    const zonePicker = document.getElementById('profZonePicker');
    zonePicker?.addEventListener('click', () => openOptionPicker(zonePicker,
        Object.entries(zones).map(([value, item]) => ({ value, label: item.label })), activeZone, switchZone));
    wireMenuEditor(document.getElementById('profNav'), {layout: menuLayout, editing: menuEditing, mayHide: canHideMenu(cfg.role), commit: commitMenu});
    document.querySelectorAll('.prof-nav-item[data-go]').forEach(n => {
        n.addEventListener('click', () => { if (!menuEditing) go(n.dataset.go); });
        n.addEventListener('keydown', event => {
            if (!menuEditing && (event.key === 'Enter' || event.key === ' ')) {
                event.preventDefault();
                go(n.dataset.go);
            }
        });
    });
    const methodistNav = document.getElementById('profNav');
    if (methodistNav) methodistNav.onclick = async event => {
        const link = event.target.closest('[data-methodist-route]');
        if (!link || activeZone !== 'methodist') return;
        if (!isProfileNavigation(event)) return;
        event.preventDefault();
        const current = document.querySelector('.prof-screen.active')?.dataset.screen;
        const creating = new URL(link.href).searchParams.get('view') === 'create';
        if ((!creating && (link.href === window.location.href || link.getAttribute('aria-current') === 'page')) || (current === 'course-builder' && builder && !await builder.canLeave())) return;
        methodistLocations.set(current, window.location.href);
        if (link.href !== window.location.href) window.history.pushState(null, '', link.href);
        restoreProfileRoute();
    };
    wireGroupItems();

    document.querySelectorAll('[data-toggle-section]').forEach(el => {
        const toggle = () => setSidebarSection(el.dataset.toggleSection, !sidebarState[el.dataset.toggleSection]);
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

    const gear = document.getElementById('profUserGear');
    if (gear) gear.addEventListener('click', () => openUserMenu(gear));

}

function wire() {
    wireSidebar();
    window.addEventListener('popstate', async () => {
        const draftAddress = scheduledEditorAddress();
        if (draftAddress) { window.history.pushState(null, '', draftAddress); toast('Сначала вернитесь из редактора урока в расписание', 'error'); return; }
        if ((!canLeaveManage() || (activeZone === 'methodist' && builder && !await builder.canLeave())) && lastProfileAddress) {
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
    const screen = canonicalScreen(params.get('screen'));
    let zone = params.get('zone');
    const gid = groupIdForRoute(params, screen);
    if (!zone && gid && zones.learn?.teaching && zones.manage?.screens.includes(screen)
        && !zones.learn.teaching.groups.some(group => String(group.id) === gid)
        && baseProfile.groups?.some(group => String(group.id) === gid)) zone = 'manage';
    return resolveProfileRoute(zones, baseProfile.screens, zone, screen);
}

function applyZoneConfig(zone) {
    const screens = zoneScreens(zones, baseProfile.screens, zone);
    const teaching = zones[zone]?.teaching;
    cfg = { ...baseProfile, ...teaching, screens };
    if (teaching) {
        cfg = scopeTeacherRequests(cfg); // Keep the office and teaching request scopes separate.
        if (cfg.ranking) cfg.ranking.subjects = cfg.ranking.subjects.filter(subject => teaching.groups.some(group => group.subject_key === subject.key));
    }
    if (cfg.exams) {
        cfg.exams = { ...cfg.exams, anonymousStats: zone === 'methodist' };
        if (teaching) {
            cfg.exams = { ...cfg.exams,
                requestParams: { teacher_view: 1 },
                subjects: cfg.exams.subjects.filter(subject => (cfg.exams.assignedSubjectKeys || []).includes(subject.key)),
                canAnonymizeGuests: false,
                canExportPii: false,
            };
        }
    }
    cfg.nav = baseProfile.nav.filter(item => screens.includes(item.key) && (!teaching || item.key !== 'activity'));
    cfg.examNav = (baseProfile.examNav || []).filter(item => screens.includes(item.key));
    window.fsProfile = cfg;
}

export function initProfile() {
    cfg = baseProfile = { screens: [], nav: [], ...(window.fsProfile || defaultConfig()) };
    zones = profileZones(cfg);
    if (!Object.keys(zones).length) {
        document.getElementById('profStage')?.append('Для вашей учётной записи нет доступных разделов кабинета.');
        return;
    }
    activeZone = routeFromLocation(new URLSearchParams(window.location.search)).zone;
    applyZoneConfig(activeZone);
    restoreSections(activeZone);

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
    const liveButton = document.getElementById('profLive');
    if (liveButton && baseProfile.schedule?.canTeach && !cfg.live) {
        groupLive = createGroupLiveBanner(liveButton, (key, params) => createApi(cfg.schedule)(key, params), (gid, lesson) => {
            openGroupTab(gid, 'schedule', lesson.scheduled_at, { ktpLesson: lesson.group_lesson_id });
        });
    }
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
    if (route.zone === 'manage' && route.screen.startsWith('manage-')) {
        const canonical = zoneUrl(cfg.profileUrl || url.href, 'manage', route.screen, route.screen === 'manage-logs' ? manageLogsLocation(url) : route.screen === 'manage-users' ? manageUsersLocation(url) : manageSettingsLocation(url));
        if (url.href !== canonical.href) window.history.replaceState(window.history.state, '', canonical);
    } else {
        if (params.get('zone') === 'methodist' && route.zone !== 'methodist') {
            url.searchParams.delete('zone');
            url.searchParams.delete('course');
            url.searchParams.delete('view');
            url.searchParams.delete('lesson');
            url.searchParams.delete('module');
            url.searchParams.delete('step');
            toast('Раздел «Методист» недоступен', 'error');
        }
        if (params.get('zone') === 'manage' && route.zone !== 'manage') {
            url.searchParams.delete('zone');
            toast('Раздел «Управление» недоступен', 'error');
        }
        if (route.zone !== 'learn') url.searchParams.set('zone', route.zone);
        url.searchParams.set('screen', route.screen);
        if (url.href !== window.location.href) window.history.replaceState(window.history.state, '', url);
    }

    restoringRoute = true;
    applyZoneConfig(route.zone);
    try {
        if (route.zone === 'methodist') {
            go(route.screen, null, route.zone);
            if (route.screen === 'course-builder') builder.route(params.get('course'), params.get('view'), params.get('lesson'), params.get('module'), params.get('step'));
            else if (route.screen === 'ktp' && params.get('gid')) selectKtpGroup(params.get('gid'), params.get('date') || '', false, positiveIdParam(params.get('ktp_l')));
        } else if (route.zone === 'manage' && route.screen.startsWith('manage-')) go(route.screen);
        else if (remembered && !params.get('group_tab') && !params.get('attempt') && !params.get('submission')) go(zonePositions.get(route.zone)?.node.dataset.screen || route.screen);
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
    const groupTab = params.get('group_tab');
    const context = gid && groupTab && groupTabRoute(cfg, gid, groupTab, undefined, wanted);
    const scope = routeFromLocation(params).zone;
    const unavailableTeachingGroup = zones[scope]?.teaching && !teacherGroupRouteAllowed(cfg, params, wanted);
    if (unavailableTeachingGroup || (groupTab && (!context || context.tab.screen !== wanted))) {
        const start = zones[scope].start;
        const url = zoneUrl(cfg.profileUrl || window.location.href, scope, start);
        window.history.replaceState(window.history.state, '', url);
        toast('Группа или вкладка недоступна', 'error');
        go(start, null, scope);
    } else if (context && context.tab.screen === wanted) {
        openGroupTab(gid, groupTab, params.get('date') || params.get(wanted + '_m') || '', {
            status: params.get('works_s'), type: params.get('works_t'), sort: params.get('works_o'), activity: wanted === 'activity',
            glid: positiveIdParam(params.get('glid')), ktpLesson: positiveIdParam(params.get('ktp_l')),
        });
        if (submissionLink) openWorkReviewFrom(submissionLink.from)('submission', submissionLink.sourceId);
        else if (attemptLink) openWorkReviewFrom(attemptLink.from)('attempt', attemptLink.sourceId);
    } else if ('summary' === wanted && (gid || params.get('summary_g')) && (pid || params.get('summary_p')) && cfg.screens.includes('summary')) {
        const groupId = gid || params.get('summary_g');
        const personId = pid || params.get('summary_p');
        if (groupTabRoute(cfg, groupId, 'works')) {
            openGroupTab(groupId, 'works', '', { mode: 'students', personId });
            if (submissionLink) openWorkReviewFrom('works')('submission', submissionLink.sourceId);
        } else {
            go('summary'); openSummaryFor(groupId, personId);
            if (submissionLink) openWorkReviewFrom('summary')('submission', submissionLink.sourceId);
        }
    } else if ('ktp' === wanted && (gid || params.get('ktp_g')) && cfg.screens.includes('ktp')) {
        // Уведомление преподавателю («не прикреплена запись»): КТП этой группы.
        const groupId = gid || params.get('ktp_g');
        const date = params.get('date') || params.get('ktp_m') || '';
        if (groupTabRoute(cfg, groupId, 'schedule')) openGroupTab(groupId, 'schedule', date, { ktpLesson: positiveIdParam(params.get('ktp_l')) });
        else if (gid) { go('ktp'); selectKtpGroup(gid, date); }
        else go('ktp');
    } else if ('journal' === wanted && (gid || params.get('journal_g')) && cfg.screens.includes('journal')) {
        openJournalFor(gid || params.get('journal_g'), params.get('date') || params.get('journal_m') || '', positiveIdParam(params.get('glid')));
    } else if ('works' === wanted && (gid || params.get('works_g')) && !submissionLink && cfg.screens.includes('works')) {
        const groupId = gid || params.get('works_g');
        if (groupTabRoute(cfg, groupId, 'works')) openGroupTab(groupId, 'works', '', { pending: !!gid && !params.has('works_s'), status: params.get('works_s'), type: params.get('works_t'), sort: params.get('works_o') });
        else go('works');
    } else if (wanted === 'activity' && groupTabRoute(cfg, gid || params.get('activity_g'), 'students', undefined, 'activity')) {
        openGroupTab(gid || params.get('activity_g'), 'students', '', { activity: true });
        if (submissionLink) openWorkReviewFrom('activity')('submission', submissionLink.sourceId);
        else if (attemptLink) openWorkReviewFrom('activity')('attempt', attemptLink.sourceId);
    } else if (gid && (!wanted || wanted === 'groups') && cfg.screens.includes('groups')) {
        openGroupTab(gid, wanted === 'groups' ? 'students' : undefined);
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
        go(fallbackScreen);
    }
}
