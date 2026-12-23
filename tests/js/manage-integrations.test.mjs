import test from 'node:test';
import assert from 'node:assert/strict';
import { integrationPatch, commitIntegrationFields, integrationSettingsHtml } from '../../src/js/profile/manage/integration-settings.js';
import { manageSettingsLocation } from '../../src/js/profile/zone-navigation.js';

const fields = [
    { name: 'site', label: 'Site key', type: 'text', value: 'public' },
    { name: 'token', label: 'Server key', type: 'password', configured: true },
    { name: 'locked', label: 'Locked key', type: 'password', configured: true, locked: true, constant: 'WP_CONST' },
];
const section = { id: 'test', title: 'Test', description: 'Integration', fields, edit: { actions: {} } };

test('integration fields send only changed public data or explicitly replaced/removed secrets', () => {
    const initial = { site: 'public', token: '', clear_token: '0' };
    assert.equal(integrationPatch(fields, initial, initial), null);
    assert.deepEqual(integrationPatch(fields, { ...initial, site: '' }, initial), { site: '' });
    assert.deepEqual(integrationPatch(fields, { ...initial, site: 'other', token: '  ' }, initial), { site: 'other' });
    assert.deepEqual(integrationPatch(fields, { ...initial, token: 'secret' }, initial), { token: 'secret' });
    assert.deepEqual(integrationPatch(fields, { ...initial, clear_token: '1', token: 'secret' }, initial), { token: '' });
    assert.equal(integrationPatch(fields, { ...initial, locked: 'forged' }, initial), null);
    assert.deepEqual(commitIntegrationFields(fields, { ...initial, clear_token: '1', token: 'secret' }), initial);
});

test('integration markup never prefills passwords and does not expose edit controls for locked fields or viewers', () => {
    const html = integrationSettingsHtml({ ...section, fields: fields.map(field => ({ ...field, value: field.type === 'password' ? 'do-not-render' : field.value })) });
    assert.doesNotMatch(html, /do-not-render/);
    assert.match(html, /name="token" autocomplete="new-password" placeholder="Ключ задан"/);
    assert.match(html, /name="locked"[^>]+disabled/);
    assert.doesNotMatch(html, /name="clear_locked"/);
    const readonly = integrationSettingsHtml({ ...section, edit: null });
    assert.doesNotMatch(readonly, /type="submit"|name="clear_token"/);
    assert.match(readonly, /name="site"[^>]+disabled/);
    assert.equal(manageSettingsLocation(new URL('https://example.test/profile/?tab=integrations#integration-fields')).anchor, 'integration-fields');
});
