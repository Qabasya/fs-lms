export function scopeTeacherRequests(config) {
    const scoped = { ...config, courses: null };
    const scope = block => ({ ...block, requestParams: { ...block.requestParams, teacher_view: 1 } });
    for (const key of ['dashboard', 'summary', 'works', 'ranking', 'review', 'attemptGrade', 'batchGrade', 'schedule', 'journal', 'roster', 'substitutions', 'taughtCourses']) {
        if (config[key]) scoped[key] = scope(config[key]);
    }
    if (config.activity) {
        scoped.activity = { ...config.activity };
        for (const key of ['events', 'program', 'attempts']) {
            if (config.activity[key]) scoped.activity[key] = scope(config.activity[key]);
        }
    }
    return scoped;
}

export function profileZones(config) {
    if (config.zones) return config.zones;
    const start = config.screens?.[0];
    return start ? { learn: { label: 'Обучение', start, nav: config.nav || [] } } : {};
}

export function zoneScreens(zones, learnScreens, zone) {
    return zones[zone]?.screens || (zone === 'learn' ? learnScreens : zone === 'manage' ? ['manage-home'] : []);
}

export function resolveProfileRoute(zones, learnScreens, requestedZone, requestedScreen) {
    const explicit = Object.hasOwn(zones, requestedZone);
    const available = Object.keys(zones);
    const zone = explicit ? requestedZone : available.find(key => zoneScreens(zones, learnScreens, key).includes(requestedScreen))
        || (zones.learn ? 'learn' : zones.manage ? 'manage' : 'methodist');
    if (zone === 'manage' && requestedScreen === 'manage-groups') requestedScreen = 'manage-settings';
    return { zone, screen: zoneScreens(zones, learnScreens, zone).includes(requestedScreen) ? requestedScreen : zones[zone]?.start };
}

export const directoryAnchors = ['subjects', 'periods', 'rooms'];
export const manageSettingsCategories = {
    learning: 'Учебный процесс', appearance: 'Оформление', communications: 'Коммуникации',
    integrations: 'Интеграции', system: 'Система', additional: 'Дополнительно',
};
const categoryAnchors = {
    learning: [...directoryAnchors, 'groups', 'exams', 'ranking', 'schedule'],
    appearance: ['avatars', 'colors', 'components', 'consultation'],
    communications: ['email-templates', 'consents', 'notifications'],
    integrations: ['s3', 'adsync', 'integration-fields'],
    system: ['roles', 'import', 'config'],
};
const legacyTabs = {
    directories: ['learning', ''], avatars: ['appearance', 'avatars'],
    'email-templates': ['communications', 'email-templates'], consents: ['communications', 'consents'],
    roles: ['system', 'roles'], import: ['system', 'import'],
};

export function settingsCategoryKey(label) {
    return Object.keys(manageSettingsCategories).find(key => manageSettingsCategories[key] === label)
        || 'extension-' + Array.from(label, char => char.codePointAt(0).toString(16)).join('-');
}

export function normalizeSettingsLocation(options = {}) {
    const legacy = Object.hasOwn(legacyTabs, options.tab) ? legacyTabs[options.tab] : null;
    const requested = legacy?.[0] || options.tab;
    const tab = Object.hasOwn(manageSettingsCategories, requested) || /^extension-[a-f0-9-]+$/.test(requested || '')
        ? requested : 'learning';
    const avatar = typeof options.avatar === 'string' && /^[a-z0-9_-]+$/.test(options.avatar) ? options.avatar : null;
    // Old subject media links now open the same picker in Appearance.
    if (tab === 'learning' && avatar) return { tab: 'appearance', anchor: 'avatars', subjectView: null, avatar: `subject-${avatar}` };
    const allowed = categoryAnchors[tab] || [];
    const anchor = allowed.includes(options.anchor) ? options.anchor : legacy?.[1] || '';
    return {
        tab, anchor,
        subjectView: tab === 'learning' && options.subjectView === 'archived' ? 'archived' : null,
        avatar: tab === 'appearance' ? avatar : null,
    };
}

const logKeys = ['tab', 'person', 'event_id', 'session_id', 'registration_id', 'actor_name', 'role', 'event_type', 'operation', 'entity_type', 'action_filter', 'login', 'result', 'reason', 'ref', 'code', 'source', 'user_id', 'actor_id', 'person_id', 'data_type', 'consent_type', 'email_type', 'status', 'date_from', 'date_to', 'orderby', 'order', 'paged'];

export function manageLogsLocation(url) {
    return Object.fromEntries(logKeys.map(key => [key, url.searchParams.get(key)]).filter(([, value]) => value));
}

const userKeys = ['tab', 'paged', 'lead_verdict', 'lead_reason', 'subnet', 'status', 'orderby', 'order', 'subject_key', 'group_id', 'student_name', 'parent_search', 'arc_status', 'reason', 'event_id', 'session_id', 'school'];

export function manageUsersLocation(url) {
    return Object.fromEntries(userKeys.map(key => [key, url.searchParams.get(key)]).filter(([, value]) => value));
}

const groupKeys = ['period_filter', 'subject_key', 'teacher_id', 'room_id', 'group_type'];
export function manageGroupsLocation(url) {
    return Object.fromEntries(groupKeys.map(key => [key, url.searchParams.get(key)]).filter(([, value]) => value));
}

export function zoneUrl(base, zone, screen, options = {}) {
    const url = new URL(base);
    url.search = '';
    url.hash = '';
    if (zone === 'manage' || zone === 'methodist') url.searchParams.set('zone', zone);
    if (zone === 'methodist' && options.course) url.searchParams.set('course', options.course);
    url.searchParams.set('screen', screen);
    if (zone === 'manage' && screen === 'manage-settings') {
        const { tab, anchor, subjectView, avatar } = normalizeSettingsLocation(options);
        url.searchParams.set('tab', tab);
        if (subjectView) url.searchParams.set('subject_view', subjectView);
        if (avatar) url.searchParams.set('avatar', avatar);
        if (anchor) url.hash = anchor;
        if (tab === 'learning') for (const key of groupKeys) {
            if (options.groupFilters?.[key]) url.searchParams.set(key, options.groupFilters[key]);
        }
    }
    if (zone === 'manage' && screen === 'manage-logs') {
        for (const key of logKeys) {
            if (options[key]) url.searchParams.set(key, options[key]);
        }
    }
    if (zone === 'manage' && screen === 'manage-groups') {
        return zoneUrl(base, 'manage', 'manage-settings', { tab: 'learning', anchor: 'groups', groupFilters: options });
    }
    if (zone === 'manage' && screen === 'manage-users') {
        for (const key of userKeys) {
            if (options[key]) url.searchParams.set(key, options[key]);
        }
    }
    return url;
}

export function manageSettingsLocation(url) {
    const legacyGroups = url.searchParams.get('screen') === 'manage-groups';
    const location = normalizeSettingsLocation({ tab: legacyGroups ? 'learning' : url.searchParams.get('tab'), subjectView: url.searchParams.get('subject_view'), avatar: url.searchParams.get('avatar'), anchor: legacyGroups ? 'groups' : url.hash.slice(1) });
    const groupFilters = manageGroupsLocation(url);
    if (location.tab === 'learning' && Object.keys(groupFilters).length) location.groupFilters = groupFilters;
    return location;
}

export function isProfileNavigation(event) {
    return !event.defaultPrevented && event.button === 0 && !event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey;
}
