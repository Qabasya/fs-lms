import assert from 'node:assert/strict';
import test from 'node:test';
import { leadsHtml, teachersHtml, teacherDetailsHtml, renderManageUsers } from '../../src/js/profile/manage/users.js';
import { FS_LMS_API } from '../../src/js/profile/api.js';
import { manageUsersLocation, zoneUrl } from '../../src/js/profile/zone-navigation.js';

const lead = { id: 8, date: 'Сегодня', name: '<Имя>', phone: '+123', verdict: 'rejected', verdictLabel: 'Отклонена', reason: '<Причина>', mailFailed: true, path: '/page', subnet: '192.0.2.0/24', ip: '192.0.2.1', checks: 'Капча', userAgent: '"<agent>', userAgentShort: '<agent>' };
const leads = { page: 1, total: 30, perPage: 20, rows: [lead], filters: { lead_verdict: '', lead_reason: '', subnet: '' }, options: { lead_verdict: [], lead_reason: [] }, topSubnets: { '192.0.2.0/24': 10 } };
const teacher = { id: 5, name: '<ФИО>', email: '<email>', subjects: [{ name: '<предмет>', groups: ['<группа>'] }] };
const teachers = { page: 1, total: 1, perPage: 20, rows: [teacher] };
const tabs = [{ id: 'tab-1', label: 'Заявки', native: false, href: '/wp-admin/admin.php?tab=tab-1' }, { id: 'tab-4', native: true, label: 'Преподаватели' }, { id: 'tab-6', native: true, label: 'Лиды с форм' }];
const config = { nonce: 'read', actions: { getUsers: 'get' }, leads: { nonce: 'delete', actions: { deleteSelected: 'selected', deleteRejected: 'rejected' } }, security: { nonce: 'unlock', actions: { unlockUser: 'unlock' } }, tabs };
const tick = () => new Promise(resolve => setImmediate(resolve));
function surface() {
    const handlers = new Map();
    return { handlers, innerHTML: '', textContent: '', setAttribute() {}, removeAttribute() {}, addEventListener(key, fn) { handlers.set(key, fn); }, removeEventListener(key) { handlers.delete(key); } };
}
function fixture() {
    const nav = surface(), content = surface(), status = surface(), details = surface(), teacherStatus = surface();
    const selected = { checked: true, value: '8' };
    const bulk = { value: 'selected' };
    content.querySelectorAll = () => [selected];
    content.querySelector = selector => ({ '[name="bulk"]': bulk, '[data-user-select-all]': {}, '[data-user-selection]': {} })[selector];
    const dialog = { ...surface(), open: false, close() { this.open = false; }, showModal() { this.open = true; }, querySelector: key => key === '[data-teacher-details]' ? details : teacherStatus };
    const root = { ...surface(), querySelector: selector => ({ '[data-users-content]': content, '[data-users-tabs]': nav, '[data-user-status]': status, '[data-user-dialog]': dialog })[selector] };
    const click = (attributes = [], dataset = {}) => {
        const button = { dataset, disabled: false, hasAttribute: name => attributes.includes(name) };
        return root.handlers.get('click')({ target: { closest: selector => selector === 'button' ? button : null } });
    };
    return { root, nav, content, status, dialog, details, teacherStatus, bulk, click };
}

test('users tables escape private data and use the shared controls, with bulk controls gated', () => {
    assert.match(leadsHtml(leads, true), /data-user-select-all/);
    assert.match(leadsHtml(leads, true), /data-user-bulk/);
    assert.match(leadsHtml(leads), /&lt;Имя&gt;/);
    assert.match(leadsHtml(leads), /stc-no/);
    assert.match(leadsHtml(leads), /Страница 1 из 2/);
    assert.doesNotMatch(leadsHtml(leads), /data-user-select-all|data-user-bulk/);
    assert.match(teachersHtml(teachers), /data-user-teacher="5"[^>]*aria-label="Просмотреть"[^>]*><svg/);
    assert.doesNotMatch(teachersHtml(teachers), /popovertarget=/);
    assert.match(teacherDetailsHtml(teacher), /&lt;email&gt;/);
    assert.match(teacherDetailsHtml(teacher), /&lt;группа&gt;/);
});

test('users URL preserves lead filters and excludes unrelated route parameters', () => {
    const url = zoneUrl('https://example.test/profile/?group=7', 'manage', 'manage-users', { tab: 'tab-6', subnet: '192.0.2.0/24', paged: 2, group: 7 });
    assert.deepEqual(manageUsersLocation(url), { tab: 'tab-6', subnet: '192.0.2.0/24', paged: '2' });
    assert.equal(url.searchParams.has('group'), false);
});

test('delegated lead deletion confirms, blocks repeat actions, refreshes the same tab and keeps access nonce', async t => {
    const old = FS_LMS_API.request;
    t.after(() => { FS_LMS_API.request = old; });
    const requests = [];
    FS_LMS_API.request = async (action, nonce, params) => { requests.push({ action, nonce, params }); return action === 'get' ? leads : { deleted: 1 }; };
    const f = fixture();
    let answer;
    const cleanup = renderManageUsers(f.root, config, new URL('https://example.test/profile/?tab=tab-6'), { confirm: () => new Promise(resolve => { answer = resolve; }) });
    await tick();
    assert.match(f.nav.innerHTML, /wp-admin\/admin.php\?tab=tab-1/);
    const pending = f.click(['data-user-bulk']);
    assert.equal(cleanup.canLeave(), false);
    await f.click(['data-user-bulk']);
    answer(false);
    await pending;
    assert.deepEqual(requests.map(r => r.action), ['get']);
    const next = f.click(['data-user-bulk']);
    answer(true);
    await next;
    assert.deepEqual(requests.map(r => r.action), ['get', 'selected', 'get']);
    assert.deepEqual(requests[1], { action: 'selected', nonce: 'delete', params: { ids: [8] } });
    assert.match(f.status.textContent, /Удалено заявок: 1/);
    cleanup();
    assert.equal(f.root.handlers.size, 0);
});

test('teacher card unlocks the selected account with its dedicated action; legacy tabs do not load', async t => {
    const old = FS_LMS_API.request;
    t.after(() => { FS_LMS_API.request = old; });
    const requests = [];
    FS_LMS_API.request = async (action, nonce, params) => { requests.push({ action, nonce, params }); return teachers; };
    const f = fixture();
    const cleanup = renderManageUsers(f.root, config, new URL('https://example.test/profile/?tab=tab-1'));
    await tick();
    assert.deepEqual(requests, []);
    cleanup.route(new URL('https://example.test/profile/?tab=tab-4'));
    await tick();
    await f.click([], { userTeacher: '5' });
    assert.equal(f.dialog.open, true);
    assert.match(f.details.innerHTML, /&lt;email&gt;/);
    await f.click(['data-user-unlock']);
    assert.deepEqual(requests[1], { action: 'unlock', nonce: 'unlock', params: { user_id: 5 } });
    assert.match(f.teacherStatus.textContent, /снята/);
    cleanup();
    assert.equal(f.dialog.open, false);
});

test('directory panel links stay in Manage without intercepting documents or other tabs', async () => {
    const { directoryPanelLink } = await import('../../src/js/profile/manage/user-panel-navigation.js');
    const base = 'https://example.test/profile/?zone=manage&screen=manage-users&tab=tab-2';
    const link = directoryPanelLink('/wp-admin/admin.php?page=fs_lms_userlist&tab=tab-2&paged=3&group_id=9', base, 'tab-2');
    assert.equal(link.pathname, '/profile/');
    assert.equal(link.searchParams.get('paged'), '3');
    assert.equal(link.searchParams.get('group_id'), '9');
    assert.equal(directoryPanelLink(link.href, base, 'tab-2').href, link.href);
    assert.equal(directoryPanelLink('/wp-admin/admin.php?page=fs_lms_userlist&tab=tab-2&action=download', base, 'tab-2'), null);
    assert.equal(directoryPanelLink('/wp-admin/admin.php?page=fs_lms_userlist&tab=tab-3', base, 'tab-2'), null);
    assert.equal(directoryPanelLink('https://other.test/?page=fs_lms_userlist&tab=tab-2', base, 'tab-2'), null);
});

test('shared enrollment widgets refresh only the active directory and release their scope', async () => {
    const { bindUserDirectoryScope, unbindUserDirectoryScope, userDirectoryRoot, refreshUserDirectory, beginUserDirectoryAction } = await import('../../src/js/admin/modules/user-directory-scope.js');
    let refreshes = 0;
    let pending = 0;
    const a = { root: {}, refresh() { refreshes++; }, beginAction() { pending++; return () => pending--; } };
    const b = { ...a, root: {} };
    bindUserDirectoryScope(a);
    assert.equal(userDirectoryRoot(), a.root);
    const end = beginUserDirectoryAction();
    assert.equal(pending, 1);
    end();
    assert.equal(pending, 0);
    refreshUserDirectory();
    assert.equal(refreshes, 1);
    bindUserDirectoryScope(b);
    unbindUserDirectoryScope(a);
    assert.equal(userDirectoryRoot(), b.root);
    unbindUserDirectoryScope(b);
});

test('native directory tab starts data and panel downloads together, and ignores a late panel after navigation', async t => {
    const oldRequest = FS_LMS_API.request;
    const oldWindow = globalThis.window;
    t.after(() => { FS_LMS_API.request = oldRequest; globalThis.window = oldWindow; });
    globalThis.window = { location: { href: 'https://example.test/profile/?tab=tab-2' }, addEventListener() {}, removeEventListener() {} };
    let dataResolve, panelResolve, imports = 0, mounts = 0;
    const requests = [];
    FS_LMS_API.request = async (action, nonce, params) => {
        requests.push(params.tab);
        if (params.tab === 'tab-2') return new Promise(resolve => { dataResolve = resolve; });
        return teachers;
    };
    const f = fixture();
    const cleanup = renderManageUsers(f.root, { ...config, tabs: [...tabs, { id: 'tab-2', label: 'Ученики', native: true }] }, new URL('https://example.test/profile/?tab=tab-2'), {
        loadPanel() {
            imports++;
            assert.ok(window.fs_lms_vars && window.fs_lms_applications_vars);
            return new Promise(resolve => { panelResolve = resolve; });
        },
    });
    await tick();
    assert.deepEqual(requests, ['tab-2']);
    assert.equal(imports, 1);
    cleanup.route(new URL('https://example.test/profile/?tab=tab-4'));
    await tick();
    assert.deepEqual(requests, ['tab-2', 'tab-4']);
    assert.equal(imports, 1);
    dataResolve({ html: '<div>Old students</div>' });
    panelResolve({ mountUserPanel() { mounts++; } });
    await tick();
    assert.equal(mounts, 0);
    assert.match(f.content.innerHTML, /&lt;ФИО&gt;/);
    cleanup();
});
