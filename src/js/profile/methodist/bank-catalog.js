import { esc } from '../utils.js';
import { openOptionPicker, pickerButtonHtml } from '../picker.js';
import { manageTable } from '../manage/table.js';
import { icoEye } from '../../common/icons.js';
import { lessonPreviewHtml } from './lesson-bank.js';
import { materialPreview } from './material-bank.js';

const statuses = [{ value: '', label: 'Все статусы' }, { value: 'publish', label: 'Опубликован' }, { value: 'draft', label: 'Черновик' }, { value: 'private', label: 'Приватный' }];
const filterLabels = { course: 'Все курсы', lesson: 'Все уроки', work: 'Все работы', type: 'Все типы' };

export function bankFilterOptions(key, options, selected) {
    const values = [{ value: '', label: filterLabels[key] }, ...options.map(o => ({ value: String(o.id), label: o.title }))];
    // An old selection may become invisible after a permission change or search.
    // Preserve its ID until cleared, but never restore a title from old responses.
    if (selected && !values.some(o => o.value === selected)) values.push({ value: selected, label: 'Выбранный фильтр (нет совпадений)' });
    return values;
}

export function resetBankFilters(state) {
    Object.assign(state, { subject: '__all__', status: '', search: '', course: '', lesson: '', work: '', type: '', page: 1 });
}

export function bankBreadcrumb(path, kind) {
    return [path.course_title, path.module_title, kind !== 'lesson' && path.lesson_title, kind === 'task' && path.work_title].filter(Boolean).join(' → ');
}

export function bankOriginRef(row, path) {
    return row.kind === 'lesson' ? 0 : Number(row.kind === 'task' ? path.work_id || row.id : row.id);
}

export function bankOrigins(row, linkable = null) {
    const groups = new Map();
    for (const path of row.origins || []) {
        const key = Number(path.course_id || 0);
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(path);
    }
    if (!groups.size) return '<span>Не входит в доступные курсы</span>';
    return '<div class="mc-library-usage">' + [...groups].map(([id, paths]) => {
        const tip = paths.map(path => bankBreadcrumb(path, row.kind)).filter(Boolean).join('\n');
        const label = id ? paths[0].course_title : 'Не входит в доступные курсы';
        const path = paths[0];
        return id && (!linkable || linkable.has(id)) ? `<button type="button" class="prof-btn" data-bank-course="${id}" data-bank-path="${Number(row.id)}" data-tooltip-multiline data-tooltip="${esc(tip)}"${paths.length > 1 ? ' aria-haspopup="dialog"' : ''}>${esc(label)}${paths.length > 1 ? ` (${paths.length})` : ''}</button>` : `<span tabindex="0" data-tooltip-multiline data-tooltip="${esc(tip || bankBreadcrumb(path, row.kind))}">${esc(label)}</span>`;
    }).join('') + '</div>';
}

export function mountMethodistBank(root, { api, subjects, courses, view, states, drawer, onOpen }) {
    const subjectOptions = [{ value: '__all__', label: 'Все предметы' }, ...subjects.map(s => ({ value: s.key, label: s.name }))];
    const subjectNames = new Map(subjectOptions.map(s => [s.value, s.label]));
    const linkable = new Set(courses.map(c => Number(c.id)));
    let kind = view === 'lessons' ? 'lesson' : states.activeKind || 'work', serial = 0, timer, request, previewRequest, disposed = false, rows = [];
    const state = () => states[kind];
    let choices = {};
    const title = () => kind === 'lesson' ? 'Банк уроков' : kind === 'work' ? 'Банк работ' : 'Банк заданий';
    const filterKeys = () => kind === 'lesson' ? ['course'] : kind === 'work' ? ['course', 'lesson', 'type'] : ['course', 'lesson', 'work', 'type'];
    const pick = (key, options, fallback) => pickerButtonHtml(options.find(o => o.value === state()[key])?.label || (state()[key] ? 'Выбранный фильтр' : fallback), { ariaLabel: fallback, attrs: `data-bank-filter="${key}"` });
    function render() {
        clearTimeout(timer);
        request?.abort();
        if (!subjects.length) { root.innerHTML = '<p>Нет активных предметов.</p>'; return; }
        if (!subjectNames.has(state().subject)) state().subject = subjectOptions[0].value;
        root.innerHTML = `<section class="mc-library mc-editor fs-manage">
            ${view === 'works' ? `<div class="mc-row"><button type="button" class="prof-btn ${kind === 'work' ? 'prof-btn-primary' : ''}" data-bank-kind="work" aria-pressed="${kind === 'work'}">Работы</button><button type="button" class="prof-btn ${kind === 'task' ? 'prof-btn-primary' : ''}" data-bank-kind="task" aria-pressed="${kind === 'task'}">Задания</button></div>` : ''}
            <div class="mc-library-filters">${pick('subject', subjectOptions, 'Предмет')}${pick('status', statuses, 'Статус')}
            <div data-origin-filters></div><label class="mc-field"><input type="search" aria-label="Поиск по названию" placeholder="Поиск по названию" data-bank-search value="${esc(state().search)}"></label><button type="button" class="prof-btn" data-bank-reset>Сбросить</button></div>
            <div data-bank-results aria-live="polite"></div><div class="mc-row mc-library-pagination"><button type="button" class="prof-btn" data-bank-prev>Назад</button><span data-bank-page></span><button type="button" class="prof-btn" data-bank-next>Далее</button></div></section>`;
        const el = root.querySelector('.mc-library');
        el.onclick = async event => {
            if (disposed || !el.isConnected) return;
            const tab = event.target.closest('[data-bank-kind]');
            if (tab && tab.dataset.bankKind !== kind) { kind = states.activeKind = tab.dataset.bankKind; serial++; clearTimeout(timer); choices = {}; render(); return; }
            if (event.target.closest('[data-bank-reset]')) { resetBankFilters(state()); choices = {}; render(); return; }
            const trigger = event.target.closest('[data-bank-filter]');
            if (trigger) {
                const key = trigger.dataset.bankFilter;
                const options = key === 'subject' ? subjectOptions : key === 'status' ? statuses : choices[key];
                if (!options) return;
                const openedVersion = serial;
                openOptionPicker(trigger, options, state()[key] || '', value => {
                    if (disposed || !el.isConnected || openedVersion !== serial) return;
                    state()[key] = value;
                    if (key === 'subject') Object.assign(state(), { course: '', lesson: '', work: '', type: '' });
                    if (key === 'course') Object.assign(state(), { lesson: '', work: '' });
                    if (key === 'lesson') state().work = '';
                    state().page = 1; choices = {}; render();
                });
                return;
            }
            const link = event.target.closest('[data-bank-course]');
            if (link) {
                const row = rows.find(row => Number(row.id) === Number(link.dataset.bankPath));
                const paths = row?.origins.filter(path => Number(path.course_id) === Number(link.dataset.bankCourse)) || [];
                const openedVersion = serial;
                const go = path => {
                    if (disposed || !el.isConnected || openedVersion !== serial || !path) return;
                    return onOpen(Number(path.course_id), Number(path.lesson_id || 0), bankOriginRef(row, path), path.module_id || '');
                };
                if (paths.length === 1) await go(paths[0]);
                else if (paths.length) {
                    const form = drawer('Выберите место использования', paths.map((path, i) => `<button type="button" class="prof-btn" data-bank-origin="${i}">${esc(bankBreadcrumb(path, row.kind))}</button>`).join(''));
                    form.querySelectorAll('[data-bank-origin]').forEach(button => button.onclick = () => go(paths[Number(button.dataset.bankOrigin)]));
                }
                return;
            }
            if (event.target.closest('[data-bank-retry]')) { load(); return; }
            if (event.target.closest('[data-bank-prev]')) { if (state().page > 1) { state().page--; load(); } return; }
            if (event.target.closest('[data-bank-next]')) { state().page++; load(); return; }
            const preview = event.target.closest('[data-bank-preview]');
            if (!preview) return;
            const row = rows.find(row => Number(row.id) === Number(preview.dataset.bankPreview));
            if (!row) return;
            const form = drawer(row.title, '<div data-bank-preview-body>Загрузка…</div>');
            const box = form.querySelector('[data-bank-preview-body]');
            let activePreview;
            form.addEventListener('mc:close', () => {
                activePreview?.abort();
                if (previewRequest === activePreview) previewRequest = undefined;
                activePreview = undefined;
            }, { once: true });
            async function loadPreview() {
                if (disposed || !box.isConnected || activePreview) return;
                const controller = new AbortController();
                previewRequest = activePreview = controller;
                const options = { signal: controller.signal };
                const timeout = setTimeout(() => controller.abort(), 45000);
                box.textContent = 'Загрузка…';
                try {
                    const data = await (row.kind === 'lesson' ? api.course('lessonPreview', { lesson_id: row.id }, options)
                        : row.kind === 'task' ? api.previewApi('getTask', { task_id: row.id }, options)
                            : api.previewApi('getRef', { ref_id: row.id, ref_type: row.kind }, options));
                    if (controller.signal.aborted) throw new Error('Сервер долго не отвечает.');
                    if (!disposed && box.isConnected) box.innerHTML = row.kind === 'lesson' ? lessonPreviewHtml(data) : materialPreview(data, row.kind);
                } catch (error) {
                    if (!disposed && box.isConnected) {
                        box.textContent = controller.signal.aborted ? 'Сервер долго не отвечает.' : error.message || 'Не удалось загрузить материал.';
                        box.insertAdjacentHTML('beforeend', ' <button type="button" class="prof-btn" data-bank-preview-retry>Повторить</button>');
                        box.querySelector('[data-bank-preview-retry]').onclick = loadPreview;
                    }
                } finally {
                    clearTimeout(timeout);
                    if (previewRequest === controller) previewRequest = undefined;
                    if (activePreview === controller) activePreview = undefined;
                }
            }
            await loadPreview();
        };
        el.querySelector('[data-bank-search]').oninput = event => {
            state().search = event.target.value; state().page = 1; serial++; clearTimeout(timer);
            request?.abort();
            rows = [];
            el.querySelector('[data-bank-results]').textContent = 'Загрузка…';
            el.querySelector('[data-bank-page]').textContent = '';
            el.querySelector('[data-bank-prev]').disabled = el.querySelector('[data-bank-next]').disabled = true;
            timer = setTimeout(load, 250);
        };
        load();
    }
    async function load() {
        const version = ++serial, el = root.querySelector('.mc-library');
        if (disposed || !el) return;
        request?.abort();
        const controller = new AbortController();
        request = controller;
        const results = el.querySelector('[data-bank-results]'), prev = el.querySelector('[data-bank-prev]'), next = el.querySelector('[data-bank-next]');
        prev.disabled = next.disabled = true;
        results.textContent = 'Загрузка…';
        const s = state();
        rows = [];
        choices = Object.fromEntries(filterKeys().map(key => [key, bankFilterOptions(key, [], s[key])]));
        el.querySelector('[data-origin-filters]').innerHTML = filterKeys().map(key => pick(key, choices[key], filterLabels[key])).join('');
        el.querySelector('[data-bank-page]').textContent = '';
        try {
            const data = await api.course('getLessonList', { kind, subject_key: s.subject, status: s.status, search: s.search, page: s.page, course_id: s.course, lesson_id: s.lesson, work_id: s.work, material_type: s.type || '' }, { signal: controller.signal });
            if (disposed || version !== serial || !el.isConnected) return;
            rows = data.rows;
            for (const key of filterKeys()) {
                choices[key] = bankFilterOptions(key, data.filters[key] || [], s[key]);
            }
            el.querySelector('[data-origin-filters]').innerHTML = filterKeys().map(key => pick(key, choices[key], filterLabels[key])).join('');
            results.innerHTML = manageTable({ label: title(), rows, empty: 'Материалы не найдены.', columns: [
                { label: 'Название', key: 'title', rowHeader: true },
                { label: 'Предмет', render: row => esc(subjectNames.get(row.subject_key) || row.subject_key || 'Общий банк') },
                { label: 'Курс', render: row => bankOrigins(row, linkable) },
                ...(kind !== 'lesson' ? [{ label: 'Тип', render: row => esc(row.type_label || '') }] : []),
                ...(kind === 'lesson' ? [{ label: 'Готовность', render: row => `<span tabindex="0" class="mc-readiness${row.ready ? ' mc-ready' : ''}" data-tooltip="${esc(row.readiness_error || 'Все обязательные шаги заполнены')}">${row.ready ? 'Готов' : 'Не готов'}</span>` }] : []),
                { label: 'Статус', render: row => esc(statuses.find(s => s.value === row.status)?.label || row.status) },
                { label: 'Действия', actions: true, render: row => `<button type="button" class="prof-btn" data-bank-preview="${Number(row.id)}" aria-label="Предпросмотр" data-tooltip="Предпросмотр">${icoEye(16)}</button>` },
            ] });
            el.querySelector('[data-bank-page]').textContent = `Страница ${s.page} · Всего: ${data.total}`;
            prev.disabled = s.page <= 1; next.disabled = !data.has_more;
        } catch (error) {
            if (disposed || version !== serial || !el.isConnected) return;
            results.textContent = error.message || 'Не удалось загрузить банк.';
            results.insertAdjacentHTML('beforeend', ' <button type="button" class="prof-btn" data-bank-retry>Повторить</button>');
        } finally {
            if (request === controller) request = undefined;
        }
    }
    render();
    return () => { disposed = true; serial++; clearTimeout(timer); request?.abort(); previewRequest?.abort(); };
}
