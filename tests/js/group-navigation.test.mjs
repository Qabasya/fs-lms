import test from 'node:test';
import assert from 'node:assert/strict';
import { groupTabs, groupTabRoute } from '../../src/js/profile/group-navigation.js';
import { profileReturnUrl } from '../../src/js/player/nav-link.js';
import { placedThemeHtml, openProgramHtml } from '../../src/js/profile/ktp/ktp-templates.js';

const config = {
    groups: [{ id: 1, name: 'Group' }, { id: 2, self_paced_course_id: 15 }, { id: 3 }],
    ktpGroups: [{ id: 1 }, { id: 2, self_paced_course_id: 15 }],
    screens: ['groups', 'ktp', 'journal', 'works'],
};

test('group opens journal with five tabs, reusing existing screens', () => {
    assert.equal(groupTabRoute(config, '1').tab.key, 'journal');
    assert.deepEqual(groupTabs(config, 1).map(t => t.key), ['journal', 'schedule', 'works', 'students', 'program']);
    assert.equal(groupTabRoute(config, 1, 'program').tab.screen, 'ktp');
});

test('group tabs respect scope and self-paced group restrictions', () => {
    assert.equal(groupTabRoute(config, 999), null);
    assert.equal(groupTabRoute(config, 1, 'nonexistent'), null);
    assert.equal(groupTabRoute(config, 3, 'schedule'), null);
    assert.deepEqual(groupTabs(config, 2).map(t => t.key), ['works', 'students']);
    assert.equal(groupTabRoute(config, 2).tab.key, 'works');
    assert.deepEqual(groupTabs({ ...config, screens: ['works'] }, 1).map(t => t.key), ['works']);
});

test('remembered tab is used only when allowed; explicit links take precedence', () => {
    assert.equal(groupTabRoute(config, 1, undefined, 'program').tab.key, 'program');
    assert.equal(groupTabRoute(config, 1, 'works', 'program').tab.key, 'works');
    assert.equal(groupTabRoute(config, 3, undefined, 'program').tab.key, 'journal');
    assert.equal(groupTabRoute(config, 2, 'journal', 'works'), null);
    assert.equal(groupTabRoute(config, 999, undefined, 'program'), null);
});

test('activity is a subview of the students tab only for an ordinary accessible group', () => {
    const withActivity = { ...config, screens: [...config.screens, 'activity'] };
    assert.deepEqual(groupTabRoute(withActivity, 1, 'students', undefined, 'activity').tab,
        { key: 'students', screen: 'activity', label: 'Ученики' });
    assert.equal(groupTabRoute(withActivity, 1, 'works', undefined, 'activity'), null);
    assert.equal(groupTabRoute(withActivity, 2, 'students', undefined, 'activity'), null);
    assert.equal(groupTabRoute(config, 1, 'students', undefined, 'activity'), null);
    assert.equal(groupTabRoute(withActivity, 999, 'students', undefined, 'activity'), null);
    assert.equal(groupTabs(withActivity, 1).length, 5);
});

test('scheduled program displays all topics and dates without claiming open access', () => {
    const themes = [{ group_lesson_id: 1, n: 1, topic: '<Topic>', scheduled_at: '2026-12-27 12:00:00' }, { group_lesson_id: 2, n: 2, topic: 'Next' }];
    const html = openProgramHtml(themes, '', '', false);
    assert.ok(html.includes('27.12.2026'));
    assert.ok(html.includes('Не назначено'));
    assert.ok(html.includes('&lt;Topic&gt;'));
    assert.ok(!html.includes('расписание не ведётся'));
    assert.ok(openProgramHtml(themes, '', '').includes('расписание не ведётся'));
});

test('journal quick action is explicit and preserves the exact group lesson ID', () => {
    const theme = { group_lesson_id: 14, topic: 'Topic' };
    const html = placedThemeHtml(theme, false, false, true, true, true);
    assert.ok(html.includes('class="pt-journal" data-glid="14"'));
    assert.ok(!placedThemeHtml(theme, false).includes('pt-journal'));
});

test('player back address keeps selected group, schedule tab and lesson number', () => {
    const profileUrl = 'https://example.test/profile/';
    const referrer = profileUrl + '?screen=ktp&gid=1&group_tab=schedule&ktp_g=1&ktp_m=2026-12&ktp_l=14';
    assert.equal(profileReturnUrl({ profileUrl, referrer, stored: '', fallback: profileUrl }), referrer);
});
