import assert from 'node:assert/strict';
import test from 'node:test';
import { menuItemHtml } from '../../src/js/profile/menu-customization.js';
import { manageSidebarHtml, manageSidebarActive, manageSection, manageSectionTabsHtml, sidebarItemContent } from '../../src/js/profile/sidebar-menu.js';
import { icoHome } from '../../src/js/common/icons.js';

const routes = ['home', 'settings', 'users', 'logs', 'print'].map(key => ({
    key: `manage-${key}`, label: key, href: `/profile/?zone=manage&screen=manage-${key}`,
}));

test('management has a static menu header and the same icon and label markup as learning', () => {
    const html = manageSidebarHtml(routes);
    assert.match(html, /<div class="prof-nav-label">Меню<\/div>/);
    assert.doesNotMatch(html, /data-toggle-section|prof-fold|data-menu-block/);
    assert.equal((html.match(/class="prof-nav-item"/g) || []).length, routes.length);
    assert.equal((html.match(/<svg width="19" height="19"/g) || []).length, routes.length);
    const content = sidebarItemContent('home', icoHome());
    assert.ok(html.includes(content));
    assert.ok(menuItemHtml({ key: 'home', label: 'home' }, icoHome(), false, false).includes(content));
});

test('management retains native links and leaves external WordPress routes outside SPA navigation', () => {
    const html = manageSidebarHtml([routes[0], { ...routes[2], external: true, label: '<Users>' }]);
    assert.match(html, /href="\/profile\/\?zone=manage&amp;screen=manage-home" data-manage-route="manage-home"/);
    assert.match(html, /title="Открыть в WordPress"/);
    assert.doesNotMatch(html, /data-manage-route="manage-users"|<Users>/);
});

test('administrative teaching and exam operations share sidebar entries while retaining authorized tab links', () => {
    const screens = ['dashboard', 'ranking', 'substitutions', 'activity', 'exam-conduct', 'exam-plan', 'exam-stats', 'exam-results', 'exam-payments'];
    const nav = [...routes, ...screens.map(key => ({ key, label: key, href: `/profile/?zone=manage&screen=${key}` }))];
    const html = manageSidebarHtml(nav);
    assert.equal((html.match(/class="prof-nav-item"/g) || []).length, routes.length + 2);
    assert.match(html, /data-manage-route="dashboard"[^>]*>.*Учебный процесс/);
    assert.match(html, /data-manage-route="exam-plan"[^>]*>.*Экзамены/);
    assert.doesNotMatch(html, /data-manage-route="exam-payments"/);
    assert.equal(manageSidebarActive(nav, 'exam-plan', 'exam-stats'), true);
    assert.equal(manageSidebarActive(nav, 'dashboard', 'ranking'), true);
    assert.equal(manageSidebarActive(nav, 'dashboard', 'exam-stats'), false);
    const tabs = manageSectionTabsHtml(nav, 'exam-payments');
    assert.equal((tabs.match(/data-manage-route=/g) || []).length, 5);
    assert.match(tabs, /data-manage-route="exam-payments"[^>]*aria-current="page"/);
    assert.deepEqual(manageSection(nav, 'ranking').tabs.map(tab => tab.key), ['dashboard', 'substitutions', 'activity', 'ranking']);
    const limited = nav.filter(route => !['exam-plan', 'exam-payments'].includes(route.key));
    assert.match(manageSidebarHtml(limited), /data-manage-route="exam-conduct"/);
    assert.doesNotMatch(manageSectionTabsHtml(limited, 'exam-stats'), /exam-plan|exam-payments/);
    assert.equal(manageSection(limited, 'exam-plan'), null);
});
