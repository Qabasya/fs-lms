import assert from 'node:assert/strict';
import test from 'node:test';

import { FS_LMS_API } from '../../src/js/profile/api.js';
import { renderExamPlan } from '../../src/js/profile/exams/exam-plan.js';
import { setCurrentSubject } from '../../src/js/profile/exams/exam-common.js';
import { renderSubstitutions } from '../../src/js/profile/substitutions.js';
import { installCtxMenu } from './ctx-menu-stub.mjs';

const tick = () => new Promise(resolve => setImmediate(resolve));

function node() {
    const listeners = new Map();
    const attributes = new Map();
    return {
        isConnected: true,
        addEventListener(type, handler) { listeners.set(type, handler); },
        setAttribute(name, value) { attributes.set(name, value); },
        getAttribute(name) { return attributes.get(name) ?? null; },
        removeAttribute(name) { attributes.delete(name); },
        getBoundingClientRect: () => ({ left: 10, top: 10, right: 210, bottom: 40, width: 200 }),
        querySelectorAll: () => [],
        fire(type) { return listeners.get(type)?.({ preventDefault() {}, currentTarget: this }); },
    };
}

function fixture() {
    const menu = installCtxMenu();
    const getMenuNode = document.getElementById;
    const elements = new Map();
    let markup = '';
    const root = {
        ...node(),
        get innerHTML() { return markup; },
        set innerHTML(html) {
            markup = html;
            elements.forEach(el => { el.isConnected = false; });
            elements.clear();
            for (const [, id] of html.matchAll(/\bid="([^"]+)"/g)) elements.set(`#${id}`, node());
            for (const key of ['data-plan-retry', 'data-subs-retry']) {
                if (html.includes(key)) elements.set(`[${key}]`, node());
            }
            if (html.includes('data-form="sub"')) {
                const controls = {
                    '[name="substitute_teacher_id"]': { value: '12' }, '[name="room_id"]': { value: '3' },
                    '[name="valid_from"]': { value: '2999-01-01' }, '[name="valid_to"]': { value: '2999-01-10' },
                    '[name="reason"]': { value: '' }, '.subs-error': { hidden: true },
                    '[data-act="clear-room"]': node(),
                };
                const form = {
                    ...node(),
                    querySelector: key => controls[key],
                    querySelectorAll: () => [controls['[data-act="clear-room"]']],
                };
                elements.set('[data-form="sub"]', form);
            }
        },
        querySelector: sel => elements.get(sel) || null,
    };
    document.getElementById = id => elements.get(`#${id}`) || getMenuNode(id);
    const requests = [];
    FS_LMS_API.request = (action, nonce, data) => new Promise((resolve, reject) => requests.push({ action, data, resolve, reject }));
    return { root, menu, requests };
}

test('экзамены: смена предмета во время чтения, повтор после ошибки и поздний ответ', async () => {
    const { root, menu, requests } = fixture();
    window.fsProfile = { exams: {
        subjects: [{ key: 'math', name: 'Математика' }, { key: 'physics', name: 'Физика' }],
        actions: { getPlan: 'plan' },
    } };
    setCurrentSubject('math');
    renderExamPlan(root);
    assert.equal(root.getAttribute('aria-busy'), 'true');
    document.getElementById('examPlanSubjectBtn').onclick();
    menu.pick('physics');
    assert.deepEqual(requests.map(r => r.data.subject_key), ['math', 'physics']);
    requests[1].reject(new Error('Нет соединения'));
    await tick();
    assert.match(root.innerHTML, /Нет соединения/);
    assert.equal(root.getAttribute('aria-busy'), null);
    root.querySelector('[data-plan-retry]').fire('click');
    assert.equal(requests[2].data.subject_key, 'physics');
    requests[2].resolve({ variants: [{ id: 1 }], rooms: [{ id: 1 }], events: [] });
    await tick();
    assert.match(root.innerHTML, /Проведений пока нет/);
    requests[0].reject(new Error('Устаревшая ошибка'));
    await tick();
    assert.match(root.innerHTML, /Проведений пока нет/);
    assert.doesNotMatch(root.innerHTML, /Устаревшая ошибка/);
});

test('замены: повтор загрузки и запись преподавателя и кабинета в одну группу при смене списка', async () => {
    const { root, menu, requests } = fixture();
    window.fsProfile = {
        groups: [{ id: 1, name: 'Первая' }, { id: 2, name: 'Вторая' }],
        substitutions: { actions: { getData: 'data', getGroupSubs: 'group', assign: 'assign', setRoom: 'room' } },
    };
    const data = { substitutions: [], group_teacher: { id: 11, name: 'Текущий' }, teachers: [{ id: 12, name: 'Другой' }], rooms: [] };
    renderSubstitutions(root);
    requests[0].reject(new Error('Нет соединения'));
    await tick();
    root.querySelector('[data-subs-retry]').fire('click');
    requests[1].resolve(data);
    await tick();
    const form = root.querySelector('[data-form="sub"]');
    form.fire('submit');
    form.fire('submit');
    form.querySelector('[data-act="clear-room"]').fire('click');
    assert.equal(requests.length, 3);
    assert.equal(form.getAttribute('aria-busy'), 'true');
    root.querySelector('#subsGroupBtn').fire('click');
    menu.pick('2');
    assert.equal(requests[3].data.group_id, 2);
    requests[3].resolve({ ...data, group_teacher: { id: 13, name: 'Вторая группа' } });
    requests[2].resolve({});
    await tick();
    assert.equal(requests[4].action, 'room');
    assert.equal(requests[4].data.group_id, 1);
    requests[4].resolve({ applied: 1 });
    await tick();
    assert.equal(requests.length, 5);
    assert.match(root.innerHTML, /Вторая группа/);
});
