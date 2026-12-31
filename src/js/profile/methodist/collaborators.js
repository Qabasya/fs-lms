import { esc, toast } from '../utils.js';
import { openOptionPicker, pickerButtonHtml } from '../picker.js';
import { confirmPopover } from '../../common/components/popconfirm.js';
import { button, field } from './view.js';

export const collaboratorModes = [
    { value: 'view', label: 'Только чтение' },
    { value: 'edit', label: 'Полный доступ' },
];

export function mountCollaborators(panel, course, api) {
    let model, results = [], selected = null, mode = 'view', version = 0, timer, busy = false, searchRead;
    const params = { course_id: course.id };
    panel.innerHTML = '<h4>Соавторы</h4><div data-collaborator-list>Загрузка соавторов…</div>'
        + '<div data-collaborator-add hidden>'
        + field('collaboratorSearch', 'Поиск сотрудника по ФИО')
        + pickerButtonHtml('Выберите сотрудника', { ariaLabel: 'Соавтор курса', attrs: 'data-collaborator-select' })
        + '<div data-collaborator-picker-status role="status"></div>'
        + pickerButtonHtml('Только чтение', { ariaLabel: 'Режим доступа', attrs: 'data-collaborator-mode' })
        + '<p data-collaborator-description>Материалы доступны для просмотра и копирования.</p>'
        + button('grantCollaborator', 'Добавить соавтора', '', 'prof-btn-primary')
        + '</div><div data-collaborator-status role="status"></div>';

    const list = panel.querySelector('[data-collaborator-list]');
    const add = panel.querySelector('[data-collaborator-add]');
    const search = panel.querySelector('[name="collaboratorSearch"]');
    const select = panel.querySelector('[data-collaborator-select]');
    const modeButton = panel.querySelector('[data-collaborator-mode]');
    const grant = panel.querySelector('[data-cmd="grantCollaborator"]');
    const status = panel.querySelector('[data-collaborator-status]');
    const pickerStatus = panel.querySelector('[data-collaborator-picker-status]');
    const label = value => collaboratorModes.find(x => x.value === value)?.label || value;

    function syncAdd() {
        grant.disabled = busy || !selected;
        select.disabled = busy || !results.length;
        select.querySelector('.kp-txt').textContent = selected?.name || 'Выберите сотрудника';
        modeButton.disabled = busy;
        modeButton.querySelector('.kp-txt').textContent = label(mode);
        panel.querySelector('[data-collaborator-description]').textContent = mode === 'view'
            ? 'Материалы доступны для просмотра и копирования.'
            : 'Доступны изменения курса и управление другими соавторами.';
    }

    function render() {
        list.innerHTML = '<div class="mc-row"><strong>Автор курса</strong><span>' + esc(model.owner.name) + '</span></div>'
            + '<div class="mc-collaborators">' + (model.collaborators.map(row =>
                '<div class="mc-collaborator-row"><span><strong>' + esc(row.name) + '</strong><small>' + esc(row.active ? row.role : 'Роль методиста недоступна') + '</small></span>'
                + (row.can_change && row.active
                    ? pickerButtonHtml(label(row.mode), { ariaLabel: 'Режим доступа ' + row.name, attrs: 'data-collaborator-change="' + Number(row.id) + '"' })
                    : '<small>' + esc(label(row.mode)) + '</small>')
                + (row.can_change ? button('revokeCollaborator', 'Отозвать', row.id) : '') + '</div>'
            ).join('') || '<p>Соавторов пока нет.</p>') + '</div>';
        add.hidden = false;
        list.querySelectorAll('[data-collaborator-change]').forEach(trigger => {
            const row = model.collaborators.find(x => Number(x.id) === Number(trigger.dataset.collaboratorChange));
            trigger.onclick = () => {
                if (busy) return;
                openOptionPicker(trigger, collaboratorModes, row.mode, value => change(row.id, value), { keyboard: true });
            };
        });
        list.querySelectorAll('[data-cmd="revokeCollaborator"]').forEach(trigger => {
            const row = model.collaborators.find(x => Number(x.id) === Number(trigger.dataset.value));
            trigger.onclick = async () => {
                if (busy || !await confirmPopover(trigger, 'Отозвать доступ ' + row.name + ' к курсу «' + course.title + '»?', 'Отозвать', { danger: true }) || !panel.isConnected) return;
                await change(row.id, 'revoke');
            };
        });
        syncAdd();
    }

    async function change(id, nextMode) {
        if (busy || !panel.isConnected) return;
        busy = true;
        status.textContent = 'Сохранение…';
        syncAdd();
        try {
            const next = await api('changeCollaborator', { ...params, user_id: id, mode: nextMode });
            if (!panel.isConnected) return;
            model = next;
            if (selected?.id === id) { selected = null; search.value = ''; }
            status.textContent = 'Права обновлены';
            toast('Права соавтора сохранены');
            render();
            await loadSearch();
        } catch (error) {
            if (panel.isConnected) status.textContent = error.message || 'Не удалось сохранить доступ';
        } finally {
            busy = false;
            if (panel.isConnected) syncAdd();
        }
    }

    async function loadSearch() {
        const serial = ++version;
        searchRead?.abort();
        searchRead = new AbortController();
        pickerStatus.textContent = 'Поиск…';
        select.disabled = true;
        try {
            const data = await api('searchCollaborators', { ...params, search: search.value.trim() }, { signal: searchRead.signal });
            if (!panel.isConnected || serial !== version) return;
            results = data.users;
            pickerStatus.textContent = results.length ? '' : 'Подходящих сотрудников нет. Нужна действующая роль методиста.';
            syncAdd();
        } catch (error) {
            if (panel.isConnected && serial === version) {
                results = [];
                pickerStatus.textContent = error.message;
                syncAdd();
            }
        }
    }
    search.oninput = () => {
        selected = null;
        version++;
        searchRead?.abort();
        clearTimeout(timer);
        syncAdd();
        timer = setTimeout(loadSearch, 200);
    };
    select.onclick = () => openOptionPicker(select, results.map(x => ({ value: String(x.id), label: x.name + ' · ' + x.role + ' · #' + x.id })), String(selected?.id || ''), value => {
        selected = results.find(x => String(x.id) === value);
        syncAdd();
    }, { keyboard: true });
    modeButton.onclick = () => openOptionPicker(modeButton, collaboratorModes, mode, value => { mode = value; syncAdd(); }, { keyboard: true });
    grant.onclick = () => selected && change(selected.id, mode);
    panel.closest('form')?.addEventListener('mc:close', () => { version++; clearTimeout(timer); searchRead?.abort(); });
    async function load() {
        try {
            const data = await api('getCollaborators', params);
            if (!panel.isConnected) return;
            model = data;
            render();
            await loadSearch();
        } catch (error) {
            if (!panel.isConnected) return;
            list.innerHTML = '<p role="alert">' + esc(error.message) + '</p>' + button('retryCollaborators', 'Повторить');
            list.querySelector('button').onclick = load;
        }
    }
    load();
}
