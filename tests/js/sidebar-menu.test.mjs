import assert from 'node:assert/strict';
import test from 'node:test';
import { menuItemHtml } from '../../src/js/profile/menu-customization.js';
import { manageSidebarHtml, sidebarItemContent } from '../../src/js/profile/sidebar-menu.js';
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
