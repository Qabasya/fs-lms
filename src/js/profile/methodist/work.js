import { esc, toast } from '../utils.js';
import { icoGrip, icoPlus } from '../../common/icons.js';
import { confirmPopover } from '../../common/components/popconfirm.js';
import { wireSortable } from '../home-customization.js';
import { openOptionPicker, pickerButtonHtml } from '../picker.js';
import { mountLegacySelectPickers } from '../manage/legacy-select-picker.js';
import { TaskFields } from '../../admin/services/task-fields.js';
import { registerBlockButtons } from '../../tinymce/editor-blocks.js';
import { button, field, types } from './view.js';
import { materialPreview } from './material-bank.js';

/**
 * Работа использует те же ID, порядок и баллы, что и конструктор в WP.
 * При изменении состава общей работы сначала создаётся отдельная копия.
 */
export async function workPanel(options) {
    const { target, s, api, subject, templates, run, drawer, render, bank, attach } = options;
    const ref = Number(s.payload.ref);
    const current = () => target.isConnected && Number(s.payload.ref) === ref;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 15000);
    target.innerHTML = `<div role="status">${esc(s.title)} · Загрузка заданий…</div>`;
    let data;
    try {
        data = await api.previewApi('getRef', { ref_id: ref, ref_type: s.type }, { signal: controller.signal });
        if (!Array.isArray(data?.tasks)) throw new Error('В ответе нет списка заданий.');
    } catch (err) {
        if (!current()) return;
        const message = controller.signal.aborted ? 'Сервер долго не отвечает.' : err.message;
        target.innerHTML = `<div class="mc-row"><strong>${esc(s.title)}</strong>
            <span role="alert">Не удалось загрузить задания. ${esc(message || '')}</span>
            ${button('retryWork', 'Повторить')}</div>`;
        const retry = target.querySelector('[data-cmd="retryWork"]');
        retry.onclick = () => {
            if (retry.disabled || !current()) return;
            retry.disabled = true;
            return workPanel(options);
        };
        return;
    } finally {
        clearTimeout(timeout);
    }
    if (!current()) return;
    const tasks = data.tasks;
    const editable = s.type === 'work' && !options.readOnly;
    const ids = tasks.map(t => Number(t.id));
    const points = Object.fromEntries(tasks.map(t => [t.id, t.points ?? 1]));
    const saveItems = async (next, taskPoints = points) => {
        let destination = ref;
        if (s.shared) {
            const copy = await api.copy('clone', { work_id: ref });
            destination = copy.id;
        }
        await api.work('save', { work_id: destination, item_ids: next, task_points: taskPoints });
        if (s.shared) await attach({ id: destination, title: data.title + ' (копия)' });
        else render();
    };
    const rows = tasks.map((t, i) => `<div class="mc-taskrow" data-id="${Number(t.id)}">
        ${editable ? icoGrip(14) : ''}<span>${i + 1}.</span>
        ${button('taskDetails', esc(t.title), i, 'mc-task-title')}
        ${editable ? `<input class="mc-points" type="number" min="1" value="${Number(t.points ?? 1)}"
            aria-label="Баллы за задание ${i+1}" data-points="${Number(t.id)}">` : ''}
        ${editable ? button('taskActions', '⋯', i, '', 'Действия задания') : `<span class="mc-task-points">${Number(t.points ?? 1)} балл.</span>`}
        <div class="mc-task-preview" hidden></div>
    </div>`).join('');
    target.innerHTML = `<div class="mc-row mc-work-heading"><h3>${esc(data.title)}</h3><span>${esc(types[s.work_type || s.type]?.[0] || 'Работа')}</span>
        ${!options.readOnly ? button('bank', 'Заменить из банка', '', 'mc-replace-work') : ''}
        ${!editable && data.preview_url ? `<a class="prof-btn" href="${esc(data.preview_url)}" target="_blank" rel="noopener">Предпросмотр ↗</a>` : ''}</div>
        ${s.shared && editable ? '<p>Общая работа. При изменении состава создаётся копия.</p>' : ''}
        <div class="mc-tasks">${rows || '<p>В работе пока нет заданий.</p>'}</div>
        ${editable ? `<div class="mc-row">${button('taskNew', icoPlus()+' Создать задание', '', 'prof-btn-primary')}
        ${button('taskBank','Из банка заданий')}</div>` : ''}`;
    const makeTask = (source, replace = false) => taskDrawer({
        api, subject, drawer, source, replace, options: templates, workType: s.work_type || 'practice', sourceWorkId: replace ? ref : 0,
        onSave: id => replace
            ? saveItems(ids.map(old => old === Number(source.id) ? Number(id) : old),
                { ...points, [id]: points[source.id] })
            : saveItems([...ids, Number(id)]),
    });
    const items = target.querySelector('.mc-tasks');
    target.addEventListener('change', e => {
        const input = e.target.closest('[data-points]');
        if (!input || !input.reportValidity()) return;
        const id = Number(input.dataset.points);
        if (Number(input.value) === points[id]) return;
        run(async () => {
            try { await saveItems(ids, { ...points, [id]: Number(input.value) }); }
            catch (err) { render(); throw err; }
        });
    });
    if (editable) wireSortable(items, '.mc-taskrow', rows => {
        const next = rows.map(r => Number(r.dataset.id));
        if (next.every((id,i) => id === ids[i])) return;
        run(async () => {
            try { await saveItems(next); } catch (err) { render(); throw err; }
        });
    });
    target.addEventListener('click', e => {
        const b = e.target.closest('[data-cmd]');
        if (!b || !target.contains(b)) return;
        if (!editable && b.dataset.cmd !== 'taskDetails') return;
        const task = tasks[Number(b.dataset.value)];
        switch (b.dataset.cmd) {
            case 'taskDetails':
                // Условие открывается под строкой задания, без смены позиции списка.
                {
                    const panel = b.closest('.mc-taskrow').querySelector('.mc-task-preview');
                    panel.hidden = !panel.hidden;
                    b.setAttribute('aria-expanded', String(!panel.hidden));
                    if (!panel.hidden) panel.innerHTML = materialPreview(task, 'task');
                }
                break;
            case 'taskActions':
                openOptionPicker(b, [{value:'copy',label:'Изменить копию'}, {value:'remove',label:'Убрать задание'}], '', async action => {
                    if (!target.isConnected) return;
                    if (action === 'copy') {
                        if (await confirmPopover(b, 'Создать отдельную копию задания?', 'Продолжить') && target.isConnected) makeTask(task, true);
                    } else if (await confirmPopover(b, 'Убрать задание из работы?', 'Убрать', { danger: true }) && target.isConnected) run(() => saveItems(ids.filter(id => id !== Number(task.id))));
                }, { keyboard: true });
                break;
            case 'taskNew': makeTask(null); break;
            case 'taskBank':
                bank(true, async item => {
                    if (ids.includes(Number(item.id))) throw new Error('Задание уже есть в работе');
                    const source = await api.previewApi('getTask', { task_id: item.id });
                    makeTask({ ...source, ...item });
                });
                break;
        }
    });
}

/** PHP получает индексированные поля и повторяющиеся [] без потери значений.
 * Для одиночных полей последнее значение выигрывает: hidden=0 перед checkbox=1.
 */
export function taskFieldParams(data) {
    const params = {};
    for (const [key, value] of data) {
        if (!key.startsWith('fs_lms_meta[')) continue;
        if (key.endsWith('[]')) (params[key] ??= []).push(value);
        else params[key] = value;
    }
    return params;
}

export function taskDrawer({ api, subject, drawer, source, replace, onSave, options = [], workType, sourceWorkId = 0, bankTaskNumber = 0 }) {
    const sourceParams = { source_subject_key: source?.source_subject_key || '', source_scope: source?.source_scope || '' };
    let template = source ? source.template_type || 'standard_task' : options[0]?.value;
    if (!options.some(o => o.value === template)) {
        toast('Шаблон задания не подходит для выбранного типа работы.', 'error');
        return;
    }
    let createdId = 0, loaded = false, serial = 0;
    const form = drawer(source ? 'Копия задания' : 'Новое задание',
        field('taskTitle', 'Название', source?.title)
        + (bankTaskNumber ? `<label class="mc-field">Номер задания<input type="number" name="bankNumber" min="1" step="1" value="${Number(bankTaskNumber)}" required></label>` : '')
        + pickerButtonHtml(options.find(o => o.value === template).label, { ariaLabel: 'Шаблон задания', disabled: Boolean(source), attrs: 'data-cmd="template"' })
        + '<div data-task-fields></div>', replace ? 'Заменить копией' : 'Добавить задание', async data => {
        if (createdId) {
            await onSave(createdId);
            return;
        }
        if (!loaded) throw new Error('Дождитесь загрузки полей');
        const title = String(data.get('taskTitle') || '').trim();
        if (!title) throw new Error('Введите название задания');
        const saved = await api.task('save', {
            ...subject, ...taskFieldParams(data), title, template, internal_problem: 1,
            inline_form: 1, work_type: workType, source_task_id: source?.id || 0, source_work_id: sourceWorkId, bank_task_number: bankTaskNumber ? Number(data.get('bankNumber')) : 0, ...sourceParams,
        });
        createdId = saved.id;
        await onSave(createdId);
    });
    const fields = form.querySelector('[data-task-fields]');
    const trigger = form.querySelector('[data-cmd="template"]');
    let clearFields = () => {};
    form.addEventListener('mc:close', () => { serial++; clearFields(); });
    form.addEventListener('submit', () => {
        fields.querySelectorAll('[data-task-rich]').forEach(area => {
            const editor = window.tinymce?.get(area.id);
            if (editor && !editor.isHidden()) editor.save();
        });
    }, true);
    async function load() {
        clearFields();
        const version = ++serial;
        loaded = false;
        fields.textContent = 'Загрузка…';
        try {
            const result = await api.task('getForm', { ...subject, template, post_id: source?.id || 0, inline_form: 1, source_work_id: sourceWorkId, ...sourceParams });
            if (version !== serial || !form.isConnected) return;
            fields.innerHTML = result.html;
            fields.querySelectorAll('button.button').forEach(b => {
                b.classList.add('prof-btn');
                if (b.classList.contains('button-primary')) b.classList.add('prof-btn-primary');
            });
            TaskFields.init(fields);
            const destroyPickers = mountLegacySelectPickers(fields);
            const editors = [...fields.querySelectorAll('[data-task-rich]')];
            clearFields = () => {
                destroyPickers();
                editors.forEach(area => window.wp?.editor?.remove(area.id));
            };
            for (const area of editors) {
                window.wp?.editor?.initialize(area.id, {
                    tinymce: {
                        height: 240, wpautop: true,
                        toolbar1: 'formatselect bold italic underline | bullist numlist blockquote | link unlink | fs_table fs_code_block fs_formula | undo redo',
                        extended_valid_elements: 'pre[class|id|style],code[class|data-lang],table[class|id|style],figure[class],figcaption',
                        setup: editor => registerBlockButtons(editor),
                    },
                    quicktags: true,
                    mediaButtons: Boolean(window.wp?.media),
                });
            }
            if (!window.wp?.media) fields.querySelectorAll('.js-file-link-select,.js-materials-select,.js-audio-select').forEach(b => {
                b.disabled = true;
                b.title = 'Нет доступа к медиатеке';
            });
            loaded = true;
        } catch (err) {
            if (version === serial) fields.textContent = err.message;
        }
    }
    trigger.onclick = () => {
        if (source || createdId) return;
        openOptionPicker(trigger, options, template, key => {
            template = key;
            trigger.querySelector('.kp-txt').textContent = options.find(o => o.value === key).label;
            load();
        });
    };
    load();
}
