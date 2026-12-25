import assert from 'node:assert/strict';
import test from 'node:test';
import { errorLogHtml, journalHtml, renderManageLogs } from '../../src/js/profile/manage/logs.js';
import { FS_LMS_API } from '../../src/js/profile/api.js';
import { manageLogsLocation, zoneUrl } from '../../src/js/profile/zone-navigation.js';

const data = {
    filters: {}, page: 1, perPage: 50, total: 51, orderby: 'id', order: 'desc',
    codes: [], tabs: [{ id: 'tab-9', label: 'Ошибки' }, { id: 'attention', label: 'Требует внимания', href: '/wp-admin/admin.php?page=fs_lms_logs&tab=attention' }],
    rows: [{ id: 1, ref: 'ABC', date: 'Сегодня', userId: 7, user: '<U>', code: 'ERR', codeLabel: '<code>', source: 'client', message: '<script>', path: '/profile/', ip: '192.0.2.1', details: [{ key: '<key>', value: '<value>' }] }],
};

test('journal uses shared table, widths, accessible sorting and escapes log payload', () => {
    const html = errorLogHtml(data);
    assert.match(html, /aria-sort="descending"/);
    assert.match(html, /class="tw-15"/);
    assert.match(html, /&lt;script&gt;/);
    assert.match(html, /&lt;script&gt; <button type="button" class="fs-log-user" data-log-detail="1"/);
    assert.doesNotMatch(html, /<value>/);
    assert.match(html, /data-log-page="2"/);
    assert.doesNotMatch(html, /<script>/);
    assert.doesNotMatch(html, /data-log-export/);
    assert.match(errorLogHtml(data, true), /data-log-export/);
});

test('journal links preserve only journal filters and pagination', () => {
    const url = zoneUrl('https://example.test/profile/?course=1', 'manage', 'manage-logs', { code: 'ERR', paged: 2, irrelevant: 'x' });
    assert.deepEqual(manageLogsLocation(url), { code: 'ERR', paged: '2' });
    assert.equal(url.searchParams.has('course'), false);
});

test('journal loads through the configured API, ignores stale responses and cleans up', async t => {
    const old = FS_LMS_API.request;
    t.after(() => { FS_LMS_API.request = old; });
    const requests = [];
    FS_LMS_API.request = (action, nonce, params) => new Promise(resolve => requests.push({ action, nonce, params, resolve }));
    const surface = () => ({ innerHTML: '', setAttribute() {}, removeAttribute() {} });
    const nav = surface();
    const content = surface();
    const handlers = new Map();
    const root = { ...surface(), querySelector: name => name === '[data-log-tabs]' ? nav : content,
        addEventListener: (event, callback) => handlers.set(event, callback), removeEventListener: event => handlers.delete(event) };
    const cleanup = renderManageLogs(root, { nonce: 'read', actions: { getErrors: 'get' }, export: {} }, new URL('https://example.test/profile/?code=OLD'));
    cleanup.route(new URL('https://example.test/profile/?code=NEW'));
    assert.equal(requests.length, 2);
    assert.deepEqual(requests[1].params, { code: 'NEW' });
    requests[1].resolve(data);
    await new Promise(resolve => setImmediate(resolve));
    assert.match(content.innerHTML, /ABC/);
    assert.match(nav.innerHTML, /tab=attention/);
    requests[0].resolve({ ...data, rows: [] });
    await new Promise(resolve => setImmediate(resolve));
    assert.match(content.innerHTML, /ABC/);
    cleanup();
    assert.equal(handlers.size, 0);
});

test('new journals use common table, filters and badges without rendering raw HTML', () => {
    const row = { id: 2, date: 'Сегодня', actor: '<U>', person: '<P>', email: '<mail>', status: 'failed', old: '••••••', new: '••••••' };
    const source = { ...data, rows: [row], filters: { person_id: 42 }, options: { person_id: [{ value: '42', label: '<P>' }] } };
    for (const tab of ['tab-2', 'tab-3', 'tab-4', 'tab-5', 'tab-6']) {
        const html = journalHtml(source, tab, true);
        assert.match(html, /data-log-id="2"/);
        assert.match(html, /data-log-export/);
        assert.doesNotMatch(html, /<P>|<U>|<mail>/);
    }
    assert.match(journalHtml(source, 'tab-6'), /stc-no/);
    assert.match(journalHtml(source, 'tab-4'), /••••••/);
});
test('new journal loads only its endpoint and renders native tabs as profile links', async t => {
    const old = FS_LMS_API.request;
    t.after(() => { FS_LMS_API.request = old; });
    const requests = [];
    FS_LMS_API.request = async (action, nonce, params) => {
        requests.push({ action, params });
        return { ...data, tabs: [...data.tabs, { id: 'tab-4', native: true, label: 'Изменения данных' }, { id: 'tab-6', native: true, label: 'Письма' }], rows: [], filters: {}, options: {} };
    };
    const surface = () => ({ innerHTML: '', setAttribute() {}, removeAttribute() {} });
    const nav = surface();
    const content = surface();
    const root = { ...surface(), querySelector: name => name === '[data-log-tabs]' ? nav : content, addEventListener() {}, removeEventListener() {} };
    const cleanup = renderManageLogs(root, { nonce: 'read', actions: { getErrors: 'errors', getLog: 'get' } }, new URL('https://example.test/profile/?tab=tab-6&status=failed'));
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(requests, [{ action: 'get', params: { tab: 'tab-6', status: 'failed' } }]);
    assert.match(nav.innerHTML, /data-log-tab="tab-4"/);
    assert.match(nav.innerHTML, /aria-current="page">Письма/);
    assert.match(nav.innerHTML, /tab=attention/);
    assert.match(content.innerHTML, /Письма/);
    cleanup();
});

test('audit and auth tables expose safe details and render unlock only with permission', () => {
    const source = { ...data, rows: [{ id: 2, actor: '<actor>', entity: '<entity>', entityId: 7, note: '<note>', reason: '<reason>', details: ['<line>'], ua: '<agent>', result: 'failure', resultLabel: '<result>' }], options: {}, filters: {} };
    assert.match(journalHtml(source, 'tab-0'), /&lt;entity&gt;/);
    assert.match(journalHtml(source, 'tab-1'), /&lt;note&gt;/);
    const auth = journalHtml(source, 'tab-8', false, true);
    assert.match(auth, /&lt;reason&gt; <button type="button" class="fs-log-user" data-log-detail="2"/);
    assert.doesNotMatch(auth, /<details>|<line>|<agent>|&lt;line&gt;|&lt;agent&gt;/);
    assert.match(journalHtml({ ...source, rows: [{ id: 3, details: [], ua: 'Browser' }] }, 'tab-8'), /data-log-detail="3"/);
    assert.doesNotMatch(journalHtml({ ...source, rows: [{ id: 4, details: [], ua: '' }] }, 'tab-8'), /data-log-detail/);
    assert.match(auth, /data-log-unlock-submit/);
    assert.doesNotMatch(auth, /data-log-export/);
    assert.doesNotMatch(journalHtml(source, 'tab-8'), /data-log-unlock-submit/);
    assert.doesNotMatch(journalHtml(source, 'tab-1', false, true), /data-log-unlock-submit/);
});

test('auth details open the shared drawer as plain text with reason and user-agent', async t => {
    const old = FS_LMS_API.request;
    t.after(() => { FS_LMS_API.request = old; });
    FS_LMS_API.request = async () => ({ ...data, rows: [{ id: 5, reason: '<reason>', details: ['<line>', 'Another detail'], ua: '<browser>' }], filters: {}, options: {}, tabs: [{ id: 'tab-8', native: true, label: 'Аутентификация' }] });
    const surface = () => ({ innerHTML: '', setAttribute() {}, removeAttribute() {} });
    const nav = surface();
    const content = surface();
    const title = {};
    const message = {};
    const dialog = { open: false, querySelector: name => name === '#fs-log-report-title' ? title : message, showModal() { this.open = true; }, close() { this.open = false; } };
    const handlers = new Map();
    const root = { ...surface(), querySelector: name => ({ '[data-log-tabs]': nav, '[data-log-content]': content, '[data-log-report-dialog]': dialog })[name],
        addEventListener: (event, callback) => handlers.set(event, callback), removeEventListener: event => handlers.delete(event) };
    const cleanup = renderManageLogs(root, { nonce: 'read', actions: { getLog: 'get' } }, new URL('https://example.test/profile/?tab=tab-8'));
    await new Promise(resolve => setImmediate(resolve));
    const button = { dataset: { logDetail: '5' }, hasAttribute: () => false };
    await handlers.get('click')({ target: { closest: selector => selector === 'button' ? button : null } });
    assert.equal(dialog.open, true);
    assert.equal(title.textContent, 'Аутентификация — подробности');
    assert.equal(message.textContent, '<reason>\n\n<line>\n\nAnother detail\n\nUser-Agent: <browser>');
    cleanup();
    assert.equal(dialog.open, false);
});

test('unlock IP uses separate authorized action and blocks repeat submit', async t => {
    const old = FS_LMS_API.request;
    t.after(() => { FS_LMS_API.request = old; });
    const requests = [];
    let finish;
    FS_LMS_API.request = (action, nonce, params) => {
        requests.push({ action, nonce, params });
        if (action === 'unlock') return new Promise(resolve => { finish = resolve; });
        return Promise.resolve({ ...data, rows: [], filters: {}, options: {}, tabs: [{ id: 'tab-8', native: true, label: 'Аутентификация' }] });
    };
    const surface = () => ({ innerHTML: '', setAttribute() {}, removeAttribute() {} });
    const nav = surface();
    const content = surface();
    const handlers = new Map();
    const root = { ...surface(), querySelector: name => name === '[data-log-tabs]' ? nav : content,
        addEventListener: (event, callback) => handlers.set(event, callback), removeEventListener: event => handlers.delete(event) };
    const cleanup = renderManageLogs(root, { nonce: 'read', actions: { getLog: 'get' }, security: { nonce: 'write', actions: { unlockIp: 'unlock' } } }, new URL('https://example.test/profile/?tab=tab-8'));
    await new Promise(resolve => setImmediate(resolve));
    const button = { disabled: false };
    const status = {};
    const form = { querySelector: name => ({ '[name="ip"]': { value: ' 192.0.2.1 ' }, '[data-log-unlock-submit]': button, '[data-log-unlock-status]': status })[name] };
    const event = { target: { closest: selector => selector === '[data-log-unlock]' ? form : null }, preventDefault() {} };
    const pending = handlers.get('submit')(event);
    await handlers.get('submit')(event);
    assert.equal(requests.length, 2);
    assert.deepEqual(requests[1], { action: 'unlock', nonce: 'write', params: { ip: '192.0.2.1' } });
    assert.equal(button.disabled, true);
    finish({ message: 'Блокировка IP снята' });
    await pending;
    assert.equal(status.textContent, 'Блокировка IP снята');
    assert.equal(button.disabled, false);
    cleanup();
});

test('remaining channels use shared pagination and keep unsupported export hidden', () => {
    const source = { ...data, rows: [{ id: 2, title: '<title>', url: 'javascript:alert(1)', details: ['<line>'], description: '<description>' }], options: {}, filters: {} };
    for (const tab of ['tab-10', 'tab-11', 'attention']) {
        const html = journalHtml(source, tab, true);
        assert.match(html, /fs-log-summary/);
        assert.match(html, /fs-log-pagination/);
        assert.doesNotMatch(html, /data-log-export/);
        assert.doesNotMatch(html, /<title>|<line>|<description>|href="javascript:/);
    }
    assert.match(journalHtml(source, 'tab-10'), /data-log-report="2"/);
    assert.doesNotMatch(journalHtml(source, 'attention'), /data-log-sort/);
    const auth = journalHtml(source, 'tab-8', false, true);
    assert.match(auth, /<form[^>]*data-log-unlock>[\s\S]*fs-log-unlock-hint[\s\S]*?<\/form>/);
});

test('report opens plain text in the native dialog and closes it on leave', async t => {
    const old = FS_LMS_API.request;
    t.after(() => { FS_LMS_API.request = old; });
    FS_LMS_API.request = async () => ({ ...data, rows: [{ id: 5, title: 'Отчёт', url: '', message: '<script>\ntext' }], filters: {}, options: {}, tabs: [{ id: 'tab-10', native: true, label: 'Найденные ошибки' }] });
    const surface = () => ({ innerHTML: '', setAttribute() {}, removeAttribute() {} });
    const nav = surface();
    const content = surface();
    const message = {};
    const dialog = { open: false, querySelector: () => message, showModal() { this.open = true; }, close() { this.open = false; } };
    const handlers = new Map();
    const root = { ...surface(), querySelector: name => ({ '[data-log-tabs]': nav, '[data-log-content]': content, '[data-log-report-dialog]': dialog })[name],
        addEventListener: (event, callback) => handlers.set(event, callback), removeEventListener: event => handlers.delete(event) };
    const cleanup = renderManageLogs(root, { nonce: 'read', actions: { getLog: 'get' } }, new URL('https://example.test/profile/?tab=tab-10'));
    await new Promise(resolve => setImmediate(resolve));
    const button = { dataset: { logReport: '5' }, hasAttribute: () => false };
    await handlers.get('click')({ target: { closest: selector => selector === 'button' ? button : null } });
    assert.equal(dialog.open, true);
    assert.equal(message.textContent, '<script>\ntext');
    cleanup();
    assert.equal(dialog.open, false);
});

test('paging and sorting reuse only the active journal dictionary, reentry reloads it', async t => {
    const old = FS_LMS_API.request;
    t.after(() => { FS_LMS_API.request = old; });
    const calls = [];
    FS_LMS_API.request = (action, nonce, params) => new Promise(resolve => calls.push({ action, params, resolve }));
    const surface = () => ({ innerHTML: '', setAttribute() {}, removeAttribute() {} });
    const nav = surface();
    const content = surface();
    const root = { ...surface(), querySelector: name => name === '[data-log-tabs]' ? nav : content, addEventListener() {}, removeEventListener() {} };
    const cleanup = renderManageLogs(root, { nonce: 'read', actions: { getErrors: 'errors', getLog: 'get' } }, new URL('https://example.test/profile/?tab=tab-9'));
    const flush = () => new Promise(resolve => setImmediate(resolve));
    calls[0].resolve({ ...data, codes: [{ value: 'ERR', label: 'Error dictionary' }] });
    await flush();
    cleanup.route(new URL('https://example.test/profile/?tab=tab-9&paged=2'));
    assert.deepEqual(calls[1].params, { tab: 'tab-9', paged: '2', skip_options: 1 });
    calls[1].resolve({ ...data, page: 2, codes: null, rows: [] });
    await flush();
    assert.match(content.innerHTML, /Error dictionary/);
    assert.doesNotMatch(content.innerHTML, /ABC/);
    cleanup.route(new URL('https://example.test/profile/?tab=tab-9&orderby=created_at'));
    assert.equal(calls[2].params.skip_options, 1);
    cleanup.route(new URL('https://example.test/profile/?tab=tab-8'));
    assert.equal(calls[3].params.skip_options, undefined);
    calls[3].resolve({ ...data, options: { reason: [{ value: 'X', label: 'Auth dictionary' }] }, rows: [] });
    await flush();
    calls[2].resolve({ ...data, codes: [{ value: 'OLD', label: 'Stale dictionary' }] });
    await flush();
    assert.match(content.innerHTML, /Auth dictionary/);
    cleanup.route(new URL('https://example.test/profile/?tab=tab-9'));
    assert.equal(calls[4].params.skip_options, undefined);
    calls[4].resolve({ ...data, codes: [] });
    await flush();
    assert.doesNotMatch(content.innerHTML, /Stale dictionary|Auth dictionary/);
    cleanup();
});
