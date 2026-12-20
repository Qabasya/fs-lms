import { createApi } from '../api.js';
import { esc } from '../utils.js';
import { manageSettingsLocation, manageSettingsTabs } from '../zone-navigation.js';
import { renderDirectories } from './directories.js';
import { renderManageRoles } from './roles.js';
import { renderManageEmailTemplates } from './email-templates.js';
import { renderManageConsents } from './consents.js';
import { renderManageImport } from './import.js';
import { renderManageAvatars } from './avatars.js';

export function renderManageSettings(root, config, initialUrl = new URL(window.location.href)) {
    let activeTab;
    let dispose;
    function route(url) {
        const location = manageSettingsLocation(url);
        const tab = manageSettingsTabs.includes(location.tab) ? location.tab : 'index';
        if (tab === activeTab) {
            dispose?.route?.(location);
            return;
        }
        dispose?.();
        activeTab = tab;
        if (tab === 'directories') dispose = renderDirectories(root, config, url, location);
        else if (tab === 'roles') dispose = renderManageRoles(root, config, url);
        else if (tab === 'email-templates') dispose = renderManageEmailTemplates(root, config, url);
        else if (tab === 'consents') dispose = renderManageConsents(root, config, url);
        else if (tab === 'import') dispose = renderManageImport(root, config, url);
        else if (tab === 'avatars') dispose = renderManageAvatars(root, config, url, location);
        else dispose = renderIndex(root, config);
    }

    route(initialUrl);
    return Object.assign(() => dispose?.(), { route, canLeave: () => dispose?.canLeave?.() ?? true });
}

function renderIndex(root, config) {
    const api = createApi(config);
    let disposed = false;
    const draw = (html) => { root.innerHTML = `<div class="fs-manage">${html}</div>`; };

    async function load() {
        root.setAttribute('aria-busy', 'true');
        draw('<p role="status">Загрузка настроек…</p>');
        try {
            const { links } = await api('getNavigation');
            if (disposed || !root.isConnected) return;
            const grouped = new Map();
            for (const link of links) {
                if (!grouped.has(link.label)) grouped.set(link.label, []);
                grouped.get(link.label).push(link);
            }
            draw(grouped.size ? [...grouped].map(([label, entries]) => `<div class="prof-card">
                <div class="prof-card-head"><h3>${esc(label)}</h3></div>
                <ul class="fs-manage-links">${entries.map(entry => `<li><a ${entry.screen === 'manage-settings' ? 'data-manage-route="manage-settings" ' : ''}href="${esc(entry.href)}">${esc(entry.title)}</a>${entry.screen ? '' : '<span>WordPress</span>'}</li>`).join('')}</ul>
            </div>`).join('') : '<p>Нет доступных разделов настроек.</p>');
        } catch (error) {
            if (disposed || !root.isConnected) return;
            draw(`<p role="alert">${esc(error.message || 'Не удалось загрузить настройки.')}</p>
                <button type="button" class="prof-btn prof-btn-sm" data-settings-retry>Повторить загрузку</button>`);
            root.querySelector('[data-settings-retry]').addEventListener('click', load);
        } finally {
            if (!disposed) root.removeAttribute('aria-busy');
        }
    }

    load();
    return () => {
        disposed = true;
        root.removeAttribute('aria-busy');
        root.replaceChildren();
    };
}
