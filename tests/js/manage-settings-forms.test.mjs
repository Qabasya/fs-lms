import assert from 'node:assert/strict';
import test from 'node:test';
import { FS_LMS_API } from '../../src/js/profile/api.js';
import { renderManageImport } from '../../src/js/profile/manage/import.js';
import { renderManageRoles, staffSubjectMode, staffSubjectsHtml } from '../../src/js/profile/manage/roles.js';
import { guardSettingsForm } from '../../src/js/profile/manage/form-navigation.js';

const url = new URL('https://lms.test/profile/?zone=manage&screen=manage-settings');
const flush = () => new Promise(resolve => setImmediate(resolve));

function surface(nodes = {}) {
    const handlers = new Map();
    return {
        handlers, innerHTML: '',
        addEventListener(event, callback) { handlers.set(event, callback); },
        removeEventListener(event) { handlers.delete(event); },
        setAttribute(name, value) { this[name] = value; },
        removeAttribute(name) { delete this[name]; },
        querySelector(selector) { return nodes[selector]; },
        replaceChildren() { this.innerHTML = ''; },
    };
}

test('роли блокируют повторную запись и возвращают подтверждённое значение при отказе', async t => {
    const previousWindow = globalThis.window;
    const previousDocument = globalThis.document;
    const previousRequest = FS_LMS_API.request;
    t.after(() => {
        globalThis.window = previousWindow;
        globalThis.document = previousDocument;
        FS_LMS_API.request = previousRequest;
    });
    globalThis.window = surface();
    globalThis.document = { activeElement: {}, body: {} };
    const root = surface();
    const status = {};
    const row = { ...surface({ '[data-staff-status]': status }), dataset: { staffId: '4' }, querySelectorAll: () => [input] };
    const input = { checked: true, disabled: false, value: 'lms_teacher', matches: () => true, closest: () => row };
    let reject;
    const writes = [];
    FS_LMS_API.request = async (action, nonce, payload) => {
        if (action === 'read') return {
            assignable: { lms_teacher: 'Преподаватель' },
            rows: [{ id: 4, name: '<Имя>', email: 'teacher@example.test', roles: [], locked: false, subject_access: 'none', subjects: null }],
            subjects: [{ key: 'math', name: 'Математика' }],
            edit: { nonce: 'write-nonce', actions: { save: 'write' } },
        };
        writes.push({ nonce, payload });
        return new Promise((_resolve, fail) => { reject = fail; });
    };
    const dispose = renderManageRoles(root, { nonce: 'read-nonce', actions: { getRoles: 'read' } }, url);
    await flush();
    assert.match(root.innerHTML, /&lt;Имя&gt;/);
    const change = root.handlers.get('change');
    const pending = change({ target: input });
    await change({ target: input });
    assert.equal(dispose.canLeave(), false);
    assert.equal(input.disabled, true);
    assert.deepEqual(writes, [{ nonce: 'write-nonce', payload: { user_id: '4', roles: ['lms_teacher'] } }]);
    reject(new Error('Роль недоступна'));
    await pending;
    assert.equal(input.checked, false);
    assert.equal(input.disabled, false);
    assert.equal(status.textContent, 'Роль недоступна');
    assert.equal(dispose.canLeave(), true);
    dispose();
    assert.equal(root.handlers.size, 0);
});

test('предметы персонала различают администратора, ненастроенный и пустой доступ', () => {
    const subjects = [{ key: 'math', name: 'Математика' }, { key: 'inf', name: '<Информатика>' }];
    assert.equal(staffSubjectMode(['lms_methodist', 'lms_teacher']), 'edit');
    assert.equal(staffSubjectMode(['lms_office', 'lms_teacher']), 'all');
    assert.equal(staffSubjectMode(['subscriber']), 'none');
    assert.equal(staffSubjectsHtml({ subject_access: 'all', subjects: [] }, subjects), 'Все предметы');
    assert.equal(staffSubjectsHtml({ subject_access: 'edit', subjects: null }, subjects), 'Не настроено');
    assert.equal(staffSubjectsHtml({ subject_access: 'edit', subjects: [] }, subjects), 'Нет предметов');
    assert.equal(staffSubjectsHtml({ subject_access: 'edit', subjects: ['inf'] }, subjects), '&lt;Информатика&gt;');
});

test('выход из настроек ролей отменяет чтение и игнорирует запоздалый ответ', async t => {
    const previousWindow = globalThis.window;
    const previousRequest = FS_LMS_API.request;
    t.after(() => {
        globalThis.window = previousWindow;
        FS_LMS_API.request = previousRequest;
    });
    globalThis.window = surface();
    const root = surface();
    let request, resolve;
    FS_LMS_API.request = (action, nonce, params, signal) => {
        request = signal;
        return new Promise(done => { resolve = done; });
    };
    const dispose = renderManageRoles(root, { nonce: 'read-nonce', actions: { getRoles: 'read' } }, url);
    assert.equal(request.aborted, false);
    dispose();
    assert.equal(request.aborted, true);
    resolve({});
    await flush();
    assert.equal(root.innerHTML, '');
    assert.equal(root.handlers.size, 0);
});

test('проверка CSV отправляет файл и dry_run без отправки писем, возвращая отчёт в форму', async t => {
    const previousWindow = globalThis.window;
    const previousRequest = FS_LMS_API.request;
    t.after(() => {
        globalThis.window = previousWindow;
        FS_LMS_API.request = previousRequest;
    });
    globalThis.window = surface();
    const status = {};
    const fields = {};
    const panel = { focus() { this.focused = true; }, hidden: true };
    const root = surface({ '[data-csv-status]': status, '[data-csv-fields]': fields, '[data-csv-report]': panel });
    const requests = [];
    FS_LMS_API.request = async (action, nonce, payload) => {
        requests.push({ action, nonce, payload });
        if (action === 'get') return {
            subjects: [{ key: 'math', name: 'Математика' }], periods: [{ key: 'p1', name: '2026' }],
            modes: { archive: 'Архив', enrolled: 'Зачисление' },
            edit: { nonce: 'run-nonce', actions: { run: 'run' } },
        };
        return { dry_run: true, created: 1, skipped: 0, errors: { 3: '<Ошибка>' } };
    };
    const dispose = renderManageImport(root, { nonce: 'get-nonce', actions: { getImport: 'get' } }, url);
    await flush();
    const selected = (value, textContent) => ({ value, selectedOptions: [{ textContent }] });
    const file = new Blob(['a;b'], { type: 'text/csv' });
    const form = Object.assign(surface(), {
        matches: selector => selector === '[data-csv-import]',
        elements: {
            subject_key: selected('math', 'Математика'), period_id: selected('p1', '2026'),
            mode: { value: 'enrolled' }, send_emails: { checked: true }, file: { files: [file], value: 'students.csv' },
        },
    });
    await root.handlers.get('submit')({ target: form, submitter: { value: 'check' }, preventDefault() {} });
    assert.deepEqual(requests[1], { action: 'run', nonce: 'run-nonce',
        payload: { subject_key: 'math', period_id: 'p1', mode: 'enrolled', send_emails: '0', dry_run: '1', file } });
    assert.match(panel.innerHTML, /Строка 3: &lt;Ошибка&gt;/);
    assert.equal(panel.focused, true);
    assert.equal(form.elements.file.value, 'students.csv');
    assert.equal(fields.disabled, false);
    dispose();
});

test('защита черновика предупреждает один раз и освобождает обработчик при уходе', t => {
    const previousWindow = globalThis.window;
    t.after(() => { globalThis.window = previousWindow; });
    const win = surface();
    globalThis.window = win;
    let dirty = true;
    let busy = false;
    let prompts = 0;
    win.confirm = () => { prompts++; return false; };
    const navigation = guardSettingsForm({ dirty: () => dirty, busy: () => busy, message: 'Уйти?' });
    assert.equal(navigation.canLeave(), false);
    busy = true;
    assert.equal(navigation.canLeave(), false);
    assert.equal(prompts, 1);
    const unload = win.handlers.get('beforeunload');
    let prevented = false;
    unload({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    dirty = busy = false;
    assert.equal(navigation.canLeave(), true);
    navigation.dispose();
    assert.equal(win.handlers.size, 0);
});
