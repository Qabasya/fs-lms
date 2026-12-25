import assert from 'node:assert/strict';
import { test } from 'node:test';
import { FS_LMS_API } from '../../src/js/profile/api.js';
import { renderJournal, setJournalGroup } from '../../src/js/profile/journal.js';

const tick = () => new Promise(setImmediate);
const months = ['2026-09', '2026-10', '2026-11'];
function payload(month, id = 1) {
    return { group_id: id, paged: true, months, month,
        students: [{ person_id: 17, name: 'Ученик' }], types: ['ПР', 'ДЗ'],
        lessons: [{ group_lesson_id: Number(month.slice(-2)), date: `${month}-01`, topic: `Тема ${month}` }],
        attendance: {}, cell_works: {} };
}
function surface() {
    const arrows = new Map(), filters = new Map();
    const gridEvents = new Map();
    const grid = { addEventListener(event, fn) { if (!gridEvents.has(event)) gridEvents.set(event, fn); }, querySelector() { return null; } };
    let retry;
    return {
        innerHTML: '',
        querySelector(selector) {
            if (selector === '.jgrid' || selector === '#jScroll') return grid;
            if (selector === '[data-j-retry]') return { addEventListener(event, fn) { retry = fn; } };
            return null;
        },
        querySelectorAll(selector) {
            if (selector === '.jm-arrow[data-mnav]') return [-1, 1].map(delta => ({ dataset: { mnav: delta }, addEventListener(event, fn) { arrows.set(delta, fn); } }));
            if (selector === '.j-filters input[data-type]') return ['ПР', 'ДЗ'].map(type => ({ dataset: { type }, checked: false, addEventListener(event, fn) { filters.set(type, fn); } }));
            return [];
        },
        arrow(delta) { arrows.get(delta)(); },
        filter(type) { filters.get(type)(); },
        retry() { retry(); },
        key(key, glid) { gridEvents.get('keydown')({ key, target: { closest() { return { dataset: { glid, pid: '17', r: '0', c: '0' } }; } }, preventDefault() {} }); },
    };
}
function setup(t, request) {
    const old = FS_LMS_API.request, oldWindow = globalThis.window;
    globalThis.window = {
        location: { href: 'https://example.test/profile/?screen=journal&journal_g=1&journal_m=2026-10' },
        history: { replaceState() {} }, fsProfile: { groups: [{ id: 1, name: 'Группа 1' }, { id: 2, name: 'Группа 2' }], journal: { actions: { getJournal: 'journal', saveAttendance: 'save' } } },
    };
    FS_LMS_API.request = request;
    t.after(() => { FS_LMS_API.request = old; globalThis.window = oldWindow; });
}

test('monthly first link, page navigation and filters use only requested month', async t => {
    const calls = [];
    setup(t, async (action, nonce, params) => { calls.push(params); return payload(params.month); });
    const root = surface();
    await renderJournal(root);
    await tick();
    assert.deepEqual(calls, [{ group_id: 1, monthly: 1, month: '2026-10' }]);
    assert.match(root.innerHTML, /Тема 2026-10/);
    root.filter('ДЗ');
    root.arrow(1);
    await tick();
    assert.deepEqual(calls[1], { group_id: 1, monthly: 1, month: '2026-11' });
    assert.match(root.innerHTML, /Тема 2026-11/);
    assert.doesNotMatch(root.innerHTML, /Тема 2026-10/);
    assert.match(root.innerHTML, /data-type="ДЗ"\s*>/);
});

test('late month cannot overwrite another month or another group; retry retains month', async t => {
    const pending = [], requests = [];
    setup(t, (action, nonce, params) => { requests.push(params); return new Promise((resolve, reject) => pending.push({ resolve, reject })); });
    const root = surface();
    await renderJournal(root);
    pending[0].resolve(payload('2026-10'));
    await tick();
    root.arrow(1);
    assert.match(root.innerHTML, /Загрузка/);
    assert.doesNotMatch(root.innerHTML, /Тема 2026-10/);
    root.arrow(-1);
    pending[2].reject(new Error('offline'));
    await tick();
    assert.match(root.innerHTML, /offline/);
    root.retry();
    assert.equal(requests[3].month, '2026-10');
    pending[3].resolve(payload('2026-10'));
    await tick();
    pending[1].resolve(payload('2026-11'));
    await tick();
    assert.match(root.innerHTML, /Тема 2026-10/);
    root.arrow(-1);
    setJournalGroup(2, '2026-11-12');
    pending[5].resolve(payload('2026-11', 2));
    await tick();
    pending[4].resolve(payload('2026-09'));
    await tick();
    assert.match(root.innerHTML, /Группа 2/);
    assert.match(root.innerHTML, /Тема 2026-11/);
    assert.doesNotMatch(root.innerHTML, /Тема 2026-09/);
});


test('changing month waits for a pending attendance write before reading new marks', async t => {
    const requests = [];
    let finishWrite;
    setup(t, (action, nonce, params) => {
        requests.push({ action, params });
        if (action === 'save') return new Promise(resolve => { finishWrite = resolve; });
        const data = payload(params.month);
        data.lessons[0].date = '2000-10-01'; // past lesson, independent of host clock
        return Promise.resolve(data);
    });
    const root = surface();
    await renderJournal(root);
    await tick();
    root.key(' ', 10);
    assert.deepEqual(requests.map(r => r.action), ['journal', 'save']);
    root.arrow(1);
    await tick();
    assert.deepEqual(requests.map(r => r.action), ['journal', 'save']);
    finishWrite({});
    await tick();
    assert.deepEqual(requests.map(r => r.action), ['journal', 'save', 'journal']);
    assert.equal(requests[2].params.month, '2026-11');
});
