import assert from 'node:assert/strict';
import test from 'node:test';
import { examFormSnapshot } from '../../src/js/profile/exams/exam-form-dismiss.js';

test('снимок формы учитывает значения кастомных пикеров, textarea и состояние чекбоксов', () => {
    const fields = [{ value: '1' }, { value: 'Причина' }, { value: 'on', checked: false }];
    const form = { querySelectorAll: selector => { assert.equal(selector, 'input, textarea, select, [data-field-picker]'); return fields; } };
    const initial = examFormSnapshot(form);
    fields[0].value = '2';
    assert.notEqual(examFormSnapshot(form), initial);
    fields[0].value = '1';
    fields[2].checked = true;
    assert.notEqual(examFormSnapshot(form), initial);
    fields[2].checked = false;
    assert.equal(examFormSnapshot(form), initial);
});
