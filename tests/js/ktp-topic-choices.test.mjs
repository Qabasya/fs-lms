import assert from 'node:assert/strict';
import { test } from 'node:test';
import { availableTopics, topicChoices } from '../../src/js/profile/ktp/ktp-calendar-model.js';

const theme = (id, order, options = {}) => ({
    group_lesson_id: id, lesson_id: id, course_order: order, part: 1, total_parts: 1, ...options,
});

test('дополнительный разбор не меняет следующую основную тему', () => {
    const themes = [
        theme(1, 0, { scheduled_at: '2026-09-01 10:00:00' }),
        theme(2, 1, { scheduled_at: '2026-09-02 10:00:00' }),
        theme(4, 3, { supplementary: true, scheduled_at: '2026-09-03 10:00:00' }),
        theme(3, 2),
        theme(5, 4, { supplementary: true }),
        theme(6, 5, { scheduled_at: '2026-09-05 10:00:00' }),
    ];
    const { next, main, supplementary } = topicChoices(themes, '2026-09-04 10:00:00');
    assert.equal(next.group_lesson_id, 3);
    assert.deepEqual(main.map(t => t.group_lesson_id), [3]);
    assert.deepEqual(supplementary.map(t => t.group_lesson_id), [5]);
});

test('пул назначения и замены исключает занятые темы, дубли и старые продолжения', () => {
    const themes = [
        theme(1, 0, { scheduled_at: '2026-09-01 10:00:00' }),
        theme(2, 0, { lesson_id: 1 }),
        theme(3, 2, { part: 2, total_parts: 2 }),
        theme(4, 1, { total_parts: 2 }),
        theme(5, 6),
        theme(6, 4, { lesson_draft: true }),
        theme(7, 5),
        theme(8, 6, { lesson_id: 5 }),
    ];
    assert.deepEqual(availableTopics(themes).map(t => t.group_lesson_id), [6, 7, 5]);
    assert.equal(topicChoices(themes, '2026-09-02 10:00:00').next.group_lesson_id, 7);
});

test('пул не предлагает отменённые, проведённые и защищённые темы без даты', () => {
    const themes = [
        theme(1, 0, { status: 'cancelled' }),
        theme(2, 1, { status: 'held' }),
        theme(3, 2, { can_move: false }),
        theme(4, 3, { status: 'scheduled' }),
    ];
    assert.deepEqual(availableTopics(themes).map(t => t.group_lesson_id), [4]);
});

test('подсказка учитывает время внутри дня, пропускает занятое и не начинает курс заново', () => {
    const themes = [
        theme(4, 3, { scheduled_at: '2026-09-02 17:00:00' }),
        theme(1, 0),
        theme(2, 1, { scheduled_at: '2026-09-02 09:00:00' }),
        theme(3, 2),
        theme(5, null),
    ];
    assert.equal(topicChoices(themes, '2026-09-02 08:00:00').next.group_lesson_id, 1);
    assert.equal(topicChoices(themes, '2026-09-02 12:00:00').next.group_lesson_id, 3);
    const after = topicChoices(themes, '2026-09-02 19:00:00');
    assert.equal(after.next, undefined);
    assert.deepEqual(after.main.map(t => t.group_lesson_id), [1, 3, 5]);
});
