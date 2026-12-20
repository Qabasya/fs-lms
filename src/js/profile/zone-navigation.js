export function profileZones(config) {
    if (config.zones) return config.zones;
    const start = config.screens?.[0];
    return start ? { learn: { label: 'Обучение', start, nav: config.nav || [] } } : {};
}

export function resolveProfileRoute(zones, learnScreens, requestedZone, requestedScreen) {
    const zone = zones[requestedZone] && ['learn', 'manage'].includes(requestedZone)
        ? requestedZone : (zones.learn ? 'learn' : 'manage');
    const allowed = zone === 'learn' ? learnScreens : (zones.manage?.screens || ['manage-home']);
    return { zone, screen: allowed.includes(requestedScreen) ? requestedScreen : zones[zone]?.start };
}

export const directoryAnchors = ['subjects', 'periods', 'rooms'];
export const manageSettingsTabs = ['directories', 'roles', 'email-templates', 'consents', 'import', 'avatars'];

export function zoneUrl(base, zone, screen, options = {}) {
    const url = new URL(base);
    url.search = '';
    url.hash = '';
    if (zone === 'manage') url.searchParams.set('zone', zone);
    url.searchParams.set('screen', screen);
    if (zone === 'manage' && screen === 'manage-settings' && manageSettingsTabs.includes(options.tab)) {
        url.searchParams.set('tab', options.tab);
        if (options.tab === 'directories') {
            if (options.subjectView === 'archived') url.searchParams.set('subject_view', 'archived');
            if (directoryAnchors.includes(options.anchor)) url.hash = options.anchor;
        }
        if ((options.tab === 'directories' || options.tab === 'avatars') && typeof options.avatar === 'string' && /^[a-z0-9_-]+$/.test(options.avatar)) {
            url.searchParams.set('avatar', options.avatar);
        }
    }
    return url;
}

export function manageSettingsLocation(url) {
    return { tab: url.searchParams.get('tab'), subjectView: url.searchParams.get('subject_view'), avatar: url.searchParams.get('avatar'), anchor: url.hash.slice(1) };
}

export function isProfileNavigation(event) {
    return !event.defaultPrevented && event.button === 0 && !event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey;
}
