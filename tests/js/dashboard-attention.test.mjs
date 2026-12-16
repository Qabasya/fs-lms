import assert from 'node:assert/strict';
import { test } from 'node:test';
import { attentionTarget } from '../../src/js/profile/dashboard.js';

test('все строки внимания несут адрес собственной группы, ученика и месяца', () => {
    const item = { group_id: 12, person_id: 33, date: '2026-11-28' };
    for (const [kind, screen] of Object.entries({
        missing_topic: 'ktp', journal: 'journal', fill: 'journal',
        absence: 'summary', homework: 'summary', review: 'works', to_review: 'works',
    })) {
        assert.deepEqual(attentionTarget(kind, item), {
            screen, groupId: 12,
            personId: screen === 'summary' ? 33 : null,
            date: ['journal', 'ktp'].includes(screen) ? '2026-11-28' : '',
        });
    }
    assert.equal(attentionTarget('review', { group_id: null }), null);
});
