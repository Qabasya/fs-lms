import { renderStatTile } from '../components/stat-tile.js';
import { esc } from '../utils.js';
import { createApi } from '../api.js';
import { beginBusy } from '../../common/components/busy.js';
import { guardSettingsForm } from './form-navigation.js';

export function moduleCard(module, writable) {
    return renderStatTile({
        label: module.title, note: module.description,
        controlId: module.id, toggle: {
            id: `manage-module-${module.id}`, label: module.title, checked: module.enabled,
            disabled: !writable || module.const_locked, action: 'module',
        },
        after: `${module.const_locked ? `<div class="st-delta">Задан в <code>${esc(module.const_key)}</code></div>` : ''}
            <div class="st-delta" data-module-status role="status"></div>`,
    });
}

export function renderManageHome(root, config) {
    const api = createApi(config);
    let disposed = false;
    let edit;
    const pending = new Set();
    const confirmed = new Map();
    const draw = html => { root.innerHTML = `<div class="fs-manage prof-dash">${html}</div>`; };

    async function load() {
        root.setAttribute('aria-busy', 'true');
        draw('<p role="status">Загрузка модулей…</p>');
        try {
            const data = await api('getModules');
            if (disposed) return;
            edit = data.edit && createApi(data.edit);
            confirmed.clear();
            data.modules.forEach(module => confirmed.set(module.id, module.enabled));
            draw(`<div class="prof-dash-hello"><h1>Модули</h1></div>${edit ? '' : '<p>Изменять состояние модулей может администратор WordPress.</p>'}
                <div class="prof-stat-tiles">${data.modules.length ? data.modules.map(module => moduleCard(module, Boolean(edit))).join('') : '<p>Нет доступных модулей.</p>'}</div>`);
        } catch (error) {
            if (disposed) return;
            draw(`<p role="alert">${esc(error.message || 'Не удалось загрузить модули.')}</p><button class="prof-btn" type="button" data-module-retry>Повторить загрузку</button>`);
            root.querySelector('[data-module-retry]').addEventListener('click', load, { once: true });
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }

    async function change(event) {
        const input = event.target;
        if (!input.matches('[data-toggle-action="module"]')) return;
        const card = input.closest('[data-control-id]');
        const module = card?.dataset.controlId;
        if (!edit || !module || !confirmed.has(module) || input.disabled || pending.has(module)) return;
        const status = card.querySelector('[data-module-status]');
        const enabled = input.checked;
        pending.add(module);
        const release = beginBusy(card, { controls: [input] });
        status.textContent = 'Сохранение…';
        try {
            const result = await edit('toggle', { module, enabled: enabled ? '1' : '0' });
            confirmed.set(module, result.enabled);
            status.textContent = '';
        } catch (error) {
            status.textContent = error.message || 'Не удалось сохранить состояние.';
        } finally {
            input.checked = confirmed.get(module);
            pending.delete(module);
            release();
            if (!disposed && document.activeElement === document.body) input.focus({ preventScroll: true });
        }
    }

    const navigation = guardSettingsForm({ busy: () => pending.size > 0 });
    root.addEventListener('change', change);
    load();
    return Object.assign(() => {
        disposed = true;
        root.removeEventListener('change', change);
        navigation.dispose();
        root.removeAttribute('aria-busy');
        root.replaceChildren();
    }, { canLeave: navigation.canLeave });
}
