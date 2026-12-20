import assert from 'node:assert/strict';
import test from 'node:test';

import { FS_LMS_API } from '../../src/js/profile/api.js';
import { exportSubject, importDescription, prepareSubjectImport } from '../../src/js/profile/manage/subject-transfer.js';

const config = {
    edit: { nonce: 'subject', actions: { getPreviewJson: 'preview_json', importJson: 'import_json' } },
    bundle: { nonce: 'zip', allowStudents: false, actions: { getPreviewZip: 'preview_zip', importZip: 'import_zip', exportZip: 'export_zip' } },
};

test('предпросмотр получает тот же файл, который пойдёт на импорт только после подтверждения', async () => {
    const calls = [];
    FS_LMS_API.request = async (action, nonce, params) => {
        calls.push([action, nonce, params]);
        return { importable: true, subject_name: 'Информатика', counts: { 'Задания': 2, 'Статьи': 0 } };
    };
    const file = new File(['mock'], 'subject.ZIP');
    const zip = await prepareSubjectImport(file, config);
    assert.deepEqual(calls, [['preview_zip', 'zip', { bundle: file }]]);
    assert.match(importDescription(zip.preview), /Информатика.*Задания: 2/s);
    assert.doesNotMatch(importDescription(zip.preview), /Статьи/);
    await zip.submit();
    assert.deepEqual(calls[1], ['import_zip', 'zip', { bundle: file }]);

    const json = await prepareSubjectImport(new File(['{}'], 'subject.json'), config);
    assert.deepEqual(calls[2], ['preview_json', 'subject', { json: '{}' }]);
    await json.submit();
    assert.deepEqual(calls[3], ['import_json', 'subject', { json: '{}' }]);
    await assert.rejects(prepareSubjectImport(new File(['bad'], 'subject.json'), config), /JSON-файл/);
    assert.equal(calls.length, 4);
});

test('ZIP из Manage включает учеников только при выданном сервером разрешении', async () => {
    const calls = [];
    FS_LMS_API.request = async (action, nonce, params) => {
        calls.push([action, nonce, params]);
        return { url: '/bundle.zip', warnings: ['Медиа пропущено'] };
    };
    const anchor = { click() { this.clicked = true; }, remove() {} };
    globalThis.document = { createElement: () => anchor, body: { append() {} } };
    const form = new FormData();
    form.set('format', 'zip');
    form.set('media', 'on');
    form.set('students', 'on');

    assert.equal(await exportSubject('inf', config, form), 'Медиа пропущено');
    assert.deepEqual(calls[0], ['export_zip', 'zip', { key: 'inf', include_curriculum: 0, include_media: 1, include_students: 0 }]);
    assert.equal(anchor.href, '/bundle.zip');
    assert.equal(anchor.clicked, true);

    await exportSubject('inf', { ...config, bundle: { ...config.bundle, allowStudents: true } }, form);
    assert.equal(calls[1][2].include_students, 1);
});
