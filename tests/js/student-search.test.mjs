import assert from 'node:assert/strict';
import test from 'node:test';

import { matchStudents, studentSearchHtml, wireStudentSearch } from '../../src/js/profile/student-search.js';

const students = [
    { person_id: 1, name: 'Иванов Семён', groups: [1] },
    { person_id: 2, name: 'Сёмин Борис <Б>', groups: [1] },
    { person_id: 3, name: 'Семёнов Антон', groups: [1, 2] },
];

function node() {
    const listeners = new Map();
    const attrs = new Map();
    return {
        hidden: true,
        addEventListener: (type, fn) => listeners.set(type, fn),
        removeEventListener: type => listeners.delete(type),
        setAttribute: (name, value) => attrs.set(name, value),
        removeAttribute: name => attrs.delete(name),
        getAttribute: name => attrs.get(name),
        fire(type, details = {}) {
            const event = { preventDefault() { this.prevented = true; }, stopPropagation() { this.stopped = true; }, ...details };
            listeners.get(type)?.(event);
            return event;
        },
    };
}

function searchFixture() {
    const list = { ...node(), id: 'sumSearchList', querySelectorAll: () => options };
    const status = node();
    let markup = '';
    let options = [];
    Object.defineProperty(list, 'innerHTML', {
        get: () => markup,
        set(html) {
            markup = html;
            options = [...html.matchAll(/id="([^"]+)" role="option"[^>]+data-i="(\d+)"/g)].map(([, id, i]) => ({
                ...node(), id, dataset: { i }, classList: { toggle() {} }, scrollIntoView() {},
            }));
        },
    });
    const root = { querySelector: sel => ({ '[role="listbox"]': list, '[role="status"]': status })[sel] };
    const input = { ...node(), value: '', closest: () => root };
    const picked = [];
    const destroy = wireStudentSearch(input, students, () => '<Группа А>', id => picked.push(id));
    return { input, list, status, picked, destroy };
}

test('поиск учитывает начало слов, приоритет фамилии и е/ё', () => {
    const ids = query => matchStudents(students, query).map(s => s.person_id);
    assert.deepEqual(ids(' СЕМ '), [3, 2, 1]);
    assert.deepEqual(ids('ИВАНОВ семен'), [1]);
    assert.deepEqual(ids('мен'), []);
    assert.deepEqual(ids(' '), []);
    assert.match(studentSearchHtml('sumSearch'), /aria-label="Поиск ученика по ФИО".*aria-controls="sumSearchList"/s);
});

test('Escape отменяет выбор, стрелка переоткрывает список, Enter подтверждает активную подсказку', () => {
    const { input, list, picked } = searchFixture();
    input.value = 'сем';
    input.fire('input');
    assert.match(list.innerHTML, /Сёмин Борис &lt;Б&gt;.*&lt;Группа А&gt;/s);
    assert.equal(input.getAttribute('aria-activedescendant'), 'sumSearchList-0');
    input.fire('keydown', { key: 'ArrowDown' });
    assert.equal(input.getAttribute('aria-activedescendant'), 'sumSearchList-1');

    const escape = input.fire('keydown', { key: 'Escape' });
    assert.ok(escape.prevented && escape.stopped);
    assert.equal(input.value, 'сем');
    assert.equal(input.getAttribute('aria-expanded'), 'false');
    assert.equal(input.getAttribute('aria-activedescendant'), undefined);
    input.fire('keydown', { key: 'Enter' });
    assert.deepEqual(picked, []);

    input.fire('keydown', { key: 'ArrowUp' });
    assert.equal(input.getAttribute('aria-activedescendant'), 'sumSearchList-2');
    input.fire('keydown', { key: 'Enter', isComposing: true });
    assert.deepEqual(picked, []);
    input.fire('keydown', { key: 'Enter' });
    assert.deepEqual(picked, [1]);
    assert.equal(input.value, '');
    assert.equal(list.hidden, true);
});

test('пустая выдача, очистка, потеря фокуса и демонтаж не подтверждают ученика', () => {
    const { input, list, status, picked, destroy } = searchFixture();
    input.value = 'нет совпадений';
    input.fire('input');
    assert.equal(status.textContent, 'Никого не нашлось');
    assert.equal(list.hidden, true);
    input.fire('keydown', { key: 'Escape' });
    assert.equal(status.hidden, true);

    input.value = 'сем';
    input.fire('input');
    const option = list.querySelectorAll()[0];
    const target = { closest: () => option };
    assert.equal(list.fire('mousedown', { button: 0, target }).prevented, true);
    assert.deepEqual(picked, []);
    list.fire('click', { target });
    assert.deepEqual(picked, [3]);

    input.value = 'сем';
    input.fire('input');
    input.fire('blur');
    list.fire('click', { target });
    input.fire('focus');
    input.value = '';
    input.fire('input');
    assert.equal(list.hidden, true);
    destroy();
    input.value = 'сем';
    input.fire('input');
    list.fire('click', { target });
    assert.equal(list.hidden, true);
    assert.deepEqual(picked, [3]);
});
