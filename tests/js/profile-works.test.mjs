import assert from 'node:assert/strict';
import test from 'node:test';

import { installCtxMenu } from './ctx-menu-stub.mjs';

/* Экран «Работы»: один список порциями, фильтры считает сервер, работа открывается на учеников.
   DOM — минимальная подделка: элементы собираются из разметки, которую экран записал в root. */

class FakeElement {
    constructor(dataset = {}) {
        this.dataset = dataset;
        this.listeners = {};
        this.value = '';
    }

    addEventListener(type, callback) {
        this.listeners[type] = callback;
    }

    fire(type) {
        this.listeners[type]?.({ currentTarget: this, target: this, stopPropagation() {} });
    }

    /** Якорь меню: позиционированию нужен только прямоугольник. */
    getBoundingClientRect() {
        return { left: 10, right: 210, top: 10, bottom: 40, width: 200 };
    }
}

class FakeRoot {
    constructor() {
        this.html = '';
        this.build();
    }

    set innerHTML(html) {
        this.html = html;
        this.build();
    }

    get innerHTML() {
        return this.html;
    }

    build() {
        const html = this.html;
        this.rows = [...html.matchAll(/data-key="([^"]+)"/g)].map((m) => new FakeElement({ key: m[1] }));
        this.statuses = [...html.matchAll(/data-status="([^"]*)"/g)].map((m) => new FakeElement({ status: m[1] }));
        this.sorts = [...html.matchAll(/data-sort="([^"]*)"/g)].map((m) => new FakeElement({ sort: m[1] }));
        this.more = /data-more/.test(html) ? new FakeElement() : null;
        this.refresh = /data-refresh/.test(html) ? new FakeElement() : null;
        this.back = /class="wk-back"/.test(html) ? new FakeElement() : null;
        this.typeBtn = /id="wkTypeBtn"/.test(html) ? new FakeElement() : null;
        this.groupBtn = /id="wkGroupBtn"/.test(html) ? new FakeElement() : null;
        const root = this;
        this.area = /id="wkListArea"/.test(html)
            ? { set innerHTML(areaHtml) { root.replaceArea(areaHtml); } }
            : null;
    }

    /** Подгрузка заменяет только область списка, остальная разметка остаётся. */
    replaceArea(areaHtml) {
        this.html = this.html.replace(/(<div id="wkListArea">)[\s\S]*(<\/div>\s*<\/div>\s*<\/div>\s*)$/, (_, open, close) => open + areaHtml + close);
        this.build();
    }

    querySelectorAll(selector) {
        if (selector === '[data-status]') { return this.statuses; }
        if (selector === '[data-sort]') { return this.sorts; }
        if (selector === '.wk-row[data-key]') { return this.rows; }
        return [];
    }

    querySelector(selector) {
        if (selector === '[data-refresh]') { return this.refresh; }
        if (selector === '[data-more]') { return this.more; }
        if (selector === '.wk-back') { return this.back; }
        if (selector === '#wkTypeBtn') { return this.typeBtn; }
        if (selector === '#wkGroupBtn') { return this.groupBtn; }
        if (selector === '#wkListArea') { return this.area; }
        return null;
    }
}

const tick = () => new Promise((resolve) => setImmediate(resolve));

const item = (lessonId, workId, extra = {}) => ({
    group_lesson_id: lessonId, work_id: workId, group_id: 1, group_name: 'Группа А', date: '2026-10-19', topic: 'Тема',
    title: `Работа ${workId}`, label: 'Практика', badge: 'ПР', total: 2, submitted: 1, missing: 1, pending: 1, ...extra,
});

/** Подготавливает окружение и запускает экран; `handler(action, params)` отвечает вместо сервера. */
async function setup(handler, { groups = [], selected = 1, dashboard = false, type = '', deferLoad = false } = {}) {
    const calls = [];
    globalThis.window = {
        location: { href: `http://localhost/profile/${selected === null ? '' : `?works_g=${selected}${type ? `&works_t=${type}` : ''}`}` },
        fsProfile: {
            works: { nonce: 'nonce', actions: { getPassedWorks: 'passed', getPassedStudents: 'students', creditWork: 'credit', uncreditWork: 'uncredit' } },
            groups,
            ...(dashboard ? { dashboard: { nonce: 'nonce', actions: { getDashboard: 'dashboard' } } } : {}),
        },
    };
    const menu = installCtxMenu();
    const { renderWorks, applyWorksStatus, openWorksFor } = await import('../../src/js/profile/works.js');
    const { FS_LMS_API, clearApiCache } = await import('../../src/js/profile/api.js');
    clearApiCache();
    window.FS_LMS_API = FS_LMS_API;
    window.FS_LMS_API.request = async (action, nonce, params) => {
        calls.push({ action, params });
        return handler(action, params);
    };
    const root = new FakeRoot();
    renderWorks(root, { deferLoad });
    await tick();

    return { root, calls, applyWorksStatus, openWorksFor, menu };
}

const students = (overrides = []) => [
    { student_person_id: 10, student_name: 'Иванов Иван', submission_id: 91, status: 'pending_review', score: null, max_score: null, credited: false },
    { student_person_id: 11, student_name: 'Петров Пётр', submission_id: 0, status: '', score: null, max_score: null, credited: false },
    ...overrides,
];

test('без выбора группы список не запрашивается', async () => {
    const { root, calls } = await setup(() => { throw new Error('unexpected request'); }, { selected: 0 });
    assert.equal(calls.length, 0);
    assert.match(root.html, /Выберите группу/);
});

test('при открытии вкладки группы запрос ждёт выбранную группу, а не использует старый фильтр', async () => {
    const groups = [{ id: 1, name: 'Первая' }, { id: 2, name: 'Вторая' }];
    const { calls, openWorksFor } = await setup(() => ({ items: [], next: null }), { groups, deferLoad: true });
    assert.equal(calls.length, 0);
    openWorksFor(2, '');
    await tick();
    assert.equal(calls.length, 1);
    assert.equal(calls[0].params.group_id, 2);
});

test('идущая сейчас группа выбирается с самостоятельной работой', async () => {
    const groups = [{ id: 5, name: 'Группа', subject: 'Информатика' }];
    const { calls } = await setup((action) => action === 'dashboard'
        ? { today: [{ group_id: 5, state: 'now', end: '16:00' }] }
        : { items: [], next: null, pending_total: 0 }, { groups, selected: null, dashboard: true });
    await tick();
    assert.equal(calls[1].params.group_id, 5);
    assert.equal(calls[1].params.type, 'independent');
});

test('первая порция грузится для выбранной группы; видно сдачи, ожидающие проверки, и число у фильтра', async () => {
    const { root, calls } = await setup(() => ({ items: [item(5, 3)], next: null, pending_total: 4 }));

    assert.deepEqual(calls[0], { action: 'passed', params: { group_id: 1, type: '', status: '', sort: '', cursor: '' } });
    assert.match(root.html, /Работа 3/);
    assert.match(root.html, /сдали 1 из 2/);
    assert.match(root.html, /на проверке 1/);
    assert.match(root.html, /data-status="pending"[^>]*>Ждут проверки<span class="wk-badge">4<\/span>/);
    assert.equal(root.more, null, 'продолжения нет — кнопки подгрузки нет');
});

test('следующая порция подгружается по метке и дописывается, повторы не дублируются', async () => {
    const { root, calls } = await setup((action, params) => params.cursor
        ? { items: [item(5, 3), item(4, 7)], next: null, pending_total: null }
        : { items: [item(5, 3)], next: '2026-10-19 10:00:00|5', pending_total: 1 });

    assert.ok(root.more, 'есть продолжение — есть кнопка подгрузки');
    root.more.fire('click');
    await tick();

    assert.equal(calls[1].params.cursor, '2026-10-19 10:00:00|5');
    assert.equal((root.html.match(/data-key=/g) || []).length, 2, 'работа 3 пришла дважды, но показана один раз');
    assert.match(root.html, /Работа 7/);
    assert.equal(root.more, null);
    assert.match(root.html, /data-status="pending"[^>]*>Ждут проверки<span class="wk-badge">1<\/span>/, 'число у фильтра не сбрасывается подгрузкой');
});

test('тип работы выбирается тем же меню, что и группа: «Все типы работ» первым, текущий отмечен', async () => {
    const { root, menu } = await setup(() => ({ items: [item(5, 3)], next: null, pending_total: 0 }));

    assert.match(root.html, /id="wkTypeBtn"[^>]*>\s*<span class="kp-txt">Все типы работ<\/span>/);
    assert.doesNotMatch(root.html, /<select/, 'родного select на экране нет');

    root.typeBtn.fire('click');

    assert.deepEqual(menu.values(), ['', 'practice', 'independent', 'homework', 'survey']);
    assert.equal(menu.labels()[0], 'Все типы работ');
    assert.deepEqual(menu.active(), ['']);
});

test('в меню групп есть пустой выбор, выбор группы перезагружает список', async () => {
    const groups = [
        { id: 4, name: 'КОГЭ-1', subject: 'Информатика', subject_key: 'inf' },
        { id: 5, name: 'КОГЭ-2', subject: 'Информатика', subject_key: 'inf' },
    ];
    const { root, calls, menu } = await setup(() => ({ items: [item(5, 3)], next: null, pending_total: 0 }), { groups });

    root.groupBtn.fire('click');

    assert.deepEqual(menu.values(), ['0', '4', '5']);
    assert.equal(menu.labels()[0], 'Выберите группу');

    menu.pick('5');
    await tick();

    assert.equal(calls[1].params.group_id, 5);
});

test('смена фильтров начинает список с первой порции и сбрасывает показанное', async () => {
    const { root, calls, menu } = await setup((action, params) => 'homework' === params.type
        ? { items: [item(9, 8)], next: null, pending_total: 0 }
        : { items: [item(5, 3)], next: 'c1', pending_total: 2 });

    root.typeBtn.fire('click');
    menu.pick('homework');
    await tick();

    assert.deepEqual(calls[1].params, { group_id: 1, type: 'homework', status: '', sort: '', cursor: '' });
    assert.match(root.html, /Работа 8/);
    assert.doesNotMatch(root.html, /Работа 3/);

    root.statuses.find((s) => s.dataset.status === 'missing').fire('click');
    await tick();

    assert.deepEqual(calls[2].params, { group_id: 1, type: 'homework', status: 'missing', sort: '', cursor: '' });
});

test('ответ на прежние фильтры не затирает список под новыми', async () => {
    const held = [];
    const { root, menu } = await setup((action, params) => {
        if ('practice' === params.type) { return new Promise((resolve) => held.push(resolve)); }
        return { items: [item(1, 1)], next: null, pending_total: 0 };
    });

    root.typeBtn.fire('click');
    menu.pick('practice');
    await tick();
    // Вернули «Все типы»: страница без фильтра уже в кеше и показывается сразу, запрос «Практики» ещё висит.
    root.typeBtn.fire('click');
    menu.pick('');
    await tick();
    held[0]({ items: [item(2, 2, { title: 'устаревшая' })], next: null, pending_total: 9 });
    await tick();

    assert.match(root.html, /Работа 1/);
    assert.doesNotMatch(root.html, /устаревшая/);
});

test('устаревший ответ первой порции игнорируется', async () => {
    const held = [];
    const { root } = await setup((action, params) => {
        if ('' === params.type && '' === params.status && !held.length) {
            return new Promise((resolve) => held.push(resolve));
        }
        return { items: [item(2, 2)], next: null, pending_total: 0 };
    });

    root.statuses.find((s) => s.dataset.status === 'pending').fire('click');
    await tick();
    held[0]({ items: [item(1, 1, { title: 'устаревшая' })], next: null, pending_total: 99 });
    await tick();

    assert.match(root.html, /Работа 2/);
    assert.doesNotMatch(root.html, /устаревшая/);
});

test('открытая работа показывает учеников; «Обновить» перечитывает их и держит последнее при сбое', async () => {
    let failStudents = false;
    const { root, calls } = await setup((action) => {
        if ('students' === action) {
            if (failStudents) { throw new Error('network error'); }
            return students();
        }
        return { items: [item(5, 3)], next: null, pending_total: 1 };
    });

    root.rows[0].fire('click');
    await tick();
    assert.deepEqual(calls[1], { action: 'students', params: { group_lesson_id: 5, work_id: 3 } });
    assert.match(root.html, /Иванов Иван/);
    assert.match(root.html, /На проверке/);
    assert.match(root.html, /Засчитать всем несдавшим|data-credit="11"/);

    const before = calls.length;
    root.refresh.fire('click');
    assert.match(root.html, /Обновление…/);
    const afterFirst = calls.length;
    root.refresh.fire('click');
    assert.equal(calls.length, afterFirst, 'второй клик во время обновления не запускает повторный запрос');
    await tick();
    assert.equal(calls.length, before + 1, 'обновляются только ученики открытой работы');

    failStudents = true;
    root.refresh.fire('click');
    await tick();
    assert.match(root.html, /Иванов Иван/, 'после неудачного обновления показаны прежние ученики');
});

test('ручное обновление списка сохраняет данные и отметку времени при сетевой ошибке, повтор заменяет список', async () => {
    let response = { items: [item(5, 3)], next: null, pending_total: 1 };
    let fail = false;
    const { root, calls } = await setup(() => {
        if (fail) throw new Error('Сеть недоступна');
        return response;
    });
    assert.match(root.html, /Обновлено: \d{2}:\d{2}:\d{2}/);
    fail = true;
    root.refresh.fire('click');
    root.refresh.fire('click');
    await tick();
    assert.equal(calls.length, 2);
    assert.match(root.html, /Работа 3/);
    assert.match(root.html, /Сеть недоступна/);
    assert.match(root.html, /Обновлено:/);
    fail = false;
    response = { items: [item(7, 9)], next: null, pending_total: 0 };
    root.more.fire('click');
    await tick();
    assert.equal(calls.length, 3);
    assert.match(root.html, /Работа 9/);
    assert.doesNotMatch(root.html, /Работа 3/);
});

test('отказ в доступе при обновлении скрывает прежние результаты', async () => {
    let denied = false;
    const { root } = await setup(() => {
        if (denied) throw Object.assign(new Error('Группа недоступна'), { status: 403 });
        return { items: [item(5, 3)], next: null };
    });
    denied = true;
    root.refresh.fire('click');
    await tick();
    assert.doesNotMatch(root.html, /Работа 3|Обновлено:/);
    assert.match(root.html, /Группа недоступна/);
});

test('карточка ученика в продолжении показывает новые задачи и общий итог', async () => {
    const { root } = await setup((action) => {
        if ('students' === action) {
            return [{
                student_person_id: 10, student_name: 'Иванов Иван', submission_id: 91, status: 'graded', score: 18, max_score: 18,
                lesson_results: [
                    { group_lesson_id: 5, at: '2026-10-19 10:00:00', new_solved: 8, solved: 8, total: 14 },
                    { group_lesson_id: 6, at: '2026-10-20 10:00:00', new_solved: 6, solved: 14, total: 14 },
                ],
            }];
        }
        return { items: [item(6, 3)], next: null, pending_total: 0 };
    });
    root.rows[0].fire('click');
    await tick();
    assert.match(root.html, /За занятие 6\/14 · всего 14\/14/);
    assert.match(root.html, /Баллы за всю работу 18 из 18/);
    assert.doesNotMatch(root.html, /За занятие 8\/14/);
});

test('read-only work keeps progress visible and removes credit and revoke controls', async () => {
    const { root } = await setup(action => action === 'students' ? [
        { student_person_id: 10, student_name: 'Student A', submission_id: 91, status: 'graded', score: 2, max_score: 2, credited: true, can_write: false },
        { student_person_id: 11, student_name: 'Student B', submission_id: 0, can_write: false },
        { student_person_id: 12, student_name: 'Student C', submission_id: 0, can_write: false },
    ] : { items: [item(5, 3)], next: null, pending_total: 0 });
    root.rows[0].fire('click');
    await tick();
    assert.match(root.html, /Student A/);
    assert.match(root.html, /Student B/);
    assert.doesNotMatch(root.html, /data-credit(?:-all)?=|data-credit-all|data-uncredit=/);
});

test('после обновления учеников счётчики работы в списке меняются на месте', async () => {
    let credited = false;
    const { root } = await setup((action) => {
        if ('students' === action) {
            return credited
                ? [
                    { student_person_id: 10, student_name: 'Иванов Иван', submission_id: 91, status: 'graded', score: 2, max_score: 2, credited: false },
                    { student_person_id: 11, student_name: 'Петров Пётр', submission_id: 92, status: 'graded', score: 2, max_score: 2, credited: true },
                ]
                : students();
        }
        return { items: [item(5, 3)], next: null, pending_total: 1 };
    });

    root.rows[0].fire('click');
    await tick();
    credited = true;
    root.refresh.fire('click');
    await tick();
    root.back.fire('click');

    assert.match(root.html, /сдали 2 из 2/);
    assert.doesNotMatch(root.html, /на проверке/);
});

test('переключатель сортировки: «Новые сдачи» отмечен в сегменте и уходит в запрос', async () => {
    const { root, calls } = await setup((action, params) => 'submissions' === params.sort
        ? { items: [item(9, 8, { title: 'Работа со свежей сдачей' })], next: null, pending_total: 0 }
        : { items: [item(5, 3)], next: null, pending_total: 1 });

    assert.match(root.html, /class="on" data-sort=""/);
    assert.match(root.html, /class="" data-sort="submissions">Новые сдачи</);

    const before = calls.length;
    root.sorts.find((s) => '' === s.dataset.sort).fire('click');
    assert.equal(calls.length, before, 'клик по активной сортировке список заново не грузит');

    root.sorts.find((s) => 'submissions' === s.dataset.sort).fire('click');
    await tick();

    assert.deepEqual(calls[1].params, { group_id: 1, type: '', status: '', sort: 'submissions', cursor: '' });
    assert.match(root.html, /class="on" data-sort="submissions"/);
    assert.match(root.html, /Работа со свежей сдачей/);
    assert.doesNotMatch(root.html, /Работа 3/);
});

test('быстрый статус из ссылки главной переключает список на «Ждут проверки»', async () => {
    const { root, calls, applyWorksStatus } = await setup(() => ({ items: [item(5, 3)], next: null, pending_total: 1 }));

    applyWorksStatus('pending');
    await tick();

    assert.equal(calls[1].params.status, 'pending');
    assert.match(root.html, /class="on" data-status="pending"/);

    const before = calls.length;
    applyWorksStatus('pending');
    assert.equal(calls.length, before, 'тот же статус список заново не грузит');
});

test('ошибка первой порции показывает сообщение с «Повторить»', async () => {
    let fail = true;
    const { root, calls } = await setup(() => {
        if (fail) { throw new Error('Сервер недоступен'); }
        return { items: [item(5, 3)], next: null, pending_total: 0 };
    });

    assert.match(root.html, /Сервер недоступен/);
    assert.ok(root.more, 'кнопка «Повторить» есть');

    fail = false;
    root.more.fire('click');
    await tick();

    assert.equal(calls.length, 2);
    assert.match(root.html, /Работа 3/);
});

test('из внимания открывается указанная группа и сбрасываются старые фильтры', async () => {
    const groups = [{id: 1, name: 'КЕГЭ-6'}, {id: 2, name: 'КОГЭ-2'}];
    const { root, calls, openWorksFor } = await setup(() => ({ items: [], next: null, pending_total: 1 }), { groups, type: 'independent' });
    assert.equal(calls[0].params.type, 'independent');
    openWorksFor(2);
    await tick();
    assert.deepEqual(calls.at(-1).params, { group_id: 2, type: '', status: 'pending', sort: '', cursor: '' });
    assert.match(root.html, /КОГЭ-2/);
});

test('поздний ответ главной не меняет группу из уведомления на текущее занятие', async () => {
    const groups = [{id: 1, name: 'КЕГЭ-6'}, {id: 2, name: 'КОГЭ-2'}];
    let resolveDashboard;
    const dashboard = new Promise(resolve => { resolveDashboard = resolve; });
    const { root, calls, openWorksFor } = await setup(action => action === 'dashboard' ? dashboard : { items: [], next: null }, { groups, selected: null, dashboard: true });
    openWorksFor(2);
    await tick();
    resolveDashboard({ today: [{ state: 'now', end: '18:00', group_id: 1 }] });
    await tick();
    assert.deepEqual(calls.filter(call => call.action === 'passed').map(call => call.params.group_id), [2]);
    assert.match(root.html, /КОГЭ-2/);
});

test('частичная практика остаётся несданной после обновления списка учеников', async () => {
    const { root } = await setup((action) => {
        if ('students' === action) {
            return [
                {student_person_id:10,student_name:'Иванов Иван',submission_id:91,all_answers_submitted:false,status:'pending_review',score:2,max_score:5,credited:false},
                {student_person_id:11,student_name:'Петров Пётр',submission_id:92,all_answers_submitted:true,status:'pending_review',score:2,max_score:5,credited:false},
            ];
        }
        return {items:[item(5,3,{submitted:1,missing:1,pending:2})],next:null,pending_total:2};
    });
    root.rows[0].fire('click');
    await tick();
    assert.match(root.html,/В процессе · есть задания на проверке/);
    assert.doesNotMatch(root.html,/data-credit="10"/);
    root.back.fire('click');
    await tick();
    assert.match(root.html,/сдали 1 из 2/);
    assert.match(root.html,/на проверке 2/);
});
