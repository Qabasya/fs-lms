import { esc } from '../utils.js';
import { manageSettingsCategories, settingsCategoryKey, zoneUrl } from '../zone-navigation.js';
import { tabsHtml } from '../../common/components/tabs.js';

/** The server is the sole source of sections and permissions, including extension links. */
export function groupSettingsLinks(links) {
    const groups = new Map();
    for (const link of links) {
        const key = settingsCategoryKey(link.label);
        if (!groups.has(key)) groups.set(key, { label: link.label, entries: [] });
        groups.get(key).entries.push(link);
    }
    const learning = groups.get('learning');
    if (learning) {
        const index = learning.entries.findIndex(entry => entry.tab === 'groups');
        const directories = learning.entries.findIndex(entry => entry.tab === 'directories');
        if (index >= 0 && directories >= 0 && index > directories + 1) {
            learning.entries.splice(directories + 1, 0, learning.entries.splice(index, 1)[0]);
        }
    }
    const system = groups.get('system');
    if (system) {
        const rank = entry => ({ roles: 0, import: 1 })[entry.tab] ?? 2;
        system.entries.sort((a, b) => rank(a) - rank(b));
    }
    const order = Object.keys(manageSettingsCategories);
    const rank = key => key === 'additional' ? order.length + 1 : order.includes(key) ? order.indexOf(key) : order.length;
    return new Map([...groups].sort(([a], [b]) => rank(a) - rank(b)));
}

export function settingsGroup(groups, tab) {
    return groups.has(tab) ? tab : groups.keys().next().value;
}

export function settingsLink(entry) {
    return `<a href="${esc(entry.href)}" title="Открыть в WordPress">${esc(entry.title)} ↗</a>`;
}

export function settingsNavigationHtml(groups, active, url) {
    if (!groups.size) return '';
    return tabsHtml({
        label: 'Разделы настроек', active, panelId: 'fs-settings-panel', idPrefix: 'fs-settings-tab-',
        items: [...groups].map(([key, group]) => ({
            key, label: group.label,
            href: zoneUrl(url, 'manage', 'manage-settings', { tab: key }),
            data: { 'manage-route': 'manage-settings' },
        })),
    });
}
