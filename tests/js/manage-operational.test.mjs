import assert from 'node:assert/strict';
import test from 'node:test';
import { groupFilterLink } from '../../src/js/profile/manage/operational.js';
import { manageGroupsLocation, manageSettingsLocation, resolveProfileRoute, zoneUrl } from '../../src/js/profile/zone-navigation.js';

const base = 'https://example.test/profile/?zone=manage&screen=manage-groups';

test('group period and filter routes keep only the directory parameters', () => {
    const link = groupFilterLink('/wp-admin/admin.php?page=fs_lms_groups&period_filter=2025&teacher_id=4&room_id=3&group_type=scheduled&subject_key=math&other=1', base);
    assert.equal(link.pathname, '/profile/');
    assert.equal(link.searchParams.get('zone'), 'manage');
    assert.equal(link.searchParams.get('screen'), 'manage-settings');
    assert.equal(link.searchParams.get('tab'), 'learning');
    assert.equal(link.hash, '#groups');
    assert.deepEqual(manageGroupsLocation(link), { period_filter: '2025', subject_key: 'math', teacher_id: '4', room_id: '3', group_type: 'scheduled' });
    assert.equal(link.searchParams.has('other'), false);
    assert.equal(groupFilterLink(link.href, base).href, link.href);
    assert.equal(zoneUrl(link.href, 'manage', 'manage-print').search, '?zone=manage&screen=manage-print');
});

test('directory link adapter leaves external and operational links alone', () => {
    for (const href of [
        'https://other.test/wp-admin/admin.php?page=fs_lms_groups',
        '/wp-admin/admin.php?page=fs_lms_groups&action=export',
        '/wp-admin/admin.php?page=fs_lms_groups&download=1',
        '/profile/?screen=groups&gid=8',
        '/wp-admin/admin.php?page=fs_lms_userlist',
    ]) assert.equal(groupFilterLink(href, base), null);
});

test('legacy groups SPA links resolve to the learning settings card with filters preserved', () => {
    const source = new URL(base + '&period_filter=2025&teacher_id=4');
    const route = resolveProfileRoute({ manage: { start: 'manage-home', screens: ['manage-home', 'manage-settings'] } }, [], 'manage', 'manage-groups');
    assert.equal(route.screen, 'manage-settings');
    const canonical = zoneUrl(source, route.zone, route.screen, manageSettingsLocation(source));
    assert.equal(canonical.hash, '#groups');
    assert.deepEqual(manageGroupsLocation(canonical), { period_filter: '2025', teacher_id: '4' });
    assert.equal(zoneUrl(canonical, route.zone, route.screen, manageSettingsLocation(canonical)).href, canonical.href);
});
