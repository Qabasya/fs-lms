import { createApi } from '../api.js';
import { esc } from '../utils.js';
import { settingsAccordion } from './card.js';
import { mountLegacySelectPickers } from './legacy-select-picker.js';
import { wrapLegacyTables } from './table.js';
import { manageGroupsLocation, zoneUrl, isProfileNavigation } from '../zone-navigation.js';

export function groupFilterLink(href, base) {
    const url = new URL(href, base);
    const current = new URL(base);
    if (url.origin !== current.origin || url.searchParams.has('action') || url.searchParams.has('download')) return null;
    if (url.searchParams.get('page') !== 'fs_lms_groups' &&
        !(url.pathname === current.pathname && (url.searchParams.get('screen') === 'manage-groups' || (url.searchParams.get('screen') === 'manage-settings' && url.hash === '#groups')))) return null;
    return zoneUrl(base, 'manage', 'manage-groups', manageGroupsLocation(url));
}

export function renderManageGroupsSettings(root, config, url) {
    root.innerHTML = settingsAccordion('groups', 'Группы', '<div data-groups-content></div>', '', { url });
    const mount = renderManageOperational(root.querySelector('[data-groups-content]'), config.groups, url, 'groups');
    return Object.assign(() => { mount(); root.replaceChildren(); }, {
        canLeave: mount.canLeave,
        route(next) { mount.route(zoneUrl(url, 'manage', 'manage-settings', next)); },
    });
}

export function renderManageOperational(root, config, initialUrl, type) {
    const api = createApi(config);
    const groups = type === 'groups';
    const title = groups ? 'Группы' : 'Центр печати';
    let params = groups ? manageGroupsLocation(initialUrl) : {};
    let active = true;
    let seq = 0;
    let panel;
    let destroyPickers;

    const canLeave = () => panel?.canLeave() ?? true;
    async function load() {
        destroyPickers?.();
        destroyPickers = undefined;
        panel?.destroy();
        panel = undefined;
        const token = ++seq;
        root.innerHTML = '<p role="status">Загрузка…</p>';
        root.setAttribute('aria-busy', 'true');
        try {
            const data = await api('getPanel', params);
            if (!active || token !== seq) return;
            window.fs_lms_vars ||= {};
            window.fs_lms_applications_vars ||= {};
            const { mountUserPanel } = await import(/* webpackChunkName: "profile-user-panels" */ './user-panels.js');
            if (!active || token !== seq) return;
            root.innerHTML = groups ? `<div class="fs-user-panel fs-operational-panel fs-groups-panel">${data.html}</div>` : `<div class="prof-dash fs-manage"><div class="fs-user-panel fs-operational-panel">${data.html}</div></div>`;
            const surface = root.querySelector('.fs-user-panel');
            if (groups) {
                wrapLegacyTables(surface, title, 'groups');
                for (const link of surface.querySelectorAll('a[href]')) {
                    const url = groupFilterLink(link.href, window.location.href);
                    if (url) link.href = url.href;
                }
                const permitted = new Set((config.learnGroups || []).map(Number));
                for (const row of surface.querySelectorAll('[data-group-id][data-group-name]')) {
                    if (row.tagName !== 'TR' || !permitted.has(Number(row.dataset.groupId))) continue;
                    const name = row.querySelector('.column-title strong');
                    if (!name) continue;
                    const url = zoneUrl(window.location.href, 'learn', 'groups');
                    url.searchParams.set('gid', row.dataset.groupId);
                    const link = document.createElement('a');
                    link.href = url.href;
                    link.dataset.operationalLearn = "1";
                    link.textContent = name.textContent;
                    name.replaceChildren(link);
                }
            }
            panel = mountUserPanel(surface, type, data.runtime, load);
            if (groups) destroyPickers = mountLegacySelectPickers(surface);
        } catch (error) {
            if (active && token === seq) root.innerHTML = `<p role="alert">${esc(error.message)}</p><button class="prof-btn prof-btn-sm" data-operational-retry>Повторить загрузку</button>`;
        } finally {
            if (active && token === seq) root.removeAttribute('aria-busy');
        }
    }
    function navigate(options) {
        if (!canLeave()) return;
        const url = zoneUrl(window.location.href, 'manage', 'manage-groups', options);
        config.navigate(url);
    }
    function submit(event) {
        if (!groups || !event.target.matches('form[method="get"]')) return;
        event.preventDefault();
        navigate(Object.fromEntries(new FormData(event.target)));
    }
    function click(event) {
        if (event.target.closest('[data-operational-retry]')) { load(); return; }
        if (!groups || !isProfileNavigation(event)) return;
        const link = event.target.closest('a[href]');
        const url = link && groupFilterLink(link.href, window.location.href);
        if (url) { event.preventDefault(); navigate(manageGroupsLocation(url)); }
        else if (link?.hasAttribute("data-operational-learn")) {
            event.preventDefault();
            if (canLeave()) config.navigate(new URL(link.href));
        }
    }
    const beforeUnload = event => {
        if (!canLeave()) { event.preventDefault(); event.returnValue = ''; }
    };
    window.addEventListener('beforeunload', beforeUnload);
    root.addEventListener('submit', submit);
    root.addEventListener('click', click);
    load();
    return Object.assign(() => {
        active = false;
        window.removeEventListener('beforeunload', beforeUnload);
        destroyPickers?.();
        panel?.destroy();
        root.removeEventListener('submit', submit);
        root.removeEventListener('click', click);
        root.replaceChildren();
        root.removeAttribute('aria-busy');
    }, { canLeave, route(url) { if (groups && canLeave()) { const next = manageGroupsLocation(url); if (JSON.stringify(params) !== JSON.stringify(next)) { params = next; load(); } } } });
}
