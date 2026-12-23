import test from 'node:test';
import assert from 'node:assert/strict';
import { adSyncSettingsHtml, adSettingsPayload, adSaveWarning, adReportHtml, runAdFullSync } from '../../src/js/profile/manage/adsync-settings.js';
import { configuredChip, statusChip } from '../../src/js/profile/manage/status-chip.js';
import { pickerButtonHtml } from '../../src/js/profile/picker.js';
import { settingsForms } from '../../src/js/profile/manage/settings-forms.js';

const settings = {
    server_url: 'https://example.test', hmac_configured: true, cert_status: 'missing',
    excluded_usernames: ['<test>'], provision_subjects: ['math'], subjects: [{ key: 'math', name: 'Математика' }], reconcile_apply: false,
    status: { counts: { pending: 2, failed: 1, dead: 0 }, last_error: '<network>' }, edit: { actions: {} },
};

test('AdSync uses compact pickers and shared status badges; viewers have no mutating controls', () => {
    const html = adSyncSettingsHtml(settings);
    assert.match(html, /class="kp-btn kp-btn-sm"/);
    assert.doesNotMatch(pickerButtonHtml('Learning'), /kp-btn-sm/);
    assert.equal(configuredChip(true), '<span class="stc stc-ok">Задан</span>');
    assert.equal(configuredChip(false), '<span class="stc stc-no">Не задан</span>');
    assert.equal(statusChip('<Ожидание>', 'wait'), '<span class="stc stc-wait">&lt;Ожидание&gt;</span>');
    assert.equal(statusChip('Статус', 'invalid'), '<span class="stc stc-none">Статус</span>');
    assert.match(html, /class="stc stc-no">Файл не найден/);
    assert.match(html, /&lt;test&gt;/);
    assert.match(html, /&lt;network&gt;/);
    assert.match(html, /data-ad-action="retry" disabled/);
    const readonly = adSyncSettingsHtml({ ...settings, edit: null });
    assert.doesNotMatch(readonly, /data-ad-action=|data-hmac-generate|type="submit"/);
    assert.match(readonly, /name="server_url"[^>]+disabled/);
    assert.match(readonly, /data-ad-refresh/);
    assert.match(adReportHtml([{ username: '<user>', status: 'error', message: '<message>' }]), /stc-no">Ошибка/);
    assert.doesNotMatch(adReportHtml([{ username: '<user>', status: 'error', message: '<message>' }]), /<user>|<message>/);
});

test('AD settings preserve arrays, normalize logins, and confirm only dangerous transitions', () => {
    const old = adSettingsPayload('https://example.test/', 'TEST', ['math'], false);
    assert.deepEqual(old, { server_url: 'https://example.test', excluded_usernames: 'test', provision_subjects: ['math'], reconcile_apply: '0' });
    assert.equal(adSaveWarning(adSettingsPayload('https://example.test', 'test; TEST', [], false), old), '');
    const next = adSettingsPayload('https://example.test', 'test, NEW; new', ['math', 'inf'], true);
    assert.deepEqual(next.provision_subjects, ['inf', 'math']);
    assert.equal(next.excluded_usernames, 'test\nnew');
    assert.match(adSaveWarning(next, old), /безвозвратные удаления.*\(1\)/);
    assert.match(adSaveWarning(next, old), /отключать лишние/);
});

test('full sync runs start, resumable step phases, and finish without transmitting passwords', async () => {
    const calls = [];
    const responses = [
        { run_id: 'run', total: 4, processed: 1, rows: [] },
        { run_id: 'run', total: 4, processed: 4, rows: [] },
        { run_id: 'run', total: 4, processed: 4, rows: [], ok: true },
    ];
    const progress = [];
    const result = await runAdFullSync(async (action, params) => { calls.push([action, params]); return responses.shift(); }, (data, phase) => progress.push([phase, data.processed]));
    assert.deepEqual(calls, [
        ['sync', { phase: 'start', run_id: '' }], ['sync', { phase: 'step', run_id: 'run' }], ['sync', { phase: 'finish', run_id: 'run' }],
    ]);
    assert.deepEqual(progress, [['start', 1], ['step', 4], ['finish', 4]]);
    assert.equal(result.ok, true);
});

test('full sync halts on network failure, skipped delivery, or no progress without replaying writes', async () => {
    for (const step of [new Error('Network'), { skipped: 'Офис недоступен' }, { run_id: 'run', total: 4, processed: 0 }]) {
        let calls = 0;
        await assert.rejects(runAdFullSync(async () => {
            calls++;
            if (calls === 1) return { run_id: 'run', total: 4, processed: 0 };
            if (step instanceof Error) throw step;
            return step;
        }, () => {}));
        assert.equal(calls, 2);
    }
});

test('shared form confirms destructive edits before write and preserves draft on cancellation', async t => {
    const previousWindow = globalThis.window;
    globalThis.window = { addEventListener() {}, removeEventListener() {}, confirm: () => false };
    t.after(() => { globalThis.window = previousWindow; });
    const field = { name: 'excluded_usernames', type: 'text', value: 'old', disabled: false, matches() { return this.disabled; } };
    const status = {};
    const form = {
        elements: [field], reportValidity: () => true, querySelector: () => status,
        addEventListener(_, fn) { this.submit = fn; }, removeEventListener() {}, setAttribute() {}, removeAttribute() {},
    };
    let allowed = false, writes = 0, saved;
    const forms = settingsForms();
    forms.bind(form, async () => { writes++; return { message: 'OK' }; }, {
        confirm: async () => allowed, onSaved: (payload, result) => { saved = [payload, result]; },
    });
    field.value = 'new';
    await form.submit({ preventDefault() {} });
    assert.equal(writes, 0);
    assert.equal(field.value, 'new');
    assert.equal(field.disabled, false);
    assert.equal(forms.canLeave(), false);
    allowed = true;
    await form.submit({ preventDefault() {} });
    assert.equal(writes, 1);
    assert.deepEqual(saved, [{ excluded_usernames: 'new' }, { message: 'OK' }]);
    assert.equal(forms.canLeave(), true);
    forms.dispose();
});
