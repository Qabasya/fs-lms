import test from 'node:test';
import assert from 'node:assert/strict';
import { coreConfigPatch, commitCoreConfig, coreConfigHtml, consultationHtml } from '../../src/js/profile/manage/config-settings.js';
import { manageSettingsLocation } from '../../src/js/profile/zone-navigation.js';

const data = {
    test_env: { value: true, editable: false, defined_in_config: true },
    otp_bypass_code: { configured: true, editable: true, defined_in_config: false },
    enc_key_set: true, hash_salt_set: false, edit: { actions: {} },
};

test('core config keeps masks and constant locks independent of admin permission', () => {
    const html = coreConfigHtml(data);
    assert.match(html, /name="test_env"[^>]*checked disabled/);
    assert.match(html, /name="otp_bypass_code"[^>]*placeholder="Код задан"/);
    assert.doesNotMatch(html, /type="password"[^>]*value=/);
    assert.match(html, /data-generate-key/);
    const readonly = coreConfigHtml({ ...data, edit: null });
    assert.match(readonly, /name="otp_bypass_code"[^>]* disabled/);
    assert.doesNotMatch(readonly, /data-generate-key|type="submit"|name="clear_otp_bypass_code"/);
});

test('OTP patch preserves a stored value unless replaced or explicitly cleared', () => {
    const initial = { test_env: '0', otp_bypass_code: '', clear_otp_bypass_code: '0' };
    assert.equal(coreConfigPatch(initial, initial), null);
    assert.deepEqual(coreConfigPatch({ ...initial, test_env: '1' }, initial), { test_env: '1' });
    assert.deepEqual(coreConfigPatch({ ...initial, otp_bypass_code: ' 123456 ' }, initial), { otp_bypass_code: '123456' });
    assert.deepEqual(coreConfigPatch({ ...initial, clear_otp_bypass_code: '1', otp_bypass_code: 'new' }, initial), { otp_bypass_code: '' });
    assert.equal(coreConfigPatch({}, initial), null);
    assert.deepEqual(commitCoreConfig(initial, { ...initial, otp_bypass_code: 'new', clear_otp_bypass_code: '1' }), initial);
});

test('consultation has a separate form with escaped URL and valid appearance anchor', () => {
    const html = consultationHtml({ consultation_url: 'https://example.test/"', edit: null });
    assert.match(html, /value="https:\/\/example.test\/&quot;" disabled/);
    assert.doesNotMatch(html, /type="submit"|otp_bypass_code/);
    assert.equal(manageSettingsLocation(new URL('https://example.test/profile/?tab=appearance#consultation')).anchor, 'consultation');
});
