import test from 'node:test';
import assert from 'node:assert/strict';
import { groupSettingsLinks, settingsGroup, settingsLink, settingsNavigationHtml } from '../../src/js/profile/manage/settings-navigation.js';
import { initTabs } from '../../src/js/common/components/tabs.js';
import { canLeaveSettingsForms } from '../../src/js/profile/manage/form-navigation.js';

const links = [
    { label: 'Учебный процесс', title: 'Справочники', tab: 'directories', screen: 'manage-settings', href: '/profile/?zone=manage&tab=learning' },
    { label: 'Учебный процесс', title: 'Экзамены', href: '/wp-admin/admin.php?page=fs_lms_settings&tab=tab-exams' },
    { label: 'Система', title: 'Роли', tab: 'roles', screen: 'manage-settings', href: '/profile/?zone=manage&tab=system#roles' },
    { label: 'Дополнительно', title: '<Расширение>', href: '/wp-admin/admin.php?page=fs_lms_settings&tab=module' },
];
const url = new URL('https://lms.test/profile/?zone=manage&screen=manage-settings');

test('категории выводятся только из разрешённого сервером реестра, активная категория соответствует маршруту', () => {
    const groups = groupSettingsLinks(links);
    assert.deepEqual([...groups.keys()], ['learning', 'system', 'additional']);
    assert.equal(settingsGroup(groups, 'system'), 'system');
    assert.equal(settingsGroup(groups, 'unknown'), 'learning');
    assert.equal(groups.get('learning').entries.length, 2);
    const html = settingsNavigationHtml(groups, 'system', url);
    assert.match(html, /role="tablist"/);
    assert.match(html, /aria-selected="true" tabindex="0" data-manage-route="manage-settings">Система/);
    assert.match(html, /tab=system/);
    assert.doesNotMatch(html, /kp-field-picker|>Справочники<|>Экзамены<|>Роли</);
    assert.equal(settingsNavigationHtml(new Map(), undefined, url), '');
});

test('внешние ссылки сохраняют обычную навигацию и экранируются', () => {
    const html = settingsLink(links[1]);
    assert.match(html, /admin.php\?page=fs_lms_settings&amp;tab=tab-exams" title="Открыть в WordPress">Экзамены/);
    assert.doesNotMatch(settingsLink(links[3]), /data-manage-route|aria-current|<Расширение>/);
    assert.match(settingsLink(links[3]), /&lt;Расширение&gt;/);
});

test('порядок категорий не зависит от порядка ответа, роли идут перед импортом', () => {
    const groups = groupSettingsLinks([
        ...links.slice().reverse(),
        { label: 'Система', tab: 'import' },
        { label: 'Коммуникации', tab: 'consents' },
        { label: 'Оформление', tab: 'avatars' },
    ]);
    assert.deepEqual([...groups.keys()], ['learning', 'appearance', 'communications', 'system', 'additional']);
    assert.deepEqual(groups.get('system').entries.map(entry => entry.tab), ['roles', 'import']);
});

test('клавиатура фокусирует соседнюю вкладку, Home/End и Space работают без смены маршрута стрелками', () => {
    const calls = [];
    const tabs = [0, 1, 2].map(i => ({ focus: () => calls.push(i), click: () => calls.push('click' + i), closest() { return this; } }));
    let handler;
    const root = { addEventListener: (_name, fn) => { handler = fn; }, removeEventListener: () => { handler = null; }, contains: () => true, querySelectorAll: () => tabs };
    const cleanup = initTabs(root);
    for (const [key, index] of [['ArrowLeft', 0], ['ArrowRight', 2], ['Home', 2], ['End', 0], [' ', 1]]) {
        handler({ key, target: tabs[index], preventDefault() {} });
    }
    assert.deepEqual(calls, [2, 0, 0, 2, 'click1']);
    cleanup();
    assert.equal(handler, null);
});

test('одна проверка всех форм блокирует запись и спрашивает о нескольких черновиках один раз', t => {
    const old = globalThis.window;
    let confirms = 0;
    globalThis.window = { confirm() { confirms++; return false; } };
    t.after(() => { globalThis.window = old; });
    const guard = (busy, dirty) => Object.assign(() => true, { busy: () => busy, dirty: () => dirty });
    assert.equal(canLeaveSettingsForms([guard(false, true), guard(true, false)]), false);
    assert.equal(confirms, 0);
    assert.equal(canLeaveSettingsForms([guard(false, true), guard(false, true)]), false);
    assert.equal(confirms, 1);
    assert.equal(canLeaveSettingsForms([guard(false, false)]), true);
});

test('groups are a learning settings entry immediately after directories', () => {
    const group = { label: 'Учебный процесс', title: 'Группы', tab: 'groups', screen: 'manage-settings', href: '/profile/?zone=manage&tab=learning#groups' };
    const entries = groupSettingsLinks([...links, group]).get('learning').entries;
    assert.deepEqual(entries.map(entry => entry.title), ['Справочники', 'Группы', 'Экзамены']);
});
