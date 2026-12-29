import { createApi } from '../api.js';
import { esc, toast } from '../utils.js';
import { fieldPickerHtml } from '../picker.js';
import { confirmPopover } from '../../common/components/popconfirm.js';
import { examSubjects, currentSubject, setCurrentSubject, subjectPickerHtml, wireSubjectPicker } from '../exams/exam-common.js';
import { materialPreview } from './material-bank.js';
import { button, field } from './view.js';
import { taskDrawer } from './work.js';

export function renderExamVariants(root, config) {
    const api = createApi(config.variant);
    const copy = createApi(config.variantCopy);
    const work = createApi(config.work);
    const preview = createApi(config.previewApi);
    const task = createApi(config.task);
    let catalog, selected = null, busy = false;

    const run = async action => {
        if (busy) return;
        busy = true;
        try { await action(); }
        catch (error) { toast(error.message || 'Не удалось сохранить изменения', 'error'); }
        finally { busy = false; }
    };
    function drawCatalog() {
        root.innerHTML = `<div class="mc-row">${subjectPickerHtml(examSubjects(), currentSubject(), 'variantSubject')}
            ${button('create', '+ Создать вариант', '', 'prof-btn-primary')}</div>
            <div class="pr-list">${catalog.variants.map(item => `<div class="pr-row"><div class="pr-info"><div class="pr-name">${esc(item.title)}</div>
                <div class="pr-sub">${esc(item.kind_label)} · ${item.count} заданий · ${item.status === 'publish' ? 'Опубликован' : 'Черновик'}</div></div>
                ${button('open', 'Открыть', item.id)}</div>`).join('') || '<p>По этому предмету пока нет вариантов.</p>'}</div>`;
        wireSubjectPicker('variantSubject', examSubjects(), currentSubject(), key => { setCurrentSubject(key); run(loadCatalog); });
    }
    async function loadCatalog() {
        selected = null;
        if (!currentSubject()) { root.textContent = 'Нет предметов с настроенным форматом экзамена.'; return; }
        catalog = await api('list', { subject_key: currentSubject() });
        drawCatalog();
    }
    async function open(id) {
        selected = await api('list', { assessment_id: id });
        drawDetail();
    }
    function drawDetail() {
        const detail = selected;
        const tasks = new Map(detail.tasks.map(t => [Number(t.id), t]));
        root.innerHTML = `<section class="prof-card"><div class="mc-row">${button('back', '← Варианты')}
            <strong>${esc(detail.kind_label)} · ${detail.status === 'publish' ? 'Опубликован' : 'Черновик'}</strong>${button('copy', 'Создать копию')}${detail.preview_url ? `<a class="prof-btn" href="${esc(detail.preview_url)}" target="_blank" rel="noopener">Предпросмотр ↗</a>` : ''}</div>
            ${detail.editable ? `<form data-title-form>${field('title', 'Название', detail.title)}<div class="mc-row"><button class="prof-btn" type="submit">Сохранить</button>
                ${detail.status !== 'publish' ? button('publish', 'Опубликовать', '', 'prof-btn-primary') : ''}</div></form>` : `<h3>${esc(detail.title)}</h3><p>Только чтение. Для изменений создайте копию.</p>`}
            ${detail.completeness ? `<p>${esc(detail.completeness)}</p>` : ''}${detail.publish_error ? `<p class="sc-notice">${esc(detail.publish_error)}</p>` : ''}</section>
            <section class="prof-card"><div class="prof-card-head"><h3>Задания</h3></div>
            <div class="mc-tasks">${detail.slots.map((id, i) => {
                const task = tasks.get(Number(id));
                return `<div class="mc-taskrow"><span>${esc(task?.number || i + 1)}.</span>${task ? button('preview', esc(task.title), id, 'mc-task-title') : '<span>Свободное место</span>'}
                    ${task && detail.editable && !detail.hybrid ? `<input class="mc-points" type="number" min="0" step="0.5" data-points="${id}" value="${Number(task.points)}" aria-label="Баллы за задание ${i+1}">` : (task ? `<span>${Number(task.points)} балл.</span>` : '')}
                    ${detail.editable ? (task ? button('editCopy', 'Изменить копию', i) + button('remove', 'Убрать', i) + button('up', '↑', i, '', 'Переместить выше') + button('down', '↓', i, '', 'Переместить ниже') : button('choose', 'Выбрать задание', i) + button('createTask', 'Создать задание', i)) : ''}</div>`;
            }).join('') || '<p>Добавьте задания из банка.</p>'}</div>
            ${detail.editable && !detail.hybrid ? button('choose', '+ Из банка', detail.slots.length, 'prof-btn-primary') + button('createTask', 'Создать задание', detail.slots.length) : ''}</section><div data-variant-dialog></div>`;
        const titleForm = root.querySelector('[data-title-form]');
        if (titleForm) titleForm.onsubmit = e => { e.preventDefault(); run(() => saveTitle(false)); };
        root.querySelectorAll('[data-points]').forEach(input => input.onchange = () => {
            if (input.reportValidity()) run(() => saveSlots(detail.slots, {[input.dataset.points]: Number(input.value)}));
        });
    }
    async function saveTitle(publish) {
        const title = root.querySelector('[name="title"]').value.trim();
        selected = await api('save', { assessment_id: selected.id, title, publish: publish ? 1 : 0 });
        drawDetail();
    }
    async function saveSlots(slots, changed = {}, beforeRender = null) {
        const title = root.querySelector('[name=title]')?.value.trim();
        if (title && title !== selected.title) {
            selected = await api('save', { assessment_id: selected.id, title });
        }
        const points = { ...Object.fromEntries(selected.tasks.map(t => [t.id, t.points])), ...changed };
        const ids = slots.map(Number).filter(Boolean);
        await api('saveItems', { assessment_id: selected.id, item_ids: ids, slot_ids: slots, task_points: points });
        beforeRender?.();
        await open(selected.id);
    }
    function closeDialog() {
        const box = root.querySelector('[data-variant-dialog]');
        box?.querySelector('form.mc-drawer')?.dispatchEvent(new Event('mc:close'));
        if (box) box.innerHTML = '';
    }
    function drawer(title, html, label, submit) {
        closeDialog();
        const box = root.querySelector('[data-variant-dialog]');
        box.innerHTML = `<div class="mc-overlay"><form class="mc-drawer" role="dialog" aria-label="${esc(title)}"><div class="mc-row"><strong>${esc(title)}</strong>${button('dismiss', '×')}</div><div class="mc-fields">${html}</div><button class="prof-btn prof-btn-primary" type="submit">${esc(label)}</button></form></div>`;
        const form = box.querySelector('form');
        form.onsubmit = e => { e.preventDefault(); run(async () => { await submit(new FormData(form)); if (form.isConnected) closeDialog(); }); };
        return form;
    }
    async function editTask(index, replace) {
        const id = selected.slots[index];
        const source = replace ? await preview('getTask', {task_id: id}) : null;
        const original = selected.tasks.find(t => Number(t.id) === Number(id));
        taskDrawer({ api: { task }, subject: {subject_key: selected.subject_key}, drawer, source, replace,
            options: config.taskTemplates.practice, workType: 'practice', bankTaskNumber: Number(original?.number) || index + 1,
            onSave: async newId => {
                const slots = [...selected.slots]; slots[index] = Number(newId);
                await saveSlots(slots, replace ? {[newId]: original?.points ?? 1} : {}, closeDialog);
            },
        });
    }

    function createForm() {
        root.insertAdjacentHTML('beforeend', `<div class="mc-overlay"><form class="mc-drawer" role="dialog" aria-label="Создать вариант"><div class="mc-row"><strong>Создать вариант</strong>${button('dismiss', '×')}</div>
            <div class="mc-fields">${field('title', 'Название')}${fieldPickerHtml(catalog.formats, catalog.formats[0]?.value || '', 'name="kind" aria-label="Формат"')}</div><button class="prof-btn prof-btn-primary" type="submit">Создать черновик</button></form></div>`);
        const form = root.querySelector('.mc-drawer');
        form.onsubmit = e => { e.preventDefault(); run(async () => {
            const data = new FormData(form);
            selected = await api('save', { subject_key: currentSubject(), title: data.get('title'), kind: form.querySelector('[name=kind]').value });
            drawDetail();
        }); };
    }
    function chooseTask(index) {
        const box = root.querySelector('[data-variant-dialog]');
        box.innerHTML = `<div class="mc-overlay"><div class="mc-drawer" role="dialog" aria-label="Банк заданий"><div class="mc-row"><strong>Банк заданий</strong>${button('dismiss', '×')}</div>
            <form data-search-form>${field('search', 'Поиск по названию')}<button class="prof-btn" type="submit">Найти</button></form><div data-search-results></div></div></div>`;
        const form = box.querySelector('form');
        const results = box.querySelector('[data-search-results]');
        let page = 1;
        async function search(append = false) {
            const rows = await work('getItems', { subject_key: selected.subject_key, scope: 'subject', source: 'subject', search: form.elements.search.value, page });
            if (!results.isConnected) return;
            if (!append) results.innerHTML = '';
            results.querySelector('[data-more]')?.remove();
            results.insertAdjacentHTML('beforeend', rows.filter(item => !selected.slots.includes(Number(item.id))).map(item => `<div class="mc-row"><span>${esc(item.title)}</span>${button('pick', 'Выбрать', item.id)}</div>`).join('') || (append ? '' : '<p>Нет доступных заданий.</p>'));
            if (rows.length >= 50) results.insertAdjacentHTML('beforeend', '<button class="prof-btn" data-more>Ещё</button>');
            results.querySelector('[data-more]')?.addEventListener('click', () => { page++; run(() => search(true)); });
        }
        form.onsubmit = e => { e.preventDefault(); page = 1; run(() => search()); };
        results.onclick = e => {
            const btn = e.target.closest('[data-cmd="pick"]');
            if (!btn) return;
            const slots = [...selected.slots]; slots[index] = Number(btn.dataset.value);
            run(() => saveSlots(slots));
        };
        // The drawer can be opened from the outer run, so initial loading is its own read.
        search().catch(error => { results.textContent = error.message; });
    }
    root.onclick = e => {
        const btn = e.target.closest('[data-cmd]');
        if (!btn) return;
        const value = Number(btn.dataset.value);
        const cmd = btn.dataset.cmd;
        if (cmd === 'dismiss') { if (btn.closest('[data-variant-dialog]')) closeDialog(); else btn.closest('.mc-overlay')?.remove(); return; }
        if (cmd === 'editCopy' || cmd === 'createTask') { run(() => editTask(value, cmd === 'editCopy')); return; }
        if (cmd === 'choose') { chooseTask(value); return; }
        if (cmd === 'create') { createForm(); return; }
        if (cmd === 'open') { run(() => open(value)); return; }
        if (cmd === 'back') { run(loadCatalog); return; }
        if (cmd === 'copy') { run(async () => { const result = await copy('clone', { assessment_id: selected.id }); await open(result.id); }); return; }
        if (cmd === 'publish') { run(async () => { if (await confirmPopover(btn, 'Опубликовать вариант?', 'Опубликовать')) await saveTitle(true); }); return; }
        if (cmd === 'preview') { run(async () => {
            const data = await preview('getTask', {task_id: value});
            root.querySelector('[data-variant-dialog]').innerHTML = `<div class="mc-overlay"><div class="mc-drawer" role="dialog" aria-label="Предпросмотр задания"><div class="mc-row"><strong>${esc(data.title)}</strong>${button('dismiss', '×')}</div><div class="mc-fields">${materialPreview(data, 'task')}</div></div></div>`;
        }); return; }
        if (['remove', 'up', 'down'].includes(cmd)) {
            const slots = [...selected.slots];
            if (cmd === 'remove') selected.hybrid ? slots[value] = 0 : slots.splice(value, 1);
            else {
                const next = value + (cmd === 'up' ? -1 : 1);
                if (next < 0 || next >= slots.length) return;
                [slots[next], slots[value]] = [slots[value], slots[next]];
            }
            run(() => saveSlots(slots));
        }
    };
    run(loadCatalog);
}
