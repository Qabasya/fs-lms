import assert from 'node:assert/strict';
import test from 'node:test';
import { practiceHistoryHtml } from '../../src/js/profile/work-review.js';

test('practice history shows just the submitted answers and paginates without grading controls', () => {
    const html = practiceHistoryHtml({
        attempts: [{ number: 21, submitted_at: '2026-12-25 12:00:00', verdict: 'pending', answer: '<script>bad</script>', code: '<tag>', score: null }],
        page: 1, pages: 2,
    });
    assert.match(html, /Попытка 21/);
    assert.match(html, /Отправлено на проверку/);
    assert.match(html, /&lt;script&gt;bad/);
    assert.match(html, /&lt;tag&gt;/);
    assert.match(html, /Страница 1 из 2/);
    assert.match(html, /data-history-page="0" disabled/);
    assert.doesNotMatch(html, /stg-save|<script>/);
});

test('practice history has a clear empty state', () => {
    assert.match(practiceHistoryHtml({ attempts: [], page: 1, pages: 1 }), /Попыток пока нет/);
});

test('legacy preliminary checks display their original verdict without points', () => {
    const html = practiceHistoryHtml({
        attempts: [{ number: 1, submitted_at: '2026-12-25 12:00:00', verdict: 'incorrect', answer: 'wrong', score: null, preliminary: true }],
        page: 1, pages: 1,
    });
    assert.match(html, /Предварительная проверка/);
    assert.match(html, /Неверно/);
    assert.doesNotMatch(html, / б\./);
});
