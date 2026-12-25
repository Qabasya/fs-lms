import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installCtxMenu } from './ctx-menu-stub.mjs';

class Element {
    constructor(dataset = {}) { this.dataset = dataset; this.listeners = {}; this.value = ''; }
    addEventListener(type, cb) { this.listeners[type] = cb; }
    fire(type) { this.listeners[type]?.({currentTarget: this, target: this}); }
    getBoundingClientRect() { return {left: 10, right: 210, top: 10, bottom: 40, width: 200}; }
}
class Root {
    set innerHTML(html) {
        this.html = html;
        this.tabs = [...html.matchAll(/data-tab="([^"]+)"/g)].map(m => new Element({tab: m[1]}));
        this.filters = [...html.matchAll(/data-filter="([^"]+)"/g)].map(m => new Element({filter: m[1]}));
        this.group = html.includes('id="actGroupBtn"') ? new Element() : null;
        this.lesson = html.includes('id="actLesson"') ? new Element() : null;
        this.more = html.includes('data-act="more"') ? new Element() : null;
    }
    get innerHTML() { return this.html || ''; }
    querySelectorAll(selector) { return selector === '[data-tab]' ? this.tabs : selector === '[data-filter]' ? this.filters : []; }
    querySelector(selector) { return {'#actGroupBtn': this.group, '#actLesson': this.lesson, '[data-act="more"]': this.more}[selector] || null; }
}
const groups = [{id: 1, name: 'Группа А', subject: 'Информатика'}, {id: 2, name: 'Группа Б', subject: 'Математика'}];
globalThis.window = { fsProfile: {groups, roster: {nonce: 'n', actions: {getRoster: 'roster'}}, activity: {
    events: {nonce: 'n', actions: {getEvents: 'events'}},
    program: {nonce: 'n', actions: {getProgram: 'program'}},
    attempts: {nonce: 'n', actions: {getAttempts: 'attempts'}},
}}};
const menu = installCtxMenu();
const {renderGroups, setGroupsGroup} = await import('../../src/js/profile/groups.js');
const {renderActivity, refreshActivityIfChanged} = await import('../../src/js/profile/activity.js');
const {clearApiCache} = await import('../../src/js/profile/api.js');
let pending = [];
function reset() {
    clearApiCache();
    pending = [];
    window.FS_LMS_API.request = (action, nonce, params) => new Promise((resolve, reject) => pending.push({action, params, resolve, reject}));
}
const settle = () => new Promise(resolve => setImmediate(resolve));
const roster = name => ({students: [{person_id: 1, name, individual: []}]});
const feed = (detail, total = 1, page = 1) => ({events: [{action: 'event', detail, actor: 'Сотрудник', created_at: '2026-01-01 10:00:00'}], total, page});
const chooseGroup = (root, id) => { root.group.fire('click'); menu.pick(String(id)); };
const chooseTab = (root, tab) => root.tabs.find(el => el.dataset.tab === tab).fire('click');
const report = title => ({steps: [{task_title: title, solved: 0, total: 0, students: []}], works: [], exams: []});

test('ростер запрашивает сразу выбранную группу, не дублирует её и игнорирует старый ответ или ошибку', async () => {
    reset();
    const root = new Root();
    setGroupsGroup(2);
    renderGroups(root);
    setGroupsGroup(2);
    assert.deepEqual(pending.map(r => r.params.group_id), [2]);
    setGroupsGroup(1);
    pending[1].resolve(roster('Новый ученик'));
    await settle();
    assert.match(root.innerHTML, /Новый ученик/);
    pending[0].resolve(roster('Чужой ученик'));
    await settle();
    assert.doesNotMatch(root.innerHTML, /Чужой ученик/);
    setGroupsGroup(2);
    setGroupsGroup(1);
    pending[3].resolve(roster('Актуальный ученик'));
    await settle();
    pending[2].reject(new Error('Ошибка чужой группы'));
    await settle();
    assert.match(root.innerHTML, /Актуальный ученик/);
    assert.doesNotMatch(root.innerHTML, /Ошибка чужой группы/);
});

test('лента активности игнорирует поздние ответы группы и страницы при смене вкладки', async () => {
    reset();
    const root = new Root();
    renderActivity(root);
    chooseGroup(root, 2);
    pending[1].resolve(feed('Новая лента', 2));
    await settle();
    pending[0].reject(new Error('Ошибка группы А'));
    await settle();
    assert.match(root.innerHTML, /Новая лента/);
    assert.doesNotMatch(root.innerHTML, /Ошибка группы А/);
    root.more.fire('click');
    root.more.fire('click');
    assert.equal(pending.length, 3);
    chooseTab(root, 'course');
    pending[3].resolve(feed('Действия новой вкладки'));
    await settle();
    pending[2].resolve(feed('Старая страница', 2, 2));
    await settle();
    assert.match(root.innerHTML, /Действия новой вкладки/);
    assert.doesNotMatch(root.innerHTML, /Старая страница/);
});

test('активность читает компактную программу, отбрасывает старую группу и позволяет менять занятие во время загрузки', async () => {
    reset();
    const root = new Root();
    renderActivity(root);
    pending[0].resolve(feed('Лента'));
    await settle();
    chooseTab(root, 'attempts');
    assert.deepEqual(pending[1].params, {group_id: 1, compact: 1});
    chooseGroup(root, 2);
    pending[1].resolve([{row: {id: 11}, topic: 'Старая тема'}]);
    await settle();
    assert.equal(pending.length, 3, 'не запрашиваем попытки старой группы');
    pending[2].resolve([{row: {id: 21}, topic: 'Тема 21'}, {row: {id: 22}, topic: 'Тема 22'}]);
    await settle();
    assert.deepEqual(pending[3].params, {group_lesson_id: 21});
    root.lesson.value = '22';
    root.lesson.fire('change');
    pending[4].resolve(report('Актуальные решения'));
    await settle();
    pending[3].reject(new Error('Ошибка предыдущего занятия'));
    await settle();
    assert.match(root.innerHTML, /Актуальные решения/);
    assert.doesNotMatch(root.innerHTML, /Ошибка предыдущего занятия|Старая тема/);
});

test('возврат в активность после мутации не использует старую ленту из памяти', async () => {
    reset();
    const root = new Root();
    renderActivity(root);
    pending[0].resolve(feed('До сохранения'));
    await settle();
    refreshActivityIfChanged();
    assert.equal(pending.length, 1);
    clearApiCache();
    refreshActivityIfChanged();
    assert.equal(pending.length, 2);
    pending[1].resolve(feed('После сохранения'));
    await settle();
    assert.match(root.innerHTML, /После сохранения/);
    assert.doesNotMatch(root.innerHTML, /До сохранения/);
});
