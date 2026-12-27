import { esc } from '../utils.js';
import { openOptionPicker, pickerButtonHtml } from '../picker.js';
import { lessonPreviewHtml } from './lesson-bank.js';
import { icoEye } from '../../common/icons.js';

const statuses = [
    { value: '', label: 'Все статусы' }, { value: 'publish', label: 'Опубликован' },
    { value: 'draft', label: 'Черновик' }, { value: 'private', label: 'Приватный' },
];

export function lessonLibraryRow(row, courseIds) {
    const id = Number(row.id);
    const readiness = row.ready ? 'Готов' : 'Не готов';
    const usage = (row.courses || []).map(c => courseIds.has(Number(c.id))
        ? '<button type="button" class="prof-btn" data-library-course="' + Number(c.id) + '" data-library-lesson="' + id + '">' + esc(c.title) + '</button>'
        : '<span>' + esc(c.title) + '</span>').join('');
    return '<div class="mc-library-item"><div class="mc-library-row">' +
        '<div class="mc-bank-title"><strong>' + esc(row.title) + '</strong><small>' + esc(statuses.find(s => s.value === row.status)?.label || row.status) + ' · Шагов: ' + Number(row.steps_count) + '</small></div>' +
        '<span tabindex="0" class="mc-readiness ' + (row.ready ? 'mc-ready' : '') + '" data-tooltip="' + esc(row.readiness_error || 'Все обязательные шаги заполнены') + '">' + readiness + '</span>' +
        '<div class="mc-library-usage">' + (usage || '<span>Не входит в курс</span>') + '</div>' +
        '<button type="button" class="prof-btn" data-library-preview="' + id + '" aria-expanded="false" aria-label="Предпросмотр урока" data-tooltip="Предпросмотр урока">' + icoEye(16) + '</button></div>' +
        '<div class="mc-import-preview" hidden></div></div>';
}

/** Read-only lesson catalog, with links back into the existing authoring screen. */
export function mountLessonLibrary(root, { api, subjects, courses, state, onOpen }) {
    const options = subjects.map(s => ({ value: s.key, label: s.name }));
    const courseIds = new Set(courses.map(c => Number(c.id)));
    if (!options.length) { root.innerHTML = '<div class="mc-library mc-editor">Нет активных предметов.</div>'; return () => {}; }
    if (!options.some(o => o.value === state.subject)) state.subject = options[0].value;
    root.innerHTML = '<section class="mc-library mc-editor"><header class="mc-row"><h2>Библиотека уроков</h2></header>' +
        '<div class="mc-library-filters">' +
        pickerButtonHtml(options.find(o => o.value === state.subject).label, { ariaLabel: 'Предмет', attrs: 'data-library-subject' }) +
        pickerButtonHtml(statuses.find(o => o.value === state.status)?.label || statuses[0].label, { ariaLabel: 'Статус урока', attrs: 'data-library-status' }) +
        '<label class="mc-field"><input type="search" aria-label="Поиск уроков" placeholder="Поиск по названию" data-library-search value="' + esc(state.search) + '"></label></div>' +
        '<div data-library-results aria-live="polite"></div><div class="mc-row mc-library-pagination"><button type="button" class="prof-btn" data-library-prev>Назад</button><span data-library-page></span><button type="button" class="prof-btn" data-library-next>Далее</button></div></section>';
    const el = root.querySelector('.mc-library');
    const results = el.querySelector('[data-library-results]');
    const prev = el.querySelector('[data-library-prev]');
    const next = el.querySelector('[data-library-next]');
    const pageLabel = el.querySelector('[data-library-page]');
    let serial = 0, timer, disposed = false;
    async function load() {
        const version = ++serial;
        prev.disabled = next.disabled = true;
        results.textContent = 'Загрузка…';
        pageLabel.textContent = 'Страница ' + state.page;
        try {
            const data = await api.course('getLessonList', { subject_key: state.subject, status: state.status, search: state.search, page: state.page });
            if (disposed || version !== serial || !el.isConnected) return;
            results.innerHTML = data.rows.map(row => lessonLibraryRow(row, courseIds)).join('') || '<p>Уроки не найдены.</p>';
            prev.disabled = state.page <= 1;
            next.disabled = !data.has_more;
        } catch (error) {
            if (disposed || version !== serial) return;
            results.textContent = error.message || 'Не удалось загрузить уроки.';
            results.insertAdjacentHTML('beforeend', ' <button type="button" class="prof-btn" data-library-retry>Повторить</button>');
        }
    }
    function reset() { state.page = 1; clearTimeout(timer); serial++; load(); }
    const picker = (selector, choices, key) => {
        const trigger = el.querySelector(selector);
        trigger.onclick = () => openOptionPicker(trigger, choices, state[key], value => {
            state[key] = value;
            trigger.querySelector('.kp-txt').textContent = choices.find(o => o.value === value).label;
            reset();
        });
    };
    picker('[data-library-subject]', options, 'subject');
    picker('[data-library-status]', statuses, 'status');
    el.querySelector('[data-library-search]').oninput = e => {
        state.search = e.target.value; state.page = 1;
        serial++; clearTimeout(timer);
        prev.disabled = next.disabled = true;
        results.textContent = 'Поиск…';
        timer = setTimeout(load, 250);
    };
    prev.onclick = () => { if (state.page > 1) { state.page--; load(); } };
    next.onclick = () => { state.page++; load(); };
    results.onclick = async e => {
        const link = e.target.closest('[data-library-course]');
        if (link) { await onOpen(Number(link.dataset.libraryCourse), Number(link.dataset.libraryLesson)); return; }
        if (e.target.closest('[data-library-retry]')) { load(); return; }
        const trigger = e.target.closest('[data-library-preview]');
        if (!trigger) return;
        const box = trigger.closest('.mc-library-item').querySelector('.mc-import-preview');
        box.hidden = !box.hidden;
        trigger.setAttribute('aria-expanded', String(!box.hidden));
        if (box.hidden || box.dataset.loaded || box.dataset.loading) return;
        box.dataset.loading = '1';
        box.textContent = 'Загрузка…';
        try {
            const lesson = await api.course('lessonPreview', { lesson_id: Number(trigger.dataset.libraryPreview) });
            if (!disposed && box.isConnected) { box.innerHTML = lessonPreviewHtml(lesson); box.dataset.loaded = '1'; }
        } catch (error) { if (box.isConnected) box.textContent = error.message; }
        finally { delete box.dataset.loading; }
    };
    load();
    return () => { disposed = true; serial++; clearTimeout(timer); };
}
