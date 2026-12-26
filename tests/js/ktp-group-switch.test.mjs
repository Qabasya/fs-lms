import assert from 'node:assert/strict';
import { test } from 'node:test';
import { FS_LMS_API } from '../../src/js/profile/api.js';
import { renderKTP, selectKtpGroup, refreshKtpCalendar } from '../../src/js/profile/ktp.js';

const tick = () => new Promise(resolve => setImmediate(resolve));

/** Каждый рендер создаёт новые DOM-элементы, как браузер. */
function mount(firstCalendar) {
    const elements = new Map();
    const calls = [];
    let resolveSecond;
    const root = {
        classList: { contains: cls => cls === 'active' },
        set innerHTML(html) {
            this.html = html;
            elements.clear();
            for (const [, id] of html.matchAll(/id="([^"]+)"/g)) {
                elements.set(id, {
                    value: '', disabled: false, listeners: {}, dataset: {}, isConnected: true,
                    setAttribute() {}, removeAttribute() {},
                    querySelector() { return { textContent: '' }; },
                    addEventListener(event, handler) { this.listeners[event] = handler; },
                });
            }
        },
        get innerHTML() { return this.html; },
    };
    globalThis.document = { getElementById: id => elements.get(id) || null, addEventListener() {} };
    globalThis.window = {
        fsProfile: {
            groups: [{ id: 1, name: 'Группа 1' }, { id: 2, name: 'Группа 2' }],
            schedule: { canTeach: false, actions: { getCalendar: 'calendar', publish: 'publish', unpublish: 'unpublish' } },
            courses: { actions: { getCourses: 'courses', assignCourse: 'assign' } },
        },
        location: { href: 'http://localhost/profile/' },
        addEventListener() {},
    };
    FS_LMS_API.request = async (action, nonce, params) => {
        calls.push({ action, params });
        if (action === 'calendar') {
            if (params.group_id === 1) return typeof firstCalendar === 'function' ? firstCalendar() : firstCalendar;
            return new Promise(resolve => { resolveSecond = resolve; });
        }
        if (action === 'courses') return { courses: [{ id: 4, title: 'Курс' }] };
        throw new Error('Устаревший обработчик не должен отправлять мутацию');
    };
    renderKTP(root);
    return { root, calls, elements, resolveSecond: data => resolveSecond(data) };
}

test('при выборе другой группы старая форма назначения удаляется и не может изменить новую группу', async () => {
    const ctx = mount({ assigned: false, themes: [], period: null });
    await tick();
    const select = ctx.elements.get('ktpCourseSel');
    const button = ctx.elements.get('ktpAssignBtn');
    select.value = '4';
    select.listeners.change();
    assert.equal(button.disabled, false);

    selectKtpGroup(2);
    assert.equal(ctx.elements.has('ktpAssignBtn'), false);
    assert.match(ctx.root.innerHTML, /Группа 2/);
    await button.listeners.click();
    assert.equal(ctx.calls.some(call => call.action === 'assign'), false);
    ctx.resolveSecond({ assigned: false, themes: [], period: null });
    await tick();
    assert.match(ctx.root.innerHTML, /Группа 2/);
    assert.ok(ctx.elements.has('ktpAssignBtn'));
});

test('при возврате к открытой КТП загружается актуальное состояние группы', async () => {
    let calendar = { assigned: false, themes: [], period: null };
    const ctx = mount(() => calendar);
    await tick();
    assert.ok(ctx.elements.has('ktpAssignBtn'));
    calendar = { assigned: true, themes: [], period: null, can_teach: false, locked: true };
    await refreshKtpCalendar();
    assert.equal(ctx.calls.filter(call => call.action === 'calendar').length, 2);
    assert.equal(ctx.elements.has('ktpAssignBtn'), false);
    assert.match(ctx.root.innerHTML, /Снять публикацию/);
});

test('при переключении группы старую кнопку публикации нельзя запустить', async () => {
    const ctx = mount({ assigned: true, themes: [], period: null, can_teach: false });
    await tick();
    const button = ctx.elements.get('ktpPublication');
    assert.ok(button);
    selectKtpGroup(2);
    assert.equal(ctx.elements.has('ktpPublication'), false);
    await button.onclick();
    assert.equal(ctx.calls.some(call => call.action === 'publish'), false);
    ctx.resolveSecond({ assigned: false, themes: [], period: null });
    await tick();
});
