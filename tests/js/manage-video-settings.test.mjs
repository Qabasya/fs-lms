import test from 'node:test';
import assert from 'node:assert/strict';
import { videoSettingsHtml, pendingVideoHtml, recordingPayload } from '../../src/js/profile/manage/video-settings.js';
import { hmacSecretValue } from '../../src/js/profile/manage/hmac-secret.js';
import { manageSettingsLocation } from '../../src/js/profile/zone-navigation.js';

const settings = { hmac_configured: true, constants: [{ name: 'FS_LMS_S3_SECRET', configured: true, description: 'Secret key' }], edit: { actions: {} } };

test('video settings display masks and administrators only receive action UI', () => {
    const html = videoSettingsHtml(settings);
    assert.match(html, /FS_LMS_S3_SECRET<\/strong><span class="stc stc-ok">Задан/);
    assert.match(html, /data-video-export/);
    assert.match(html, /data-video-pending/);
    assert.match(html, /data-hmac-generate/);
    const readonly = videoSettingsHtml({ ...settings, edit: null });
    assert.doesNotMatch(readonly, /data-hmac-generate|data-video-export|data-video-pending/);
    assert.equal(manageSettingsLocation(new URL('https://example.test/profile/?tab=integrations#s3')).anchor, 's3');
});

test('HMAC generation uses 32 random bytes without making requests', () => {
    const crypto = { getRandomValues(bytes) { assert.equal(bytes.length, 32); return bytes.fill(0xaf); } };
    assert.equal(hmacSecretValue(crypto), 'af'.repeat(32));
});

test('missing recordings render escaped values and preserve unsaved row drafts', () => {
    const lesson = { id: 12, group_name: '<group>', topic: 'Topic', scheduled_at: 'date', candidates: [{ id: 5, s3_key: '<file>', recorded_at: 'date' }] };
    const html = pendingVideoHtml({ lessons: [lesson], count: 1 }, new Map([['12', { recording: '5', url: 'https://example.test/"' }]]));
    assert.match(html, /&lt;group&gt;/);
    assert.match(html, /&lt;file&gt;/);
    assert.match(html, /value="5" data-video-recording/);
    assert.match(html, /value="https:\/\/example.test\/&quot;"/);
    assert.doesNotMatch(html, /<group>|<file>/);
    assert.match(pendingVideoHtml({ lessons: [], count: 0 }), /Занятий без записи нет/);
});

test('attachment and manual URL keep existing AJAX field contracts and reject empty inputs', () => {
    const row = { dataset: { videoLesson: '12' }, querySelector: selector => ({ value: selector === '[data-video-recording]' ? '5' : ' s3://bucket/recording ' }) };
    assert.deepEqual(recordingPayload(row, 'attach'), { group_lesson_id: '12', recording_id: '5' });
    assert.deepEqual(recordingPayload(row, 'setUrl'), { group_lesson_id: '12', recording_url: 's3://bucket/recording' });
    assert.equal(recordingPayload({ ...row, querySelector: () => ({ value: '' }) }, 'setUrl'), null);
});
