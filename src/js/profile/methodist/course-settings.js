import { esc, toast } from '../utils.js';
import { openOptionPicker, pickerButtonHtml } from '../picker.js';
import { confirmPopover } from '../../common/components/popconfirm.js';

export const courseStatuses = [
    { value: 'draft', label: 'Черновик' },
    { value: 'publish', label: 'Опубликован' },
    { value: 'private', label: 'Приватный' },
];

export function courseSettingsPatch(course, { title, status, thumbnailId, paced, audience }) {
    const patch = { course_id: course.id, expected_meta_revision: course.meta_revision };
    if (title !== course.title) patch.title = title;
    if (status !== course.status) patch.status = status;
    if (thumbnailId !== Number(course.thumbnail_id || 0)) patch.thumbnail_id = thumbnailId;
    const old = course.audience_subject_keys || [];
    if (course.can_edit_access && (paced !== course.self_paced_enabled || audience.length !== old.length || audience.some(key => !old.includes(key)))) {
        patch.self_paced_enabled = Number(paced);
        patch.audience_subject_keys = JSON.stringify(audience);
    }
    return patch;
}

export function groupsForCourse(groups, course) {
    const sameSubject = groups.filter(g => g.subject_key === course.subject_key && !g.self_paced_course_id);
    return {
        assigned: sameSubject.filter(g => Number(g.course_id) === Number(course.id)),
        available: sameSubject.filter(g => !Number(g.course_id) && !g.locked),
        locked: sameSubject.filter(g => !Number(g.course_id) && g.locked),
    };
}

/** Assignment is independent from the settings form; it never replaces another course. */
export function mountAssignmentPanel(panel, { course, groups, api, run }) {
    let selected = null;
    function render() {
        const { assigned, available, locked } = groupsForCourse(groups, course);
        if (!available.includes(selected)) selected = null;
        panel.innerHTML = `<h4>Назначение группам</h4>
            <div>${assigned.length ? assigned.map(g => `<div>${esc(g.name)}${g.locked ? ' · КТП опубликован' : ''}</div>`).join('') : 'Курс пока не назначен группам.'}</div>
            ${available.length ? `<div class="mc-row">${pickerButtonHtml(selected?.name || 'Выберите группу', { ariaLabel: 'Группа для назначения', attrs: 'data-cmd="assignmentGroup"' })}
                <button type="button" class="prof-btn" data-cmd="assignGroup" ${selected ? '' : 'disabled'}>Назначить</button></div>` : '<p>Нет свободных групп этого предмета.</p>'}
            ${locked.length ? '<p>Группы с опубликованным КТП недоступны для назначения.</p>' : ''}
            <p>Замена уже назначенного курса выполняется в КТП. Назначение не публикует курс или КТП.</p><div data-assignment-feedback role="status"></div>`;
        const trigger = panel.querySelector('[data-cmd="assignmentGroup"]');
        if (!trigger) return;
        trigger.onclick = () => openOptionPicker(trigger, available.map(g => ({ value: String(g.id), label: g.name })), String(selected?.id || ''), id => {
            selected = available.find(g => String(g.id) === id);
            render();
        });
        const assign = panel.querySelector('[data-cmd="assignGroup"]');
        assign.onclick = async () => {
            const group = selected;
            if (!group || !await confirmPopover(assign, `Назначить курс «${course.title}» группе «${group.name}»?`, 'Назначить') || !panel.isConnected) return;
            run(async () => {
                const result = await api('assignCourse', { group_id: group.id, course_id: course.id, policy: 'append', expected_course_id: 0 });
                group.course_id = course.id;
                selected = null;
                render();
                const warnings = result.warnings || [];
                panel.querySelector('[data-assignment-feedback]').textContent = warnings.length ? warnings.join('; ') : `Добавлено тем: ${result.added}`;
                toast('Курс назначен группе');
            });
        };
    }
    render();
}
