import { createApi } from '../api.js';
import { createImagePicker } from './media-picker.js';
import { esc, fmtDate, shortName } from '../utils.js';
import { confirmDialog } from '../../common/components/confirm-dialog.js';
import { directoryAnchors, zoneUrl } from '../zone-navigation.js';
import { directoryColorFields, directoryExportFields, directoryFields, directorySubmission, holidayRow } from './directory-forms.js';
import { exportSubject, importDescription, prepareSubjectImport } from './subject-transfer.js';

const titles = { subjects: 'Предметы', periods: 'Учебные периоды', rooms: 'Кабинеты' };
const nouns = { subjects: 'предмет', periods: 'период', rooms: 'кабинет' };

function button(command, label, id = '') {
    return `<button type="button" class="prof-btn prof-btn-sm" data-directory-action="${command}" data-record="${esc(id)}">${label}</button>`;
}

function table(label, columns, rows, empty) {
    return `<div class="fs-directory-scroll" tabindex="0" role="region" aria-label="${esc(label)}"><table>
        <thead><tr>${columns.map(column => `<th scope="col">${column}</th>`).join('')}</tr></thead>
        <tbody>${rows.length ? rows.map(cells => `<tr data-directory-row="${esc(cells.id)}">${cells.values.map(value => `<td>${value}</td>`).join('')}</tr>`).join('') : `<tr><td colspan="${columns.length}">${empty}</td></tr>`}</tbody>
    </table></div>`;
}

function subjectsTable(data, url) {
    const views = ['active', 'archived'].map(view => {
        const href = zoneUrl(url, 'manage', 'manage-settings', { tab: 'directories', subjectView: view, anchor: 'subjects' });
        return `<a href="${esc(href)}" data-manage-route="manage-settings"${data.view === view ? ' aria-current="page"' : ''}>${view === 'active' ? 'Активные' : 'Архив'} (${data[view]})</a>`;
    });
    const rows = data.rows.map(row => ({ id: row.key, values: [
        `<span class="fs-directory-subject">${row.avatar ? `<img src="${esc(row.avatar)}" alt="" width="26" height="26">` : `<span class="fs-directory-initials${row.color ? ` fs-color-${esc(row.color)}` : ''}" aria-hidden="true">${esc(shortName(row.name))}</span>`}
            ${row.bank ? `<a href="${esc(row.bank)}">${esc(row.name)}</a>` : esc(row.name)}</span>`,
        esc(row.key), esc(row.tasks ?? '—'), esc(row.articles ?? '—'), esc(row.groups),
        button('color', 'Цвет', row.key) + (data.appearance.canPickAvatar ? button('avatar', 'Аватар', row.key) : '')
            + (row.avatar ? button('clear-avatar', 'Убрать аватар', row.key) : '')
            + (data.edit ? button('edit', 'Изменить', row.key) + button('archive', row.archived ? 'Восстановить' : 'В архив', row.key)
            + button('export', 'Экспорт', row.key) + button('delete', 'Удалить', row.key) : ''),
    ] }));
    return `<nav class="fs-directory-views" aria-label="Списки предметов">${views.join('')}</nav>`
        + table('Предметы', ['Название', 'Ключ', 'Задания', 'Статьи', 'Группы', 'Действия'], rows, data.view === 'archived' ? 'В архиве нет предметов.' : 'Нет активных предметов.');
}

function periodsTable(data) {
    const rows = data.rows.map(row => ({ id: row.id, values: [
        esc(row.name), esc(fmtDate(row.start_date)), esc(fmtDate(row.end_date)), esc(row.groups),
        row.is_current ? 'Текущий' : '—', ...(data.edit ? [button('edit', 'Изменить', row.id) + button('delete', 'Удалить', row.id)] : []),
    ] }));
    return table('Учебные периоды', ['Название', 'Начало', 'Окончание', 'Группы', 'Статус', ...(data.edit ? ['Действия'] : [])], rows, 'Учебных периодов пока нет.');
}

function roomsTable(data) {
    const subjects = new Map(data.subjects.map(subject => [subject.key, subject.name]));
    const rows = data.rows.map(row => ({ id: row.id, values: [
        esc(row.name), esc(row.seats || '—'), row.is_active ? 'Активен' : 'Отключён',
        esc(row.allowed_subjects.map(key => subjects.get(key) || key).join(', ') || 'Любой'),
        row.groups.map(group => `<span class="fs-tip" tabindex="0" data-tooltip="${esc(group.schedule || 'Расписание не задано')}">${esc(group.name)}</span>`).join(', ') || '—',
        button('edit', 'Изменить', row.id) + button('delete', 'Удалить', row.id),
    ] }));
    return table('Кабинеты', ['Название', 'Мест', 'Статус', 'Предметы', 'Группы', 'Действия'], rows, 'Кабинетов пока нет.');
}

const tables = { subjects: subjectsTable, periods: periodsTable, rooms: roomsTable };

function storageKey(url) {
    return `fsManageDirectories:v1:${url.pathname}:${window.fsProfile?.user?.id || 0}`;
}

function savedCards(key) {
    try {
        const values = JSON.parse(localStorage.getItem(key) || '[]');
        return new Set(Array.isArray(values) ? values.filter(value => directoryAnchors.includes(value)) : []);
    } catch { return new Set(); }
}

export function renderDirectories(root, config, url, initialLocation) {
    const api = createApi(config);
    const storage = storageKey(url);
    const collapsed = savedCards(storage);
    const requests = new Map();
    const writing = new Set();
    const cards = new Map();
    let subjectView = initialLocation.subjectView === 'archived' ? 'archived' : 'active';
    let anchor = initialLocation.anchor;
    let pendingAvatar = initialLocation.avatar;
    const media = createImagePicker();
    let disposed = false;
    let editor = null;

    root.innerHTML = `<div class="fs-manage">
        <nav class="fs-directory-views" aria-label="Настройки"><a data-manage-route="manage-settings" href="${esc(zoneUrl(url, 'manage', 'manage-settings'))}">Все настройки</a><span aria-current="page">Справочники</span></nav>
        <div data-directory-status role="status">Загрузка справочников…</div>
        <div data-directory-cards></div>
        <input type="file" accept=".json,.zip" data-subject-import hidden aria-label="Файл импорта предмета">
        <dialog class="fs-directory-dialog" aria-labelledby="fs-directory-title">
            <form><h3 id="fs-directory-title"></h3><div data-directory-fields></div><p data-directory-error role="alert" hidden></p>
            <div class="fs-directory-actions"><button type="button" class="prof-btn" data-directory-cancel>Отмена</button>
                <button type="submit" class="prof-btn prof-btn-primary">Сохранить</button></div></form>
        </dialog>
    </div>`;
    const status = root.querySelector('[data-directory-status]');
    const container = root.querySelector('[data-directory-cards]');
    const dialog = root.querySelector('dialog');
    const form = dialog.querySelector('form');
    const fields = form.querySelector('[data-directory-fields]');
    const errorBox = form.querySelector('[data-directory-error]');
    const submit = form.querySelector('[type="submit"]');
    const importInput = root.querySelector('[data-subject-import]');

    const section = card => container.querySelector(`[data-directory-card="${card}"]`);
    const snapshot = () => JSON.stringify([...new FormData(form)]);
    const dirty = () => editor && !editor.saved && snapshot() !== editor.initial;
    // The native dialog owns the top layer; browser confirmation also covers Back and Escape.
    // eslint-disable-next-line no-alert
    const canLeave = () => !editor?.busy && !writing.size && (!dirty() || window.confirm('Закрыть форму с несохранёнными изменениями?'));

    function setCollapsed(card, closed) {
        const node = section(card);
        if (!node) return;
        const body = node.querySelector('[data-directory-content]');
        const toggle = node.querySelector('[data-directory-action="toggle"]');
        if (closed && body.contains(document.activeElement)) toggle.focus();
        body.hidden = closed;
        toggle.setAttribute('aria-expanded', String(!closed));
    }

    function showAnchor() {
        if (!directoryAnchors.includes(anchor) || !section(anchor)) return;
        const card = anchor;
        setCollapsed(card, false);
        requestAnimationFrame(() => { if (!disposed) section(card)?.scrollIntoView({ block: 'start' }); });
        anchor = '';
    }

    function draw(card, data) {
        if (!section(card)) {
            const following = directoryAnchors.slice(directoryAnchors.indexOf(card) + 1).map(section).find(Boolean);
            (following || container).insertAdjacentHTML(following ? 'beforebegin' : 'beforeend', `<section id="${card}" class="prof-card" data-directory-card="${card}">
                <div class="prof-card-head"><h3><button type="button" class="fs-directory-toggle" data-directory-action="toggle" aria-controls="fs-dir-${card}">${titles[card]}</button></h3>
                    <span data-directory-count aria-live="polite"></span><div data-directory-add></div></div>
                <div id="fs-dir-${card}" data-directory-content><div data-directory-body></div><div data-directory-message aria-live="polite"></div></div>
            </section>`);
            setCollapsed(card, collapsed.has(card));
        }
        const node = section(card);
        const oldScroll = node.querySelector('.fs-directory-scroll');
        const focus = document.activeElement?.closest?.('[data-directory-action]');
        const focusInCard = Boolean(focus && node.contains(focus));
        const addVisible = data.edit && (card !== 'subjects' || data.view !== 'archived');
        node.querySelector('[data-directory-add]').innerHTML = addVisible
            ? button('add', `Добавить ${nouns[card]}`) + (card === 'subjects' ? button('import', 'Импортировать предмет') : '') : '';
        node.querySelector('[data-directory-count]').textContent = String(data.rows.length);
        node.querySelector('[data-directory-body]').innerHTML = tables[card](data, url)
            + (card === 'subjects' && data.avatarsUrl ? `<p class="fs-directory-views"><a data-manage-route="manage-settings" href="${esc(data.avatarsUrl)}">Логотип и аватары групп</a></p>` : '');
        const scroll = node.querySelector('.fs-directory-scroll');
        if (oldScroll && scroll) scroll.scrollLeft = oldScroll.scrollLeft;
        if (focusInCard && !focus.isConnected) {
            const replacement = [...node.querySelectorAll('[data-directory-action]')].find(el => el.dataset.record === focus.dataset.record && el.dataset.directoryAction === focus.dataset.directoryAction);
            (replacement || node.querySelector('[data-directory-action="toggle"]')).focus({ preventScroll: true });
        }
        node.querySelector('[data-directory-message]').replaceChildren();
    }

    function report(card, text, retry = false) {
        const node = card ? section(card)?.querySelector('[data-directory-message]') : status;
        if (!node) return;
        node.textContent = text;
        if (retry) node.insertAdjacentHTML('beforeend', ` ${button('retry', 'Обновить список')}`);
    }

    async function read(card = '', afterSave = false, includeRooms = false) {
        const token = Symbol();
        const keys = card ? [card, ...(includeRooms ? ['rooms'] : [])] : directoryAnchors;
        keys.forEach(key => { requests.set(key, token); section(key)?.setAttribute('aria-busy', 'true'); });
        if (!card) root.setAttribute('aria-busy', 'true');
        try {
            const response = await api('getDirectories', { ...(card ? { card } : {}), subject_view: subjectView, include_rooms: includeRooms ? '1' : '0' });
            if (disposed) return;
            if (!card) status.textContent = '';
            for (const key of keys) {
                const data = response.cards[key];
                if (requests.get(key) !== token) continue;
                if (!data) {
                    cards.delete(key);
                    section(key)?.remove();
                    continue;
                }
                cards.set(key, data);
                draw(key, data);
            }
            if (!cards.size && !card) status.textContent = 'Нет доступных справочников.';
            showAnchor();
            if (pendingAvatar && keys.includes('subjects')) {
                const subject = cards.get('subjects')?.rows.find(row => row.key === pendingAvatar);
                pendingAvatar = null;
                const current = new URL(window.location.href);
                current.searchParams.delete('avatar');
                window.history.replaceState(window.history.state, '', current);
                if (subject) openAvatar(subject, false);
            }
        } catch (error) {
            if (!disposed && keys.some(key => requests.get(key) === token)) {
                report(card, afterSave ? 'Изменения сохранены. Не удалось обновить список.' : error.message, true);
            }
        } finally {
            if (!disposed) {
                if (!card) root.removeAttribute('aria-busy');
                keys.forEach(key => {
                    if (requests.get(key) !== token) return;
                    requests.delete(key);
                    section(key)?.removeAttribute('aria-busy');
                });
            }
        }
    }

    function edit(card, row, trigger, mode = 'edit') {
        if (editor) return;
        const data = cards.get(card);
        const titles = { color: `Цвет предмета «${row?.name}»`, export: `Экспорт предмета «${row?.name}»` };
        dialog.querySelector('h3').textContent = titles[mode] || `${row ? 'Изменить' : 'Добавить'} ${nouns[card]}`;
        fields.innerHTML = mode === 'color' ? directoryColorFields(row, data.appearance.families)
            : mode === 'export' ? directoryExportFields(data.bundle.allowStudents) : directoryFields(card, row, data.subjects || []);
        submit.hidden = mode === 'color';
        submit.textContent = mode === 'export' ? 'Скачать' : 'Сохранить';
        errorBox.hidden = true;
        editor = { card, row, trigger, mode, initial: snapshot(), busy: false };
        dialog.showModal();
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!editor || editor.busy || editor.mode === 'color') return;
        const editing = editor;
        const { card, row } = editing;
        const formData = new FormData(form);
        editor.busy = true;
        submit.disabled = true;
        fields.inert = true;
        form.setAttribute('aria-busy', 'true');
        errorBox.hidden = true;
        try {
            const data = cards.get(card);
            if (editing.mode === 'export') {
                const warnings = await exportSubject(row.key, data, formData);
                if (!disposed) report('subjects', warnings ? `Файл подготовлен. ${warnings}` : 'Файл подготовлен.');
            } else {
                const submission = directorySubmission(card, row, formData);
                await createApi(data.edit)(submission.action, submission.params);
            }
            if (disposed) return;
            editing.saved = true;
            dialog.close();
            if (editing.mode !== 'export') read(card, true, card === 'subjects');
        } catch (error) {
            if (!disposed) { errorBox.textContent = error.message; errorBox.hidden = false; }
        } finally {
            if (!disposed) {
                editing.busy = false;
                submit.disabled = false;
                fields.inert = false;
                form.removeAttribute('aria-busy');
            }
        }
    });

    async function saveColor(color) {
        if (editor?.mode !== 'color' || editor.busy) return;
        const editing = editor;
        const data = cards.get('subjects');
        editing.busy = true;
        fields.inert = true;
        form.setAttribute('aria-busy', 'true');
        errorBox.hidden = true;
        try {
            const result = await createApi(data.appearance)('saveColor', { key: editing.row.key, color });
            if (disposed) return;
            editing.row.color = result.color;
            const currentColors = window.fsProfile?.subjectColors;
            if (currentColors) {
                if (result.color) currentColors[editing.row.key] = result.color;
                else delete currentColors[editing.row.key];
            }
            editing.saved = true;
            dialog.close();
            draw('subjects', data);
            if (!section('subjects')?.contains(document.activeElement)) section('subjects')?.querySelector('[data-directory-action="toggle"]').focus({ preventScroll: true });
        } catch (error) {
            if (!disposed) { errorBox.textContent = error.message; errorBox.hidden = false; }
        } finally {
            editing.busy = false;
            if (!disposed) { fields.inert = false; form.removeAttribute('aria-busy'); }
        }
    }

    async function saveAvatar(row, attachmentId) {
        const identity = `subjects:${row.key}`;
        if (writing.has(identity)) return;
        const data = cards.get('subjects');
        writing.add(identity);
        try {
            const result = await createApi(data.appearance)('saveAvatar', { entity: 'subject', key: row.key, attachment_id: attachmentId });
            if (disposed) return;
            row.avatar = result.url;
            const currentAvatars = window.fsProfile?.avatars?.subject;
            if (currentAvatars) {
                if (result.url) currentAvatars[row.key] = result.url;
                else delete currentAvatars[row.key];
            }
            if (cards.get('subjects') === data) draw('subjects', data);
        } catch (error) { if (!disposed) report('subjects', error.message); }
        finally { writing.delete(identity); }
    }

    function openAvatar(row, allowNavigation) {
        if (!cards.get('subjects').appearance.canPickAvatar) return;
        if (!media.open(`Аватар предмета «${row.name}»`, id => saveAvatar(row, id))) {
            if (allowNavigation) {
                const target = zoneUrl(url, 'manage', 'manage-settings', { tab: 'directories', subjectView, anchor: 'subjects', avatar: row.key });
                window.location.assign(target.href);
            } else report('subjects', 'Медиатека WordPress не загрузилась.');
        }
    }

    dialog.addEventListener('cancel', event => { if (!canLeave()) event.preventDefault(); });
    dialog.addEventListener('close', () => {
        const trigger = editor?.trigger;
        editor = null;
        if (trigger?.isConnected) trigger.focus({ preventScroll: true });
    });
    dialog.addEventListener('click', event => {
        if (event.target.closest('[data-directory-cancel]') && canLeave()) dialog.close();
        if (event.target.closest('[data-add-holiday]')) fields.querySelector('[data-holidays]').insertAdjacentHTML('beforeend', holidayRow());
        if (event.target.closest('[data-remove-holiday]')) event.target.closest('[data-holiday]').remove();
        const shade = event.target.closest('[data-directory-color]');
        if (shade) saveColor(shade.dataset.directoryColor);
    });
    form.addEventListener('change', event => {
        if (event.target.name !== 'format') return;
        const zip = fields.querySelector('[data-zip-options]');
        zip.hidden = zip.disabled = event.target.value !== 'zip';
    });

    importInput.addEventListener('change', async () => {
        const file = importInput.files[0];
        importInput.value = '';
        const data = cards.get('subjects');
        const identity = 'subjects:import';
        if (!file || !data?.edit || writing.has(identity)) return;
        writing.add(identity);
        try {
            report('subjects', 'Проверяем файл…');
            const { format, preview, submit: run } = await prepareSubjectImport(file, data);
            if (disposed) return;
            if (!preview.importable) { report('subjects', importDescription(preview)); return; }
            report('subjects', 'Предпросмотр импорта готов.');
            if (!await confirmDialog(importDescription(preview), 'Импортировать') || disposed) { report('subjects', 'Импорт отменён.'); return; }
            report('subjects', 'Импортируем предмет…');
            await run();
            if (!disposed) await read(format === 'zip' ? '' : 'subjects', true, true);
        } catch (error) { if (!disposed) report('subjects', error.message); }
        finally { writing.delete(identity); }
    });

    async function changeRow(card, row, command, trigger) {
        const data = cards.get(card);
        const identity = `${card}:${row.key || row.id}`;
        if (writing.has(identity)) return;
        writing.add(identity);
        trigger.disabled = true;
        try {
            const archive = command === 'archive';
            const actions = card === 'periods' ? data.delete : data.edit;
            const mutate = createApi(actions);
            const params = card === 'subjects' ? { key: row.key } : (card === 'periods' ? { period_id: row.id } : { room_id: row.id });
            if (archive) params.archived = row.archived ? '0' : '1';
            let message = archive ? `${row.archived ? 'Восстановить' : 'Архивировать'} предмет «${row.name}»?` : `Удалить ${nouns[card]} «${row.name}»?`;
            if (card === 'periods') {
                const impact = await mutate('getCheck', params);
                message += ` Групп: ${impact.group_count}, записей учеников: ${impact.student_count}. Действие необратимо.`;
            } else if (card === 'rooms') message += ' Занятия сохранятся, назначение кабинета будет снято.';
            if (card === 'subjects' && !archive) {
                const impact = await mutate('getCheck', { subject_key: row.key });
                message += ` Будут безвозвратно удалены связанные данные. Групп: ${impact.group_count}, записей учеников: ${impact.student_count}.`;
                const decision = await confirmDialog(message, 'Продолжить', 'Отмена', 'Скачать JSON');
                if (!decision || disposed) return;
                if (decision === 'extra') await exportSubject(row.key, data);
                if (disposed || !await confirmDialog(`Удалить «${row.name}» безвозвратно?`, 'Удалить навсегда') || disposed) return;
                params.force = impact.group_count ? '1' : '0';
            } else if (disposed || !await confirmDialog(message, archive ? 'Подтвердить' : 'Удалить') || disposed) return;
            await mutate(command, params);
            if (!disposed) await read(card, true, card === 'subjects');
        } catch (error) { if (!disposed) report(card, error.message); }
        finally {
            writing.delete(identity);
            if (trigger.isConnected) { trigger.disabled = false; trigger.focus({ preventScroll: true }); }
        }
    }

    const handleClick = event => {
        const trigger = event.target.closest('[data-directory-action]');
        if (!trigger || !root.contains(trigger)) return;
        const card = trigger.closest('[data-directory-card]')?.dataset.directoryCard;
        const command = trigger.dataset.directoryAction;
        if (command === 'retry') { read(card || '', Boolean(card), card === 'subjects'); return; }
        if (command === 'toggle') {
            if (trigger.getAttribute('aria-expanded') === 'true') collapsed.add(card);
            else collapsed.delete(card);
            setCollapsed(card, collapsed.has(card));
            try { localStorage.setItem(storage, JSON.stringify([...collapsed])); } catch { /* private mode */ }
            return;
        }
        const data = cards.get(card);
        if (!data || requests.has(card) || (card === 'subjects' && data.view !== subjectView)) return;
        const row = data.rows.find(item => String(item.key ?? item.id) === trigger.dataset.record);
        if (row && writing.has(`${card}:${row.key || row.id}`)) return;
        if (command === 'color' && row) { edit(card, row, trigger, 'color'); return; }
        if (command === 'avatar' && row) { openAvatar(row, true); return; }
        if (command === 'clear-avatar' && row) { saveAvatar(row, 0); return; }
        if (!data.edit) return;
        if (command === 'import') { importInput.click(); return; }
        if (command === 'export' && row) { edit(card, row, trigger, 'export'); return; }
        if (command === 'add' || (command === 'edit' && row)) edit(card, row, trigger);
        else if (row && (command === 'delete' || command === 'archive')) changeRow(card, row, command, trigger);
    };
    const beforeUnload = event => {
        if (dirty() || editor?.busy || writing.size) { event.preventDefault(); event.returnValue = ''; }
    };
    root.addEventListener('click', handleClick);
    window.addEventListener('beforeunload', beforeUnload);
    read();

    return Object.assign(() => {
        disposed = true;
        root.removeEventListener('click', handleClick);
        window.removeEventListener('beforeunload', beforeUnload);
        media.dispose();
        if (dialog.open) dialog.close();
        root.removeAttribute('aria-busy');
        root.replaceChildren();
    }, { canLeave, route(location) {
        anchor = location.anchor;
        const nextView = location.subjectView === 'archived' ? 'archived' : 'active';
        if (subjectView !== nextView) {
            subjectView = nextView;
            read('subjects');
        } else showAnchor();
    } });
}
