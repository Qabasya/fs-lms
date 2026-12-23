import { esc } from './utils.js';
import { icoHome, icoUsers, icoJournal, icoSliders, icoPrinter } from '../common/icons.js';

const MANAGE_ICONS = {
    'manage-home': icoHome(),
    'manage-settings': icoSliders(),
    'manage-users': icoUsers(),
    'manage-logs': icoJournal(),
    'manage-print': icoPrinter(),
};

export function sidebarItemContent(label, icon) {
    return `<span class="ni-ico" aria-hidden="true">${icon}</span><span class="prof-menu-title">${esc(label)}</span>`;
}

export function manageSidebarHtml(routes) {
    return `<nav aria-label="Разделы управления">
        <div class="prof-nav-label">Меню</div>
        ${routes.map(route => {
            const navigation = route.external ? ' title="Открыть в WordPress"' : ` data-manage-route="${esc(route.key)}"`;
            return `<a class="prof-nav-item" href="${esc(route.href)}"${navigation}>${sidebarItemContent(route.label, MANAGE_ICONS[route.key] || '')}</a>`;
        }).join('')}
    </nav>`;
}
