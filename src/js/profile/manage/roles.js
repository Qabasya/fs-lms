import { createApi } from '../api.js';
import { esc } from '../utils.js';
import { zoneUrl } from '../zone-navigation.js';

export function renderManageRoles(root, config, url) {
    const api = createApi(config);
    const index = zoneUrl(url, 'manage', 'manage-settings');
    const confirmed = new Map();
    const pending = new Set();
    let disposed = false;
    let save;

    function draw(content) {
        root.innerHTML = `<div class="fs-manage">
            <nav class="fs-directory-views" aria-label="Настройки"><a data-manage-route="manage-settings" href="${esc(index)}">Все настройки</a><span aria-current="page">Роли</span></nav>
            <section class="prof-card">${content}</section>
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
            const rows = data.rows.map(row => {
                confirmed.set(String(row.id), row.roles);
                return `<tr data-staff-id="${esc(row.id)}">
                    <td><strong>${esc(row.name)}</strong><br>${esc(row.email)}</td>
                    ${roles.map(([role, label]) => `<td><input type="checkbox" value="${esc(role)}" aria-label="${esc(`${row.name}: ${label}`)}"${row.roles.includes(role) ? ' checked' : ''}${row.locked ? ' disabled' : ''}></td>`).join('')}
                    <td data-staff-status aria-live="polite"></td></tr>`;
            });
            draw(`<div class="prof-card-head"><h3>Роли персонала</h3></div>
                <div class="fs-directory-scroll" role="region" aria-label="Роли персонала" tabindex="0"><table>
                    <thead><tr><th scope="col">Пользователь</th>${roles.map(([, label]) => `<th scope="col">${esc(label)}</th>`).join('')}<th scope="col">Состояние</th></tr></thead>
                    <tbody>${rows.length ? rows.join('') : `<tr><td colspan="${roles.length + 2}">Нет пользователей.</td></tr>`}</tbody>
                </table></div>`);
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
        const enabled = inputs.filter(control => !control.disabled);
        const roles = inputs.filter(control => control.checked).map(control => control.value);
        const status = row.querySelector('[data-staff-status]');
        pending.add(id);
        enabled.forEach(control => { control.disabled = true; });
        row.setAttribute('aria-busy', 'true');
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
            enabled.forEach(control => { control.disabled = false; });
            row.removeAttribute('aria-busy');
            if (!disposed && document.activeElement === document.body) input.focus({ preventScroll: true });
        }
    };

    const beforeUnload = event => {
        if (pending.size) { event.preventDefault(); event.returnValue = ''; }
    };

    root.addEventListener('change', change);
    window.addEventListener('beforeunload', beforeUnload);
    load();
    return Object.assign(() => {
        disposed = true;
        root.removeEventListener('change', change);
        window.removeEventListener('beforeunload', beforeUnload);
        root.removeAttribute('aria-busy');
        root.replaceChildren();
    }, { canLeave: () => !pending.size });
}
