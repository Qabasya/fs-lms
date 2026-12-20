import { esc } from '../utils.js';

export function manageRouteLink(route, className = '') {
    const navigation = route.external ? ' title="Открыть в WordPress"' : ` data-manage-route="${esc(route.key)}"`;
    return `<a class="${esc(className)}" href="${esc(route.href)}"${navigation}>${esc(route.label)}</a>`;
}

export function renderManageHome(root, routes) {
    root.innerHTML = `<div class="fs-manage"><div class="prof-card">
        <div class="prof-card-head"><h3>Разделы FS LMS</h3></div>
        <ul class="fs-manage-links">${routes.map(route => `
            <li>${manageRouteLink(route)}${route.external ? '<span>WordPress</span>' : ''}</li>`).join('')}</ul>
    </div></div>`;
}
