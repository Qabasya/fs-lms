import { bindDrawerBackdrop } from './drawer.js';
import { actionBarHtml, updateActionBar } from './action-bar.js';
import { icoX } from '../../common/icons.js';
import { renderRowActions } from '../../common/components/row-actions.js';
import { statusChip } from './status-chip.js';
import { createApi } from '../api.js';
import { esc } from '../utils.js';
import { fieldPickerHtml } from '../picker.js';
import { manageUsersLocation, zoneUrl, isProfileNavigation } from '../zone-navigation.js';
import { confirmPopover } from '../../common/components/popconfirm.js';
import { manageTable, wrapLegacyTables } from './table.js';
import { directoryPanelLink, directoryPanelForm } from './user-panel-navigation.js';

const col = (label, key, width) => ({ label, key, width });
const fmt = n => Number(n).toLocaleString('ru-RU');
const filters = ['lead_verdict', 'lead_reason', 'subnet'];
const option = (value, label) => ({ value, label });

function picker(name, label, options, value) {
    return `<div class="fs-directory-field"><label for="fs-user-${name}">${esc(label)}</label>${fieldPickerHtml(options, value, `id="fs-user-${name}" name="${name}"`, 'kp-btn-sm')}</div>`;
}

function subnetButton(subnet, label = subnet) {
    return `<button type="button" class="fs-log-sort" data-user-subnet="${esc(subnet)}">${esc(label)}</button>`;
}

function pagination(data) {
    const pages = Math.max(1, Math.ceil(data.total / data.perPage));
    if (pages <= 1) return '';
    return `<div class="fs-directory-actions fs-log-pagination" aria-label="Страницы"><button class="prof-btn prof-btn-sm" data-user-page="${data.page - 1}" ${data.page <= 1 ? 'disabled' : ''}>Назад</button><span>Страница ${esc(data.page)} из ${pages}</span><button class="prof-btn prof-btn-sm" data-user-page="${data.page + 1}" ${data.page >= pages ? 'disabled' : ''}>Далее</button></div>`;
}

function card(data, title, controls, columns, empty) {
    return `<div class="prof-card"><div class="prof-card-head"><h3>${esc(title)}</h3></div><div class="fs-log-body">${controls}<p class="fs-log-summary">Найдено записей: <strong>${fmt(data.total)}</strong></p>${manageTable({ label: title, columns, rows: data.rows, empty })}${pagination(data)}</div></div>`;
}

export function leadsHtml(data, canDelete = false) {
    const columns = [
        ...(canDelete ? [{ label: 'Выбор', selection: true, header: () => '<input type="checkbox" data-user-select-all aria-label="Выбрать все заявки на странице">', render: row => `<input type="checkbox" data-user-select value="${esc(row.id)}" aria-label="Выбрать заявку ${esc(row.id)}">` }] : []),
        col('Получена', 'date', 10), col('Имя', 'name', 15), col('Телефон', 'phone', 10),
        { label: 'Результат', width: 10, render: row => `${statusChip(row.verdictLabel, row.verdict === 'accepted' ? 'ok' : 'no')}${row.reason ? `<small>${esc(row.reason)}</small>` : ''}${row.mailFailed ? '<small>письмо не ушло</small>' : ''}` },
        col('Страница', 'path', 15),
        { label: 'IP / подсеть', width: 10, render: row => `${esc(row.ip)}${row.subnet ? `<small>${subnetButton(row.subnet)}</small>` : ''}` },
        { label: 'Проверки', render: row => `${esc(row.checks)}<small title="${esc(row.userAgent)}">${esc(row.userAgentShort)}</small>` },
    ];
    const controls = `<form class="fs-directory-actions" data-user-filters>
        ${picker('lead_verdict', 'Результат', [option('', 'Все результаты'), ...data.options.lead_verdict], data.filters.lead_verdict)}
        ${picker('lead_reason', 'Причина', [option('', 'Все причины'), ...data.options.lead_reason], data.filters.lead_reason)}
        <label class="fs-directory-field">Подсеть<input name="subnet" type="search" value="${esc(data.filters.subnet)}" placeholder="195.209.221.0/24"></label>
        <button class="prof-btn prof-btn-sm" type="submit">Применить</button><button type="button" class="prof-btn prof-btn-sm" data-user-reset>Сбросить</button>
        </form>
        ${Object.keys(data.topSubnets).length ? `<p class="fs-user-subnets">Больше всего отказов с подсетей: ${Object.entries(data.topSubnets).map(([subnet, count]) => subnetButton(subnet, `${subnet} (${fmt(count)})`)).join(' ')}</p>` : ''}
        ${canDelete ? `<div class="fs-directory-actions"><button type="button" class="prof-btn prof-btn-sm fs-text-danger" data-user-bulk="rejected">Удалить все отклонённые</button></div>${actionBarHtml(0, [{label: 'Удалить', danger: true, attrs: 'data-user-bulk="selected"'}], 'data-user-clear', 'data-user-action-bar')}` : ''}`;
    return card(data, 'Лиды с форм', controls, columns, 'Заявок нет.');
}

const subjectLines = row => row.subjects.map(subject => `<div>${esc(subject.name)}</div>`).join('') || '—';
const groupLines = row => row.subjects.map(subject => `<div>${esc(subject.groups.join(', '))}</div>`).join('') || '—';

export function teachersHtml(data) {
    return card(data, 'Преподаватели', '', [col('ФИО', 'name', 20), { label: 'Предметы', render: subjectLines }, { label: 'Группы', render: groupLines }, { label: 'Действия', width: 15, actions: true, render: row => renderRowActions([{ label: 'Просмотреть', icon: 'view', 'data-user-teacher': row.id }], { variant: 'icons' }) }], 'Преподавателей пока нет.');
}

export function teacherDetailsHtml(teacher) {
    return `<dl class="fs-user-details"><div><dt>ФИО</dt><dd>${esc(teacher.name)}</dd></div><div><dt>Email</dt><dd>${esc(teacher.email)}</dd></div><div><dt>Предметы</dt><dd>${subjectLines(teacher)}</dd></div><div><dt>Группы</dt><dd>${groupLines(teacher)}</dd></div></dl>`;
}

const PANEL_TABS = new Set(['tab-1', 'tab-2', 'tab-3', 'tab-5', 'tab-7']);

export function renderManageUsers(root, config, initialUrl = new URL(window.location.href), { confirm = null, loadPanel = () => import(/* webpackChunkName: 'profile-user-panels' */ './user-panels.js') } = {}) {
    const api = createApi(config);
    const deleteApi = config.leads && createApi(config.leads);
    const securityApi = config.security && createApi(config.security);
    const tabs = config.tabs;
    const fallback = tabs.find(tab => tab.native)?.id;
    let params = manageUsersLocation(initialUrl);
    let seq = 0;
    let disposed = false;
    let busy = false;
    let current;
    let teacher;
    let panel;
    const canLeave = () => !busy && (panel?.canLeave() ?? true);
    const activeTab = () => tabs.some(tab => tab.id === params.tab) ? params.tab : fallback;
    root.innerHTML = `<div class="prof-dash fs-manage fs-manage-users"><h1 class="fs-settings-heading">Пользователи</h1><nav class="fs-tabs" aria-label="Категории пользователей" data-users-tabs></nav><p role="status" data-user-status></p><div data-users-content></div><dialog class="fs-directory-dialog is-drawer" data-user-dialog aria-labelledby="fs-teacher-title"><div class="fs-directory-dialog-head"><h3 id="fs-teacher-title">Карточка преподавателя</h3><button type="button" class="prof-icon-ghost" data-user-close aria-label="Закрыть">${icoX(18)}</button></div><div data-teacher-details></div><p role="status" data-teacher-status></p><div class="fs-directory-dialog-footer"><button type="button" class="prof-btn prof-btn-sm" data-user-close>Закрыть</button>${securityApi ? '<button type="button" class="prof-btn prof-btn-sm" data-user-unlock>Снять блокировку входа</button>' : ''}</div></dialog></div>`;
    const content = root.querySelector('[data-users-content]');
    const nav = root.querySelector('[data-users-tabs]');
    const status = root.querySelector('[data-user-status]');
    const dialog = root.querySelector('[data-user-dialog]');
    async function load() {
        panel?.destroy();
        panel = undefined;
        if (dialog.open) dialog.close();
        teacher = undefined;
        current = undefined;
        const token = ++seq;
        const id = activeTab();
        nav.innerHTML = tabs.map(tab => {
            if (tab.id === id && tab.native) return `<span class="fs-tab" aria-current="page">${esc(tab.label)}</span>`;
            const href = tab.native ? zoneUrl(initialUrl, 'manage', 'manage-users', { tab: tab.id }).href : tab.href;
            return `<a class="fs-tab" href="${esc(href)}"${tab.native ? ` data-user-tab="${esc(tab.id)}"` : ''}>${esc(tab.label)}${tab.native ? '' : ' ↗'}</a>`;
        }).join('');
        const tab = tabs.find(item => item.id === id);
        if (!tab?.native) {
            content.removeAttribute('aria-busy');
            content.innerHTML = tab ? `<p><a href="${esc(tab.href)}">Открыть «${esc(tab.label)}» в прежнем интерфейсе</a></p>` : '<p>Нет доступных вкладок.</p>';
            return;
        }
        content.setAttribute('aria-busy', 'true');
        content.innerHTML = '<p>Загрузка…</p>';
        try {
            const query = { ...params, tab: id, paged: params.paged || 1 };
            if (id === 'tab-6') for (const key of filters) query[key] = params[key] || '';
            const getPanel = () => {
                // The old action modules capture these objects on import; keep their identity stable.
                window.fs_lms_vars ||= {};
                window.fs_lms_applications_vars ||= {};
                return loadPanel();
            };
            // Legacy panels (applications, students, parents, archive, guests) need both data
            // and the same large chunk. Download them concurrently, but mount only the active tab.
            const [data, loadedPanel] = await Promise.all([
                api('getUsers', query),
                PANEL_TABS.has(id) ? getPanel() : null,
            ]);
            if (disposed || token !== seq) return;
            if (data.html !== undefined) {
                const { mountUserPanel } = loadedPanel || await getPanel();
                if (disposed || token !== seq) return;
                content.innerHTML = `<div class="prof-card"><div class="prof-card-head"><h3>${esc(tab.label)}</h3></div><div class="fs-log-body fs-user-panel wrap">${data.html}</div></div>`;
                const surface = content.querySelector('.fs-user-panel');
                wrapLegacyTables(surface, tab.label, id);
                for (const link of surface.querySelectorAll('a[href]')) {
                    const destination = directoryPanelLink(link.href, window.location.href, id);
                    if (destination) link.href = destination.href;
                }
                panel = mountUserPanel(surface, id, data.runtime, load);
                return;
            }
            current = data;
            content.innerHTML = id === 'tab-6' ? leadsHtml(data, Boolean(deleteApi)) : teachersHtml(data);
        } catch (error) {
            if (!disposed && token === seq) content.innerHTML = `<p role="alert">${esc(error.message)}</p><button class="prof-btn prof-btn-sm" data-user-retry>Повторить загрузку</button>`;
        } finally { if (!disposed && token === seq) content.removeAttribute('aria-busy'); }
    }
    function navigate(options) {
        if (!canLeave()) return;
        status.textContent = '';
        const url = zoneUrl(window.location.href, 'manage', 'manage-users', options);
        if (config.navigate) { config.navigate(url); return; }
        if (url.href !== window.location.href) window.history.pushState(null, '', url);
        params = manageUsersLocation(url);
        load();
    }
    function selection() {
        const boxes = [...content.querySelectorAll('[data-user-select]')];
        const chosen = boxes.filter(box => box.checked);
        const all = content.querySelector('[data-user-select-all]');
        if (all) { all.checked = boxes.length > 0 && chosen.length === boxes.length; all.indeterminate = chosen.length > 0 && chosen.length < boxes.length; }
        const label = content.querySelector('[data-user-selection]');
        if (label) label.textContent = chosen.length ? `Выбрано: ${chosen.length}` : '';
        const bar = content.querySelector('[data-user-action-bar]');
        updateActionBar(bar, chosen.length);
        return chosen.map(box => Number(box.value));
    }
    function change(event) {
        if (event.target.hasAttribute('data-user-select-all')) content.querySelectorAll('[data-user-select]').forEach(box => { box.checked = event.target.checked; });
        if (event.target.hasAttribute('data-user-select-all') || event.target.hasAttribute('data-user-select')) selection();
    }
    function submit(event) {
        const form = event.target.closest('[data-user-filters]');
        if (!form) {
            const legacy = event.target.closest('.fs-user-panel form[method="get"]');
            if (legacy) { event.preventDefault(); navigate(directoryPanelForm(legacy, activeTab())); }
            return;
        }
        event.preventDefault();
        navigate({ tab: activeTab(), ...Object.fromEntries(filters.map(key => [key, form.querySelector(`[name="${key}"]`).value.trim()])) });
    }
    async function bulk(button) {
        const action = button.dataset.userBulk || content.querySelector('[name="bulk"]')?.value;
        const ids = selection();
        if (!['selected', 'rejected'].includes(action) || (action === 'selected' && !ids.length)) { status.textContent = action ? 'Выберите заявки для удаления.' : 'Выберите действие.'; return; }
        busy = true;
        button.disabled = true;
        try {
            const message = action === 'selected' ? `Удалить выбранные заявки (${ids.length})? Удаление необратимо.` : 'Удалить все отклонённые заявки, в том числе за пределами текущей страницы и фильтров? Удаление необратимо.';
            if (!(confirm ? await confirm(message, 'Удалить') : await confirmPopover(button, message, 'Удалить', { danger: true })) || disposed) return;
            const result = await deleteApi(action === 'selected' ? 'deleteSelected' : 'deleteRejected', action === 'selected' ? { ids } : {});
            if (!disposed) { status.textContent = `Удалено заявок: ${fmt(result.deleted)}.`; await load(); }
        } catch (error) { if (!disposed) status.textContent = error.message; }
        finally { busy = false; button.disabled = false; }
    }
    async function click(event) {
        const legacyLink = event.target.closest('.fs-user-panel a[href]');
        if (legacyLink && isProfileNavigation(event)) {
            const destination = directoryPanelLink(legacyLink.href, window.location.href, activeTab());
            if (destination) { event.preventDefault(); navigate(manageUsersLocation(destination)); return; }
        }
        const link = event.target.closest('a.fs-tab');
        if (link && isProfileNavigation(event)) {
            if (!canLeave() || link.dataset.userTab) event.preventDefault();
            if (link.dataset.userTab) navigate({ tab: link.dataset.userTab });
            return;
        }
        const button = event.target.closest('button');
        if (!button || busy || button.disabled) return;
        if (button.hasAttribute('data-user-retry')) { load(); return; }
        if (button.hasAttribute('data-user-close')) { dialog.close(); return; }
        if (!current) return;
        if (button.hasAttribute('data-user-clear')) {
            content.querySelectorAll('[data-user-select]').forEach(box => { box.checked = false; });
            selection();
            content.querySelector('[data-user-select-all]')?.focus();
            return;
        }
        if (button.hasAttribute('data-user-reset')) navigate({ tab: activeTab() });
        if (button.dataset.userPage) navigate({ tab: activeTab(), ...current.filters, paged: button.dataset.userPage });
        if (button.dataset.userSubnet) navigate({ tab: 'tab-6', subnet: button.dataset.userSubnet });
        if (button.hasAttribute('data-user-bulk') && deleteApi && activeTab() === 'tab-6') await bulk(button);
        if (button.dataset.userTeacher && activeTab() === 'tab-4') {
            teacher = current.rows.find(row => String(row.id) === button.dataset.userTeacher);
            if (!teacher) return;
            dialog.querySelector('[data-teacher-details]').innerHTML = teacherDetailsHtml(teacher);
            dialog.querySelector('[data-teacher-status]').textContent = '';
            if (!dialog.open) dialog.showModal();
        }
        if (button.hasAttribute('data-user-unlock') && teacher && securityApi && dialog.open) {
            busy = true;
            button.disabled = true;
            const result = dialog.querySelector('[data-teacher-status]');
            try {
                await securityApi('unlockUser', { user_id: teacher.id });
                if (!disposed) result.textContent = 'Блокировка входа снята.';
            } catch (error) { if (!disposed) result.textContent = error.message; }
            finally { busy = false; button.disabled = false; }
        }
    }
    const destroyBackdrop = bindDrawerBackdrop(dialog, () => { if (!busy) dialog.close(); });
    const cancel = event => { if (busy) event.preventDefault(); };
    dialog.addEventListener('cancel', cancel);
    const beforeUnload = event => { if (!canLeave()) { event.preventDefault(); event.returnValue = ''; } };
    if (typeof window !== 'undefined') window.addEventListener('beforeunload', beforeUnload);
    root.addEventListener('click', click);
    root.addEventListener('submit', submit);
    root.addEventListener('change', change);
    load();
    return Object.assign(() => {
        disposed = true;
        panel?.destroy();
        panel = undefined;
        if (dialog.open) dialog.close();
        dialog.removeEventListener('cancel', cancel);
        destroyBackdrop();
        if (typeof window !== 'undefined') window.removeEventListener('beforeunload', beforeUnload);
        root.removeEventListener('click', click);
        root.removeEventListener('submit', submit);
        root.removeEventListener('change', change);
        root.innerHTML = '';
    }, { route(url) { if (canLeave()) { params = manageUsersLocation(url); status.textContent = ''; load(); } }, canLeave });
}
