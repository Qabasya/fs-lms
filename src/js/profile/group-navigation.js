import { ordinaryGroups } from './ordinary-groups.js';
import { zoneUrl } from './zone-navigation.js';

const tabs = [
    { key: 'journal', screen: 'journal', label: 'Журнал' },
    { key: 'schedule', screen: 'ktp', label: 'Расписание' },
    { key: 'works', screen: 'works', label: 'Работы' },
    { key: 'students', screen: 'groups', label: 'Ученики' },
    { key: 'program', screen: 'ktp', label: 'Программа' },
];

/** Preserve existing group storage; a service group is not an ordinary open group. */
export function groupSections(groups) {
    const sections = [
        { key: 'scheduled', label: 'Групповые занятия', groups: [] },
        { key: 'individual', label: 'Индивидуальные занятия', groups: [] },
        { key: 'shared', label: 'Общие курсы', groups: [] },
        { key: 'online', label: 'Онлайн-курсы', groups: [] },
        { key: 'legacy', label: 'Открытые и прежние группы', groups: [] },
    ];
    for (const context of groups) {
        const group = context.group;
        const type = group.self_paced_course_id ? 'online' : group.group_type || group.access_mode || 'scheduled';
        const sectionType = type === 'individual_fixed' ? 'individual' : type;
        (sections.find(section => section.key === sectionType) || sections[4]).groups.push(context);
    }
    return sections.filter(section => section.groups.length);
}

/** Only groups and screens exposed by the server can participate in group navigation. */
export function groupTabs(config, gid) {
    const group = (config.groups || []).find(g => String(g.id) === String(gid));
    if (!group) return [];
    const hasOrdinaryGroup = ordinaryGroups([group]).length > 0;
    const hasKtp = ordinaryGroups(config.ktpGroups || config.groups).some(g => String(g.id) === String(gid));
    return tabs.filter(t => config.screens.includes(t.screen) &&
        (t.screen !== 'ktp' || hasKtp) && (t.screen !== 'journal' || hasOrdinaryGroup));
}

export function groupTabRoute(config, gid, key, rememberedKey, requestedScreen) {
    const allowed = groupTabs(config, gid);
    const tab = key ? allowed.find(t => t.key === key) : allowed.find(t => t.key === rememberedKey) || allowed[0];
    if (!tab) return null;
    const group = config.groups.find(g => String(g.id) === String(gid));
    if (requestedScreen === 'activity') {
        return tab.key === 'students' && ordinaryGroups([group]).length && config.screens.includes('activity')
            ? { group, tab: { ...tab, screen: 'activity' } } : null;
    }
    return { group, tab };
}

/** A new group/tab starts with its own address, not the previous group's filters. */
export function groupTabUrl(base, zone, context) {
    const url = zoneUrl(base, zone, context.tab.screen);
    // Explicit teaching scope must not be reinterpreted as an office link on reload.
    url.searchParams.set('zone', zone);
    url.searchParams.set('gid', context.group.id);
    url.searchParams.set('group_tab', context.tab.key);
    return url;
}

/** Old links use screen-specific group parameters; ignore unrelated stale filters. */
export function groupIdForRoute(params, screen) {
    return params.get('gid') || (['journal', 'ktp', 'works', 'summary', 'activity'].includes(screen) ? params.get(screen + '_g') : null);
}

export function teacherGroupRouteAllowed(config, params, screen) {
    const id = groupIdForRoute(params, screen);
    return !id || (config.groups || []).some(group => String(group.id) === id);
}
