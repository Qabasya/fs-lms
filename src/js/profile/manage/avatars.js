import { createApi } from '../api.js';
import { avatarUrl, esc, shortName } from '../utils.js';
import { zoneUrl } from '../zone-navigation.js';
import { createImagePicker } from './media-picker.js';

function controls(row, canPick) {
    const preview = row.url || avatarUrl(row.subjectKey);
    return `<div class="fs-avatar-controls" data-avatar-row="${esc(row.key)}">
        ${preview ? `<img src="${esc(preview)}" alt="" width="32" height="32">` :
            `<span class="fs-directory-initials" aria-hidden="true">${esc(row.key === 'brand' ? 'ШБ' : shortName(row.name))}</span>`}
        ${canPick ? `<button class="prof-btn prof-btn-sm" type="button" data-avatar-pick aria-label="Выбрать изображение: ${esc(row.name)}">Выбрать</button>` : ''}
        <button class="prof-btn prof-btn-sm" type="button" data-avatar-clear aria-label="Убрать изображение: ${esc(row.name)}"${row.id ? '' : ' hidden'}>Убрать</button>
        <span data-avatar-status role="status"></span>
    </div>`;
}

function updateBrand(url) {
    const mark = document.querySelector('.prof-brand-mark');
    const fallback = document.querySelector('[data-profile-brand-default]');
    if (!mark || !fallback) return;
    if (!url) {
        mark.replaceChildren(fallback.content.cloneNode(true));
        return;
    }
    const image = document.createElement('img');
    image.className = 'prof-brand-logo';
    image.alt = '';
    image.src = url;
    mark.replaceChildren(image);
}

export function renderManageAvatars(root, config, url, location) {
    const api = createApi(config);
    const media = createImagePicker();
    const index = zoneUrl(url, 'manage', 'manage-settings');
    const subjects = zoneUrl(url, 'manage', 'manage-settings', { tab: 'directories', anchor: 'subjects' });
    const rows = new Map();
    const pending = new Set();
    let data;
    let save;
    let disposed = false;

    const draw = content => { root.innerHTML = `<div class="fs-manage">
        <nav class="fs-directory-views" aria-label="Настройки"><a data-manage-route="manage-settings" href="${esc(index)}">Все настройки</a><span aria-current="page">Аватары</span></nav>
        ${content}
    </div>`; };

    async function load() {
        root.setAttribute('aria-busy', 'true');
        draw('<p role="status">Загрузка аватаров…</p>');
        try {
            data = await api('getAvatars');
            if (disposed) return;
            save = createApi(data.edit);
            const brand = { ...data.brand, key: 'brand', name: 'Логотип кабинета' };
            rows.set(brand.key, brand);
            for (const row of data.groups) rows.set(row.key, row);
            draw(`<section class="prof-card"><div class="prof-card-head"><h3>Логотип кабинета</h3></div>${controls(brand, data.canPick)}</section>
                <section class="prof-card"><div class="prof-card-head"><h3>Аватары групп</h3></div>
                <p>Если у группы нет своего изображения, используется аватар предмета или буквы. <a data-manage-route="manage-settings" href="${esc(subjects)}">Аватары и цвета предметов</a></p>
                ${data.canPick ? '' : '<p>Для выбора изображения требуется доступ к медиатеке WordPress.</p>'}
                ${data.groups.length ? `<div class="fs-directory-scroll" role="region" aria-label="Аватары групп" tabindex="0"><table>
                    <thead><tr><th scope="col">Группа</th><th scope="col">Предмет</th><th scope="col">Аватар</th></tr></thead>
                    <tbody>${data.groups.map(row => `<tr><th scope="row">${esc(row.name)}</th><td>${esc(row.subject)}</td><td>${controls(row, data.canPick)}</td></tr>`).join('')}</tbody>
                </table></div>` : '<p>Групп пока нет.</p>'}</section>`);
            if (location.avatar) {
                const current = new URL(window.location.href);
                current.searchParams.delete('avatar');
                window.history.replaceState(window.history.state, '', current);
                const row = rows.get(location.avatar);
                const control = row ? root.querySelector(`[data-avatar-row="${row.key}"]`) : null;
                if (control) select(control, row, false);
            }
        } catch (error) {
            if (disposed) return;
            draw(`<p role="alert">${esc(error.message)}</p><button class="prof-btn" type="button" data-avatar-retry>Повторить загрузку</button>`);
            root.querySelector('[data-avatar-retry]').addEventListener('click', load);
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }

    async function update(control, row, attachmentId) {
        if (pending.has(row.key)) return;
        const status = control.querySelector('[data-avatar-status]');
        pending.add(row.key);
        const buttons = [...control.querySelectorAll('button')];
        buttons.forEach(button => { button.disabled = true; });
        control.setAttribute('aria-busy', 'true');
        status.textContent = 'Сохранение…';
        try {
            const brand = row.key === 'brand';
            const result = await save('save', { entity: brand ? 'brand' : 'group', key: brand ? '' : row.key, attachment_id: attachmentId });
            if (disposed) return;
            Object.assign(row, result);
            if (brand) updateBrand(row.url);
            else {
                const groups = window.fsProfile?.avatars?.group;
                if (groups && row.url) groups[row.key] = row.url;
                else if (groups) delete groups[row.key];
            }
            control.outerHTML = controls(row, data.canPick);
            const replacement = root.querySelector(`[data-avatar-row="${row.key}"]`);
            replacement.querySelector('[data-avatar-status]').textContent = 'Сохранено.';
            if (document.activeElement === document.body) replacement.querySelector('[data-avatar-pick], [data-avatar-clear]:not([hidden])')?.focus({ preventScroll: true });
        } catch (error) { if (!disposed) status.textContent = error.message; }
        finally {
            pending.delete(row.key);
            control.removeAttribute('aria-busy');
            buttons.forEach(button => { button.disabled = false; });
        }
    }

    function select(control, row, allowNavigation) {
        if (!data.canPick || pending.has(row.key)) return;
        if (media.open(row.name, id => update(control, row, id))) return;
        if (allowNavigation) {
            const target = zoneUrl(url, 'manage', 'manage-settings', { tab: 'avatars', avatar: row.key });
            window.location.assign(target.href);
        } else control.querySelector('[data-avatar-status]').textContent = 'Медиатека WordPress не загрузилась.';
    }

    const click = event => {
        const control = event.target.closest('[data-avatar-row]');
        if (!control) return;
        const row = rows.get(control.dataset.avatarRow);
        if (event.target.closest('[data-avatar-pick]')) select(control, row, true);
        if (event.target.closest('[data-avatar-clear]')) update(control, row, 0);
    };
    const beforeUnload = event => {
        if (pending.size) { event.preventDefault(); event.returnValue = ''; }
    };

    root.addEventListener('click', click);
    window.addEventListener('beforeunload', beforeUnload);
    load();
    return Object.assign(() => {
        disposed = true;
        media.dispose();
        root.removeEventListener('click', click);
        window.removeEventListener('beforeunload', beforeUnload);
        root.removeAttribute('aria-busy');
        root.replaceChildren();
    }, { canLeave: () => !pending.size });
}
