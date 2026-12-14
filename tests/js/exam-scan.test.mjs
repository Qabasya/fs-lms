import assert from 'node:assert/strict';
import test from 'node:test';
import { scanCard } from '../../src/js/profile/exams/exam-scan.js';
import { FS_LMS_API } from '../../src/js/profile/api.js';

test('скан один, имя экранировано, кнопка замены требует причину для утверждённой работы', () => {
    const scan = { name: '<Работа>.pdf', size: 1048576, open_url: '/scan?v=1', download_url: '/scan?v=1&download=1' };
    const html = scanCard(scan, { editable: true, approved: true });
    assert.match(html, /&lt;Работа&gt;\.pdf/);
    assert.match(html, /1 МБ/);
    assert.match(html, /Заменить файл/);
    assert.match(html, /<textarea rows="1"[^>]*data-scan-reason/);
    assert.equal((html.match(/type="file"/g) || []).length, 1);
    assert.doesNotMatch(scanCard(scan), /type="file"|data-scan-reason/);
    assert.equal(scanCard(null), '');
    assert.match(scanCard(null, { editable: true }), /Добавить файл/);
});

test('загрузка передаёт PDF через multipart API вместе с версией и nonce', async () => {
    const originalFetch = globalThis.fetch;
    const originalWindow = globalThis.window;
    globalThis.window = { fsProfile: { ajax: { url: '/ajax' } } };
    try {
        globalThis.fetch = async (url, { body, headers }) => {
            assert.equal(url, '/ajax');
            assert.ok(body instanceof FormData);
            assert.equal(body.get('action'), 'upload_exam_scan');
            assert.equal(body.get('security'), 'nonce');
            assert.equal(body.get('result_version'), '3');
            assert.equal(body.get('scan').name, 'a.pdf');
            assert.equal(await body.get('scan').text(), '%PDF');
            assert.equal(headers['Content-Type'], undefined);
            return { json: async () => ({ success: true, data: { result_version: 4 } }) };
        };
        const result = await FS_LMS_API.request('upload_exam_scan', 'nonce', { scan: new File(['%PDF'], 'a.pdf', { type: 'application/pdf' }), result_version: 3 });
        assert.equal(result.result_version, 4);
    } finally {
        globalThis.fetch = originalFetch;
        globalThis.window = originalWindow;
    }
});
