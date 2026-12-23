import test from 'node:test';
import assert from 'node:assert/strict';
import { commonExpulsionGroups, expulsionTargets } from '../../src/js/admin/modules/bulk-expulsion.js';

const record = (group_id, record_id) => ({ group_id, record_id, subject_name: 'Информатика', group_title: 'Группа ' + group_id });
const students = [
    { id: '1', enrollments: [record(10, 100), record(20, 200)] },
    { id: '2', enrollments: [record(10, 101), record(30, 301)] },
];

test('one shared group maps to an explicit enrollment of every selected student', () => {
    assert.deepEqual(commonExpulsionGroups(students), [{ id: 10, label: 'Информатика — Группа 10' }]);
    assert.deepEqual(expulsionTargets(students, '10'), [
        { student_id: '1', record_id: 100 }, { student_id: '2', record_id: 101 },
    ]);
});

test('no common group, missing records or ambiguous group never produce a partial batch', () => {
    assert.deepEqual(commonExpulsionGroups([{ id: 1, enrollments: [record(10, 100)] }, { id: 2, enrollments: [record(20, 200)] }]), []);
    assert.deepEqual(expulsionTargets(students, 20), []);
    assert.deepEqual(expulsionTargets(students, ''), []);
    assert.deepEqual(expulsionTargets([...students, { id: 3, enrollments: [] }], 10), []);
    assert.deepEqual(expulsionTargets([...students, { id: 3, enrollments: [record(10, 10), record(10, 11)] }], 10), []);
    assert.deepEqual(expulsionTargets([{ id: 3, enrollments: {} }], 10), []);
});
