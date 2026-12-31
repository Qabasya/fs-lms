import assert from 'node:assert/strict';
import test from 'node:test';

import { scopeTeacherRequests, profileZones, resolveProfileRoute, zoneUrl, isProfileNavigation, manageSettingsLocation } from '../../src/js/profile/zone-navigation.js';
import { FS_LMS_API } from '../../src/js/profile/api.js';
import { renderManageSettings } from '../../src/js/profile/manage/settings.js';
import { mountManageSettings } from '../../src/js/profile/manage/load-settings.js';

const config = { screens: ['dashboard', 'journal'], nav: [{ key: 'journal', label: 'Журнал' }] };
const settingsUrl = new URL('https://lms.test/profile/?zone=manage&screen=manage-settings');
const learn = profileZones(config).learn;
const manage = { label: 'Управление', start: 'manage-home', nav: [] };

test('старый конфиг сохраняет Learn, а права на Manage приходят с сервера', () => {
    assert.deepEqual(profileZones(config), { learn });
    assert.deepEqual(profileZones({ ...config, zones: {} }), {});
    assert.deepEqual(resolveProfileRoute({ learn }, config.screens, 'manage', 'manage-home'), { zone: 'learn', screen: 'dashboard' });
    assert.deepEqual(resolveProfileRoute({ manage }, [], null, null), { zone: 'manage', screen: 'manage-home' });
});

test('каждая зона открывает свои маршруты и очищает параметры чужого экрана', () => {
    const zones = { learn, manage };
    assert.deepEqual(resolveProfileRoute(zones, config.screens, null, 'journal'), { zone: 'learn', screen: 'journal' });
    assert.deepEqual(resolveProfileRoute(zones, config.screens, 'manage', 'journal'), { zone: 'manage', screen: 'manage-home' });
    const manageUrl = zoneUrl('https://lms.test/site/profile/?screen=journal&journal_g=4&journal_m=2026-09', 'manage', 'manage-home');
    assert.equal(manageUrl.href, 'https://lms.test/site/profile/?zone=manage&screen=manage-home');
    const learnUrl = zoneUrl('https://lms.test/site/profile/?zone=manage&tab=directories#rooms', 'learn', 'journal');
    assert.equal(learnUrl.href, 'https://lms.test/site/profile/?screen=journal');
});

test('офисные учебные экраны доступны в административной зоне и по старым адресам', () => {
    const office = { ...manage, screens: ['manage-home', 'journal', 'substitutions'] };
    assert.deepEqual(resolveProfileRoute({ manage: office }, config.screens, null, 'journal'), { zone: 'manage', screen: 'journal' });
    assert.deepEqual(resolveProfileRoute({ learn, manage: office }, config.screens, 'manage', 'journal'), { zone: 'manage', screen: 'journal' });
    assert.deepEqual(resolveProfileRoute({ learn, manage: office }, config.screens, null, 'substitutions'), { zone: 'manage', screen: 'substitutions' });
});

test('справочники сохраняют только разрешённый якорь и выбор архива', () => {
    const source = new URL('https://lms.test/site/profile/?tab=directories&subject_view=archived&gid=3#subjects');
    assert.equal(zoneUrl(source, 'manage', 'manage-settings', manageSettingsLocation(source)).href,
        'https://lms.test/site/profile/?zone=manage&screen=manage-settings&tab=learning&subject_view=archived#subjects');
    assert.equal(zoneUrl(source, 'manage', 'manage-settings', { tab: 'directories', subjectView: 'other', anchor: 'invalid' }).href,
        'https://lms.test/site/profile/?zone=manage&screen=manage-settings&tab=learning');
});

test('маршрут аватаров сохраняет указатель медиатеки без состояния справочников', () => {
    const target = zoneUrl(settingsUrl, 'manage', 'manage-settings', { tab: 'avatars', avatar: '17', anchor: 'subjects' });
    assert.equal(target.href, 'https://lms.test/profile/?zone=manage&screen=manage-settings&tab=appearance&avatar=17#avatars');
});

test('старый маршрут аватара предмета открывает оформление, новый сохраняется без изменений', () => {
    const target = zoneUrl(settingsUrl, 'manage', 'manage-settings', { tab: 'learning', subjectView: 'archived', anchor: 'subjects', avatar: 'inf' });
    assert.equal(target.href, settingsUrl.href + '&tab=appearance&avatar=subject-inf#avatars');
    assert.equal(zoneUrl(target, 'manage', 'manage-settings', manageSettingsLocation(target)).href, target.href);
});

test('отложенный модуль настроек открывает последний маршрут и пропускает ответ после выхода', async () => {
    let resolveModule;
    const root = {
        innerHTML: '',
        setAttribute(name, val) { this[name] = val; },
        removeAttribute(name) { delete this[name]; },
        replaceChildren() { this.innerHTML = ''; },
    };
    const rendered = [];
    const module = { renderManageSettings: (_root, _config, url) => { rendered.push(url); return () => {}; } };
    const load = () => new Promise(resolve => { resolveModule = resolve; });
    const first = mountManageSettings(root, {}, settingsUrl, load);
    first();
    resolveModule(module);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(rendered.length, 0);

    const next = new URL(settingsUrl.href + '&tab=consents');
    const second = mountManageSettings(root, {}, settingsUrl, load);
    second.route(next);
    resolveModule(module);
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(rendered, [next]);
    second();
});

test('новая вкладка и модификаторы мыши оставляют обычную навигацию ссылки', () => {
    assert.equal(isProfileNavigation({ button: 0 }), true);
    for (const modifier of ['altKey', 'ctrlKey', 'metaKey', 'shiftKey', 'defaultPrevented']) {
        assert.equal(isProfileNavigation({ button: 0, [modifier]: true }), false);
    }
    assert.equal(isProfileNavigation({ button: 1 }), false);
});

function settingsRoot() {
    const node = () => ({
        innerHTML: '', handlers: new Map(),
        setAttribute(name, val) { this[name] = val; },
        removeAttribute(name) { delete this[name]; },
        addEventListener(name, fn) { this.handlers.set(name, fn); },
        removeEventListener(name) { this.handlers.delete(name); },
        contains() { return false; },
        replaceChildren() { this.innerHTML = ''; },
    });
    let nav = node();
    let content = node();
    const root = { ...node(), querySelector: selector => selector === '[data-settings-navigation]' ? nav : content };
    root.replaceChildren = () => { nav = node(); content = node(); root.innerHTML = ''; };
    return root;
}

function settingsGlobals(t) {
    const previousDocument = globalThis.document;
    const previousRequest = FS_LMS_API.request;
    globalThis.document = { activeElement: null, getElementById: () => null };
    t.after(() => { globalThis.document = previousDocument; FS_LMS_API.request = previousRequest; });
}

test('индекс настроек загружает только ссылки и повторяет запрос после ошибки', async t => {
    settingsGlobals(t);
    const calls = [];
    const root = settingsRoot();
    const nav = root.querySelector('[data-settings-navigation]');
    const content = root.querySelector('[data-settings-content]');
    FS_LMS_API.request = async (action, nonce) => {
        calls.push([action, nonce]);
        if (calls.length === 1) throw new Error('Нет соединения');
        return { links: [
            { label: 'Учебный процесс', title: 'Периоды', href: '/wp-admin/admin.php?page=fs_lms_settings&tab=tab-3' },
            { label: 'Дополнительно', title: '<Расширение>', href: '/wp-admin/admin.php?page=fs_lms_settings&tab=test' },
        ] };
    };
    const dispose = renderManageSettings(root, { nonce: 'nav', actions: { getNavigation: 'get_manage_settings_navigation' } }, settingsUrl);
    assert.equal(nav['aria-busy'], 'true');
    await new Promise(resolve => setImmediate(resolve));
    assert.match(nav.innerHTML, /role="alert">Нет соединения/);
    assert.equal(nav['aria-busy'], undefined);
    nav.handlers.get('click')({ target: { closest: () => true } });
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(calls, Array(2).fill(['get_manage_settings_navigation', 'nav']));
    assert.match(content.innerHTML, /data-settings-card-toggle[^>]*>Периоды<\/button>/);
    assert.match(content.innerHTML, /fs_lms_settings&amp;tab=tab-3/);
    assert.doesNotMatch(content.innerHTML, /&lt;Расширение&gt;/);
    assert.match(nav.innerHTML, /role="tablist"/);
    assert.match(nav.innerHTML, /Дополнительно/);
    dispose();
    assert.equal(nav.handlers.size, 0);
});

test('после выхода из настроек старый ответ не заменяет новый экран', async t => {
    settingsGlobals(t);
    const pending = [];
    FS_LMS_API.request = () => new Promise(resolve => pending.push(resolve));
    const root = settingsRoot();
    const config = { nonce: 'nav', actions: { getNavigation: 'get_manage_settings_navigation' } };
    const dispose = renderManageSettings(root, config, settingsUrl);
    dispose();
    const second = renderManageSettings(root, config, settingsUrl);
    const nav = root.querySelector('[data-settings-navigation]');
    const content = root.querySelector('[data-settings-content]');
    pending[0]({ links: [] });
    await new Promise(resolve => setImmediate(resolve));
    assert.match(nav.innerHTML, /Загрузка разделов настроек/);
    assert.equal(nav['aria-busy'], 'true');
    pending[1]({ links: [] });
    await new Promise(resolve => setImmediate(resolve));
    assert.match(content.innerHTML, /Нет доступных разделов/);
    assert.equal(nav['aria-busy'], undefined);
    second();
});

test('категория монтирует несколько разрешённых карточек одновременно, не пересоздаёт их при переходе внутри и уничтожает при выходе', async t => {
    settingsGlobals(t);
    const root = settingsRoot();
    const content = root.querySelector('[data-settings-content]');
    const mounts = [];
    const destroyed = [];
    const routed = [];
    const containers = new Map();
    content.querySelector = selector => {
        const match = /^\[data-settings-section="(\d+)"\]$/.exec(selector);
        if (!match || !content.innerHTML.includes(`data-settings-section="${match[1]}"`)) return null;
        if (!containers.has(match[1])) containers.set(match[1], {});
        return containers.get(match[1]);
    };
    const renderer = key => (container, _config, _url, location) => {
        mounts.push([key, container, location.tab]);
        return Object.assign(() => destroyed.push(key), { route: location => routed.push([key, location.anchor]) });
    };
    const renderedSections = new Map(['roles', 'import', 'consents', 'email-templates', 'directories'].map(key => [key, renderer(key)]));
    let navReads = 0;
    FS_LMS_API.request = async () => {
        navReads++;
        return { links: [
            { label: 'Система', title: 'Импорт', tab: 'import', screen: 'manage-settings' },
            { label: 'Система', title: 'Роли', tab: 'roles', screen: 'manage-settings' },
            { label: 'Система', title: 'Конфигурация', href: '/wp-admin/admin.php?tab=tab-7' },
            { label: 'Коммуникации', title: 'Согласия', tab: 'consents', screen: 'manage-settings' },
        ] };
    };
    const route = tab => new URL(settingsUrl.href + '&tab=' + tab);
    const dispose = renderManageSettings(root, { nonce: 'nav', actions: { getNavigation: 'get_manage_settings_navigation' } }, route('roles'), renderedSections);
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(mounts.map(([key]) => key), ['roles', 'import']);
    assert.notEqual(mounts[0][1], mounts[1][1]);
    assert.match(content.innerHTML, /Конфигурация/);
    assert.doesNotMatch(content.innerHTML, /Согласия/);
    dispose.route(route('system#import'));
    assert.equal(mounts.length, 2);
    assert.deepEqual(routed, [['roles', 'import'], ['import', 'import']]);
    dispose.route(route('communications'));
    assert.deepEqual(destroyed, ['roles', 'import']);
    assert.deepEqual(mounts.map(([key]) => key), ['roles', 'import', 'consents']);
    assert.equal(navReads, 1);
    // An unavailable category falls back to the first permitted one, never requests absent data.
    dispose.route(route('learning'));
    assert.equal(mounts.at(-1)[0], 'consents');
    assert.equal(mounts.length, 3);
    dispose();
    assert.deepEqual(destroyed, ['roles', 'import', 'consents']);
});

test('прежние ссылки на отдельные карточки преобразуются в новые категории и якоря', () => {
    const cases = { roles: 'system#roles', import: 'system#import', consents: 'communications#consents', 'email-templates': 'communications#email-templates', avatars: 'appearance#avatars' };
    for (const [legacy, canonical] of Object.entries(cases)) {
        const url = new URL(settingsUrl.href + '&tab=' + legacy);
        assert.equal(zoneUrl(url, 'manage', 'manage-settings', manageSettingsLocation(url)).href, settingsUrl.href + '&tab=' + canonical);
    }
});

test('teacher scope covers journal, schedule, roster and nested activity without mutating office config', () => {
    const block = { actions: { getCalendar: 'calendar' }, requestParams: { existing: 2 } };
    const original = {
        schedule: block, journal: block, roster: block, courses: block, taughtCourses: block,
        activity: { events: block, program: block, attempts: block },
    };
    const scoped = scopeTeacherRequests(original);
    for (const api of [scoped.schedule, scoped.journal, scoped.roster, scoped.taughtCourses, ...Object.values(scoped.activity)]) {
        assert.deepEqual(api.requestParams, { existing: 2, teacher_view: 1 });
        assert.notEqual(api, block);
    }
    assert.equal(scoped.courses, null);
    assert.equal(original.courses, block);
    assert.deepEqual(block.requestParams, { existing: 2 });
});
