import { esc } from '../utils.js';
import { openOptionPicker, pickerButtonHtml } from '../picker.js';
import { button, field, types } from './view.js';
import { icoEye, icoX } from '../../common/icons.js';

export function lessonPreviewHtml(lesson) {
    const steps = lesson.steps || [];
    return `<small>${lesson.published ? 'Опубликован' : 'Черновик'} · Шагов: ${steps.length}</small>` +
        (steps.length ? `<ol>${steps.map(step => {
            const type = types[step.work_type || step.type]?.[0] || 'Шаг';
            const excerpt = step.excerpt || '';
            return `<li><strong>${esc(type)}${step.title && step.title !== type ? ': ' + esc(step.title) : ''}</strong>${excerpt ? `<div>${esc(excerpt.slice(0, 240))}${excerpt.length > 240 ? '…' : ''}</div>` : ''}</li>`;
        }).join('')}</ol>` : '<p>В уроке пока нет шагов.</p>');
}

/** Импортирует копии в один модуль. Выбор сохраняется при смене предмета и поиске. */
export function lessonBank({ api, course, module, subjects, drawer, onImported }) {
    const options = subjects.map(s => ({ value: s.key, label: s.name }));
    let subject = options.find(s => s.value === course.subject_key) || options[0];
    if (!subject) throw new Error('Нет доступных предметов');
    const selected = new Map();
    let confirmed = '', serial = 0, timer;
    const form = drawer(`Импорт в модуль «${module.title}»`,
        pickerButtonHtml(subject.label, { ariaLabel: 'Предмет источника', attrs: 'data-cmd="sourceSubject"' })
        + field('search', 'Поиск уроков')
        + '<p>Уроки, работы и контрольные будут скопированы в конец модуля как черновики. Задания в работах останутся ссылками; при изменении можно создать свою копию.</p>'
        + '<div class="mc-import-selection" data-selection></div><div data-duplicates role="alert" hidden></div><div data-results></div>',
        'Импортировать', async () => {
            const ids = [...selected.keys()];
            if (!ids.length) throw new Error('Выберите уроки для импорта');
            const key = ids.join(',');
            const result = await api.course('importLessons', {
                course_id: course.id, module_id: module.id, lesson_ids: ids, force: Number(confirmed === key), expected_structure_revision: course.structure_revision,
            });
            if (result.status === 'duplicates') {
                confirmed = key;
                warning.hidden = false;
                warning.textContent = `Уже импортировались: ${result.duplicates.map(d => d.title).join(', ')}. Повторный импорт создаст новые копии.`;
                submit.textContent = 'Импортировать повторно';
                return false;
            }
            if (result.status !== 'imported' || !result.nodes?.length) throw new Error('Не удалось импортировать уроки');
            await onImported(result, ids.length);
        });
    const trigger = form.querySelector('[data-cmd="sourceSubject"]');
    const summary = form.querySelector('[data-selection]');
    const warning = form.querySelector('[data-duplicates]');
    const submit = form.querySelector('button[type="submit"]');
    const results = form.querySelector('[data-results]');

    function refreshSelection() {
        confirmed = '';
        warning.hidden = true;
        submit.disabled = selected.size === 0;
        submit.textContent = selected.size ? `Импортировать (${selected.size})` : 'Импортировать';
        summary.innerHTML = selected.size ? `<strong>Выбрано: ${selected.size}</strong><div class="mc-import-chips">${[...selected].map(([id, item]) =>
            button('removeSelected', `${esc(item.title)} ${icoX(12)}`, id, '', `Снять выбор: ${item.title} (${item.subject})`)).join('')}</div>` : '';
        results.querySelectorAll('input[data-lesson-id]').forEach(input => { input.checked = selected.has(Number(input.dataset.lessonId)); });
    }

    function search() {
        clearTimeout(timer);
        const version = ++serial;
        const source = subject;
        const searchText = form.elements.search.value;
        results.textContent = 'Загрузка…';
        timer = setTimeout(async () => {
            try {
                const rows = await api.lesson('getCandidates', { subject_key: source.value, kind: 'lesson', source: 'subject', search: searchText });
                if (!form.isConnected || serial !== version) return;
                results.innerHTML = rows.map(r => `<div class="mc-import-result"><div class="mc-import-row"><label><input type="checkbox" data-lesson-id="${Number(r.id)}" ${selected.has(Number(r.id)) ? 'checked' : ''}><span>${esc(r.title)}</span></label>${button('previewLesson', icoEye(), r.id, '', 'Посмотреть содержание урока')}</div><div class="mc-import-preview" hidden></div></div>`).join('') || 'Ничего не найдено';
                results.onchange = e => {
                    const input = e.target.closest('input[data-lesson-id]');
                    if (!input) return;
                    const id = Number(input.dataset.lessonId);
                    const row = rows.find(r => Number(r.id) === id);
                    if (!row) return;
                    if (input.checked) selected.set(id, { title: row.title, subject: source.label });
                    else selected.delete(id);
                    refreshSelection();
                };
            } catch (err) {
                if (form.isConnected && serial === version) results.textContent = err.message;
            }
        }, 200);
    }
    summary.onclick = e => {
        const remove = e.target.closest('[data-cmd="removeSelected"]');
        if (remove) {
            selected.delete(Number(remove.dataset.value));
            refreshSelection();
        }
    };
    results.onclick = async e => {
        const trigger = e.target.closest('[data-cmd="previewLesson"]');
        if (!trigger) return;
        const box = trigger.closest('.mc-import-result').querySelector('.mc-import-preview');
        const show = box.hidden;
        box.hidden = !show;
        trigger.setAttribute('aria-expanded', String(show));
        if (!show || box.dataset.loaded || box.dataset.loading) return;
        box.dataset.loading = '1';
        box.textContent = 'Загрузка…';
        try {
            const lesson = await api.course('lessonPreview', { lesson_id: Number(trigger.dataset.value) });
            if (!box.isConnected) return;
            box.innerHTML = lessonPreviewHtml(lesson);
            box.dataset.loaded = '1';
        } catch (err) {
            if (box.isConnected) box.textContent = err.message;
        } finally {
            delete box.dataset.loading;
        }
    };
    trigger.onclick = () => openOptionPicker(trigger, options, subject.value, key => {
        subject = options.find(s => s.value === key);
        trigger.querySelector('.kp-txt').textContent = subject.label;
        search();
    });
    form.elements.search.oninput = search;
    form.addEventListener('mc:close', () => { serial++; clearTimeout(timer); });
    refreshSelection();
    search();
}
