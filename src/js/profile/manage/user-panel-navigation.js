import { manageUsersLocation, zoneUrl } from '../zone-navigation.js';

export function directoryPanelLink(href, base, allowedTab) {
    let url;
    try { url = new URL(href, base); } catch { return null; }
    const current = new URL(base);
    const query = url.searchParams;
    if (url.origin !== current.origin || query.get('tab') !== allowedTab || query.has('action') || query.has('download')) return null;
    const legacy = query.get('page') === 'fs_lms_userlist';
    const native = url.pathname === current.pathname && query.get('zone') === 'manage' && query.get('screen') === 'manage-users';
    return legacy || native ? zoneUrl(base, 'manage', 'manage-users', manageUsersLocation(url)) : null;
}

export function directoryPanelForm(form, tab) {
    return { ...Object.fromEntries(new FormData(form)), tab, paged: '' };
}
