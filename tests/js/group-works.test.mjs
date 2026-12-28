import test from 'node:test';
import assert from 'node:assert/strict';
import { matrixMark, matrixCounts } from '../../src/js/profile/group-works.js';

const tasks = [{ id: 1 }, { id: 2 }];

test('matrix separates completed, working and not started students', () => {
    const work = { tasks, students: [
        { all_answers_submitted: true, marks: ['correct', 'accepted'] },
        { all_answers_submitted: false, marks: ['pending', 'remaining'], task_details: { 1: { recorded: true } } },
        { all_answers_submitted: false, marks: ['pending', 'pending'], task_details: { 1: { recorded: false }, 2: { recorded: false } } },
    ] };
    assert.deepEqual(matrixCounts(work), { done: 1, working: 1, missing: 1 });
    assert.equal(matrixMark(work.students[2], tasks[0], 0), 'remaining');
});
