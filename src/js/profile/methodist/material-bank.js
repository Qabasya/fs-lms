import { esc } from '../utils.js';
import { openOptionPicker, pickerButtonHtml } from '../picker.js';
import { icoEye } from '../../common/icons.js';
import { buildRefTaskBody } from '../../common/task-preview.js';
import { button, field } from './view.js';

export function materialPreview(data, kind) {
    const task = t => buildRefTaskBody(t) + (t.solution_html ? `<h4>Решение</h4>${t.solution_html}` : '')
        + (t.hint_html ? `<h4>Подсказка</h4>${t.hint_html}` : '');
    if (kind === 'task') return task(data);
    const tasks = data.tasks || [];
    return (kind === 'assessment' && data.preview_url ? `<a class="prof-btn" href="${esc(data.preview_url)}" target="_blank" rel="noopener">Предпросмотр ↗</a>` : '') + `<strong>Заданий: ${tasks.length}</strong>` + tasks.map((t, i) =>
        `<details><summary>${i + 1}. ${esc(t.title)}${t.points == null ? '' : ` · ${Number(t.points)} балл(ов)`}</summary>${task(t)}</details>`).join('');
}

/** Read-only bank with explicit selection and lazy preview; never edits a source. */
export function materialBank({ api, course, subjects, step, kind, drawer, run, choose }) {
    const task = kind === 'task', work = kind === 'work', paginated = task || work;
    const subjectOptions = subjects.map(s => ({ value: s.key, label: s.name }));
    const sourceOptions = [
        { value: 'subject', label: 'Предмет и его банк' },
        { value: 'public', label: 'Публичные задания' },
        { value: 'all', label: 'Предмет и весь банк' },
    ];
    let subject = subjectOptions.find(s => s.value === course.subject_key) || subjectOptions[0];
    let source = sourceOptions[0], page = 1, serial = 0, timer, rows = [];
    if (!subject) throw new Error('Нет доступных предметов');
    const form = drawer(task ? 'Банк заданий' : work ? 'Банк работ' : 'Банк контрольных',
        (paginated ? pickerButtonHtml(subject.label, { ariaLabel: 'Предмет источника', attrs: 'data-cmd="bankSubject"' }) : '')
        + (task ? pickerButtonHtml(source.label, { ariaLabel: 'Источник заданий', attrs: 'data-cmd="bankSource"' }) : '')
        + field('search', 'Поиск')
        + `<p>${task ? 'Выбранное задание будет скопировано в редактор.' : work ? 'Будут созданы независимые копии работы и её заданий.' : 'Будут созданы независимые копии контрольной и её заданий.'}</p>`
        + '<div data-results></div><div data-bank-status role="status"></div>'
        + '<div data-bank-more hidden></div>');
    const results = form.querySelector('[data-results]');
    const status = form.querySelector('[data-bank-status]');
    const more = form.querySelector('[data-bank-more]');
    const preview = new Map();
    function bindPicker(cmd, options, current, set) {
        const trigger = form.querySelector(`[data-cmd="${cmd}"]`);
        if (!trigger) return;
        trigger.onclick = () => openOptionPicker(trigger, options, current().value, key => {
            const option = options.find(o => o.value === key);
            set(option);
            trigger.querySelector('.kp-txt').textContent = option.label;
            reset();
        });
    }
    bindPicker('bankSubject', subjectOptions, () => subject, value => { subject = value; });
    bindPicker('bankSource', sourceOptions, () => source, value => { source = value; });
    async function load(version) {
        status.textContent = 'Загрузка…';
        more.hidden = true;
        const args = { subject_key: paginated ? subject.value : course.subject_key, target_subject: course.subject_key,
            search: form.elements.search.value, scope: 'subject', work_type: step.work_type, source: source.value, page };
        try {
            const batch = await (task ? api.work('getItems', args) : work ? api.lesson('getWorks', args)
                : api.lesson('getCandidates', { ...args, kind }));
            if (!form.isConnected || version !== serial) return;
            const seen = new Set(rows.map(r => Number(r.id)));
            const incoming = batch.filter(r => !seen.has(Number(r.id)));
            incoming.forEach(r => {
                const i = rows.length;
                rows.push({ ...r, source_subject_key: args.subject_key, source_scope: args.source });
                results.insertAdjacentHTML('beforeend', `<div class="mc-import-result"><div class="mc-import-row"><span class="mc-bank-title">${esc(r.title)}</span>`
                    + button('bankPreview', icoEye(), i, '', 'Предпросмотр')
                    + button('bankChoose', 'Копировать', i)
                    + '</div><div class="mc-import-preview" hidden></div></div>');
            });
            status.textContent = rows.length ? '' : 'Ничего не найдено';
            more.hidden = !paginated || batch.length < 50;
            more.innerHTML = button('bankMore', 'Загрузить ещё');
        } catch (err) {
            if (form.isConnected && version === serial) {
                status.textContent = err.message || 'Ошибка загрузки';
                more.hidden = false;
                more.innerHTML = button('bankRetry', 'Повторить');
            }
        }
    }
    function reset() {
        clearTimeout(timer);
        const version = ++serial;
        rows = []; page = 1; preview.clear(); results.innerHTML = ''; more.hidden = true;
        status.textContent = 'Загрузка…';
        timer = setTimeout(() => load(version), 200);
    }
    more.onclick = e => {
        const cmd = e.target.closest('button')?.dataset.cmd;
        if (!cmd || more.hidden) return;
        if (cmd === 'bankMore') page++;
        load(serial);
    };
    results.onclick = async e => {
        const b = e.target.closest('button[data-cmd]');
        if (!b) return;
        const item = rows[Number(b.dataset.value)];
        if (!item) return;
        const version = serial;
        if (b.dataset.cmd === 'bankChoose') {
            run(async () => {
                if (version !== serial || !form.isConnected) return;
                await choose(item);
                form.mcClose?.();
            });
            return;
        }
        if (b.dataset.cmd !== 'bankPreview') return;
        const box = b.closest('.mc-import-result').querySelector('.mc-import-preview');
        box.hidden = !box.hidden;
        b.setAttribute('aria-expanded', String(!box.hidden));
        if (box.hidden || box.dataset.loading) return;
        box.dataset.loading = '1';
        box.textContent = 'Загрузка…';
        try {
            if (!preview.has(item.id)) {
                const data = await (task ? api.previewApi('getTask', { task_id: item.id })
                    : api.previewApi('getRef', { ref_id: item.id, ref_type: kind }));
                if (version !== serial || !box.isConnected) return;
                preview.set(item.id, materialPreview(data, kind));
            }
            box.innerHTML = preview.get(item.id);
        } catch (err) { if (box.isConnected) box.textContent = err.message || 'Ошибка предпросмотра'; }
        finally { delete box.dataset.loading; }
    };
    form.elements.search.oninput = reset;
    form.addEventListener('mc:close', () => { serial++; clearTimeout(timer); });
    reset();
}
