import assert from 'node:assert/strict';
import { test } from 'node:test';

const groups = [{id: 1, name: "Первая"}, {id: 2, name: "Вторая"}];
const requests = [];
globalThis.window = {
    location: {href: 'https://example.test/profile/?screen=journal'},
    history: {state: null, replaceState() {}},
    fsProfile: { groups, journal: {actions: {getJournal: 'journal'}}, dashboard: {actions: {getDashboard: 'dashboard'}} },
    FS_LMS_API: { request: () => { throw new Error('unexpected request'); } },
};

const { renderJournal, setJournalGroup } = await import('../../src/js/profile/journal.js');
const tick = () => new Promise(setImmediate);
const grid = { addEventListener() {}, querySelector() { return null; } };
const surface = () => ({ innerHTML: '', querySelector(selector) { return selector === '.jgrid' || selector === '#jScroll' ? grid : null; }, querySelectorAll() { return []; } });
const payload = id => ({ group_id: id, students: [{ person_id: 17, name: 'Ученик' }], lessons: [{ group_lesson_id: id, date: '2000-10-01', topic: `Группа ${id}` }], attendance: {} });

test('журнал получает автовыбор и данные одним запросом, явная ссылка имеет приоритет', async () => {
    let selected = 2;
    window.FS_LMS_API.request = async (action, nonce, params) => {
        requests.push({ action, params });
        return payload(params.auto_select ? selected : params.group_id);
    };
    const view = surface();
    await renderJournal(view);
    await tick();
    assert.deepEqual(requests, [{ action: 'journal', params: { group_id: 1, monthly: 1, auto_select: 1, available_group_ids: [1, 2] } }]);
    assert.match(view.innerHTML, /Группа 2/);
    selected = 1;
    requests.length = 0;
    await renderJournal(view);
    await tick();
    assert.match(view.innerHTML, /Группа 1/);
    window.location.href += '&journal_g=2';
    requests.length = 0;
    await renderJournal(view);
    await tick();
    assert.deepEqual(requests, [{ action: 'journal', params: { group_id: 2, monthly: 1 } }]);
});

test('задержавшийся автовыбор не отменяет ручной выбор группы', async () => {
    window.location.href = 'https://example.test/profile/?screen=journal';
    let resolve;
    window.FS_LMS_API.request = (action, nonce, params) => {
        requests.push({action, params});
        if (params.auto_select) return new Promise(r => { resolve = r; });
        return Promise.resolve(payload(params.group_id));
    };
    requests.length = 0;
    const view = surface();
    await renderJournal(view);
    setJournalGroup(1);
    await tick();
    resolve(payload(2));
    await tick();
    assert.equal(requests.length, 2);
    assert.deepEqual(requests[1].params, { group_id: 1, monthly: 1 });
    assert.match(view.innerHTML, /Группа 1/);
    assert.doesNotMatch(view.innerHTML, /Группа 2/);
});

test('прямой переход из уведомления в момент монтажа не запускает автовыбор', async () => {
    window.location.href = 'https://example.test/profile/?screen=journal';
    requests.length = 0;
    window.FS_LMS_API.request = async (action, nonce, params) => { requests.push({ action, params }); return payload(params.group_id); };
    const pending = renderJournal(surface());
    setJournalGroup(2);
    await pending;
    await tick();
    assert.deepEqual(requests, [{ action: 'journal', params: { group_id: 2, monthly: 1 } }]);
});

test('журнал сортирует по русскому алфавиту и сохраняет отметки учеников', async () => {
    window.location.href = 'https://example.test/profile/?journal_g=1';
    window.FS_LMS_API.request = async () => ({
        students: [
            { person_id: 17, name: 'Яковлев Иван' },
            { person_id: 24, name: 'Ёлкин Иван' },
            { person_id: 31, name: 'Егоров Иван' },
            { person_id: 13, name: 'Яковлев Андрей' },
        ],
        lessons: [{ group_lesson_id: 52, date: '2000-10-01', topic: 'Тема' }],
        attendance: { 52: { 17: true, 31: false } },
    });
    const grid = { addEventListener() {}, querySelector() { return null; } };
    const journalRoot = {
        innerHTML: '',
        querySelector(selector) { return selector === '.jgrid' || selector === '#jScroll' ? grid : null; },
        querySelectorAll() { return []; },
    };

    await renderJournal(journalRoot);
    await new Promise(setImmediate);

    const rowIds = [...journalRoot.innerHTML.matchAll(/<tr data-pid="(\d+)">/g)].map(match => Number(match[1]));
    assert.deepEqual(rowIds, [31, 24, 13, 17]);
    assert.match(journalRoot.innerHTML, /class="gc att absent" data-glid="52" data-pid="31" data-r="0"/);
    assert.match(journalRoot.innerHTML, /class="gc att present" data-glid="52" data-pid="17" data-r="3"/);
});

test('уведомление выбирает нужный месяц, поздний ответ другой группы не перерисовывает журнал', async () => {
    window.location.href = 'https://example.test/profile/?journal_g=1';
    const pending = new Map();
    window.FS_LMS_API.request = (action, nonce, params) => new Promise(resolve => pending.set(params.group_id, resolve));
    const grid = { addEventListener() {}, querySelector() { return null; } };
    const journalRoot = {
        innerHTML: '',
        querySelector(selector) { return selector === '.jgrid' || selector === '#jScroll' ? grid : null; },
        querySelectorAll() { return []; },
    };
    await renderJournal(journalRoot);
    setJournalGroup(2, '2000-10-15');
    pending.get(2)({students: [{person_id: 17, name: 'Ученик'}], lessons: [
        { group_lesson_id: 12, date: '2000-10-01', topic: 'Нужный месяц' },
        { group_lesson_id: 13, date: '2000-11-01', topic: 'Другой месяц' },
    ], attendance: {}});
    await new Promise(setImmediate);
    pending.get(1)({students: [{person_id: 17, name: 'Ученик'}], lessons: [
        { group_lesson_id: 11, date: '2000-10-01', topic: 'Чужая группа' },
    ], attendance: {}});
    await new Promise(setImmediate);
    assert.match(journalRoot.innerHTML, /Октябрь 2000/);
    assert.match(journalRoot.innerHTML, /Нужный месяц/);
    assert.doesNotMatch(journalRoot.innerHTML, /Чужая группа|Другой месяц/);
});

test('нет темы: столбец целиком использует общий белый тултип, без browser title', async () => {
    window.location.href = 'https://example.test/profile/?journal_g=1';
    window.FS_LMS_API.request = async () => ({
        students: [{ person_id: 17, name: 'Ученик' }],
        lessons: [{ group_lesson_id: null, date: '2000-10-01', no_topic: true }],
        attendance: {},
    });
    const grid = { addEventListener() {}, querySelector() { return null; } };
    const journalRoot = { innerHTML: '', querySelector(selector) { return selector === '.jgrid' || selector === '#jScroll' ? grid : null; }, querySelectorAll() { return []; } };
    await renderJournal(journalRoot);
    await new Promise(setImmediate);
    assert.match(journalRoot.innerHTML, /<th[^>]*data-tooltip="Для занятия не назначена тема!"[^>]*>/);
    assert.match(journalRoot.innerHTML, /<td[^>]*data-tooltip="Для занятия не назначена тема!"[^>]*>/);
    assert.doesNotMatch(journalRoot.innerHTML, /title="Для занятия не назначена тема!"/);
});
