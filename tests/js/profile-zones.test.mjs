import assert from 'node:assert/strict';
import test from 'node:test';

import { profileZones, resolveProfileRoute, zoneUrl, isProfileNavigation, manageSettingsLocation } from '../../src/js/profile/zone-navigation.js';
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

test('справочники сохраняют только разрешённый якорь и выбор архива', () => {
    const source = new URL('https://lms.test/site/profile/?tab=directories&subject_view=archived&gid=3#subjects');
    assert.equal(zoneUrl(source, 'manage', 'manage-settings', manageSettingsLocation(source)).href,
        'https://lms.test/site/profile/?zone=manage&screen=manage-settings&tab=directories&subject_view=archived#subjects');
    assert.equal(zoneUrl(source, 'manage', 'manage-settings', { tab: 'directories', subjectView: 'other', anchor: 'invalid' }).href,
        'https://lms.test/site/profile/?zone=manage&screen=manage-settings&tab=directories');
});

test('маршрут аватаров сохраняет указатель медиатеки без состояния справочников', () => {
    const target = zoneUrl(settingsUrl, 'manage', 'manage-settings', { tab: 'avatars', avatar: '17', anchor: 'subjects' });
    assert.equal(target.href, 'https://lms.test/profile/?zone=manage&screen=manage-settings&tab=avatars&avatar=17');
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

test('индекс настроек загружает только ссылки и повторяет запрос после ошибки', async () => {
    const calls = [];
    let retry;
    const root = {
        innerHTML: '', isConnected: true,
        setAttribute(name, value) { this[name] = value; },
        removeAttribute(name) { delete this[name]; },
        querySelector: () => ({ addEventListener(type, cb) { retry = cb; } }),
    };
    FS_LMS_API.request = async (action, nonce) => {
        calls.push([action, nonce]);
        if (calls.length === 1) throw new Error('Нет соединения');
        return { links: [
            { label: 'Учебный процесс', title: 'Периоды', href: '/wp-admin/admin.php?page=fs_lms_settings&tab=tab-3' },
            { label: 'Дополнительно', title: '<Расширение>', href: '/wp-admin/admin.php?page=fs_lms_settings&tab=test' },
        ] };
    };
    renderManageSettings(root, { nonce: 'nav', actions: { getNavigation: 'get_manage_settings_navigation' } }, settingsUrl);
    assert.equal(root['aria-busy'], 'true');
    await new Promise(resolve => setImmediate(resolve));
    assert.match(root.innerHTML, /role="alert">Нет соединения/);
    assert.equal(root['aria-busy'], undefined);
    await retry();
    assert.deepEqual(calls, Array(2).fill(['get_manage_settings_navigation', 'nav']));
    assert.match(root.innerHTML, /<h3>Учебный процесс<\/h3>/);
    assert.match(root.innerHTML, /fs_lms_settings&amp;tab=tab-3/);
    assert.match(root.innerHTML, /&lt;Расширение&gt;/);
});

test('после выхода из настроек старый ответ не заменяет новый экран', async () => {
    const pending = [];
    FS_LMS_API.request = () => new Promise(resolve => pending.push(resolve));
    const root = {
        innerHTML: '', isConnected: true,
        setAttribute(name, val) { this[name] = val; },
        removeAttribute(name) { delete this[name]; },
        replaceChildren() { this.innerHTML = ''; },
    };
    const config = { nonce: 'nav', actions: { getNavigation: 'get_manage_settings_navigation' } };
    const dispose = renderManageSettings(root, config, settingsUrl);
    dispose();
    renderManageSettings(root, config, settingsUrl);
    pending[0]({ links: [] });
    await new Promise(resolve => setImmediate(resolve));
    assert.match(root.innerHTML, /Загрузка настроек/);
    assert.equal(root['aria-busy'], 'true');
    pending[1]({ links: [] });
    await new Promise(resolve => setImmediate(resolve));
    assert.match(root.innerHTML, /Нет доступных разделов/);
    assert.equal(root['aria-busy'], undefined);
});
