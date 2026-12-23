import assert from 'node:assert/strict';
import test from 'node:test';
import { FS_LMS_API } from '../../src/js/profile/api.js';
import { renderManageHome, moduleCard } from '../../src/js/profile/manage/home.js';

const tick = () => new Promise(resolve => setImmediate(resolve));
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

test('карточка модуля экранирует текст, константа и отсутствие права блокируют переключатель', () => {
    const module = { id: 'm', title: '<Модуль>', description: '"Текст"', enabled: true, const_locked: true, const_key: 'LOCKED' };
    assert.match(moduleCard(module, true), /aria-label="&lt;Модуль&gt;" data-toggle-action="module" checked disabled/);
    assert.match(moduleCard(module, true), /LOCKED/);
    assert.doesNotMatch(moduleCard(module, true), /Включ[её]н|Выключ[её]н|st-val|Сохранено/);
    assert.match(moduleCard({ ...module, const_locked: false }, false), /checked disabled/);
    assert.doesNotMatch(moduleCard({ ...module, const_locked: false }, true), /disabled/);
});

test('консоль блокирует повторную запись, откатывает ошибку и принимает подтверждённое состояние', async t => {
    const original = [globalThis.window, globalThis.document, FS_LMS_API.request];
    t.after(() => { [globalThis.window, globalThis.document, FS_LMS_API.request] = original; });
    globalThis.window = surface();
    globalThis.document = { activeElement: {}, body: {} };
    const root = surface();
    const status = {};
    const card = { ...surface({ '[data-module-status]': status }), dataset: { controlId: 'test' } };
    const input = { checked: true, disabled: false, matches: () => true, closest: () => card };
    const requests = [];
    let finish, fail;
    FS_LMS_API.request = async (action, nonce, payload) => {
        if (action === 'read') return { modules: [{ id: 'test', title: 'Тест', enabled: false }], edit: { nonce: 'write-nonce', actions: { toggle: 'write' } } };
        requests.push({ nonce, payload });
        return new Promise((resolve, reject) => { finish = resolve; fail = reject; });
    };
    const dispose = renderManageHome(root, { nonce: 'read-nonce', actions: { getModules: 'read' } });
    await tick();
    assert.match(root.innerHTML, /Тест/);
    const change = root.handlers.get('change');
    const pending = change({ target: input });
    await change({ target: input });
    assert.equal(requests.length, 1);
    assert.equal(dispose.canLeave(), false);
    assert.equal(input.disabled, true);
    fail(new Error('Отказ'));
    await pending;
    assert.equal(input.checked, false);
    assert.equal(status.textContent, 'Отказ');
    input.checked = true;
    const saved = change({ target: input });
    finish({ enabled: true });
    await saved;
    assert.equal(input.checked, true);
    assert.equal(status.textContent, '');
    assert.equal(dispose.canLeave(), true);
    dispose();
    assert.equal(root.handlers.size, 0);
});
