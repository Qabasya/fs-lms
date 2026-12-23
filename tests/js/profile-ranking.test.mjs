import assert from 'node:assert/strict';
import { test } from 'node:test';

/* Экран «Рейтинг»: селекты — разметка «Сводки по ученику» (sum-pickers, kp-кнопки),
   таблица — классы журнала (jgrid, cell-idx/cell-name, липкая шапка, hover). */

globalThis.window = { fsProfile: { groups: [] } };

const { rankingPickersHtml, rankingTableHtml, scoreBreakdownHtml, renderRanking, rankingScoreTipPosition } = await import('../../src/js/profile/ranking.js');
const textContent = html => html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();

test('каждое число и знак расчёта находится в отдельной колонке', () => {
    const html = scoreBreakdownHtml({ score: 117, breakdown: [
        { source: 'practice', amount: 105, max_amount: 273, weight: 1 },
        { source: 'independent', amount: 12, max_amount: 113, weight: 1 },
    ] });
    assert.match(html, /<span class="ranking-score-number">105<\/span><span>×<\/span><span class="ranking-score-number">1<\/span><span>=<\/span><strong class="ranking-score-number">105<\/strong><span>из<\/span><strong class="ranking-score-number">273<\/strong>/);
    assert.match(html, /<span class="ranking-score-number">12<\/span><span>×<\/span>/);
});

test('практика показывает расчёты друг под другом в одной строке работы', () => {
    const practice = { source: 'practice', amount: 123, weight: 1, task_groups: [
        { points: 1, count: 100 }, { points: 2, count: 10 }, { points: 3, count: 1 },
    ] };
    const html = scoreBreakdownHtml({ score: 123, breakdown: [practice] });
    assert.match(html, /<li><span>Практика<\/span><span class="ranking-score-values">/);
    assert.equal((html.match(/<li>/g) || []).length, 1);
    assert.match(textContent(html), /100 × 1 = 100 10 × 2 = 20/);
    assert.doesNotMatch(html, /Стоимость задания|решений:/);
    assert.match(textContent(html), /100 × 1 = 100/);
    assert.match(textContent(html), /10 × 2 = 20/);
    assert.match(textContent(html), /1 × 3 = 3/);
    assert.doesNotMatch(html, /123 × 1/);
    assert.match(textContent(scoreBreakdownHtml({ score: 61.5, breakdown: [{ ...practice, weight: 0.5 }] })), /123 × 0,5 = 61,5/);
    assert.doesNotMatch(scoreBreakdownHtml({ score: 0, breakdown: [{ ...practice, weight: 0 }] }), /Практика|123 × 0/);
});

test('нулевые категории и группы не показываются, коэффициент подписан явно', () => {
    const html = scoreBreakdownHtml({ score: 4, breakdown: [
        { source: 'practice', amount: 5, weight: 0, task_groups: [{ points: 2, count: 1 }, { points: 3, count: 1 }] },
        { source: 'independent', amount: 0, weight: 1 },
        { source: 'survey', amount: 1, weight: 1 },
        { source: 'assessment', amount: 3, weight: 1 },
        { source: 'attendance_bonus', amount: 0, weight: 0 },
    ] });
    assert.doesNotMatch(html, /Практика|Самостоятельная работа|Серии посещений/);
    assert.match(html, /Опрос/);
    assert.match(html, /Итого: <strong>4/);
    const weighted = scoreBreakdownHtml({ score: 1, breakdown: [
        { source: 'practice', amount: 2, weight: 0.5, task_groups: [{ points: 0, count: 5 }, { points: 2, count: 1 }] },
    ] });
    assert.doesNotMatch(weighted, /5 × 0/);
    assert.match(textContent(weighted), /С коэффициентом: 2 × 0,5 = 1/);
});

test('расчёт баллов показывает типы, веса, бонус и итог; строка кликабельна для сотрудника', () => {
    const row = { person_id: 7, name: 'Ученик', score: 7, groups: [], breakdown: [
        { source: 'homework', amount: 3, weight: 2 },
        { source: 'attendance_bonus', amount: 1, weight: 1, streak_length: 3 },
    ] };
    const details = scoreBreakdownHtml(row);
    assert.match(details, /Домашняя работа/);
    assert.match(textContent(details), /3 × 2 = 6/);
    assert.match(details, /длина серии: 3/);
    assert.match(details, /Итого: <strong>7/);
    assert.match(rankingTableHtml({ rows: [row] }), /<tr data-score-row="7"/);
    assert.doesNotMatch(rankingTableHtml({ rows: [row] }, false, true), /data-score-row/);
});

const subject = { key: 'inf_ege', name: 'Информатика ЕГЭ' };
const groups = [
    { id: 1, name: 'МЕГЕ-1', subject: 'Информатика ЕГЭ', subject_key: 'inf_ege' },
    { id: 2, name: 'МЕГЕ-2', subject: 'Информатика ЕГЭ', subject_key: 'inf_ege' },
];
const periods = [
    { from: '2026-09-01 00:00:00', until: '2026-12-01 00:00:00', label: 'Сентябрь — ноябрь 2026', current: true },
    { from: '2026-06-01 00:00:00', until: '2026-09-01 00:00:00', label: 'Июнь — август 2026', current: false },
];

test('селекты: разметка «Сводки» (sum-pickers, prof-ktp-pick), группа — чип-кнопка без направления', () => {
    const html = rankingPickersHtml(subject, groups, 1, periods, '');

    assert.match(html, /^<div class="sum-pickers">/);
    assert.match(html, /kp-label">Период<\/span>/);
    assert.match(html, /kp-label">Направление<\/span>/);
    assert.match(html, /kp-label">Группа<\/span>/);
    assert.match(html, /id="rankingPeriod"/);
    assert.match(html, /id="rankingSubject"/);
    assert.match(html, /id="rankingGroup"/);
    assert.match(html, /<span class="kp-txt">МЕГЕ-1<\/span>/);
    assert.doesNotMatch(html, /МЕГЕ-1 · Информатика ЕГЭ/);
    assert.match(rankingPickersHtml(subject, groups, 1, periods, '', false, 1), /Моя группа/);
});

test('селекты: текущий период без выбора, выбранный — по метке, без выбранной группы — «Все группы»', () => {
    assert.match(rankingPickersHtml(subject, groups, 0, periods, ''), /Текущий/);
    assert.match(rankingPickersHtml(subject, groups, 0, periods, '2026-06-01 00:00:00'), /Июнь — август 2026/);
    assert.doesNotMatch(rankingPickersHtml(subject, groups, 0, periods, ''), /МЕГЕ-1 · Информатика ЕГЭ/);
});

test('таблица: классы журнала; место и ученик — cell-idx/cell-name, группа и баллы — по центру', () => {
    const html = rankingTableHtml({
        period: 'Сентябрь — ноябрь',
        rows: [
            { person_id: 11, rank: 1, name: 'Белов Иван', groups: [{ id: 1, name: 'МЕГЕ-1' }, { id: 2, name: 'МЕГЕ-2' }], score: 90 },
            { person_id: 12, rank: 2, name: 'Андреев Иван', groups: [{ id: 1, name: 'МЕГЕ-1' }], score: 89.5 },
        ],
    });

    assert.match(html, /<table class="jgrid ranking-table fs-color-gray-7">/);
    assert.match(html, /<th class="col-name"><div class="hd-name">Ученик<\/div><\/th>/);
    assert.match(html, /<th class="col-mid"><div class="hd-name">Группа<\/div><\/th>/);
    assert.match(html, /<th class="col-mid"><div class="hd-name">Баллы<\/div><\/th>/);
    assert.match(html, /<th class="col-rank"><div class="hd-name">Место в рейтинге<\/div><\/th>/);
    assert.match(html, /<td class="cell-name"><div class="cn-wrap"><span class="cn-name">/);
    assert.doesNotMatch(html, /cn-ava/, 'аватарки из таблицы убраны');
    assert.match(html, /cn-name">Белов Иван<\/span><\/div><\/td>/);
    assert.match(html, /<td class="cell-c">МЕГЕ-1, МЕГЕ-2<\/td>/);
    assert.match(html, /<td class="cell-c">89,5<\/td>/);
    assert.match(html, /<span class="ranking-rank-value">2<\/span><span class="ranking-trend-slot" aria-hidden="true"><\/span>/);
    assert.doesNotMatch(html, /<caption/, 'подпись периода над таблицей убрана — период виден в селекте');
});

test('динамика места: неизменный контейнер и доступные стрелки без даты снимка', () => {
    const row = { person_id: 1, rank: 2, name: 'Ученик', groups: [], score: 20 };
    const html = rankingTableHtml({ rows: [
        { ...row, trend: { direction: 'up', baseline_at: '2026-11-06 00:00:00' } },
        { ...row, trend: { direction: 'down', baseline_at: '2026-11-06 00:00:00' } },
        { ...row, trend: null },
        row,
        { ...row, trend: { direction: 'same', baseline_at: '2026-11-06 00:00:00' } },
    ] });
    assert.equal((html.match(/class="ranking-trend-slot"/g) || []).length, 5);
    assert.match(html, /ranking-trend--up" tabindex="0" role="img" aria-label="Место поднялось" data-tooltip-placement="anchor" data-tooltip="Место поднялось"/);
    assert.match(html, /ranking-trend--down" tabindex="0" role="img" aria-label="Место опустилось" data-tooltip-placement="anchor" data-tooltip="Место опустилось"/);
    assert.doesNotMatch(html, /2026-11-06|06\.11\.2026/);
    assert.equal((html.match(/aria-hidden="true"/g) || []).length, 3);
    const escaped = rankingTableHtml({ rows: [{ ...row, trend: { direction: 'up', baseline_at: '" onmouseover="bad' } }] });
    assert.doesNotMatch(escaped, /title="[^"]*" onmouseover=/);
});

test('имя ученика — кнопка-ссылка в «Сводку», как в журнале; без обработчика — просто текст', () => {
    globalThis.window.location = { href: 'https://example.test/profile' };

    const linked = rankingTableHtml({
        period: 'Сентябрь — ноябрь',
        rows: [{ person_id: 11, rank: 1, name: 'Белов Иван', groups: [{ id: 1, name: 'МЕГЕ-1' }], score: 90 }],
    }, true);

    assert.match(linked, /<button type="button" class="cn-wrap cn-link" data-summary-pid="11" data-summary-gid="1" data-href="[^"]*screen=summary[^"]*gid=1[^"]*pid=11/);
    assert.match(linked, /data-tooltip="Открыть сводку по ученику"/);

    const plain = rankingTableHtml({
        period: 'Сентябрь — ноябрь',
        rows: [{ person_id: 11, rank: 1, name: 'Белов Иван', groups: [{ id: 1, name: 'МЕГЕ-1' }], score: 90 }],
    });
    assert.doesNotMatch(plain, /cn-link/);
});

test('таблица: пустой срез — строка-заглушка на все колонки', () => {
    const html = rankingTableHtml({ period: 'Сентябрь — ноябрь', rows: [] });

    assert.match(html, /cell-empty" colspan="5">Нет активных учеников/);
});

test('в ученическом рейтинге отмечена только строка текущего ученика', () => {
    const data = { viewer_person_id: 12, rows: [
        { person_id: 11, name: 'Первый', groups: [], score: 4, rank: 1 },
        { person_id: 12, name: 'Я', groups: [], score: 3, rank: 2 },
    ] };
    const html = rankingTableHtml(data, false, true);
    assert.match(html, /ranking-table--learner/);
    assert.equal((html.match(/class="ranking-self"/g) || []).length, 1);
    assert.match(html, /<tr class="ranking-self">\s*<td class="cell-name">[^]*?Я/);
    assert.doesNotMatch(rankingTableHtml(data, true), /ranking-self|ranking-table--learner/);
    assert.doesNotMatch(rankingTableHtml({ ...data, viewer_person_id: 99 }, false, true), /ranking-self/);
});

test('ученик может открыть расчёт только по собственной строке', () => {
    const data = { viewer_person_id: 12, rows: [
        { person_id: 11, name: 'Другой', groups: [], score: 4, rank: 1 },
        { person_id: 12, name: 'Я', groups: [], score: 3, rank: 2, breakdown: [] },
    ] };
    const html = rankingTableHtml(data, false, true);
    assert.match(html, /<tr[^>]*data-score-row="12"[^>]*>/);
    assert.doesNotMatch(html, /data-score-row="11"/);
    assert.doesNotMatch(html, /ranking-own-info|ranking-own-name/);
    assert.match(html, /<tr[^>]*data-score-row="12"[^>]*data-tooltip="Показать расчёт моих баллов"/);
    assert.equal((html.match(/data-tooltip="Показать расчёт моих баллов"/g) || []).length, 1);
    assert.match(html, /data-tooltip-placement="cursor"/);
    assert.doesNotMatch(html, /title="Показать расчёт моих баллов"/);
    const oldColors = window.fsProfile.subjectColors;
    try {
        window.fsProfile.subjectColors = { inf_ege: 'teal-7' };
        assert.match(rankingTableHtml({ ...data, subject_key: 'inf_ege' }, false, true), /ranking-table--learner fs-color-teal-7/);
        assert.match(rankingTableHtml({ ...data, subject_key: 'inf_ege' }, false, false), /ranking-table fs-color-teal-7/);
    } finally {
        window.fsProfile.subjectColors = oldColors;
    }
    assert.doesNotMatch(rankingTableHtml({ ...data, viewer_person_id: 99 }, false, true), /Показать расчёт моих баллов/);
});

test('селекты: без выбора направления (showSubject=false) — только период и группа', () => {
    const html = rankingPickersHtml(subject, groups, 1, periods, '', false);

    assert.match(html, /kp-label">Период<\/span>/);
    assert.match(html, /kp-label">Группа<\/span>/);
    assert.doesNotMatch(html, /kp-label">Направление<\/span>/);
    assert.doesNotMatch(html, /id="rankingSubject"/);
});

test('расчёт показывает максимум назначенных задач и строку с нулём решённых', () => {
    const html = scoreBreakdownHtml({ score: 3, max_score: 11, breakdown: [
        { source: 'practice', amount: 3, max_amount: 9, weight: 1, task_groups: [
            { points: 1, count: 3, max_count: 5 }, { points: 2, count: 0, max_count: 2 },
        ] },
        { source: 'homework', amount: 0, max_amount: 2, weight: 1 },
    ] });
    assert.match(textContent(html), /3 × 1 = 3 из 5/);
    assert.match(textContent(html), /0 × 2 = 0 из 4/);
    assert.match(html, /Домашняя работа/);
    assert.match(html, /Итого: <strong>3 из 11/);
});

test('неизвестный максимум отмечен явно, известные части сохранены', () => {
    const html = scoreBreakdownHtml({ score: 3, max_score: null, max_unknown: true, breakdown: [
        { source: 'practice', amount: 3, max_amount: null, max_unknown: true, weight: 1, task_groups: [
            { points: 1, count: 3, max_count: 5 },
        ] },
        { source: 'homework', amount: 1, max_amount: 2, weight: 1 },
    ] });
    assert.match(textContent(html), /3 из 5/);
    assert.match(textContent(html), /1 из 2/);
    assert.match(html, /Итого: <strong>3 из неизвестного максимума/);
    assert.match(html, /Практика[\s\S]*неизвестного максимума/);
});

test('неопределённый зачёт помечает сумму как неполную', () => {
    const html = scoreBreakdownHtml({ score: 3, max_unknown: true, score_unknown: true, breakdown: [
        { source: 'homework', amount: 3, max_unknown: true, score_unknown: true, weight: 1 },
    ] });
    assert.match(html, /Итого: <strong>3 \(неполный результат\)/);
});

test('таблица не выдаёт неполные баллы и неизвестное место за точный результат', () => {
    const html = rankingTableHtml({ rows: [{ person_id: 1, name: 'Иван', score: 3, score_unknown: true, rank: null, groups: [] }] });
    assert.match(html, /3 \(неполный результат\)/);
    assert.doesNotMatch(html, />null</);
    assert.match(html, /ranking-rank-value">—/);
});

test('процент прохождения доступен всем ролям, неизвестный процент показан прочерком', () => {
    const rows = [
        { person_id: 1, name: 'Иван', score: 4, completion_percent: 66.67 },
        { person_id: 2, name: 'Олег', score: 0, completion_percent: 0 },
        { person_id: 3, name: 'Анна', score: 3, completion_percent: null },
    ];
    for (const learner of [false, true]) {
        const html = rankingTableHtml({ rows }, false, learner);
        assert.match(html, /hd-name">Процент прохождения/);
        assert.match(html, /<td class="cell-c">66,67%<\/td>/);
        assert.match(html, /<td class="cell-c">0%<\/td>/);
        assert.doesNotMatch(html, /null%|NaN%/);
        assert.match(html, /<td class="cell-c">—<\/td>/);
    }
});

test('строка открывает баллы мышью и клавиатурой; имя открывает только сводку', async t => {
    const { FS_LMS_API } = await import('../../src/js/profile/api.js');
    const oldRequest = FS_LMS_API.request;
    const oldDocument = globalThis.document;
    const oldWindow = globalThis.window;
    t.after(() => {
        FS_LMS_API.request = oldRequest;
        globalThis.document = oldDocument;
        globalThis.window = oldWindow;
    });
    const node = () => ({
        events: {}, dataset: {}, style: {}, classes: new Set(),
        addEventListener(type, callback) { this.events[type] = callback; },
        focus() {},
        closest(selector) { return selector === '[data-summary-pid]' && this.dataset.summaryPid ? this : null; },
        get classList() {
            return { add: (...values) => values.forEach(value => this.classes.add(value)), remove: (...values) => values.forEach(value => this.classes.delete(value)) };
        },
    });
    const pop = node();
    const close = node();
    pop.querySelector = () => close;
    pop.querySelectorAll = () => [close];
    const shell = node();
    let rows = [], names = [];
    Object.defineProperty(shell, 'innerHTML', {
        set(html) {
            rows = [...html.matchAll(/data-score-row="(\d+)"/g)].map(match => Object.assign(node(), { dataset: { scoreRow: match[1] } }));
            names = [...html.matchAll(/data-summary-pid="(\d+)" data-summary-gid="(\d+)"/g)].map(match => Object.assign(node(), { dataset: { summaryPid: match[1], summaryGid: match[2] } }));
        },
    });
    shell.querySelectorAll = selector => selector === '[data-score-row]' ? rows : selector === '[data-summary-pid]' ? names : [];
    shell.querySelector = () => null;
    globalThis.document = { createElement: () => shell, getElementById: id => id === 'profGradePop' ? pop : null };
    globalThis.window = { fsProfile: { ranking: { subjects: [subject], actions: { getRanking: 'get_ranking' } } }, location: { href: 'https://example.test/profile' }, removeEventListener() {} };
    FS_LMS_API.request = async () => ({ rows: [{ person_id: 7, name: 'Иван', groups: [{ id: 2 }], score: 9, max_score: 10, breakdown: [] }] });
    const summaries = [];
    renderRanking({ replaceChildren() {}, contains: () => true }, { openSummary: (...args) => summaries.push(args) });
    await new Promise(resolve => setImmediate(resolve));
    const row = rows[0], name = names[0];
    // Click on a span inside the name bubbles through the button to the row.
    const nameChild = { closest: selector => name.closest(selector) };
    name.events.click({ target: nameChild });
    row.events.click({ target: nameChild });
    assert.deepEqual(summaries, [[2, 7]]);
    assert.equal(pop.classes.has('open'), false);
    // Enter/Space on the name must not also activate its parent row.
    for (const key of ['Enter', ' ']) row.events.keydown({ target: name, key });
    assert.equal(pop.classes.has('open'), false);
    row.events.click({ target: { closest: () => null } });
    assert.equal(pop.classes.has('open'), true);
    assert.match(pop.innerHTML, /Итого: <strong>9 из 10 \(90%\)/);
    for (const key of ['Enter', ' ']) {
        pop.classes.clear();
        let prevented = false;
        row.events.keydown({ target: row, key, preventDefault() { prevented = true; } });
        assert.equal(prevented, true);
        assert.equal(pop.classes.has('open'), true);
    }
});


test('тултип следует за курсором и остаётся в пределах окна', () => {
    assert.deepEqual(rankingScoreTipPosition(100, 100, 180, 30, 800, 600), { left: 112, top: 112 });
    assert.deepEqual(rankingScoreTipPosition(790, 590, 180, 30, 800, 600), { left: 598, top: 548 });
    assert.deepEqual(rankingScoreTipPosition(2, 2, 180, 30, 200, 80), { left: 10, top: 14 });
});
