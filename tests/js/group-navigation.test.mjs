import test from 'node:test';
import assert from 'node:assert/strict';
import { groupTabs, groupTabRoute, groupTabUrl, groupIdForRoute, teacherGroupRouteAllowed, groupSections } from '../../src/js/profile/group-navigation.js';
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

test('group navigation distinguishes four teaching formats from legacy open groups', () => {
    const groups = [{ id: 1, group_type: 'scheduled' }, { id: 2, group_type: 'individual' }, { id: 3, group_type: 'shared' },
        { id: 4, group_type: 'open', self_paced_course_id: 25 }, { id: 5, group_type: 'open' }, { id: 6, group_type: 'legacy_open_shared' }, { id: 7, group_type: 'individual_fixed' }];
    assert.deepEqual(groupSections(groups.map(group => ({ group }))).map(section => [section.key, section.groups.map(context => context.group.id)]),
        [['scheduled', [1]], ['individual', [2, 7]], ['shared', [3]], ['online', [4]], ['legacy', [5, 6]]]);
});

test('published KTP keeps the broadcast action while schedule mutations remain locked', () => {
    const theme = { group_lesson_id: 14, topic: 'Topic', scheduled_at: '2026-12-30 15:00:00', lesson_id: 5, broadcast_disabled: true };
    const html = placedThemeHtml(theme, false, false, true, true);
    assert.match(html, /data-broadcast-disabled="1"/);
    assert.match(html, /Без трансляции/);
    assert.doesNotMatch(html, /data-replace="1"|draggable="true"/);
    assert.doesNotMatch(placedThemeHtml(theme, false, false, false, true), /data-broadcast-disabled=/);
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

test('switching groups clears the previous filters and keeps the explicit work zone', () => {
    const source = 'https://example.test/profile/?zone=manage&screen=works&gid=1&group_tab=works&works_g=1&works_p=50&submission=51#old';
    const context = groupTabRoute(config, 3, 'works');
    assert.equal(groupTabUrl(source, 'learn', context).href, 'https://example.test/profile/?screen=works&zone=learn&gid=3&group_tab=works');
    assert.equal(groupTabUrl(source, 'manage', context).href, 'https://example.test/profile/?zone=manage&screen=works&gid=3&group_tab=works');
});

test('a foreign group cannot open a different teacher group as fallback', () => {
    assert.equal(teacherGroupRouteAllowed(config, new URLSearchParams('gid=99&group_tab=works'), 'works'), false);
    assert.equal(teacherGroupRouteAllowed(config, new URLSearchParams('journal_g=99'), 'journal'), false);
    assert.equal(teacherGroupRouteAllowed(config, new URLSearchParams('journal_g=99&works_g=1'), 'works'), true);
    assert.equal(groupIdForRoute(new URLSearchParams('journal_g=99'), 'dashboard'), null);
    assert.equal(teacherGroupRouteAllowed({ groups: [] }, new URLSearchParams('gid=1'), 'journal'), false);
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
