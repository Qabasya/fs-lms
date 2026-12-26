import assert from 'node:assert/strict';
import test from 'node:test';

import { renderTask, VERDICT_LABEL } from '../../src/js/profile/task-render.js';

/** Ручная задача экзамена со всеми полями оценивания — худший случай для режима read_only. */
function manualTask(extra = {}) {
    return {
        n: 14,
        task_id: 42,
        anchor: 'u-abc123',
        condition: '<p>Условие</p>',
        answer: '5',
        code: null,
        files: [],
        correct: '7',
        verdict: 'incorrect',
        score: 0,
        max_score: 2,
        manual: true,
        criteria: [{ label: 'К1', max_points: 2, awarded: 1 }],
        oge_rubric: { max_points: 3, html: '<p>Уровни</p>' },
        task_submission_id: 77,
        gradable: true,
        ...extra,
    };
}

const MANAGE_EXAM = { mode: 'manage', kind: 'exam', canGradeAttempt: true, canGradeBatch: true };

test('read_only не содержит ни форм оценивания, ни зачёта, независимо от полей задачи', () => {
    for (const kind of ['exam', 'work']) {
        const html = renderTask(manualTask(), { mode: 'read_only', kind, canGradeAttempt: true, canGradeBatch: true });

        assert.doesNotMatch(html, /stg-save/);
        assert.doesNotMatch(html, /stg-credit/);
        assert.doesNotMatch(html, /sum-task-grade/);
        assert.doesNotMatch(html, /sum-task-credit/);
        assert.doesNotMatch(html, /data-task-id/);
    }
});

test('manage для ручной задачи экзамена содержит форму оценки без отдельного зачёта', () => {
    const html = renderTask(manualTask({ criteria: [], oge_rubric: null }), MANAGE_EXAM);

    assert.match(html, /sum-task-grade/);
    assert.match(html, /stg-save">Оценить</);
    assert.doesNotMatch(html, /stg-ok-cb/);
    assert.doesNotMatch(html, /stg-credit/, 'Есть «Оценить» — «Засчитать задание» не нужен.');
});

test('оценённая преподавателем задача: поля заблокированы, кнопка «Изменить оценку»', () => {
    const html = renderTask(manualTask({ criteria: [], oge_rubric: null, manually_graded: true, score: 1 }), MANAGE_EXAM);

    assert.match(html, /sum-task-grade is-graded/);
    assert.match(html, /stg-score"[^>]*disabled/);
    assert.match(html, /stg-fb"[^>]*disabled/);
    assert.match(html, /prof-btn-danger stg-save">Изменить оценку</);
    assert.doesNotMatch(html, /stg-credit/);
});

test('не оценённая задача: кнопка «Оценить», поля доступны', () => {
    const html = renderTask(manualTask({ criteria: [], oge_rubric: null, manually_graded: false }), MANAGE_EXAM);

    assert.doesNotMatch(html, /is-graded/);
    assert.doesNotMatch(html, /stg-score"[^>]*disabled/);
    assert.match(html, /prof-btn-primary stg-save">Оценить</);
});

test('комментарий к задаче — растущий textarea с одной строкой и безопасным многострочным текстом', () => {
    const html = renderTask(manualTask({ feedback: 'Первая строка\n</textarea><script>', criteria: [], oge_rubric: null }), MANAGE_EXAM);
    assert.match(html, /<textarea class="stg-fb" rows="1"[^>]*>Первая строка\n&lt;\/textarea&gt;&lt;script&gt;<\/textarea>/);
});

test('manage без транспорта оценки не рисует формы', () => {
    const html = renderTask(manualTask(), { mode: 'manage', kind: 'exam' });

    assert.doesNotMatch(html, /stg-save/);
    assert.doesNotMatch(html, /stg-credit/);
});

test('покритерийное оценивание остаётся только в manage', () => {
    assert.match(renderTask(manualTask(), MANAGE_EXAM), /sum-task-grade--criteria/);
    assert.doesNotMatch(renderTask(manualTask(), { mode: 'read_only', kind: 'exam' }), /sum-task-grade--criteria/);
});

test('эталонный ответ не выводится при вердикте «верно» и выводится при остальных', () => {
    const correct = renderTask(manualTask({ verdict: 'correct' }), { mode: 'read_only', kind: 'exam' });
    const wrong = renderTask(manualTask({ verdict: 'incorrect' }), { mode: 'read_only', kind: 'exam' });

    assert.doesNotMatch(correct, /Правильный ответ/);
    assert.match(wrong, /Правильный ответ/);
});

test('код выводится блоком, файлы — списком; ответ-код без ответа не рисует пустую строку «Ответ»', () => {
    const html = renderTask(
        manualTask({ answer: '', code: 'print(1 < 2)', files: [{ url: 'https://x/f.png', name: 'f.png', mime: 'image/png' }, { url: 'https://x/a.zip', name: 'a.zip', mime: 'application/zip' }] }),
        { mode: 'read_only', kind: 'exam' },
    );

    assert.match(html, /sum-task-code-pre/);
    assert.match(html, /1 &lt; 2/);
    assert.match(html, /sum-task-files__img/);
    assert.match(html, /sum-task-files__link/);
    assert.doesNotMatch(html, /Ответ ученика:/);
});

test('подписи новых вердиктов и якорь задания', () => {
    assert.equal(VERDICT_LABEL.unanswered, 'Нерешено');
    assert.equal(VERDICT_LABEL.partial, 'Частично верно');

    const unanswered = renderTask(manualTask({ verdict: 'unanswered' }), { mode: 'read_only', kind: 'exam' });
    const partial = renderTask(manualTask({ verdict: 'partial' }), { mode: 'read_only', kind: 'exam' });

    assert.match(unanswered, /sv-unanswered">Нерешено</);
    assert.match(partial, /sv-partial">Частично верно</);
    assert.match(unanswered, /<div class="sum-task" id="u-abc123">/);
});

test('без якоря у корня задачи нет атрибута id', () => {
    const html = renderTask(manualTask({ anchor: undefined }), { mode: 'read_only', kind: 'exam' });

    assert.match(html, /<div class="sum-task">/);
});

test('условие и ответ ученика экранируются', () => {
    const html = renderTask(manualTask({ answer: '<script>x</script>' }), { mode: 'read_only', kind: 'exam' });

    assert.doesNotMatch(html, /<script>x<\/script>/);
    assert.match(html, /&lt;script&gt;/);
});

test('автозадание, зачтённое преподавателем: вместо «Засчитать» — красная «Отменить зачёт»', () => {
    const t = { n: 1, task_id: 7, verdict: 'correct', manual: false, manually_graded: true, score: 1, max_score: 1, condition: 'у' };
    const html = renderTask(t, MANAGE_EXAM);

    assert.match(html, /prof-btn-danger stg-uncredit">Отменить зачёт</);
    assert.doesNotMatch(html, /stg-credit"/);
});

test('работа: зачтённое автозадание тоже отменяется; ручное — нет', () => {
    const auto = { n: 1, task_submission_id: 21, task_id: 7, verdict: 'correct', gradable: false, manually_graded: true, condition: 'у' };
    const manual = { n: 2, task_submission_id: 22, task_id: 8, verdict: 'correct', gradable: true, manually_graded: true, condition: 'у' };
    const ctx = { mode: 'manage', kind: 'work', canGradeBatch: true };

    assert.match(renderTask(auto, ctx), /stg-uncredit/);
    assert.doesNotMatch(renderTask(manual, ctx), /stg-uncredit/);
});

test('Робо в работе предлагает 1 за код и 0 без кода, сохраняя выставленный балл', () => {
    const ctx = { mode: 'manage', kind: 'work', canGradeBatch: true };
    const robo = { robo: true, answer: '', score: 0, max_score: 1 };
    const gradeField = /class="stg-score"[^>]* value="([^"]*)"/;

    for (const [code, expected] of [['move()', '1'], ['0', '1'], [null, '0'], ['', '0'], [' \n\t', '0']]) {
        const html = renderTask(manualTask({ ...robo, code }), ctx);
        assert.equal(html.match(gradeField)?.[1], expected);
        assert.match(html, /stg-save">Оценить</);
    }
    const graded = renderTask(manualTask({ ...robo, code: 'move()', manually_graded: true }), ctx);
    assert.equal(graded.match(gradeField)?.[1], '0');
    assert.match(graded, /stg-save">Изменить оценку</);
});

test('код Робо подсвечивает Wiring и экранирует содержимое, остальные задания выводят код без этой подсветки', () => {
    const task = manualTask({ code: 'void setup() {\n  digitalWrite(8, HIGH); // <img src=x>\n}', robo: true });
    const html = renderTask(task);
    assert.match(html, /fs-hl-keyword">void/);
    assert.match(html, /fs-hl-function">setup/);
    assert.match(html, /fs-hl-builtin">digitalWrite/);
    assert.match(html, /fs-hl-number">8/);
    assert.match(html, /fs-hl-comment">\/\/ &lt;img src=x&gt;/);
    assert.doesNotMatch(html, /<img/);
    assert.doesNotMatch(renderTask({ ...task, robo: false }), /fs-hl-/);
});

test('гибридная проверка требует явно выбранного уровня, включая ноль', () => {
    const task = manualTask({ hybrid: true, score: null, levels: { 0: 'Нет решения', 1: 'Часть\nИЛИ', 2: '<полное>' }, criteria: [] });
    const html = renderTask(task, MANAGE_EXAM);
    assert.match(html, /Балл преподавателя/);
    assert.doesNotMatch(html, /value="0" checked/);
    assert.match(html, /Часть<br>ИЛИ/);
    assert.match(html, /&lt;полное&gt;/);
    assert.match(html, /Не приступал/);
    assert.doesNotMatch(html, /stg-save|>Оценить</);
    assert.match(renderTask({ ...task, score: 0, manually_graded: true }, MANAGE_EXAM), /value="0" checked/);
    assert.match(renderTask({ ...task, score: 0, not_started: true, manually_graded: true }, MANAGE_EXAM), /stg-not-started" checked/);
});

test('сумма гибридных критериев не подставляет ноль в незаполненный критерий', () => {
    const task = manualTask({ hybrid: true, score: null, criteria: [{ label: 'К1', max_points: 2, awarded: null }] });
    assert.match(renderTask(task, MANAGE_EXAM), /stgc-points" min="0" max="2" step="1" value=""/);
    assert.doesNotMatch(renderTask(task, { mode: 'read_only', kind: 'exam' }), /stg-points|stgc-points|stg-save/);
});


test('опубликованный бумажный ответ показывает начисленные баллы без формы', () => {
    const html = renderTask(manualTask({ hybrid: true, paper_answer: true, manual: undefined, score: 1, levels: { 0: 'Нет', 1: 'Часть', 2: 'Полное' } }), { mode: 'read_only', kind: 'exam' });
    assert.match(html, /<p class="sum-task-ans">Часть<\/p>/);
    assert.doesNotMatch(html, /Уровень 1/);
    assert.doesNotMatch(html, /stg-save|Ответ ученика:/);
});


test('ручное задание практики можно вернуть отдельно, но не из режима чтения', () => {
    const task = manualTask({ verdict: 'pending', can_return: true });
    const ctx = { mode: 'manage', kind: 'work', canGradeBatch: true };
    assert.match(renderTask(task, ctx), /stg-return/);
    assert.doesNotMatch(renderTask({ ...task, can_return: false }, ctx), /stg-return/);
    assert.doesNotMatch(renderTask(task, { ...ctx, mode: 'read_only' }), /stg-return/);
    const returned = renderTask({ ...task, verdict: 'returned', can_return: false }, ctx);
    assert.match(returned, /На доработке/);
    assert.doesNotMatch(returned, /stg-save/);
});

test('practice history is only available to staff for taskwise practice', () => {
    const task = manualTask();
    assert.match(renderTask(task, { mode: 'manage', kind: 'work', taskwisePractice: true }), /data-task-id="42"><summary>История попыток/);
    assert.doesNotMatch(renderTask(task, { mode: 'manage', kind: 'work' }), /wr-practice-history/);
    assert.doesNotMatch(renderTask(task, { mode: 'read_only', kind: 'work', taskwisePractice: true }), /wr-practice-history/);
});

test('practice review controls carry the revision of the displayed answer', () => {
    const task = manualTask({ verdict: 'pending', can_return: true, review_revision: 'f'.repeat(64) });
    const html = renderTask(task, { mode: 'manage', kind: 'work', canGradeBatch: true, taskwisePractice: true });
    assert.match(html, /data-review-revision="f{64}"/);
    assert.match(html, /stg-return/);
});
