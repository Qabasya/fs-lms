import { esc, toast, closeCtxMenu } from '../utils.js';
import { pickerButtonHtml, openOptionPicker } from '../picker.js';
import { createApi } from '../api.js';

let active = null;
export const scheduledEditorAddress = () => active?.address || '';

export async function openScheduledLessonEditor({ api, config, groupId, courseId, start, onDone }) {
    if (active) return;
    const params = { group_id: groupId, course_id: courseId, scheduled_at: start };
    const previousFocus = document.activeElement;
    const background = [...document.querySelectorAll('.prof-main, #profSidebar')].map(el => [el, el.inert]);
    background.forEach(([el]) => { el.inert = true; });
    const panel = document.createElement('section');
    panel.className = 'mc-schedule-overlay';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-modal', 'true');
    panel.setAttribute('aria-label', 'Новый урок из расписания');
    document.body.append(panel);
    active = { address: window.location.href };
    let builder, assigned, mountCourseBuilder;
    function close() {
        closeCtxMenu();
        builder?.dispose();
        panel.remove();
        background.forEach(([el, inert]) => { el.inert = inert; });
        active = null;
        previousFocus?.focus?.();
        if (assigned) Promise.resolve(onDone(assigned)).catch(err => toast(err.message, 'error'));
    }
    function edit(data) {
        builder = mountCourseBuilder(panel, { ...config, scheduledDraft: { start, close, finish: async (lesson, publish) => {
            assigned ||= await api('finishScheduledDraft', { group_id: groupId, lesson_id: lesson.id, publish_requested: Number(publish) });
            if (publish) {
                try {
                    await createApi(config.course)('updateLesson', { course_id: courseId, lesson_id: lesson.id, title: lesson.title, published: 1 });
                } catch (err) {
                    throw new Error('Урок назначен, но публикация не выполнена. ' + err.message);
                }
            }
            const message = publish ? 'Урок опубликован и назначен группе' : 'Черновик сохранён в курсе и назначен группе';
            close();
            toast(message + (assigned.warnings?.length ? '. ' + assigned.warnings.join('; ') : ''));
        } } }, () => {});
        builder.openScheduled(data);
        panel.querySelector('[data-cmd="scheduleBack"]')?.focus();
    }
    function error(message) {
        panel.innerHTML = '<div class="mc-editor mc-schedule-start"><p>' + esc(message) + '</p><button class="prof-btn" data-close>Закрыть</button></div>';
        panel.querySelector('[data-close]').onclick = close;
        panel.querySelector('[data-close]').focus();
    }
    panel.innerHTML = '<p class="rev-loading">Загрузка…</p>';
    try {
        const [course, editor] = await Promise.all([
            api('getScheduledContext', params),
            import(/* webpackChunkName: "profile-course-builder" */ '../methodist/builder.js'),
        ]);
        mountCourseBuilder = editor.mountCourseBuilder;
        const modules = course.modules.map(m => ({ value: m.id, label: m.title }));
        let selected = modules[0];
        const drafts = (course.scheduled_drafts || []).map(d => '<button type="button" class="prof-btn" data-draft="' + Number(d.id) + '">' + esc(d.title + ' · ' + d.module) + '</button>').join('');
        panel.innerHTML = '<form class="mc-editor mc-schedule-start"><h2>Новый урок</h2><p>' + esc(course.title + ' · ' + start) + '</p>' +
            (drafts ? '<strong>Продолжить черновик</strong><div class="mc-row">' + drafts + '</div><strong>Или создать новый</strong>' : '') +
            '<label class="mc-field">Модуль' + pickerButtonHtml(selected.label, { attrs: 'data-module', ariaLabel: 'Модуль' }) + '</label>' +
            '<label class="mc-field">Название урока<input name="title" required></label><p>Черновик сохраняется отдельно. В курс и расписание он попадёт только после подтверждения; публикация урока — отдельное действие.</p>' +
            '<div class="mc-row"><button type="button" class="prof-btn" data-close>Отмена</button><button type="submit" class="prof-btn prof-btn-primary">Создать черновик</button></div></form>';
        const form = panel.querySelector('form');
        const trigger = form.querySelector('[data-module]');
        form.querySelector('[data-close]').onclick = close;
        form.querySelectorAll('[data-draft]').forEach(button => { button.onclick = async () => {
            if (form.inert) return;
            form.inert = true;
            try {
                const draft = await api('getScheduledDraft', { group_id: groupId, lesson_id: Number(button.dataset.draft) });
                if (draft.start !== start || Number(draft.course.id) !== Number(courseId)) throw new Error('Контекст черновика изменился.');
                edit(draft);
            } catch (err) { toast(err.message, 'error'); form.inert = false; }
        }; });
        trigger.onclick = () => openOptionPicker(trigger, modules, selected.value, value => {
            selected = modules.find(m => m.value === value);
            trigger.querySelector('.kp-txt').textContent = selected.label;
        });
        form.onsubmit = async e => {
            e.preventDefault();
            const title = form.elements.title.value.trim();
            if (!title || form.inert) return;
            form.inert = true;
            try { edit(await api('createScheduledDraft', { ...params, module_id: selected.value, title })); }
            catch (err) { toast(err.message, 'error'); form.inert = false; }
        };
        form.elements.title.focus();
    } catch (err) { error(err.message || 'Редактор недоступен.'); }
}
