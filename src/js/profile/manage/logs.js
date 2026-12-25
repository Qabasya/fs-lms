import { bindDrawerBackdrop } from './drawer.js';
import { icoX } from '../../common/icons.js';
import { createApi } from '../api.js';
import { esc, toast } from '../utils.js';
import { fieldPickerHtml } from '../picker.js';
import { manageLogsLocation, zoneUrl, isProfileNavigation } from '../zone-navigation.js';
import { manageTable } from './table.js';
import { archiveHtml, mountLogArchive } from './log-archive.js';

const errorFilters = ['ref', 'code', 'source', 'user_id'];
const col = (label, key, width) => ({ label, key, width });
const detailButton = row => ` <button type="button" class="fs-log-user" data-log-detail="${esc(row.id)}">Подробнее</button>`;
const channels = {
    'tab-10': { title: 'Найденные ошибки', fields: [], columns: [
        { label: 'Страница', render: row => /^https?:\/\//i.test(row.url || '') ? `<a href="${esc(row.url)}" target="_blank" rel="noopener noreferrer">${esc(row.title)}</a>` : esc(row.title) },
        { label: 'Текст', width: 15, render: row => `<button type="button" class="prof-btn prof-btn-sm" data-log-report="${esc(row.id)}">Показать текст</button>` },
    ] },
    'tab-11': { title: 'Экзамены', fields: [['person', 'ФИО участника'], ['action_filter', 'Действие', 'Все действия'], ['result', 'Результат', 'Все результаты'], ['event_id', 'Проведение №'], ['session_id', 'Сеанс №'], ['registration_id', 'Заявка №']], columns: [
        { label: 'Действие', width: 20, render: row => `${esc(row.action)}${row.details?.length ? `<details><summary>Подробнее</summary>${row.details.map(line => `<div>${esc(line)}</div>`).join('')}</details>` : ''}` },
        col('Кто', 'actor', 10), col('Участник', 'person', 10),
        { label: 'Объект', render: row => `${row.event ? `<div>Проведение «${esc(row.event)}»</div>` : ''}${row.session ? `<div>Сеанс ${esc(row.session)}</div>` : ''}${!row.event && !row.session ? '—' : ''}` },
        { label: 'Результат', width: 5, render: row => `<span class="stc ${row.result === 'success' ? 'stc-ok' : 'stc-no'}">${row.result === 'success' ? 'Успех' : 'Сбой'}</span>` },
        col('IP', 'ip', 10),
    ] },
    attention: { title: 'Требует внимания', fields: [['actor_name', 'ФИО'], ['role', 'Роль', 'Все роли'], ['event_type', 'Тип события', 'Все события']], columns: [
        col('Роль', 'role', 10), col('Пользователь', 'actor', 15), col('Тип события', 'type', 20), col('Описание', 'description'),
    ] },
    'tab-0': { title: 'Действия', export: 'exportEntityAudit', fields: [['actor_id', 'Пользователь', 'Все пользователи'], ['operation', 'Операция', 'Все операции'], ['entity_type', 'Тип сущности', 'Все типы']], columns: [
        col('Пользователь', 'actor', 10), col('Операция', 'operation', 10), col('Тип сущности', 'type', 10),
        { label: 'Сущность', render: row => `${esc(row.entity)}${row.entityId ? `<small>#${esc(row.entityId)}</small>` : ''}` },
        col('Прошлое значение', 'old'), col('IP', 'ip', 10),
    ] },
    'tab-1': { title: 'Зачисления', export: 'exportEnrollment', fields: [['action_filter', 'Действие', 'Все действия'], ['actor_id', 'Пользователь', 'Все пользователи']], columns: [
        col('Пользователь', 'actor', 10),
        { label: 'Действие', render: row => `${esc(row.action)}${row.note ? `<small>${esc(row.note)}</small>` : ''}` },
        col('Субъект', 'person', 15), col('Группа', 'group', 7), col('IP', 'ip', 10),
    ] },
    'tab-8': { title: 'Аутентификация', export: 'exportAuth', fields: [['login', 'Логин или email'], ['action_filter', 'Действие', 'Все действия'], ['result', 'Результат', 'Все результаты'], ['reason', 'Причина', 'Все причины']], columns: [
        col('Логин', 'login', 20), col('Действие', 'action', 15),
        { label: 'Результат', width: 7, render: row => `<span class="stc ${row.result === 'success' ? 'stc-ok' : 'stc-no'}">${esc(row.resultLabel)}</span>` },
        { label: 'Причина', render: row => `${esc(row.reason)}${row.details?.length || row.ua ? detailButton(row) : ''}` },
        col('IP', 'ip', 10),
    ] },
    'tab-2': { title: 'Доступ к ПД', export: 'exportPii', fields: [['actor_id', 'ID пользователя'], ['person_id', 'ID субъекта ПД']], columns: [
        col('Кто смотрел', 'actor', 10), col('Субъект ПД', 'person', 15), col('Поля', 'fields'), col('Причина', 'reason', 20), col('IP', 'ip', 10),
    ] },
    'tab-3': { title: 'Экспорт', export: 'exportExport', fields: [['actor_id', 'Пользователь', 'Все пользователи'], ['data_type', 'Тип данных', 'Все типы']], columns: [
        col('Пользователь', 'actor', 10), col('Тип данных', 'type', 15), col('Действие', 'action'), col('Цели', 'targets'), col('IP', 'ip', 10),
    ] },
    'tab-4': { title: 'Изменения данных', export: 'exportDataChange', fields: [['actor_id', 'Пользователь', 'Все администраторы'], ['person_id', 'Субъект ПД', 'Все субъекты ПД']], columns: [
        col('Пользователь', 'actor', 10), col('Субъект ПД', 'person', 15), col('Поле', 'field', 20), col('Старое значение', 'old'), col('Новое значение', 'new'),
    ] },
    'tab-5': { title: 'Согласия', export: 'exportConsent', fields: [['consent_type', 'Тип согласия', 'Все типы согласия']], columns: [
        col('Тип согласия', 'type', 20), col('Хеш согласия', 'hash'), col('IP', 'ip', 10), col('User-Agent', 'ua'),
    ] },
    'tab-6': { title: 'Письма', export: 'exportEmail', fields: [['email_type', 'Тип письма', 'Все типы'], ['status', 'Статус', 'Все статусы'], ['person_id', 'Субъект ПД', 'Все субъекты ПД']], columns: [
        col('Пользователь', 'actor', 10), col('Тип письма', 'type'), col('Субъект ПД', 'person'), col('Email получателя', 'email', 15),
        { label: 'Статус', width: 10, render: row => `<span class="stc ${row.status === 'success' ? 'stc-ok' : 'stc-no'}">${row.status === 'success' ? 'Успешно' : 'Ошибка'}</span>` },
    ] },
};
const filterValue = (data, key) => data.filters[key] ?? '';

function input(data, name, label, type = 'text') {
    return `<label class="fs-directory-field">${esc(label)}<input type="${type}" name="${name}" value="${esc(filterValue(data, name))}"></label>`;
}

function picker(data, name, label, options) {
    return `<div class="fs-directory-field"><label for="fs-log-${name}">${esc(label)}</label>${fieldPickerHtml(options, filterValue(data, name), `id="fs-log-${name}" name="${name}"`, 'kp-btn-sm')}</div>`;
}

function sortable(data, label, key) {
    return {
        label,
        headerAttrs: { 'aria-sort': data.orderby === key ? (data.order === 'asc' ? 'ascending' : 'descending') : 'none' },
        header: () => `<button type="button" class="fs-log-sort" data-log-sort="${key}">${label}${data.orderby === key ? (data.order === 'asc' ? ' ↑' : ' ↓') : ''}</button>`,
    };
}

export function errorLogHtml(data, canExport = false) {
    const columns = [
        { ...sortable(data, 'Инцидент', 'id'), identifier: true, render: row => `<code>#${esc(row.ref)}</code>` },
        { ...sortable(data, 'Дата', 'created_at'), date: true, key: 'date' },
        { label: 'Пользователь', width: 15, render: row => row.userId ? `<button type="button" class="fs-log-user" data-log-user="${esc(row.userId)}">${esc(row.user)}</button>` : esc(row.user) },
        { label: 'Код', width: 10, render: row => `<span class="stc ${row.source === 'client' ? 'fs-log-client' : 'stc-no'}">${esc(row.code)}</span><small>${esc(row.codeLabel)}</small>` },
        { label: 'Сообщение', render: row => `${esc(row.message)}${row.details.length ? detailButton(row) : ''}` },
        { label: 'Где', width: 15, render: row => `<code>${esc(row.action ?? '')}</code><small>${esc(row.path)}</small>` },
        { label: 'IP', width: 10, key: 'ip' },
    ];
    const codes = [{ value: '', label: 'Все коды' }, ...data.codes];
    if (data.filters.code && !codes.some(code => code.value === data.filters.code)) codes.push({ value: data.filters.code, label: data.filters.code });
    const fields = `
        ${input(data, 'ref', 'Номер инцидента', 'search')}
        ${picker(data, 'code', 'Код', codes)}
        ${picker(data, 'source', 'Источник', [{ value: '', label: 'Любой источник' }, { value: 'server', label: 'Сервер' }, { value: 'client', label: 'Браузер' }])}
        ${input(data, 'user_id', 'ID пользователя')}`;
    return logCard(data, 'Ошибки', fields, columns, canExport);
}

export function journalHtml(data, tab, canExport = false, canUnlock = false) {
    if (tab === 'tab-9') return errorLogHtml(data, canExport);
    const channel = channels[tab];
    const fields = channel.fields.map(([name, label, all]) => {
        if (!all) return input(data, name, label);
        const options = [{ value: '', label: all }, ...(name === 'status'
            ? [{ value: 'success', label: 'Успешно' }, { value: 'failed', label: 'Ошибка' }]
            : data.options[name] || [])];
        const selected = String(filterValue(data, name));
        if (selected && !options.some(option => String(option.value) === selected)) options.push({ value: selected, label: selected });
        return picker(data, name, label, options);
    }).join('');
    const leading = tab === 'attention'
        ? [{ ...col('ID', 'id'), identifier: true }, { ...col('Дата и время', 'date'), date: true }]
        : tab === 'tab-10'
            ? [{ ...sortable(data, 'ID', 'id'), identifier: true, render: row => `<code>#${esc(row.id)}</code>` }, { ...sortable(data, 'Дата и время', 'created_at'), key: 'date', date: true }]
            : [{ ...sortable(data, 'ID', 'id'), key: 'id', identifier: true }, { ...sortable(data, 'Дата', 'created_at'), key: 'date', date: true }];
    return logCard(data, channel.title, fields, [...leading, ...channel.columns], Boolean(channel.export && canExport), tab === 'tab-8' && canUnlock);
}

function logCard(data, title, fields, columns, canExport, canUnlock = false) {
    const pages = Math.max(1, Math.ceil(data.total / data.perPage));
    const page = data.page;
    return `<div class="prof-card">
        <div class="prof-card-head"><h3>${esc(title)}</h3></div>
        <div class="fs-log-body">
            <form class="fs-directory-actions" data-log-filters>
                ${fields}
                ${input(data, 'date_from', 'С', 'date')}${input(data, 'date_to', 'По', 'date')}
                <button class="prof-btn prof-btn-sm" type="submit">Применить</button>
                <button class="prof-btn prof-btn-sm" type="button" data-log-reset>Сбросить</button>
                ${canExport ? '<button class="prof-btn prof-btn-sm" type="button" data-log-export>Экспорт CSV</button>' : ''}
            </form>
            ${canUnlock ? `<form class="fs-directory-actions fs-log-unlock" data-log-unlock>
                <label class="fs-directory-field">Снять блокировку IP<input type="text" name="ip" placeholder="IPv4 или IPv6" autocomplete="off" required></label>
                <button class="prof-btn prof-btn-sm" type="submit" data-log-unlock-submit>Разблокировать</button>
                <span class="fs-log-unlock-hint">Блокировка учётной записи снимается отдельно в карточке пользователя.</span>
                <span data-log-unlock-status role="status"></span>
            </form>` : ''}
            <p class="fs-log-summary">Найдено записей: <strong>${Number(data.total).toLocaleString('ru-RU')}</strong></p>
            ${manageTable({ label: title, columns, rows: data.rows, empty: 'Записи не найдены.', rowAttrs: row => ({ 'data-log-id': row.id }) })}
            ${pages > 1 || page > 1 ? `<div class="fs-directory-actions fs-log-pagination" aria-label="Страницы журнала">
                <button class="prof-btn prof-btn-sm" data-log-page="${page - 1}" ${page <= 1 ? 'disabled' : ''}>Назад</button>
                <span>Страница ${esc(page)} из ${pages}</span>
                <button class="prof-btn prof-btn-sm" data-log-page="${page + 1}" ${page >= pages ? 'disabled' : ''}>Далее</button>
            </div>` : ''}
        </div></div>`;
}

export function renderManageLogs(root, config, initialUrl = new URL(window.location.href)) {
    const api = createApi(config);
    const exporter = config.export ? createApi(config.export) : null;
    const security = config.security ? createApi(config.security) : null;
    let params = manageLogsLocation(initialUrl);
    let seq = 0;
    let disposed = false;
    let current;
    // Only the active channel's filter dictionary, never log rows, survives pagination/sort.
    let dictionary = null;
    const activeTab = () => params.tab || 'tab-9';
    const exportAction = () => activeTab() === 'tab-9' ? 'exportErrors' : channels[activeTab()]?.export;
    root.innerHTML = `<div class="prof-dash fs-manage fs-manage-logs"><h1 class="fs-settings-heading">Журналы</h1>${config.archive ? archiveHtml() : ''}<nav class="fs-tabs" aria-label="Каналы журналов" data-log-tabs></nav><div data-log-content></div><dialog class="fs-directory-dialog fs-log-report-dialog is-drawer" data-log-report-dialog aria-labelledby="fs-log-report-title"><div class="fs-directory-dialog-head"><h3 id="fs-log-report-title">Сообщение об ошибке</h3><button type="submit" form="fs-log-report-close-form" class="prof-icon-ghost" aria-label="Закрыть">${icoX(18)}</button></div><div data-log-report-text></div><form id="fs-log-report-close-form" method="dialog" class="fs-directory-dialog-footer"><button type="submit" class="prof-btn prof-btn-sm">Закрыть</button></form></dialog></div>`;
    const destroyBackdrop = bindDrawerBackdrop(root.querySelector('[data-log-report-dialog]'));
    const nav = root.querySelector('[data-log-tabs]');
    const content = root.querySelector('[data-log-content]');

    async function load() {
        const dialog = root.querySelector('[data-log-report-dialog]');
        if (dialog?.open) dialog.close();
        const request = ++seq;
        content.setAttribute('aria-busy', 'true');
        content.innerHTML = '<p role="status">Загрузка журнала…</p>';
        current = undefined;
        try {
            const tabId = activeTab();
            const reused = dictionary?.tab === tabId ? dictionary : null;
            const data = await api(tabId === 'tab-9' ? 'getErrors' : 'getLog', reused ? { ...params, skip_options: 1 } : params);
            if (disposed || request !== seq) return;
            const field = tabId === 'tab-9' ? 'codes' : 'options';
            // Old servers can still return the dictionary on every request.
            if (data[field] != null) dictionary = { tab: tabId, values: data[field] };
            else if (reused) data[field] = reused.values;
            current = data;
            nav.innerHTML = data.tabs.map(tab => {
                if (tab.id === tabId) return `<span class="fs-tab" aria-current="page">${esc(tab.label)}</span>`;
                const href = tab.native ? zoneUrl(initialUrl, 'manage', 'manage-logs', { tab: tab.id }).href : tab.href;
                return `<a class="fs-tab" href="${esc(href)}"${tab.native ? ` data-log-tab="${esc(tab.id)}"` : ''}>${esc(tab.label)}${tab.native ? '' : ' ↗'}</a>`;
            }).join('');
            content.innerHTML = journalHtml(data, tabId, Boolean(exporter && config.export.actions?.[exportAction()]), Boolean(security && config.security.actions?.unlockIp));
        } catch (error) {
            if (disposed || request !== seq) return;
            content.innerHTML = `<p role="alert">${esc(error.message)}</p><button class="prof-btn prof-btn-sm" data-log-retry>Повторить загрузку</button>`;
        } finally {
            if (!disposed && request === seq) content.removeAttribute('aria-busy');
        }
    }

    function navigate(options, refreshOptions = false) {
        if (refreshOptions || (options.tab || 'tab-9') !== activeTab()) dictionary = null;
        const url = zoneUrl(window.location.href, 'manage', 'manage-logs', options);
        if (url.href !== window.location.href) window.history.pushState(null, '', url);
        params = manageLogsLocation(url);
        load();
    }

    async function submit(event) {
        const unlock = event.target.closest('[data-log-unlock]');
        if (unlock) {
            event.preventDefault();
            if (!security || activeTab() !== 'tab-8' || !current) return;
            const button = unlock.querySelector('[data-log-unlock-submit]');
            const status = unlock.querySelector('[data-log-unlock-status]');
            const ip = unlock.querySelector('[name="ip"]').value.trim();
            if (button.disabled || !ip) return;
            button.disabled = true;
            status.textContent = 'Разблокировка…';
            try {
                const data = await security('unlockIp', { ip });
                if (!disposed) status.textContent = data.message;
            } catch (error) {
                if (!disposed) status.textContent = error.message;
            } finally { button.disabled = false; }
            return;
        }
        const form = event.target.closest('[data-log-filters]');
        if (!form) return;
        event.preventDefault();
        const filterKeys = [...(activeTab() === 'tab-9' ? errorFilters : channels[activeTab()].fields.map(field => field[0])), 'date_from', 'date_to'];
        const filters = Object.fromEntries(filterKeys.map(key => [key, form.querySelector(`[name="${key}"]`).value.trim()]));
        navigate({ tab: activeTab(), ...filters, order: current.order, orderby: current.orderby });
    }

    async function click(event) {
        const link = event.target.closest('[data-log-tab]');
        if (link && isProfileNavigation(event)) {
            event.preventDefault();
            navigate({ tab: link.dataset.logTab });
            return;
        }
        const target = event.target.closest('button');
        if (!target || target.disabled) return;
        if (target.hasAttribute('data-log-retry')) { load(); return; }
        if (!current) return;
        if ((activeTab() === 'tab-10' && target.dataset.logReport) || target.dataset.logDetail) {
            const row = current.rows.find(row => String(row.id) === (target.dataset.logReport || target.dataset.logDetail));
            const dialog = root.querySelector('[data-log-report-dialog]');
            if (row && dialog && !dialog.open) {
                const body = dialog.querySelector('[data-log-report-text]');
                const isAuth = activeTab() === 'tab-8';
                dialog.querySelector('#fs-log-report-title').textContent = isAuth ? 'Аутентификация — подробности' : 'Сообщение об ошибке';
                body.textContent = isAuth
                    ? [row.reason, ...(row.details || []), row.ua ? `User-Agent: ${row.ua}` : ''].filter(Boolean).join('\n\n')
                    : row.message;
                if (target.dataset.logDetail && !isAuth) {
                    const list = document.createElement('dl');
                    for (const item of row.details || []) {
                        const name = document.createElement('dt');
                        const value = document.createElement('dd');
                        name.textContent = item.key;
                        value.textContent = item.value;
                        list.append(name, value);
                    }
                    body.append(list);
                }
                dialog.showModal();
            }
            return;
        }
        if (target.hasAttribute('data-log-reset')) navigate({ tab: activeTab() }, true);
        if (target.dataset.logSort) navigate({ tab: activeTab(), ...current.filters, orderby: target.dataset.logSort, order: current.orderby === target.dataset.logSort && current.order === 'desc' ? 'asc' : 'desc' });
        if (target.dataset.logUser) navigate({ tab: activeTab(), user_id: target.dataset.logUser });
        if (target.dataset.logPage) navigate({ ...params, paged: target.dataset.logPage });
        if (exporter && target.hasAttribute('data-log-export')) {
            target.disabled = true;
            try {
                const data = await exporter(exportAction(), current.filters);
                if (!disposed && data.url) window.location.assign(data.url);
            } catch (error) {
                if (!disposed) toast(error.message, 'error');
            } finally { target.disabled = false; }
        }
    }

    const destroyArchive = config.archive ? mountLogArchive(root.querySelector('[data-log-archive]'), createApi(config.archive), { onPurge: () => { dictionary = null; load(); } }) : null;
    root.addEventListener('submit', submit);
    root.addEventListener('click', click);
    load();
    const destroy = () => {
        disposed = true;
        dictionary = null;
        current = undefined;
        destroyArchive?.();
        destroyBackdrop();
        const dialog = root.querySelector('[data-log-report-dialog]');
        if (dialog?.open) dialog.close();
        root.removeEventListener('submit', submit);
        root.removeEventListener('click', click);
        root.innerHTML = '';
    };
    destroy.route = url => {
        const next = manageLogsLocation(url);
        if ((next.tab || 'tab-9') !== activeTab()) dictionary = null;
        params = next;
        load();
    };
    return destroy;
}
