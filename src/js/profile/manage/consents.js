import { confirmDialog } from '../../common/components/confirm-dialog.js';
import { createApi } from '../api.js';
import { esc } from '../utils.js';
import { zoneUrl } from '../zone-navigation.js';
import { guardSettingsForm } from './form-navigation.js';

function documentLink(href, label) {
    return `<a href="${esc(href)}" target="_blank" rel="noopener">${esc(label)}</a>`;
}

function consentRows(rows, writable) {
    if (!rows.length) return '<p>Согласия ещё не созданы.</p>';
    return `<ul class="fs-consent-rows">${rows.map(row => `<li>
        <div><strong>${esc(row.name)}</strong> <code>${esc(row.key)}</code>${row.published ? '' : ' · Черновик'}</div>
        <div class="fs-directory-actions">
            ${row.current ? documentLink(row.current.href, 'Открыть текст') : '<span>Текст ещё не добавлен</span>'}
            ${row.editUrl ? documentLink(row.editUrl, 'Редактировать текст') : ''}
            ${writable ? `<button type="button" class="prof-btn prof-btn-sm" data-consent-delete="${esc(row.key)}">Удалить</button>` : ''}
        </div>
        ${row.versions.length ? `<details data-consent-history="${esc(row.key)}"><summary>История версий</summary>
            <ul>${row.versions.map(version => `<li>
                <span>${esc(version.date)}${version.current ? ' · текущая версия' : ''}</span>
                ${documentLink(version.href, version.hash)}
            </li>`).join('')}</ul></details>` : ''}
    </li>`).join('')}</ul>`;
}

export function renderManageConsents(root, config, url) {
    const api = createApi(config);
    const index = zoneUrl(url, 'manage', 'manage-settings');
    let rows = [];
    let edit;
    let changing = false;
    let lookup = 0;
    let disposed = false;

    const draw = content => { root.innerHTML = `<div class="fs-manage">
        <nav class="fs-directory-views" aria-label="Настройки"><a data-manage-route="manage-settings" href="${esc(index)}">Все настройки</a><span aria-current="page">Согласия</span></nav>
        ${content}
    </div>`; };

    function updateRows() {
        const list = root.querySelector('[data-consent-rows]');
        const expanded = new Set([...list.querySelectorAll('details[open]')].map(item => item.dataset.consentHistory));
        list.innerHTML = consentRows(rows, Boolean(edit));
        list.querySelectorAll('details').forEach(item => { item.open = expanded.has(item.dataset.consentHistory); });
    }

    async function load() {
        root.setAttribute('aria-busy', 'true');
        draw('<p role="status">Загрузка согласий…</p>');
        try {
            const data = await api('getConsents');
            if (disposed) return;
            rows = data.rows;
            edit = data.edit && createApi(data.edit);
            draw(`<section class="prof-card">
                <div class="prof-card-head"><h3>Согласия</h3></div>
                <p>Для форм заявок опубликуйте согласие с ключом <code>pd_processing</code>. Текст и ревизии хранятся на странице WordPress.</p>
                <div data-consent-rows></div>
                ${edit ? `<form data-consent-add class="fs-consent-form">
                    <label class="fs-directory-field">Название<input name="name" required></label>
                    <label class="fs-directory-field">Ключ<input name="key" pattern="[a-z0-9_\\-]+" title="Строчные латинские буквы, цифры, дефис или подчёркивание" required></label>
                    <button class="prof-btn prof-btn-primary" type="submit">Добавить согласие</button>
                </form><p data-consent-status role="status" tabindex="-1"></p>` : ''}
            </section>
            ${edit ? `<section class="prof-card">
                <div class="prof-card-head"><h3>Поиск версии</h3></div>
                <form data-consent-lookup class="fs-consent-form">
                    <label class="fs-directory-field">Хеш SHA-256<input name="hash" required></label>
                    <button class="prof-btn" type="submit">Найти</button>
                </form><div class="fs-consent-match" data-consent-match role="status"></div>
            </section>` : ''}`);
            updateRows();
        } catch (error) {
            if (disposed) return;
            draw(`<p role="alert">${esc(error.message)}</p><button class="prof-btn" type="button" data-consent-retry>Повторить загрузку</button>`);
            root.querySelector('[data-consent-retry]').addEventListener('click', load);
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }

    async function change(action, payload, form) {
        if (!edit || changing) return;
        const status = root.querySelector('[data-consent-status]');
        changing = true;
        try {
            if (action === 'delete' && (!await confirmDialog('Удалить согласие из списка? Страница и её история сохранятся.', 'Удалить') || disposed)) return;
            status.textContent = 'Сохранение…';
            const result = await edit(action, payload);
            if (disposed) return;
            if (form && form.elements.name.value.trim() === payload.name && form.elements.key.value === payload.key) form.reset();
            if (action === 'delete') rows = rows.filter(row => row.key !== result.key);
            else rows.push({ key: result.key, name: result.name, editUrl: result.edit_url, published: false, current: null, versions: [] });
            updateRows();
            status.textContent = action === 'delete' ? 'Согласие удалено.' : 'Согласие добавлено.';
            if (!form) status.focus();
        } catch (error) { if (!disposed) status.textContent = error.message; }
        finally { changing = false; }
    }

    async function find(form) {
        if (!edit) return;
        const status = root.querySelector('[data-consent-match]');
        const hash = form.elements.hash.value.trim().toLowerCase();
        const request = ++lookup;
        status.textContent = 'Поиск…';
        try {
            const result = await edit('getVersion', { hash });
            if (disposed || request !== lookup) return;
            if (!result.found) {
                status.textContent = 'Версия не найдена.';
                return;
            }
            const row = rows.find(item => item.key === result.key);
            const version = row?.versions.find(item => item.hash === hash);
            status.innerHTML = `<strong>${esc(result.name)}</strong> · ${esc(result.version)}
                ${version ? documentLink(version.href, 'Открыть версию') : row?.editUrl ? documentLink(row.editUrl, 'Открыть редактор') : ''}`;
        } catch (error) { if (!disposed && request === lookup) status.textContent = error.message; }
    }

    const submit = event => {
        const form = event.target;
        if (form.matches('[data-consent-add]')) {
            event.preventDefault();
            change('add', { key: form.elements.key.value, name: form.elements.name.value.trim() }, form);
        } else if (form.matches('[data-consent-lookup]')) {
            event.preventDefault();
            find(form);
        }
    };
    const click = event => {
        const button = event.target.closest('[data-consent-delete]');
        if (button) change('delete', { key: button.dataset.consentDelete });
    };
    const navigation = guardSettingsForm({
        busy: () => changing,
        dirty: () => {
            const form = root.querySelector('[data-consent-add]');
            return Boolean(form?.elements.name.value || form?.elements.key.value);
        },
        message: 'Уйти без добавления согласия?',
    });

    root.addEventListener('submit', submit);
    root.addEventListener('click', click);
    load();
    return Object.assign(() => {
        disposed = true;
        root.removeEventListener('submit', submit);
        root.removeEventListener('click', click);
        navigation.dispose();
        root.removeAttribute('aria-busy');
        root.replaceChildren();
    }, { canLeave: navigation.canLeave });
}
