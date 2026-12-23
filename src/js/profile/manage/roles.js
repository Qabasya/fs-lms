import { settingsCard, settingsAccordion } from './card.js';
import { guardSettingsForm } from './form-navigation.js';
import { manageTable } from './table.js';
import { beginBusy } from '../../common/components/busy.js';
import { createApi } from '../api.js';
import { esc } from '../utils.js';

export function renderManageRoles(root, config, url) {
    const api = createApi(config);
    const confirmed = new Map();
    const pending = new Set();
    let disposed = false;
    let save;

    function draw(content, title = '') {
        root.innerHTML = `<div class="fs-manage">

            ${title ? settingsAccordion('roles', title, content, '', { url }) : settingsCard(title, content)}
        </div>`;
    }

    async function load() {
        root.setAttribute('aria-busy', 'true');
        draw('<p role="status">Загрузка ролей…</p>');
        try {
            const data = await api('getRoles');
            if (disposed) return;
            save = createApi(data.edit);
            confirmed.clear();
            const roles = Object.entries(data.assignable);
            data.rows.forEach(row => confirmed.set(String(row.id), row.roles));
            const columns = [
                { label: 'Пользователь', render: row => `<strong>${esc(row.name)}</strong><br>${esc(row.email)}` },
                ...roles.map(([role, label]) => ({ label, render: row => `<input type="checkbox" value="${esc(role)}" aria-label="${esc(`${row.name}: ${label}`)}"${row.roles.includes(role) ? ' checked' : ''}${row.locked ? ' disabled' : ''}>` })),
                { label: 'Состояние', attrs: { 'data-staff-status': '', 'aria-live': 'polite' }, render: () => '' },
            ];
            draw(manageTable({ label: 'Роли персонала', columns, rows: data.rows, empty: 'Нет пользователей.', rowAttrs: row => ({ 'data-staff-id': row.id }) }), 'Роли персонала');
        } catch (error) {
            if (disposed) return;
            draw(`<p role="alert">${esc(error.message)}</p><button type="button" class="prof-btn prof-btn-sm" data-roles-retry>Повторить загрузку</button>`);
            root.querySelector('[data-roles-retry]').addEventListener('click', load);
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }

    const change = async event => {
        const input = event.target;
        const row = input.closest('[data-staff-id]');
        const id = row?.dataset.staffId;
        if (!id || input.disabled || pending.has(id)) return;
        const inputs = [...row.querySelectorAll('input[type="checkbox"]')];
        const roles = inputs.filter(control => control.checked).map(control => control.value);
        const status = row.querySelector('[data-staff-status]');
        pending.add(id);
        const release = beginBusy(row, { controls: inputs });
        status.textContent = 'Сохранение…';
        try {
            await save('save', { user_id: id, roles });
            confirmed.set(id, roles);
            status.textContent = 'Сохранено.';
        } catch (error) {
            inputs.forEach(control => { control.checked = confirmed.get(id).includes(control.value); });
            status.textContent = error.message;
        } finally {
            pending.delete(id);
            release();
            if (!disposed && document.activeElement === document.body) input.focus({ preventScroll: true });
        }
    };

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
