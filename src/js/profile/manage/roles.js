import { settingsCard, settingsAccordion } from './card.js';
import { guardSettingsForm } from './form-navigation.js';
import { manageTable } from './table.js';
import { beginBusy } from '../../common/components/busy.js';
import { renderRowActions, rowActionAnchor } from '../../common/components/row-actions.js';
import { closePopconfirmWithin, openPopconfirmPanel } from '../../common/components/popconfirm.js';
import { createApi } from '../api.js';
import { esc } from '../utils.js';

export function staffSubjectMode(roles) {
    return roles.includes('administrator') || roles.includes('lms_office') ? 'all' : roles.some(role => ['lms_teacher', 'lms_methodist'].includes(role)) ? 'edit' : 'none';
}

export function staffSubjectsHtml(row, subjects) {
    if (row.subject_access === 'all') return 'Все предметы';
    if (row.subject_access !== 'edit') return '—';
    if (row.subjects === null) return 'Не настроено';
    const names = subjects.filter(subject => row.subjects.includes(subject.key)).map(subject => subject.name);
    return names.length ? esc(names.join(', ')) : 'Нет предметов';
}

function subjectActions(row) {
    return row.subject_access === 'edit' && !row.locked ? renderRowActions([{ label: 'Настройка доступа', 'data-staff-subjects': row.id }], { variant: 'icons', moreLabel: `Действия: ${row.name}` }) : '';
}

export function renderManageRoles(root, config, url) {
    const api = createApi(config);
    const confirmed = new Map();
    const pending = new Set();
    let disposed = false;
    let request;
    let save;
    let subjectOptions = [];
    const staff = new Map();
    let editor = null;

    function draw(content, title = '') {
        root.innerHTML = `<div class="fs-manage">

            ${title ? settingsAccordion('roles', title, content, '', { url }) : settingsCard(title, content)}
        </div>`;
    }

    async function load() {
        if (disposed || request) return;
        const controller = new AbortController();
        request = controller;
        root.setAttribute('aria-busy', 'true');
        draw('<p role="status">Загрузка ролей…</p>');
        try {
            const data = await api('getRoles', {}, { signal: controller.signal });
            if (disposed) return;
            save = createApi(data.edit);
            confirmed.clear();
            staff.clear();
            subjectOptions = data.subjects;
            const roles = Object.entries(data.assignable);
            data.rows.forEach(row => { confirmed.set(String(row.id), row.roles); staff.set(String(row.id), row); });
            const columns = [
                { label: 'Пользователь', render: row => `<strong>${esc(row.name)}</strong><br>${esc(row.email)}` },
                ...roles.map(([role, label]) => ({ label, render: row => `<input type="checkbox" value="${esc(role)}" aria-label="${esc(`${row.name}: ${label}`)}"${row.roles.includes(role) ? ' checked' : ''}${row.locked ? ' disabled' : ''}>` })),
                { label: 'Предметы', attrs: { 'data-staff-subject-label': '' }, render: row => staffSubjectsHtml(row, subjectOptions) },
                { label: 'Состояние', attrs: { 'data-staff-status': '', 'aria-live': 'polite' }, render: () => '' },
                { label: 'Действия', actions: true, attrs: { 'data-staff-actions': '' }, render: subjectActions },
            ];
            draw((data.subject_access_enabled ? '' : '<p>Назначения предметов сохраняются. Ограничения будут включены после проверки действующих назначений и серверных прав.</p>') + manageTable({ label: 'Роли персонала', columns, rows: data.rows, empty: 'Нет пользователей.', rowAttrs: row => ({ 'data-staff-id': row.id }) }), 'Роли персонала');
        } catch (error) {
            if (disposed) return;
            draw(`<p role="alert">${esc(error.message)}</p><button type="button" class="prof-btn prof-btn-sm" data-roles-retry>Повторить загрузку</button>`);
            root.querySelector('[data-roles-retry]').addEventListener('click', load);
        } finally {
            request = undefined;
            if (!disposed) root.removeAttribute('aria-busy');
        }
    }

    function refreshSubjects(row, record) {
        row.querySelector('[data-staff-subject-label]').innerHTML = staffSubjectsHtml(record, subjectOptions);
        row.querySelector('[data-staff-actions]').innerHTML = subjectActions(record);
    }

    const click = event => {
        const command = event.target.closest('[data-staff-subjects]');
        if (!command || editor) return;
        const id = command.dataset.staffSubjects;
        const record = staff.get(id);
        if (!record || pending.has(id) || record.subject_access !== 'edit' || record.locked) return;
        const row = command.closest('[data-staff-id]');
        const anchor = rowActionAnchor(command);
        const panel = document.createElement('form');
        panel.className = 'fs-popconfirm fs-directory-rename';
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', `Настройка доступа: ${record.name}`);
        panel.innerHTML = `<strong>${esc(record.name)}</strong><fieldset><legend>Предметы</legend><div class="fs-directory-subject-options">${subjectOptions.map(subject => `<label><input type="checkbox" name="subject" value="${esc(subject.key)}"${record.subjects?.includes(subject.key) ? ' checked' : ''}> ${esc(subject.name)}</label>`).join('') || '<p>Нет активных предметов.</p>'}</div></fieldset><p role="alert" hidden></p><div class="fs-popconfirm-actions"><button type="button" class="prof-btn prof-btn-sm">Отмена</button><button type="submit" class="prof-btn prof-btn-sm prof-btn-primary">Сохранить</button></div>`;
        root.querySelector('.fs-manage').append(panel);
        const errorBox = panel.querySelector('[role="alert"]');
        const cancel = panel.querySelector('[type="button"]');
        const selection = () => new FormData(panel).getAll('subject');
        const original = JSON.stringify(selection());
        const handle = openPopconfirmPanel(anchor, panel, { manual: true, canClose: () => !pending.has(id), focus: panel.querySelector('input') || cancel, onClose: () => { panel.remove(); editor = null; } });
        if (!handle) { panel.remove(); return; }
        editor = { id, dirty: () => JSON.stringify(selection()) !== original, close: handle.close };
        cancel.addEventListener('click', () => handle.close(false));
        panel.addEventListener('submit', async event => {
            event.preventDefault();
            if (pending.has(id)) return;
            const keys = selection();
            pending.add(id);
            const release = beginBusy(panel, { controls: [...panel.querySelectorAll('input, button'), ...row.querySelectorAll('input, button')] });
            errorBox.hidden = true;
            try {
                const result = await save('saveSubjects', { user_id: id, subjects: JSON.stringify(keys) });
                if (disposed) return;
                record.subjects = result.subjects;
                row.querySelector('[data-staff-subject-label]').innerHTML = staffSubjectsHtml(record, subjectOptions);
                row.querySelector('[data-staff-status]').textContent = 'Сохранено.';
                release();
                handle.close(true, true);
            } catch (error) {
                if (!disposed) { errorBox.textContent = error.message; errorBox.hidden = false; handle.place(); }
            } finally { pending.delete(id); release(); }
        });
    };

    const change = async event => {
        const input = event.target;
        const row = input.closest('[data-staff-id]');
        const id = row?.dataset.staffId;
        if (!id || !input.matches('input[type="checkbox"]') || input.disabled || pending.has(id)) return;
        if (editor?.id === id) editor.close(false);
        const inputs = [...row.querySelectorAll('input[type="checkbox"]')];
        const roles = inputs.filter(control => control.checked).map(control => control.value);
        const status = row.querySelector('[data-staff-status]');
        pending.add(id);
        const release = beginBusy(row, { controls: [...inputs, ...row.querySelectorAll('button')] });
        status.textContent = 'Сохранение…';
        try {
            await save('save', { user_id: id, roles });
            confirmed.set(id, roles);
            const record = staff.get(id);
            record.roles = roles;
            record.subject_access = staffSubjectMode(roles);
            if (!disposed) refreshSubjects(row, record);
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

    const navigation = guardSettingsForm({ busy: () => pending.size > 0, dirty: () => !!editor?.dirty() });

    root.addEventListener('change', change);
    root.addEventListener('click', click);
    load();
    return Object.assign(() => {
        disposed = true;
        request?.abort();
        closePopconfirmWithin(root);
        root.removeEventListener('change', change);
        root.removeEventListener('click', click);
        navigation.dispose();
        root.removeAttribute('aria-busy');
        root.replaceChildren();
    }, { canLeave: navigation.canLeave });
}
