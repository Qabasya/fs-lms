import { esc } from './utils.js';
import { zoneUrl } from './zone-navigation.js';
import { icoHome, icoUsers, icoJournal, icoSliders, icoPrinter, icoCalendarBoard, icoSwap, icoClock, icoStar, icoDocCheck } from '../common/icons.js';

const MANAGE_ICONS = {
    'manage-home': icoHome(),
    'manage-settings': icoSliders(),
    'manage-users': icoUsers(),
    'manage-logs': icoJournal(),
    'manage-print': icoPrinter(),
    dashboard: icoCalendarBoard(),
    substitutions: icoSwap(),
    activity: icoClock(),
    ranking: icoStar(),
    'exam-conduct': icoCalendarBoard(),
    'exam-plan': icoCalendarBoard(),
    'exam-results': icoDocCheck(),
    'exam-stats': icoStar(),
    'exam-payments': icoDocCheck(),
};

export function sidebarItemContent(label, icon) {
    return `<span class="ni-ico" aria-hidden="true">${icon}</span><span class="prof-menu-title">${esc(label)}</span>`;
}

const manageSections = [
    { label: 'Учебный процесс', tabs: { dashboard: 'Расписание', substitutions: 'Замены', activity: 'Активность', ranking: 'Рейтинг' } },
    { label: 'Экзамены', tabs: { 'exam-plan': 'Назначение', 'exam-conduct': 'Проведение', 'exam-results': 'Результаты', 'exam-stats': 'Статистика', 'exam-payments': 'Оплаты гостей' } },
];

export function manageSection(routes, screen) {
    const section = manageSections.find(section => Object.hasOwn(section.tabs, screen));
    if (!section) return null;
    const tabs = Object.entries(section.tabs).flatMap(([key, label]) => {
        const route = routes.find(route => route.key === key && !route.external);
        return route ? [{ ...route, label }] : [];
    });
    return tabs.some(tab => tab.key === screen) ? { label: section.label, tabs } : null;
}

export function manageSidebarActive(routes, key, screen) {
    return key === screen || !!manageSection(routes, screen)?.tabs.some(tab => tab.key === key);
}

export function manageSectionTabsHtml(routes, screen) {
    const section = manageSection(routes, screen);
    if (!section) return '';
    return section.tabs.map(tab => `<a class="prof-group-tab${tab.key === screen ? ' active' : ''}" data-manage-route="${esc(tab.key)}" href="${esc(tab.href)}"${tab.key === screen ? ' aria-current="page"' : ''}>${esc(tab.label)}</a>`).join('');
}

export function manageSidebarHtml(routes) {
    const emitted = new Set();
    const items = routes.flatMap(route => {
        const section = manageSection(routes, route.key);
        if (!section) return [route];
        if (emitted.has(section.label)) return [];
        emitted.add(section.label);
        return [{ ...section.tabs[0], label: section.label }];
    });
    return `<nav aria-label="Разделы управления">
        <div class="prof-nav-label">Меню</div>
        ${items.map(route => {
            const navigation = route.external ? ' title="Открыть в WordPress"' : ` data-manage-route="${esc(route.key)}"`;
            return `<a class="prof-nav-item" href="${esc(route.href)}"${navigation}>${sidebarItemContent(route.label, MANAGE_ICONS[route.key] || '')}</a>`;
        }).join('')}
    </nav>`;
}

/** Use the same course links on the builder, banks, programs and exam screens. */
export function methodistCourseListHtml(courses, base, currentId = 0, creating = false) {
    const url = id => zoneUrl(base, 'methodist', 'course-builder', { course: id });
    const createUrl = url(0);
    createUrl.searchParams.set('view', 'create');
    const links = courses.map(course => {
        const selected = Number(currentId) === Number(course.id) && !creating;
        const detail = [course.online_source_id ? 'Онлайн-программа' : '', course.access_mode && course.access_mode !== 'owner'
            ? [course.author_name, course.access_mode === 'view' ? 'Только чтение' : 'Полный доступ'].filter(Boolean).join(' · ') : ''].filter(Boolean).join(' · ');
        return `<a class="prof-nav-item mc-side${selected ? ' active' : ''}" data-methodist-route="course-builder" href="${esc(url(course.id).href)}"${selected ? ' aria-current="page"' : ''} data-tooltip="${esc([course.title, detail].filter(Boolean).join(' · '))}"><span class="prof-menu-title">${esc(course.title)}${detail ? `<small>${esc(detail)}</small>` : ''}</span></a>`;
    }).join('');
    return links + `<a class="prof-nav-item mc-side${creating ? ' active' : ''}" data-methodist-route="course-builder" href="${esc(createUrl.href)}"${creating ? ' aria-current="page"' : ''}>+ Создать курс</a>`;
}
