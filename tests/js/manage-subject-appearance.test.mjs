import test from 'node:test';
import assert from 'node:assert/strict';
import { subjectsTable } from '../../src/js/profile/manage/directories.js';
import { subjectAppearanceTable, subjectColorOptions } from '../../src/js/profile/manage/avatars.js';

const row = { key: 'inf', name: 'Информатика', color: 'blue-6', avatar: '/avatar.png', groups: 1 };

test('учебный процесс показывает аватар, но не позволяет менять оформление через действия', () => {
    const data = { active: 1, archived: 0, view: 'active', rows: [row], edit: {} };
    const url = new URL('https://lms.test/profile/');
    const html = subjectsTable(data, url);
    assert.match(html, /\/avatar\.png/);
    assert.match(html, /data-directory-action="edit"/);
    assert.match(html, /data-directory-action="archive"/);
    assert.doesNotMatch(html, /data-directory-action="(?:color|avatar|clear-avatar)"/);
    assert.doesNotMatch(subjectsTable({ ...data, edit: null }, url), /Действия/);
});

test('оформление содержит независимые действия аватара и цвета даже для архива', () => {
    const subject = { ...row, entity: 'subject', archived: true, id: 8, url: row.avatar };
    const html = subjectAppearanceTable([subject], true, { blue: 'Синий' });
    assert.match(html, /Информатика \(архив\)/);
    assert.match(html, /data-avatar-row="subject-inf"/);
    assert.match(html, /data-avatar-pick/);
    assert.match(html, /data-avatar-clear/);
    assert.match(html, /data-color-pick="subject-inf"/);
    assert.match(html, /fs-color-blue-6/);
    assert.match(html, /<td data-subject-color-cell=""><button/);
    assert.match(html, /popovertarget="fs-color-subject-inf"/);
    assert.match(html, /data-color-menu="subject-inf" popover/);
    assert.match(html, /Синий 6/);
    assert.doesNotMatch(html, /<dialog/);
    const limited = subjectAppearanceTable([subject], false);
    assert.doesNotMatch(limited, /data-avatar-pick/);
    assert.match(limited, /data-color-pick/);
});

test('первый уровень показывает названия цветов и сброс, но не оттенки', () => {
    const html = subjectColorOptions(row, { blue: 'Синий', red: 'Красный' });
    assert.match(html, /data-color-family="blue" aria-current="true"/);
    assert.match(html, /data-color-family="red"/);
    assert.match(html, /data-subject-color="default"/);
    assert.doesNotMatch(html, /data-subject-color="blue-6"/);
    assert.match(subjectColorOptions({ color: null }, {}), /data-subject-color="default" aria-current="true"/);
});

test('второй уровень показывает все десять оттенков выбранного цвета и возврат', () => {
    const html = subjectColorOptions(row, { blue: 'Синий', red: 'Красный' }, 'blue');
    assert.match(html, /data-color-back/);
    assert.match(html, /data-subject-color="blue-6" aria-current="true"/);
    assert.deepEqual([...html.matchAll(/data-subject-color="([^"]+)"/g)].map(match => match[1]),
        Array.from({ length: 10 }, (_, shade) => `blue-${shade}`));
    assert.doesNotMatch(html, /data-color-family|red-/);
});
