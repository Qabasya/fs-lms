import { bindDrawerBackdrop } from './drawer.js';
import { icoX } from '../../common/icons.js';
import { segmentedLinksHtml } from '../segmented.js';
import { renderRowActions } from '../../common/components/row-actions.js';
import { manageTable } from './table.js';
import { statusChip } from './status-chip.js';
import { settingsAccordion, setSettingsCardExpanded } from './card.js';
import { beginBusy } from '../../common/components/busy.js';
import { guardSettingsForm } from './form-navigation.js';
import { createApi } from '../api.js';
import { esc, fmtDate, shortName } from '../utils.js';
import { confirmDialog } from '../../common/components/confirm-dialog.js';
import { closePopconfirmWithin, confirmPopover, openPopconfirmPanel } from '../../common/components/popconfirm.js';
import { directoryAnchors, zoneUrl } from '../zone-navigation.js';
import { directoryExportFields, directoryFields, directorySubmission, holidayRow } from './directory-forms.js';
import { exportSubject, importDescription, prepareSubjectImport } from './subject-transfer.js';

const titles = { subjects: 'Предметы', periods: 'Учебные периоды', rooms: 'Кабинеты' };
const nouns = { subjects: 'предмет', periods: 'период', rooms: 'кабинет' };

function button(command, label, id = '') {
    return `<button type="button" class="prof-btn prof-btn-sm" data-directory-action="${command}" data-record="${esc(id)}">${label}</button>`;
}

function actions(row, commands) {
    const id = row.key ?? row.id;
    return renderRowActions(commands.filter(Boolean).map(([command, label]) => ({
        label,
        icon: ['edit', 'delete'].includes(command) ? command : undefined,
        class: command === 'delete' ? 'fs-text-danger' : '',
        'data-directory-action': command,
        'data-record': id,
    })), { variant: 'icons', moreLabel: `Дополнительные действия: ${row.name}`, moreData: { 'data-directory-more': '', 'data-record': id } });
}

function actionFocus(trigger) {
    return trigger?.closest('.fs-row-menu')?.previousElementSibling || trigger;
}

function table(label, columns, rows, empty) {
    return manageTable({ label, columns, rows, empty, rowAttrs: row => ({ 'data-directory-row': row.key ?? row.id }) });
}

export function subjectsTable(data, url) {
    const views = ['active', 'archived'].map(view => {
        const href = zoneUrl(url, 'manage', 'manage-settings', { tab: 'learning', subjectView: view, anchor: 'subjects' });
        return { href, label: `${view === 'active' ? 'Активные' : 'Архив'} (${data[view]})`,
            active: data.view === view, data: { 'data-manage-route': 'manage-settings', 'data-directory-view': view } };
    });
    const columns = [
        { label: 'Название', render: row => `<span class="fs-directory-subject">${row.avatar ? `<img src="${esc(row.avatar)}" alt="" width="26" height="26">` : `<span class="fs-directory-initials${row.color ? ` fs-color-${esc(row.color)}` : ''}" aria-hidden="true">${esc(shortName(row.name))}</span>`}
            ${row.bank ? `<a href="${esc(row.bank)}">${esc(row.name)}</a>` : esc(row.name)}</span>` },
        { label: 'Ключ', key: 'key' },
        { label: 'Задания', render: row => esc(row.tasks ?? '—') },
        { label: 'Статьи', render: row => esc(row.articles ?? '—') },
        { label: 'Группы', key: 'groups' },
    ];
    if (data.edit) columns.push({ label: 'Действия', actions: true, render: row => actions(row, [
        ['edit', 'Изменить'],
        ['archive', row.archived ? 'Восстановить' : 'В архив'],
        ['export', 'Экспорт'],
        ['delete', 'Удалить'],
    ]) });
    return segmentedLinksHtml('Списки предметов', views)
        + table('Предметы', columns, data.rows, data.view === 'archived' ? 'В архиве нет предметов.' : 'Нет активных предметов.');
}

function periodsTable(data) {
    const columns = [
        { label: 'Название', key: 'name' },
        { label: 'Начало', render: row => esc(fmtDate(row.start_date)) },
        { label: 'Окончание', render: row => esc(fmtDate(row.end_date)) },
        { label: 'Группы', key: 'groups' },
        { label: 'Статус', render: row => row.is_current ? statusChip('Текущий', 'ok') : '—' },
    ];
    if (data.edit) columns.push({ label: 'Действия', actions: true, render: row => actions(row, [['edit', 'Изменить'], ['delete', 'Удалить']]) });
    return table('Учебные периоды', columns, data.rows, 'Учебных периодов пока нет.');
}

function roomsTable(data) {
    const subjects = new Map(data.subjects.map(subject => [subject.key, subject.name]));
    const columns = [
        { label: 'Название', key: 'name' },
        { label: 'Мест', render: row => esc(row.seats || '—') },
        { label: 'Статус', render: row => statusChip(row.is_active ? 'Активен' : 'Отключён', row.is_active ? 'ok' : 'none') },
        { label: 'Предметы', render: row => esc(row.allowed_subjects.map(key => subjects.get(key) || key).join(', ') || 'Любой') },
        { label: 'Группы', render: row => row.groups.map(group => `<span class="fs-tip" tabindex="0" data-tooltip="${esc(group.schedule || 'Расписание не задано')}">${esc(group.name)}</span>`).join(', ') || '—' },
    ];
    if (data.edit) columns.push({ label: 'Действия', actions: true, render: row => actions(row, [['edit', 'Изменить'], ['delete', 'Удалить']]) });
    return table('Кабинеты', columns, data.rows, 'Кабинетов пока нет.');
}

const tables = { subjects: subjectsTable, periods: periodsTable, rooms: roomsTable };

export function renderDirectories(root, config, url, initialLocation) {
    const api = createApi(config);
    const requests = new Map();
    const writing = new Set();
    const cards = new Map();
    let subjectView = initialLocation.subjectView === 'archived' ? 'archived' : 'active';
    let anchor = initialLocation.anchor;
    let disposed = false;
    let editor = null;

    root.innerHTML = `<div class="fs-manage">

        <div data-directory-status role="status">Загрузка справочников…</div>
        <div data-directory-cards></div>
        <input type="file" accept=".json,.zip" data-subject-import hidden aria-label="Файл импорта предмета">
        <dialog class="fs-directory-dialog" aria-labelledby="fs-directory-title">
            <form><div class="fs-directory-dialog-head"><h3 id="fs-directory-title"></h3><button type="button" class="prof-icon-ghost" data-directory-cancel aria-label="Закрыть">${icoX(18)}</button></div><div data-directory-fields></div><p data-directory-error role="alert" hidden></p>
            <div class="fs-directory-dialog-footer"><button type="button" class="prof-btn" data-directory-cancel>Отмена</button>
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
    const navigation = guardSettingsForm({ busy: () => Boolean(editor?.busy || writing.size), dirty, message: 'Закрыть форму с несохранёнными изменениями?' });
    const canLeave = navigation.canLeave;

    function showAnchor() {
        if (!directoryAnchors.includes(anchor) || !section(anchor)) return;
        const card = anchor;
        setSettingsCardExpanded(section(card), true);
        requestAnimationFrame(() => { if (!disposed) section(card)?.scrollIntoView({ block: 'start' }); });
        anchor = '';
    }

    function draw(card, data) {
        if (!section(card)) {
            const following = directoryAnchors.slice(directoryAnchors.indexOf(card) + 1).map(section).find(Boolean);
            (following || container).insertAdjacentHTML(following ? 'beforebegin' : 'beforeend', settingsAccordion(card, titles[card],
                '<div data-directory-body></div><div data-directory-message aria-live="polite"></div>',
                '<span data-directory-count aria-live="polite"></span><div data-directory-add></div>',
                { url, attrs: { id: card, 'data-directory-card': card }, bodyAttrs: { 'data-directory-content': '' } }));
        }
        const node = section(card);
        const oldScroll = node.querySelector('.fs-directory-scroll');
        const focus = document.activeElement?.closest?.('[data-directory-action], [data-directory-more], [data-directory-view]');
        const focusInCard = Boolean(focus && node.contains(focus));
        const addVisible = data.edit && (card !== 'subjects' || data.view !== 'archived');
        node.querySelector('[data-directory-add]').innerHTML = addVisible
            ? button('add', `Добавить ${nouns[card]}`) + (card === 'subjects' ? button('import', 'Импортировать предмет') : '') : '';
        node.querySelector('[data-directory-count]').textContent = String(data.rows.length);
        node.querySelector('[data-directory-body]').innerHTML = tables[card](data, url)
            + (card === 'subjects' && data.avatarsUrl ? `<p class="fs-directory-views"><a data-manage-route="manage-settings" href="${esc(data.avatarsUrl)}">Аватары и цвета предметов</a></p>` : '');
        const scroll = node.querySelector('.fs-directory-scroll');
        if (oldScroll && scroll) scroll.scrollLeft = oldScroll.scrollLeft;
        if (focusInCard && !focus.isConnected) {
            const replacement = [...node.querySelectorAll('[data-directory-action], [data-directory-more], [data-directory-view]')].find(el => el.dataset.record === focus.dataset.record && el.dataset.directoryAction === focus.dataset.directoryAction && el.dataset.directoryView === focus.dataset.directoryView);
            (replacement || node.querySelector('[data-settings-card-toggle]')).focus({ preventScroll: true });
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
        const titles = { export: `Экспорт предмета «${row?.name}»` };
        dialog.classList.toggle('is-drawer', mode !== 'export');
        dialog.querySelector('h3').textContent = titles[mode] || `${row ? 'Изменить' : 'Добавить'} ${nouns[card]}`;
        fields.innerHTML = mode === 'export' ? directoryExportFields(data.bundle.allowStudents) : directoryFields(card, row, data.subjects || []);
        submit.textContent = mode === 'export' ? 'Скачать' : 'Сохранить';
        errorBox.hidden = true;
        editor = { card, row, trigger: actionFocus(trigger), mode, initial: snapshot(), busy: false };
        dialog.showModal();
    }

    function renameSubject(row, trigger) {
        if (editor) return;
        const panel = document.createElement('form');
        if (typeof panel.showPopover !== 'function') { edit('subjects', row, trigger); return; }
        const data = cards.get('subjects');
        const identity = `subjects:${row.key}`;
        panel.className = 'fs-popconfirm fs-directory-rename';
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', 'Изменить предмет');
        panel.innerHTML = `${directoryFields('subjects', row, [])}
            <p role="alert" hidden></p>
            <div class="fs-popconfirm-actions">
                <button type="button" class="prof-btn prof-btn-sm">Отмена</button>
                <button type="submit" class="prof-btn prof-btn-sm prof-btn-primary">Сохранить</button>
            </div>`;
        root.querySelector('.fs-manage').append(panel);
        const input = panel.elements.name;
        const cancel = panel.querySelector('[type="button"]');
        const save = panel.querySelector('[type="submit"]');
        const errorBox = panel.querySelector('[role="alert"]');
        let busy = false;
        const handle = openPopconfirmPanel(actionFocus(trigger), panel, {
            manual: true, canClose: () => !busy, focus: input,
            onClose: () => panel.remove(),
        });
        if (!handle) { panel.remove(); return; }
        cancel.addEventListener('click', () => handle.close(false));
        panel.addEventListener('submit', async event => {
            event.preventDefault();
            if (busy || writing.has(identity)) return;
            busy = true;
            writing.add(identity);
            const submission = directorySubmission('subjects', row, new FormData(panel));
            const release = beginBusy(panel, { controls: [input, cancel, save] });
            errorBox.hidden = true;
            try {
                await createApi(data.edit)(submission.action, submission.params);
                if (disposed) return;
                handle.close(true, true);
                await read('subjects', true, true);
            } catch (error) {
                if (!disposed) { errorBox.textContent = error.message; errorBox.hidden = false; handle.place(); }
            } finally {
                busy = false;
                writing.delete(identity);
                release();
            }
        });
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!editor || editor.busy) return;
        const editing = editor;
        const { card, row } = editing;
        const formData = new FormData(form);
        editor.busy = true;
        const release = beginBusy(form, { controls: [submit], inert: [fields] });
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
            editing.busy = false;
            release();
        }
    });

    let closingPrompt = false;
    async function requestClose() {
        if (!dialog.open || closingPrompt || editor?.busy || writing.size) return;
        const editing = editor;
        if (dirty()) {
            closingPrompt = true;
            try {
                const anchor = dialog.querySelector('.fs-directory-dialog-footer [data-directory-cancel]');
                if (!await confirmPopover(anchor, 'Закрыть форму без сохранения изменений?', 'Не сохранять', { danger: true })) return;
            } finally { closingPrompt = false; }
        }
        if (dialog.open && editor === editing && !editor?.busy && !disposed) dialog.close();
    }
    const destroyBackdrop = bindDrawerBackdrop(dialog, requestClose);
    dialog.addEventListener('cancel', event => { event.preventDefault(); requestClose(); });
    dialog.addEventListener('close', () => {
        const trigger = editor?.trigger;
        editor = null;
        if (trigger?.isConnected) trigger.focus({ preventScroll: true });
    });
    dialog.addEventListener('click', event => {
        if (event.target.closest('[data-directory-cancel]')) requestClose();
        if (event.target.closest('[data-add-holiday]')) fields.querySelector('[data-holidays]').insertAdjacentHTML('beforeend', holidayRow());
        if (event.target.closest('[data-remove-holiday]')) event.target.closest('[data-holiday]').remove();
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
        const focus = actionFocus(trigger);
        const surface = trigger.closest('[data-directory-row]');
        const release = beginBusy(surface, { controls: [...surface.querySelectorAll('button')] });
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
                await mutate(command, params);
            } else {
                if (disposed || !await confirmPopover(focus, message, archive ? (row.archived ? 'Восстановить' : 'В архив') : 'Удалить', {
                    danger: !archive,
                    run: () => mutate(command, params),
                }) || disposed) return;
            }
            if (!disposed) await read(card, true, card === 'subjects');
        } catch (error) { if (!disposed) report(card, error.message); }
        finally {
            writing.delete(identity);
            release();
            if (!disposed && (focus.isConnected || document.activeElement === document.body)) {
                const replacement = focus.isConnected ? focus : [...section(card).querySelectorAll('[data-directory-more]')].find(item => item.dataset.record === String(row.key ?? row.id));
                (replacement || section(card).querySelector('[data-settings-card-toggle]')).focus({ preventScroll: true });
            }
        }
    }

    const handleClick = event => {
        const trigger = event.target.closest('[data-directory-action]');
        if (!trigger || !root.contains(trigger)) return;
        const card = trigger.closest('[data-directory-card]')?.dataset.directoryCard;
        const command = trigger.dataset.directoryAction;
        if (command === 'retry') { read(card || '', Boolean(card), card === 'subjects'); return; }
        const data = cards.get(card);
        if (!data || requests.has(card) || (card === 'subjects' && data.view !== subjectView)) return;
        const row = data.rows.find(item => String(item.key ?? item.id) === trigger.dataset.record);
        if (row && writing.has(`${card}:${row.key || row.id}`)) return;
        if (!data.edit) return;
        if (command === 'import') { importInput.click(); return; }
        if (command === 'export' && row) { edit(card, row, trigger, 'export'); return; }
        if (card === 'subjects' && command === 'edit' && row) { renameSubject(row, trigger); return; }
        if (command === 'add' || (command === 'edit' && row)) edit(card, row, trigger);
        else if (row && (command === 'delete' || command === 'archive')) changeRow(card, row, command, trigger);
    };
    root.addEventListener('click', handleClick);
    read();

    return Object.assign(() => {
        disposed = true;
        root.removeEventListener('click', handleClick);
        navigation.dispose();
        destroyBackdrop();
        closePopconfirmWithin(root);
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
