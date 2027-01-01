import { esc, fmtDate, fmtDateTime, fmtDuration, toast, openGradePopDrawer, closeGradePop } from './utils.js';
import { createApi } from './api.js';
import { openOptionPicker, pickerButtonHtml } from './picker.js';
import { icoChevronLeft, icoChevronRight, icoX } from '../common/icons.js';
import { badgeHtml, workMarkHtml, workMarkText, workCardHtml, workStatusText } from './work-card.js';
import { buildRefTaskBody } from '../common/task-preview.js';
import { renderTask } from './task-render.js';
import { wireSubmissionTaskGrading, wireTaskCredit } from './work-review.js';
import { initCodeBlocks } from '../frontend/components/code-block.js';
import { confirmPopover } from '../common/components/popconfirm.js';
import { readNav, saveNav } from './nav-state.js';

const filters = [
    { value: '', label: 'Все ученики' }, { value: 'present', label: 'Присутствовали' },
    { value: 'absent', label: 'Отсутствовали' }, { value: 'errors', label: 'Есть ошибки' },
    { value: 'pending', label: 'На проверке' }, { value: 'done', label: 'Завершили' },
    { value: 'missing', label: 'Не приступили' },
];
const typeOptions = [
    { value: '', label: 'Все типы работ' }, { value: 'ПР', label: 'Практика' },
    { value: 'СР', label: 'Самостоятельная работа' }, { value: 'ДЗ', label: 'Домашняя работа' }, { value: 'ОП', label: 'Опрос' },
    { value: 'КР', label: 'Контрольные' }, { value: 'ЭКЗ', label: 'Экзамены' },
];
const attendance = { present: 'Присутствовал', absent: 'Отсутствовал', none: 'Нет отметки' };
const solvedMarks = ['correct', 'corrected', 'accepted'];
const remember = new Map();
let active = null;

export function stopGroupWorks() {
    if (!active) return;
    active.request?.abort();
    active.drawerRequest?.abort();
    if (active.drawerToken) closeGradePop();
    active.root.onclick = null;
    active.root.onkeydown = null;
    active = null;
}

export function renderGroupWorks(root, group, { openWorkReview, mode, personId } = {}) {
    stopGroupWorks();
    const profile = window.fsProfile || {};
    if (!profile.works?.actions?.getLessonMatrix || !profile.summary?.actions?.getGroupWorkStudent) return false;
    const nav = readNav('works');
    const zone = new URL(window.location.href).searchParams.get('zone') || '';
    const rememberKey = `${zone}:${group.id}`;
    const saved = Number(nav.g) === Number(group.id) ? nav : remember.get(rememberKey) || {};
    active = {
        root, group, rememberKey, openWorkReview, worksApi: createApi(profile.works), summaryApi: createApi(profile.summary), reviewApi: createApi(profile.review), gradeApi: profile.batchGrade ? createApi(profile.batchGrade) : null,
        mode: mode || (['students', 'lessons'].includes(saved.m) ? saved.m : (group.self_paced_course_id ? 'students' : 'lessons')),
        lesson: Number(saved.l) || 0, person: Number(personId || saved.p) || 0,
        filter: saved.f || '', work: saved.w || '', type: saved.t || '',
        data: null, busy: false, error: '', updated: null,
    };
    fetchSelection(active);
    return true;
}

function stateNav(s) {
    const values = { g: s.group.id, m: s.mode, l: s.lesson || '', p: s.person || '', f: s.filter, w: s.work, t: s.type };
    remember.set(s.rememberKey, values);
    saveNav('works', values);
}

async function fetchSelection(s, refresh = false) {
    if (s.busy || active !== s) return;
    const drawer = refresh && s.drawerToken ? { token: s.drawerToken, anchor: s.drawerAnchor } : null;
    if (!refresh && s.drawerToken) { s.drawerRequest?.abort(); s.drawerToken = null; closeGradePop(); }
    const scroll = s.root.scrollTop;
    const tables = new Map([...s.root.querySelectorAll('[data-matrix-table]')].map(t => [t.dataset.matrixTable, [t.scrollLeft, t.scrollTop]]));
    s.busy = true;
    const request = new AbortController();
    s.request = request;
    s.error = '';
    if (!refresh) { s.data = null; s.updated = null; }
    render(s);
    try {
        const data = s.mode === 'lessons'
            ? await s.worksApi('getLessonMatrix', { group_id: s.group.id, group_lesson_id: s.lesson }, { signal: request.signal })
            : await s.summaryApi('getGroupWorkStudent', { group_id: s.group.id, student_person_id: s.person }, { signal: request.signal });
        if (active !== s) return;
        s.data = data;
        if (s.mode === 'lessons') {
            s.lesson = Number(data.selected_id) || 0;
            if (!workOptions(s).some(o => o.value === s.work)) s.work = '';
        } else s.person = Number(data.person_id) || 0;
        s.updated = new Date();
    } catch (e) {
        if (active !== s) return;
        s.error = e.message || 'Не удалось загрузить прогресс.';
        if (e.status === 401 || e.status === 403 || e.code === 'W-ACCESS') {
            s.data = null; s.updated = null;
            if (s.mode === 'lessons') s.lesson = 0; else s.person = 0;
            if (s.drawerToken) { s.drawerRequest?.abort(); s.drawerToken = null; closeGradePop(); }
        }
    } finally {
        if (s.request === request) s.request = null;
        if (active === s) {
            s.busy = false;
            render(s);
            if (refresh) {
                s.root.scrollTop = scroll;
                s.root.querySelectorAll('[data-matrix-table]').forEach(t => {
                    const old = tables.get(t.dataset.matrixTable);
                    if (old) { t.scrollLeft = old[0]; t.scrollTop = old[1]; }
                });
                if (!s.error && drawer?.anchor && s.drawerToken === drawer.token && document.getElementById('profGradePop')?.classList.contains('open')) {
                    const { task, work, student } = drawer.anchor.dataset;
                    const replacement = [...s.root.querySelectorAll('[data-task]')].find(el => el.dataset.task === task && el.dataset.work === work && el.dataset.student === student);
                    if (replacement) openTask(s, replacement);
                    else { s.drawerRequest?.abort(); s.drawerToken = null; closeGradePop(); }
                }
            }
        }
    }
}

function choose(s, key, value, load = false) {
    if (active !== s || s.busy || s[key] === value) return;
    s[key] = value;
    if (key === 'lesson') s.work = '';
    if (load) fetchSelection(s);
    else render(s);
}

function workOptions(s) {
    const works = s.data?.works || [];
    return [{ value: '', label: 'Все работы' }, ...(works.some(w => w.previous_homework) ? [{ value: 'homework', label: 'ДЗ прошлого занятия' }] : []),
        ...works.filter(w => !w.previous_homework).map(w => ({ value: workKey(w), label: `${w.badge || ''} ${w.title}`.trim() }))];
}
const workKey = w => `${w.group_lesson_id}:${w.work_id}`;
const optionLabel = (options, value) => options.find(o => o.value === value)?.label || options[0]?.label || '';
const pick = (label, key) => pickerButtonHtml(label, { attrs: `data-picker="${key}"`, ariaLabel: label });

function render(s) {
    stateNav(s);
    const mode = s.mode;
    const info = s.updated ? `Обновлено ${s.updated.toLocaleTimeString('ru-RU')}` : '';
    s.root.innerHTML = `<div class="prof-works gw-workspace">
        <div class="gw-toolbar"><div class="sum-tabs fs-tabs gw-tabs" aria-label="Вид работ">
            ${[['lessons', 'По занятиям'], ['students', 'По ученикам']].map(([key, title]) => `<button type="button" class="sum-tab fs-tab${mode === key ? ' active' : ''}" data-mode="${key}" aria-current="${mode === key ? 'page' : 'false'}"${s.busy ? ' disabled' : ''}>${title}</button>`).join('')}
        </div><div class="gw-refresh"><span role="status">${esc(info)}</span><button type="button" class="prof-btn prof-btn-sm" data-refresh${s.busy ? ' disabled' : ''}>${s.busy ? 'Загрузка…' : 'Обновить'}</button></div></div>
        ${s.data ? (mode === 'lessons' ? lessonControls(s) : studentControls(s)) : ''}
        ${s.error ? `<div class="gw-error" role="alert">${esc(s.error)} <button type="button" class="prof-btn prof-btn-sm" data-refresh>Повторить</button></div>` : ''}
        ${s.data ? (mode === 'lessons' ? matrixHtml(s) : studentHtml(s)) : (!s.error ? '<div class="j-empty">Загрузка…</div>' : '')}
    </div>`;
    wire(s);
}

function lessonControls(s) {
    const lessons = s.data.lessons || [];
    const i = lessons.findIndex(l => Number(l.id) === s.lesson);
    const label = i < 0 ? 'Нет прошедших занятий' : `${fmtDateTime(lessons[i].at)} · ${lessons[i].topic}`;
    return `<div class="gw-controls"><div class="gw-lesson-nav">
        <button type="button" class="prof-btn prof-btn-sm" data-lesson="${lessons[i - 1]?.id || 0}" aria-label="Предыдущее занятие"${i <= 0 || s.busy ? ' disabled' : ''}>${icoChevronLeft()}</button>
        ${pick(label, 'lesson')}
        <button type="button" class="prof-btn prof-btn-sm" data-lesson="${lessons[i + 1]?.id || 0}" aria-label="Следующее занятие"${i < 0 || i >= lessons.length - 1 || s.busy ? ' disabled' : ''}>${icoChevronRight()}</button>
        <button type="button" class="prof-btn prof-btn-sm" data-current${i === lessons.length - 1 || s.busy ? ' disabled' : ''}>Текущее</button></div>
        ${pick(optionLabel(workOptions(s), s.work), 'work')}${pick(optionLabel(filters, s.filter), 'filter')}</div>`;
}

function studentControls(s) {
    const students = s.data.students || [];
    const student = students.find(st => Number(st.person_id) === s.person);
    return `<div class="gw-controls">${pick(student?.name || 'Нет учеников', 'person')}${pick(optionLabel(typeOptions, s.type), 'type')}</div>`;
}

export function matrixMark(student, task, index) {
    const mark = student.marks?.[index];
    const details = student.task_details?.[task.id];
    if (!mark || (details && !details.recorded && !student.credited && !solvedMarks.includes(mark))) return 'remaining';
    return mark;
}

export function matrixCounts(work) {
    const students = work.students || [];
    const done = students.filter(s => s.all_answers_submitted).length;
    const started = students.filter(s => s.all_answers_submitted || s.attempts > 0 || work.tasks.some((task, i) => !['remaining', 'missed', 'unanswered'].includes(matrixMark(s, task, i)))).length;
    return { done, working: started - done, missing: students.length - started };
}

function filteredStudents(work, filter) {
    const students = work.students || [];
    return students.filter(s => {
        if (filter === 'present' || filter === 'absent') return s.attendance === filter;
        if (filter === 'errors' || filter === 'pending') return work.tasks.some((task, i) => matrixMark(s, task, i) === (filter === 'errors' ? 'incorrect' : 'pending'));
        if (filter === 'done') return s.all_answers_submitted;
        if (filter === 'missing') return matrixCounts({ ...work, students: [s] }).missing === 1;
        return true;
    });
}

function matrixHtml(s) {
    const items = (s.data.works || []).filter(w => !s.work || (s.work === 'homework' ? w.previous_homework : workKey(w) === s.work));
    return items.length ? items.map(w => matrixCard(w, s.filter)).join('') : '<div class="j-empty">Работ в выбранном занятии нет.</div>';
}

function matrixCard(work, filter) {
    const counts = matrixCounts(work);
    const rows = filteredStudents(work, filter);
    const key = workKey(work);
    const header = work.tasks.map((task, i) => {
        const marks = (work.students || []).map(s => matrixMark(s, task, i));
        const started = marks.filter(m => !['remaining', 'missed', 'unanswered'].includes(m)).length;
        const done = marks.filter(m => solvedMarks.includes(m)).length;
        return `<th><button type="button" class="gw-task-number" data-work="${key}" data-task="${task.id}" data-tooltip-placement="anchor" aria-label="${esc(`Задание ${i + 1}: ${task.title}`)}" data-tooltip="${esc(`${task.title} · Решили ${done} из ${started} приступивших · Не приступили ${marks.length - started}`)}">${i + 1}</button><small>${started ? Math.round(done / started * 100) + '%' : '—'}</small><small class="gw-not-started">${marks.length - started} не нач.</small></th>`;
    }).join('');
    return `<section class="prof-card gw-work"><div class="prof-card-head gw-work-head"><div>${badgeHtml(work.badge)} <strong>${esc(work.title)}</strong>${work.previous_homework ? `<small>ДЗ прошлого занятия · ${esc(fmtDate(work.date))}</small>` : ''}</div>
        <div class="gw-counts"><span>Завершили <b>${counts.done}</b></span><span>Работают <b>${counts.working}</b></span><span>Не приступили <b>${counts.missing}</b></span></div></div>
        <div class="gw-table-scroll" data-matrix-table="${key}"><table class="gw-table"><thead><tr><th class="gw-name">Ученик</th>${header}<th>Решено</th></tr></thead><tbody>
        ${rows.map(st => matrixRow(work, st)).join('') || `<tr><td class="gw-empty" colspan="${work.tasks.length + 2}">Нет учеников по фильтру.</td></tr>`}</tbody></table></div></section>`;
}

function matrixRow(work, student) {
    const marks = work.tasks.map((task, i) => matrixMark(student, task, i));
    const done = marks.filter(m => solvedMarks.includes(m)).length;
    return `<tr><td class="gw-name"><button type="button" class="gw-person" data-person="${student.student_person_id}">${esc(student.student_name)}</button><small>${esc(attendance[student.attendance] || '')}</small></td>
        ${work.tasks.map((task, i) => {
            const d = student.task_details?.[task.id];
            const hint = [`Задание ${i + 1}. ${task.title}`, workMarkText(marks[i]), d?.answer ? `Ответ: ${d.answer}` : '', d?.submitted_at ? fmtDateTime(d.submitted_at) : '', student.attempts ? `Сдач работы: ${student.attempts}` : '', student.duration_sec ? fmtDuration(student.duration_sec) : ''].filter(Boolean).join(' · ');
            return `<td>${workMarkHtml(marks[i], hint, `data-work="${workKey(work)}" data-task="${task.id}" data-student="${student.student_person_id}"`, true)}</td>`;
        }).join('')}<td class="gw-result">${done}/${work.tasks.length}</td></tr>`;
}

function studentHtml(s) {
    const lessons = s.data.summary?.lessons || [];
    if (!lessons.length) return '<div class="j-empty">Занятий пока нет.</div>';
    return lessons.map(l => {
        const works = (l.works || []).filter(w => !s.type || w.badge === s.type);
        if (s.type && !works.length) return '';
        return `<section class="prof-card gw-work gw-student-card"><div class="prof-card-head gw-work-head"><div><strong>${esc(l.topic || 'Занятие')}</strong><small>${esc([l.date ? fmtDate(l.date) : '', attendance[l.attendance]].filter(Boolean).join(' · '))}</small></div></div><div class="wk-sub-list">${works.map(w => workCardHtml({
            title: w.title, badge: w.badge, marks: w.marks, lessonResults: w.lesson_result ? [w.lesson_result] : [], subtitle: workStatusText(w), date: w.submitted_at, duration: w.duration_sec, sourceType: w.source_type, sourceId: w.source_id,
            action: s.data.summary?.can_write === false ? '' : w.credited ? `<button type="button" class="prof-btn prof-btn-sm" data-credit="undo" data-gl="${w.group_lesson_id}" data-work-id="${w.work_id}">Отменить зачёт</button>` : (!w.source_id && w.work_id ? `<button type="button" class="prof-btn prof-btn-sm" data-credit="add" data-gl="${w.group_lesson_id}" data-work-id="${w.work_id}">Засчитать</button>` : ''),
        })).join('') || '<div class="j-empty">Работ нет.</div>'}</div></section>`;
    }).join('') || '<div class="j-empty">Нет работ по фильтру.</div>';
}

function wire(s) {
    const root = s.root;
    root.onclick = e => {
        const btn = e.target.closest('button');
        if (btn?.dataset.mode) return choose(s, 'mode', btn.dataset.mode, true);
        if (btn?.hasAttribute('data-refresh')) return fetchSelection(s, !!s.data);
        if (btn?.dataset.lesson) return choose(s, 'lesson', Number(btn.dataset.lesson), true);
        if (btn?.hasAttribute('data-current')) return choose(s, 'lesson', 0, true);
        if (btn?.dataset.person) { if (s.busy) return; s.person = Number(btn.dataset.person); s.mode = 'students'; return fetchSelection(s); }
        if (btn?.dataset.picker) return openPicker(s, btn);
        if (btn?.dataset.credit) return credit(s, btn);
        if (btn?.dataset.task) return openTask(s, btn);
        const card = e.target.closest('[data-src-id]');
        if (card && !btn) s.openWorkReview?.(card.dataset.srcType, Number(card.dataset.srcId));
    };
    root.onkeydown = e => {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.matches('[data-src-id]')) {
            e.preventDefault(); s.openWorkReview?.(e.target.dataset.srcType, Number(e.target.dataset.srcId));
        }
    };
}

function openPicker(s, btn) {
    if (s.busy || !s.data) return;
    const key = btn.dataset.picker;
    const options = { lesson: () => (s.data.lessons || []).map(l => ({ value: String(l.id), label: `${fmtDateTime(l.at)} · ${l.topic}` })), person: () => (s.data.students || []).map(st => ({ value: String(st.person_id), label: st.name })), work: () => workOptions(s), filter: () => filters, type: () => typeOptions }[key]?.() || [];
    if (!options.length) return;
    const load = key === 'lesson' || key === 'person';
    openOptionPicker(btn, options, String(s[key]), value => choose(s, key, load ? Number(value) : value, load));
}

async function credit(s, btn) {
    if (active !== s || s.busy) return;
    const undo = btn.dataset.credit === 'undo';
    const person = s.person;
    if (await confirmPopover(btn, undo ? 'Снять зачёт этой работы?' : 'Выставить максимальный балл за работу?', undo ? 'Отменить зачёт' : 'Засчитать', { danger: undo, run: () => {
        if (active !== s || s.person !== person || s.mode !== 'students' || s.busy || !btn.isConnected) return;
        return s.worksApi(undo ? 'uncreditWork' : 'creditWork', { group_lesson_id: btn.dataset.gl, work_id: btn.dataset.workId, ...(undo ? { person_id: person } : { person_ids: [person] }) });
    } })) {
        if (active === s && s.person === person) fetchSelection(s, true);
    }
}

async function openTask(s, btn) {
    if (active !== s || s.busy) return;
    const work = (s.data?.works || []).find(w => workKey(w) === btn.dataset.work);
    const task = work?.tasks.find(t => Number(t.id) === Number(btn.dataset.task));
    if (!task) return;
    const student = work.students.find(st => Number(st.student_person_id) === Number(btn.dataset.student));
    const pop = document.getElementById('profGradePop');
    if (!pop) return;
    const token = Symbol();
    s.drawerRequest?.abort();
    const request = new AbortController();
    s.drawerRequest = request;
    s.drawerToken = token;
    s.drawerAnchor = btn;
    const dismiss = () => { request.abort(); s.drawerToken = null; closeGradePop(); };
    const top = `<div class="gw-drawer-head"><div><strong>${esc(task.title)}</strong><small>${esc(student?.student_name || 'Коллективный разбор')}</small></div><button type="button" class="prof-btn prof-btn-sm" data-close aria-label="Закрыть">${icoX()}</button></div>`;
    pop.innerHTML = top + '<p>Загрузка…</p>';
    openGradePopDrawer(pop, dismiss, btn);
    pop.querySelector('[data-close]').onclick = dismiss;
    try {
        let body = '';
        let detail = null;
        if (student?.submission_id) {
            detail = await s.reviewApi('getDetail', { source_type: 'submission', source_id: student.submission_id }, { signal: request.signal });
            if (active !== s || s.drawerToken !== token || !pop.classList.contains('open')) return;
            const item = detail.tasks?.find(t => Number(t.task_id) === Number(task.id));
            const canGrade = Boolean(s.gradeApi) && detail.can_write !== false;
            if (item) body = renderTask(item, { mode: canGrade ? 'manage' : 'read_only', kind: 'work', canGradeBatch: canGrade }) + '<button type="button" class="prof-btn prof-btn-primary" data-review>Открыть проверку работы</button>';
        }
        if (!body) {
            const data = await s.worksApi('getLessonTaskPreview', { group_lesson_id: work.group_lesson_id, work_id: work.work_id, task_id: task.id }, { signal: request.signal });
            body = buildRefTaskBody(data) + (data.solution_html ? `<h4>Решение</h4>${data.solution_html}` : '');
        }
        if (active !== s || s.drawerToken !== token || !pop.classList.contains('open')) return;
        pop.innerHTML = top + `<div class="gw-drawer-body">${body}</div>`;
        pop.querySelector('[data-close]').onclick = dismiss;
        const review = pop.querySelector('[data-review]');
        if (review) review.onclick = () => { dismiss(); s.openWorkReview?.('submission', student.submission_id); };
        if (detail && detail.can_write !== false && s.gradeApi) {
            const onSaved = () => fetchSelection(s, true);
            wireSubmissionTaskGrading(pop, { gradeApi: s.gradeApi, detailApi: s.reviewApi, onSaved });
            wireTaskCredit(pop, detail, { gradeApi: s.gradeApi, onSaved, onFailure: e => toast(e.message, 'error') });
        }
        initCodeBlocks();
    } catch (e) {
        if (active === s && s.drawerToken === token && !request.signal.aborted && pop.classList.contains('open')) {
            pop.innerHTML = top + `<p role="alert">${esc(e.message)}</p>`;
            pop.querySelector('[data-close]').onclick = dismiss;
            toast(e.message, 'error');
        }
    } finally { if (s.drawerRequest === request) s.drawerRequest = null; }
}
