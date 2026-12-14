import assert from 'node:assert/strict';
import test from 'node:test';
import { examTaskChips } from '../../src/js/profile/exams/exam-review.js';
import { resultCaption } from '../../src/js/profile/exams/exam-result.js';

test('в разборе экзамена навигация по заданиям вместо таблиц', () => {
    const html = examTaskChips({ units: [
        { number: '1', anchor: 'one', status: 'correct' },
        { number: '13', anchor: 'thirteen', status: 'unanswered' },
        { number: '14', anchor: 'fourteen', status: 'partial' },
    ] });
    assert.match(html, /wr-chip is-correct/);
    assert.match(html, /data-anchor="thirteen"/);
    assert.match(html, /wr-chip is-partial/);
    assert.doesNotMatch(html, /<table|Краткие ответы|Развёрнутые ответы/);
    assert.equal(examTaskChips({ tasks: [] }), '');
    assert.equal(resultCaption({ direction: 'ege', final: true, secondary: 50, secondary_max: 100, test_scale: true }), '50 из 100');
});
