import { ordinaryGroups } from './ordinary-groups.js';

const tabs = [
    { key: 'journal', screen: 'journal', label: 'Журнал' },
    { key: 'schedule', screen: 'ktp', label: 'Расписание' },
    { key: 'works', screen: 'works', label: 'Работы' },
    { key: 'students', screen: 'groups', label: 'Ученики' },
    { key: 'program', screen: 'ktp', label: 'Программа' },
];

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
