import assert from 'node:assert/strict';
import test from 'node:test';

import { directorySubmission, directoryFields, holidayRanges } from '../../src/js/profile/manage/directory-forms.js';

function form(entries) {
    const data = new FormData();
    for (const [key, value] of entries) data.append(key, value);
    return data;
}

test('форма периода сохраняет совместимый payload и отличает удаление всех выходных от обычной даты', () => {
    const data = form([['name', 'Зима'], ['start_date', '2026-12-01'], ['end_date', '2027-02-28'], ['is_current', 'on'],
        ['holiday_from', '2026-12-31'], ['holiday_until', '2027-01-03']]);
    assert.deepEqual(directorySubmission('periods', { id: 'winter' }, data), {
        action: 'save', params: {
            id: 'winter', action_type: 'edit', name: 'Зима', start_date: '2026-12-01', end_date: '2027-02-28',
            is_current: '1', holiday_ranges: '[{"from":"2026-12-31","until":"2027-01-03"}]',
        },
    });
    data.delete('holiday_from');
    data.delete('holiday_until');
    assert.equal(directorySubmission('periods', { id: 'winter' }, data).params.holiday_ranges, '[]');
    assert.deepEqual(holidayRanges(['2027-01-02', '2026-12-31', '2027-01-01', '2027-01-02', '2027-01-04']), [
        { from: '2026-12-31', until: '2027-01-02' }, { from: '2027-01-04', until: '2027-01-04' },
    ]);
});

test('правка кабинета сохраняет отключённый статус и даёт снять архивное назначение', () => {
    const row = { id: 8, name: '<Кабинет>', seats: 0, is_active: false, allowed_subjects: ['arc', 'missing'] };
    const markup = directoryFields('rooms', row, [{ key: 'arc', name: 'Старый', archived: true }, { key: 'hidden', name: 'Скрытый', archived: true }]);
    assert.match(markup, /&lt;Кабинет&gt;/);
    assert.match(markup, /value="arc" checked/);
    assert.match(markup, /value="missing" checked/);
    assert.doesNotMatch(markup, /value="hidden"/);
    assert.deepEqual(directorySubmission('rooms', row, form([['name', 'Кабинет'], ['seats', '0']])), {
        action: 'save', params: { room_id: 8, name: 'Кабинет', seats: '0', is_active: '0', allowed_subjects: [] },
    });
});

test('редактор предмета сохраняет существующий ключ и передаёт 0 при создании без банка', () => {
    const markup = directoryFields('subjects', { key: 'old', name: 'Предмет <1>' }, []);
    assert.match(markup, /name="name" value="Предмет &lt;1&gt;" required/);
    assert.equal((markup.match(/<input\b/g) || []).length, 1);
    const data = form([['name', 'Новый'], ['key', 'new'], ['tasks_count', '0']]);
    assert.deepEqual(directorySubmission('subjects', { key: 'old' }, data), { action: 'save', params: { key: 'old', name: 'Новый' } });
    assert.deepEqual(directorySubmission('subjects', null, data), { action: 'create', params: { key: 'new', name: 'Новый', tasks_count: '0' } });
});
