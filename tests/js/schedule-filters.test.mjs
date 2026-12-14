import assert from 'node:assert/strict';
import test from 'node:test';
import { matchesScheduleFilters, scheduleFilterOptions } from '../../src/js/profile/dashboard.js';
import { readScheduleMode } from '../../src/js/profile/schedule-view.js';

test('schedule filters intersect by IDs; missing fields do not match', () => {
    const event = { subject_key: 'inf', group_id: 1, teacher_id: 6, room_id: 3 };
    assert.ok(matchesScheduleFilters(event, { subject_key: 'inf', teacher_id: '6', room_id: '3' }));
    assert.ok(!matchesScheduleFilters(event, { subject_key: 'inf', teacher_id: '7' }));
    assert.ok(!matchesScheduleFilters({ kind: 'exam' }, { group_id: '1' }));
    assert.ok(matchesScheduleFilters({ kind: 'exam' }, { group_id: '' }));
});

test('group options follow the selected subject and deduplicate by ID', () => {
    const a = { subject_key: 'inf', group_id: 1, group_name: 'A' };
    const b = { subject_key: 'math', group_id: 2, group_name: 'B' };
    assert.deepEqual(scheduleFilterOptions([a, a, b], 'group_id', 'group_name', 'inf'), [{ value: '1', label: 'A' }]);
});

test('schedule preferences are user specific and tolerate unavailable storage', () => {
    Object.defineProperty(globalThis, 'localStorage', {
        configurable: true,
        value: { getItem: key => ({ 'fsProfScheduleMode:1': 'week', 'fsProfScheduleMode:2': 'invalid' })[key] },
    });
    try {
        assert.equal(readScheduleMode(1), 'week');
        assert.equal(readScheduleMode(2), 'today');
        assert.equal(readScheduleMode(3), 'today');
        globalThis.localStorage.getItem = () => { throw new Error('blocked'); };
        assert.equal(readScheduleMode(1), 'today');
    } finally {
        delete globalThis.localStorage;
    }
});
