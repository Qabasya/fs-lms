import { beginFieldPickerLoad } from './picker.js';
/* ══════════════════════════════════════════════════════════════════════
   КТП / Расписание — реальные данные через AJAX (Эпик 1).
   Источник: window.fsProfile.{groups, schedule:{nonce,actions}, ajax.url}.
   getCalendar → банк тем + календарь; drag → pin_lesson; даты назначаются вручную.

   Ядро: общий стейт (root/state/api/coursesApi), загрузка/рендер групповой
   доски, drag-and-drop, публикация. Вынесено в ktp/:
   ktp-calendar-model (чистые вычисления), ktp-templates (HTML-шаблоны),
   ktp-popovers (поповеры темы), ktp-individual (инд. занятия).
   ══════════════════════════════════════════════════════════════════════ */

import { esc, toast, fmtDayMonth, openCtxMenu, openCtxMenuRaw, closeCtxMenu } from './utils.js';
import { icoChevronLeft, icoChevronRight, icoInfo } from '../common/icons.js';
import { confirmDialog } from '../common/components/confirm-dialog.js';
import { confirmPopover } from '../common/components/popconfirm.js';
import { createApi } from './api.js';
import { DOW_RU, MONTHS_RU } from './constants.js';
import { groupPickerBtnHtml, openGroupPicker } from './picker.js';
import { availableTopics, computeMonths, individualMonths, initialCursor, shiftMonth, monthCells, durationMinutes, endAfter, hasStarted, suggestLessonTime } from './ktp/ktp-calendar-model.js';
import { groupBankHeadHtml, publicationButtonHtml, changeCourseButtonHtml, themeCardHtml, lessonTimesHtml, placedThemeHtml, extraCardHtml, ktpHelpHtml, openProgramHtml, emptyStateHtml, changeCourseHtml, noGroupsHtml } from './ktp/ktp-templates.js';
import { openTopicPicker, attachDeadlinesClick, attachPlacedThemeClick, attachRecordingClick, attachThemeActionsClick, broadcastActionLabel, changeLessonBroadcast } from './ktp/ktp-popovers.js';
import { INDI_ID, loadIndividual } from './ktp/ktp-individual.js';
import { openIndiModal } from './indi-modal.js';
import { openOffScheduleModal } from './ktp/ktp-offschedule-modal.js';
import { readNav, saveNav } from './nav-state.js';
import { ordinaryGroups } from './ordinary-groups.js';
import { openScheduledLessonEditor, scheduledEditorAddress } from './ktp/scheduled-lesson-editor.js';

let root = null;
let state = null;
let api = null;
let coursesApi = null;
let calendarRequest = 0;
let calendarRefreshBound = false;
/* Контекст модуля инд. занятий: общий стейт + колбек меню групп (см. ktp-individual). */
let indiCtx = null;

export function renderKTP(r, handlers = {}) {
    root = r;
    const p = handlers.config || window.fsProfile || {};
    calendarRequest++;
    state = {
        groups:  ordinaryGroups(p.ktpGroups || p.groups),
        teachingGroups: ordinaryGroups(p.ktpGroups || p.groups),
        canTeach: p.schedule?.canTeach !== false,
        canAssignCourse: !!p.courses,
        sched:   p.schedule || null,
        groupId: null,
        data:    null,
        changeCourseOpen: false,
        programView: false,
        openJournal: handlers.openJournal,
        onCalendar: handlers.onCalendar,
        months:  [],
        cursor:  0,
        dragGlid: null,
        individual: [],      // #1: инд. занятия всех групп (сквозной календарь)
        indiMonths: [],      // месяцы диапазона инд. занятий
        indiCursor: 0,       // текущий месяц календаря инд. занятий
        indiSelected: null,  // выбранный слот (group_lesson_id) для назначения урока
        indiCandidates: null, // кандидаты-уроки для выбранного слота (null = не загружены)
    };
    api = createApi(state.sched);
    coursesApi = p.courses ? createApi(p.courses) : null;
    indiCtx = { root, state, api, openGroupMenu };

    if (!calendarRefreshBound) {
        calendarRefreshBound = true;
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState !== 'hidden') refreshKtpCalendar();
        });
        window.addEventListener('pageshow', event => { if (event.persisted) refreshKtpCalendar(); });
    }

    if (!state.groups.length || !state.sched) {
        root.innerHTML = noGroupsHtml();
        return;
    }
    if (handlers.deferLoad) return;

    // Состояние из адреса (nav-state.js): группа и месяц, на которых остановились до ухода в плеер.
    const nav = readNav('ktp');
    state.pendingMonth = nav.m || null;
    state.selectedLesson = Number(nav.l) || 0;
    if (state.canTeach && nav.g && String(INDI_ID) === nav.g) {
        saveNav('ktp', { g: INDI_ID });
        loadIndividual(indiCtx);
        return;
    }
    state.groupId = (state.groups.find(g => String(g.id) === nav.g) || state.groups[0]).id;
    renderGroupLoading();
    loadCalendar();
}

/** Не оставляем открытым выбор тем со снимком расписания из другой вкладки. */
export function refreshKtpCalendar() {
    if (scheduledEditorAddress() || !root?.classList.contains('active') || !state?.groupId || state.groupId === INDI_ID || !state.data) return;
    closeCtxMenu();
    return reloadCalendar();
}

/* Группа и месяц КТП — в адрес: «Назад» из плеера вернёт на то же место. */
function persistNav() {
    const month = state.months[state.cursor];
    saveNav('ktp', {
        g: state.groupId,
        l: state.selectedLesson || '',
        m: month && !state.data?.individual ? `${month.y}-${String(month.m + 1).padStart(2, '0')}` : '',
    });
}

/* Ссылка `?screen=ktp&gid=N` (уведомление «не прикреплена запись»): открыть КТП на этой группе. */
export function selectKtpView(program) {
    if (!state || state.programView === program) return;
    state.programView = program;
    if (state.data) render();
}

export function selectKtpGroup(gid, date = '', program = false, lessonId = 0) {
    const g = state && state.groups.find(x => String(x.id) === String(gid));
    if (!g) { toast('Группа недоступна', 'error'); return; }
    if (g.id === state.groupId && !date && !lessonId && state.data) {
        selectKtpView(program);
        persistNav();
        if (state.onCalendar) refreshKtpCalendar();
        return;
    }
    state.programView = program;
    state.selectedLesson = Number(lessonId) || 0;
    state.pendingSlot = !lessonId && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(date) ? date : null;
    state.groupId = g.id;
    state.changeCourseOpen = false;
    renderGroupLoading();
    state.pendingMonth = /^\d{4}-\d{2}/.test(date) ? date.slice(0, 7) : null;
    loadCalendar();
}

function currentGroup() {
    return state.groups.find(g => g.id === state.groupId) || state.groups[0];
}
/* T1.8: КТП опубликована (заблокирована) — правки структуры/расписания недоступны. */
function isLocked() { return !!(state.data && state.data.locked); }
function canTeachCalendar() { return state.canTeach && state.data?.can_teach !== false; }

/** Пока загружается другая группа, на экране нет действий от прежней. */
function renderGroupLoading(message = '') {
    state.data = null;
    state.onCalendar?.(state.groupId, null);
    state.dragGlid = null;
    state.dragFromCalendar = false;
    root.innerHTML = `<div class="prof-ktp"><div class="prof-ktp-grid">
        <div class="prof-theme-bank">${groupBankHeadHtml(groupPickerBtnHtml(currentGroup(), 'ktpGroupBtn'))}
            <div class="tb-head"><h3>Темы курса</h3></div>
        </div>
        <div class="prof-kal"><div class="rev-loading">${esc(message || 'Загрузка…')}</div></div>
    </div></div>`;
    document.getElementById('ktpGroupBtn').onclick = openGroupMenu;
}

/* ── AJAX ─────────────────────────────────────────────────────────────── */
async function loadCalendar(keepMonth = false) {
    const shown = keepMonth && state.months[state.cursor];
    const requested = state.groupId;
    const request = ++calendarRequest;
    let data;
    try {
        data = await api('getCalendar', { group_id: requested, ...(state.canTeach ? {} : { planning_view: 1 }) });
    } catch (e) {
        if (request === calendarRequest && requested === state.groupId) { renderGroupLoading(e.message || 'Не удалось загрузить КТП'); }
        return;
    }
    // Группу успели сменить, пока шёл запрос (меню, ссылка ?gid=) — ответ прежней группы не показываем.
    if (request !== calendarRequest || requested !== state.groupId) { return; }
    if (keepMonth && root.classList.contains('active')) closeCtxMenu();
    state.dragGlid = null;
    state.dragFromCalendar = false;
    state.data = data;
    state.onCalendar?.(requested, data.live);
    state.months = state.data.individual
        ? individualMonths(state.data.period, state.data.themes)
        : computeMonths(state.data.period);
    state.cursor = initialCursor(state.data.themes, state.months);
    if (shown) {
        const idx = state.months.findIndex(mm => mm.y === shown.y && mm.m === shown.m);
        if (idx >= 0) state.cursor = idx;
    } else if (state.pendingMonth) {
        const idx = state.months.findIndex(mm => `${mm.y}-${String(mm.m + 1).padStart(2, '0')}` === state.pendingMonth);
        if (idx >= 0) state.cursor = idx;
    }
    state.pendingMonth = null;
    render();
}

/* Перезагрузка после правки: остаёмся на открытом месяце, а не прыгаем к самой ранней теме. */
const reloadCalendar = () => loadCalendar(true);

/* ── Render ───────────────────────────────────────────────────────────── */
function render() {
    const g = currentGroup();
    const assigned = state.data.assigned;
    const locked = isLocked();
    const open = !!state.data.open;
    const program = open || state.programView;
    const individual = !!state.data.individual;
    const groupHead = groupBankHeadHtml(groupPickerBtnHtml(g, 'ktpGroupBtn'));
    const changeCourse = assigned ? changeCourseButtonHtml(state.canAssignCourse, locked) : '';
    const publish = publicationButtonHtml({ assigned, open, individual, locked });

    root.innerHTML = `
    <div class="prof-ktp">
        ${assigned && state.canAssignCourse && state.changeCourseOpen && !locked ? changeCourseHtml() : ''}
        ${assigned && program ? openProgramHtml(state.data.themes || [], groupHead, changeCourse, open) : `
        <div class="prof-ktp-grid">
            <div class="prof-theme-bank">
                ${groupHead}
                <div class="tb-head"><h3>Темы курса</h3><span class="tbh-count" id="ktpBankCount"></span></div>
                <div class="prof-theme-list" id="ktpBank">${assigned ? '' : '<div class="tb-empty">Курс не назначен.</div>'}</div>
            </div>
            ${assigned ? `<div class="prof-kal">
                <div class="kal-head ktp-calendar-head">
                    <div class="ktp-month-nav">
                        <button type="button" class="prof-icon-ghost" id="ktpPrev" aria-label="Предыдущий месяц">${icoChevronLeft(18)}</button>
                        <div class="kal-month" id="ktpMonth"></div>
                        <button type="button" class="prof-icon-ghost" id="ktpNext" aria-label="Следующий месяц">${icoChevronRight(18)}</button>
                    </div>
                    <span class="prof-spacer"></span>
                    <div class="ktp-calendar-actions">${changeCourse}${publish}</div>
                    <button type="button" class="jm-info" id="ktpHelpBtn" aria-label="Как работать с КТП" data-tooltip="Как работать с КТП" data-tooltip-placement="anchor">${icoInfo(16)}</button>
                </div>
                <div class="kal-grid-wrap">
                    <div class="kal-dow">${DOW_RU.map(d => `<span>${d}</span>`).join('')}</div>
                    <div class="kal-grid" id="ktpGrid"></div>
                </div>
            </div>` : emptyStateHtml(g, state.canAssignCourse)}
        </div>`}
    </div>`;

    document.getElementById('ktpGroupBtn').onclick = openGroupMenu;
    const helpBtn = document.getElementById('ktpHelpBtn');
    if (helpBtn) {
        helpBtn.addEventListener('click', () => openCtxMenuRaw(ktpHelpHtml({ individual, locked, canAssignCourse: state.canAssignCourse, canTeach: canTeachCalendar() }), helpBtn, null, { alignRight: true, flip: true }));
    }
    const changeBtn = document.getElementById('ktpChangeCourse');
    if (changeBtn && !locked) {
        changeBtn.onclick = () => {
            state.changeCourseOpen = !state.changeCourseOpen;
            render();
        };
    }
    const publicationBtn = document.getElementById('ktpPublication');
    if (publicationBtn) publicationBtn.onclick = () => {
        if (state.groupId !== g.id || document.getElementById('ktpPublication') !== publicationBtn) return;
        publicationBtn.disabled = true;
        return changePublication(g.id, locked, publicationBtn);
    };

    if (assigned && !program) {
        document.getElementById('ktpPrev').onclick = () => shiftMonthBy(-1);
        document.getElementById('ktpNext').onclick = () => shiftMonthBy(1);
        renderBank();
        renderCalendar();
    }
    if (assigned && program) persistNav();
    if (assigned && state.canAssignCourse && state.changeCourseOpen && !locked) {
        document.getElementById('ktpCancelChange').onclick = () => {
            state.changeCourseOpen = false;
            render();
        };
        wireCoursePicker(true);
    } else if (!assigned && state.canAssignCourse) {
        wireCoursePicker(false);
    }
}

/* Курс-пикер: первое назначение или замена курса в уже заполненной КТП. */
async function wireCoursePicker(replacing) {
    const groupId = state.groupId;
    const currentCourseId = state.data.course_id;
    const sel = document.getElementById('ktpCourseSel');
    const btn = document.getElementById('ktpAssignBtn');
    if (!state.canAssignCourse || !sel || !btn || !coursesApi) { return; }

    const isCurrent = () => state.groupId === groupId && document.getElementById('ktpCourseSel') === sel;
    const finish = beginFieldPickerLoad(sel, () => wireCoursePicker(replacing));
    try {
        const d = await coursesApi('getCourses', { group_id: groupId });
        if (!isCurrent()) return;
        const courses = ((d && d.courses) || []).filter(c => !replacing || Number(c.id) !== Number(currentCourseId));
        finish(courses.length
            ? [{ value: '', label: '— выберите курс —' }, ...courses.map(c => ({ value: c.id, label: c.title }))]
            : [{ value: '', label: replacing ? 'Других курсов по этому предмету нет' : 'Нет курсов по этому предмету' }]);
    } catch (e) {
        if (!isCurrent()) return;
        finish([], '', 'Не удалось загрузить курсы');
        toast(e.message, 'error');
        return;
    }

    sel.addEventListener('change', () => { btn.disabled = !sel.value; });
    btn.addEventListener('click', async () => {
        if (!isCurrent() || btn.disabled || !sel.value) return;
        const courseId = sel.value;
        if (replacing) {
            const confirmed = await confirmPopover(btn,
                'Сменить курс? Темы без данных учеников будут заменены. Проведённые занятия, посещаемость и решения останутся в КТП и журнале.',
                'Сменить курс'
            );
            if (!confirmed || !isCurrent()) { if (isCurrent()) btn.disabled = !sel.value; return; }
        }
        if (!isCurrent() || btn.disabled || sel.value !== courseId) return;
        btn.disabled = true;
        try {
            const res = await coursesApi('assignCourse', {
                group_id: groupId,
                course_id: courseId,
                policy: replacing ? 'replace' : 'append',
            });
            const warnings = (res && res.warnings) || [];
            toast(warnings.length
                ? `Курс ${replacing ? 'сменён' : 'назначен'}. Внимание: ${warnings.join('; ')}`
                : `Курс ${replacing ? 'сменён' : 'назначен'}`, warnings.length ? 'error' : 'ok');
            if (state.groupId === groupId) { state.changeCourseOpen = false; await reloadCalendar(); }
        } catch (e) { toast(e.message, 'error'); if (isCurrent()) btn.disabled = !sel.value; }
    });
}

function renderBank() {
    const bank = document.getElementById('ktpBank');
    if (!bank) return;
    const unplaced = state.data.themes.filter(t => !t.scheduled_at);
    const selectable = new Set(availableTopics(state.data.themes).map(t => t.group_lesson_id));
    bank.innerHTML = unplaced.length
        ? unplaced.map(t => themeCardHtml(t, canTeachCalendar() && (state.data.individual || selectable.has(t.group_lesson_id)), isLocked())).join('')
        : `<div class="tb-empty">Все темы распределены по датам.</div>`;
    const count = document.getElementById('ktpBankCount');
    if (count) {
        // T12.6: считаем по уникальным темам (n), не по строкам — origin+continuation = 1 тема,
        // «распределена», только когда размещены ВСЕ её части.
        const byN = {};
        state.data.themes.forEach(t => (byN[t.n] = byN[t.n] || []).push(t));
        const groups = Object.values(byN);
        const placed = groups.filter(g => g.every(t => t.scheduled_at)).length;
        count.textContent = `${placed} / ${groups.length} распределено`;
    }
    if (canTeachCalendar() && !isLocked()) {
        bank.querySelectorAll('.prof-theme-card[draggable="true"]').forEach(attachDrag);
        // Обратный drag: карточка занятия из календаря → банк (вернуть тему в пул).
        attachBankDrop(bank.closest('.prof-theme-bank') || bank);
    }
}

function renderCalendar() {
    if (!state.months.length) return;
    const { y, m } = state.months[state.cursor];
    document.getElementById('ktpMonth').textContent = `${MONTHS_RU[m]} ${y}`;
    persistNav();
    document.getElementById('ktpPrev').disabled = state.cursor <= 0;
    document.getElementById('ktpNext').disabled = state.cursor >= state.months.length - 1;

    // Индивидуальная группа: выходных периода и штатных дней нет — любой день обычный.
    const individual = !!state.data.individual;
    const holidays = new Set(individual ? [] : (state.data.holidays || []));
    const lessonDays = new Set(state.data.lessonDays || []);
    const lessonTimes = state.data.lessonTimes || {};
    const editable = canTeachCalendar() && !isLocked() && !individual;
    // T12.5: на один день может быть две (и более) темы одной группы — стек, не перезапись.
    const byDate = {};
    state.data.themes.forEach(t => {
        if (!t.scheduled_at) return;
        const ds = t.scheduled_at.slice(0, 10);
        (byDate[ds] = byDate[ds] || []).push(t);
    });
    // Доп. занятия для части группы — по карточке на занятие в своём дне.
    const extraByDate = {};
    (state.data.extras || []).forEach(x => {
        if (!x.scheduled_at) return;
        const ds = x.scheduled_at.slice(0, 10);
        (extraByDate[ds] = extraByDate[ds] || []).push(x);
    });

    const journalLink = canTeachCalendar() && typeof state.openJournal === 'function' && (window.fsProfile?.screens || []).includes('journal') && ordinaryGroups(window.fsProfile?.groups).some(g => String(g.id) === String(state.groupId));
    let cells = '';
    for (const cell of monthCells(y, m)) {
        if ('empty' === cell.type) { cells += `<div class="kal-cell empty"></div>`; continue; }
        const { date: ds, day: d } = cell;
        const isHol = holidays.has(ds);
        const isLesson = lessonDays.has(ds);
        const dayThemes = byDate[ds] || [];
        const times = state.data.lessonSlots?.[ds] || (lessonTimes[ds] ? [lessonTimes[ds]] : []);

        let cls = 'kal-cell';
        if (isHol) cls += ' holiday';
        else if (!isLesson && !individual) cls += ' no-lesson';
        // Клик по любому дню (и по занятию, и по выходному) добавляет доп. занятие для части группы.
        if (canTeachCalendar() && !individual && !state.data.open) cls += ' kal-cell--extra';

        cells += `<div class="${cls}" data-day="${ds}" data-lesson="${isLesson && !isHol ? 1 : 0}">
            <div class="kal-date">
                <span class="kd-num">${d}</span>
                ${isHol ? `<span class="kd-tag hol">вых</span>` : ''}
                ${isLesson && !isHol ? lessonTimesHtml(ds, times, dayThemes, editable) : ''}
            </div>
            ${dayThemes.map(t => placedThemeHtml(t, state.data.video_enabled, individual, canTeachCalendar(), isLocked(), journalLink)).join('')}
            ${(extraByDate[ds] || []).map(x => extraCardHtml(x, canTeachCalendar())).join('')}
        </div>`;
    }

    const grid = document.getElementById('ktpGrid');
    grid.innerHTML = cells;
    grid.querySelectorAll('.pt-journal').forEach(button => button.addEventListener('click', event => {
        event.stopPropagation();
        const theme = state.data.themes.find(t => String(t.group_lesson_id) === button.dataset.glid);
        if (theme) state.openJournal(state.groupId, theme.scheduled_at, theme.group_lesson_id);
    }));
    if (state.pendingSlot) {
        const slot = grid.querySelector(`[data-start="${state.pendingSlot}"], [data-slot="${state.pendingSlot}"]`);
        const target = slot || grid.querySelector(`[data-day="${state.pendingSlot.slice(0, 10)}"]`);
        target?.scrollIntoView({ block: 'center', inline: 'nearest' });
        target?.classList.add('ktp-return-target');
        slot?.focus({ preventScroll: true });
        state.pendingSlot = null;
    }
    if (state.selectedLesson) {
        const card = grid.querySelector('.placed-theme[data-glid="' + state.selectedLesson + '"]');
        if (card) { card.classList.add('ktp-return-target'); card.scrollIntoView({ block: 'nearest', inline: 'nearest' }); }
    }
    // Этап 2 (★): клик по карточке занятия — переход в плеер курса (teacher-режим).
    // Навигация к контенту, не правка структуры/расписания — доступна даже при lock КТП.
    if (canTeachCalendar()) grid.querySelectorAll('.placed-theme:not(.placed-extra)').forEach(el => attachPlacedThemeClick(el, () => state.data.themes || [], t => { state.selectedLesson = Number(t.group_lesson_id); persistNav(); }));
    // Доп. занятие — тот же вход в плеер; ссылку отдаёт сервер в data-url карточки.
    grid.querySelectorAll('.placed-extra[data-url]').forEach(el => el.addEventListener('click', () => { window.location.href = el.dataset.url; }));
    // T12.3: дедлайны — delivery, не структура/расписание — доступны даже при lock КТП (T1.8).
    grid.querySelectorAll('.pt-deadlines').forEach(el => attachDeadlinesClick(el, api));
    // Индикатор записи занятия — тоже ведёт в плеер (Этап 2, ★); тоже delivery, доступен даже при lock КТП.
    grid.querySelectorAll('.pt-recording').forEach(el => attachRecordingClick(el, api, reloadCalendar));
    grid.querySelectorAll('.pt-more:not(.pt-extra-more)').forEach(el =>
        attachThemeActionsClick(el, api, reloadCalendar, individual && !isLocked() ? editLessonTime : null,
            () => availableTopics(state.data.themes), replacePlacedTopic));
    grid.querySelectorAll('.kd-lesson[data-start]').forEach(btn => btn.addEventListener('click', event => {
        event.stopPropagation();
        const start = btn.dataset.start;
        openTopicPicker(btn, state.data.themes, glid => {
            if (btn.isConnected) doPin(glid, start.slice(0, 10), start);
        }, !individual && !state.data.open && state.data.course_id && !isLocked() && canTeachCalendar() && window.fsProfile?.scheduleAuthor && state.sched.actions?.createScheduledDraft ? () => {
            if (!btn.isConnected || isLocked() || !canTeachCalendar()) return;
            const groupId = state.groupId;
            openScheduledLessonEditor({ api, config: window.fsProfile.scheduleAuthor, groupId, courseId: state.data.course_id, start, onDone: async result => {
                if (state.groupId !== groupId) return;
                state.selectedLesson = Number(result.group_lesson_id);
                await reloadCalendar();
            } });
        } : null);
    }));
    // Доп. занятие вне расписания для части группы: не трогает программу и расписание, доступно и при lock КТП.
    if (canTeachCalendar() && !individual && !state.data.open) {
        grid.querySelectorAll('.kal-cell--extra[data-day]').forEach(cell => cell.addEventListener('click', e => {
            // Клик по карточке занятия или её кнопкам не создаёт новое занятие.
            if (e.target.closest('.placed-theme')) { return; }
            openExtraLesson(cell, cell.dataset.day);
        }));
        grid.querySelectorAll('.pt-extra-more').forEach(btn => btn.addEventListener('click', e => {
            e.stopPropagation();
            const extra = (state.data.extras || []).find(x => x.extra_key === btn.dataset.extra);
            if (!extra) return;
            openCtxMenu(btn, [{ v: 'edit', label: 'Изменить занятие' }, { v: 'broadcast', label: broadcastActionLabel(extra.broadcast_disabled) }], action => {
                if (!btn.isConnected) return;
                if (action === 'edit') openIndiModal({ api, anchor: btn, groups: state.teachingGroups, extra, onSaved: reloadCalendar });
                else changeLessonBroadcast(api, reloadCalendar, extra.group_lesson_id, extra.broadcast_disabled);
            });
        }));
    }
    if (canTeachCalendar() && !isLocked()) {
        // Этап 4: drop доступен на любой день периода (кроме выходных), не только
        // на дни со штатным слотом — attachDrop() сам разруливает slot/off-schedule.
        grid.querySelectorAll('.kal-cell[data-day]:not(.holiday)').forEach(attachDrop);
        grid.querySelectorAll('.placed-theme[draggable="true"]').forEach(attachDrag);
    }
}

/* ── Interactions ─────────────────────────────────────────────────────── */
function shiftMonthBy(d) {
    state.selectedLesson = 0;
    state.cursor = shiftMonth(state.cursor, state.months.length, d);
    renderCalendar();
}

/* Клик по свободному дню: занятие вне расписания для части группы (чекбоксы учеников, тема из курса группы). */
function openExtraLesson(anchor, day) {
    const group = state.groups.find(g => g.id === state.groupId) || { id: state.groupId, name: '' };
    openIndiModal({ api, anchor, groups: state.teachingGroups, multi: true, fixed: { group, date: day }, onSaved: reloadCalendar });
}

function openGroupMenu() {
    openGroupPicker(document.getElementById('ktpGroupBtn'), state.groups, state.groupId, id => {
        state.groupId = id;
        state.selectedLesson = 0;
        state.changeCourseOpen = false;
        state.pendingMonth = null;
        saveNav('ktp', { g: id });
        if (INDI_ID === id) { loadIndividual(indiCtx); } else { renderGroupLoading(); loadCalendar(); }
    }, state.canTeach ? [{ v: String(INDI_ID), label: 'Индивидуальные занятия', swatchClass: 'chip-indi', chip: 'Инд' }] : []);
}

/* T1.8: публикация/снятие публикации КТП. */
async function changePublication(groupId, locked, button) {
    try {
        await api(locked ? 'unpublish' : 'publish', { group_id: groupId, ...(state.canTeach ? {} : { planning_view: 1 }) });
        toast(locked ? 'Публикация снята — редактирование доступно' : 'КТП опубликована — редактирование заблокировано');
        if (state.groupId === groupId) await reloadCalendar();
    } catch (e) {
        toast(e.message, 'error');
        if (document.getElementById('ktpPublication') === button) button.disabled = false;
    }
}

/* ── Drag-and-drop ────────────────────────────────────────────────────── */
function attachDrag(el) {
    el.addEventListener('dragstart', e => {
        state.dragGlid = el.dataset.glid;
        // Откуда тянут: из календаря — можно вернуть в пул, из банка — только на дату.
        state.dragFromCalendar = el.classList.contains('placed-theme');
        el.classList.add('dragging');
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', state.dragGlid);
    });
    el.addEventListener('dragend', () => {
        state.dragGlid = null;
        state.dragFromCalendar = false;
        el.classList.remove('dragging');
        document.querySelectorAll('.drop-ok').forEach(n => n.classList.remove('drop-ok'));
    });
}

/**
 * Этап 4: время ближайшей встречи группы — дефолт для модалки урока вне
 * расписания. lessonTimes уже посчитан из meetings (SessionCalendarService),
 * отдельного запроса не нужно — берём дату из lessonTimes, ближайшую к day.
 */
function nearestMeetingTime(day) {
    const days = Object.keys(state.data.lessonTimes || {});
    if (!days.length) return '15:00';
    const target = new Date(day).getTime();
    const nearest = days.reduce((best, d) =>
        Math.abs(new Date(d).getTime() - target) < Math.abs(new Date(best).getTime() - target) ? d : best
    );
    const m = (state.data.lessonTimes[nearest] || '').match(/\d{1,2}:\d{2}/);
    return m ? m[0] : '15:00';
}

/* ── Индивидуальная группа: занятия на любые дни и время, перенос в т.ч. начавшегося ── */
function themeById(glid) {
    return (state.data?.themes || []).find(t => String(t.group_lesson_id) === String(glid));
}

/* Занятие уже началось или прошло — переносить можно (ученик просит сдвинуть), но спрашиваем. */
async function confirmMoveStarted(theme, anchor) {
    if (!hasStarted(theme)) return true;
    return !!await confirmPopover(anchor, 'Занятие уже началось или прошло. Перенести его?', 'Перенести');
}

async function dropIndividual(cell, glid, day) {
    const data = state.data;
    const theme = themeById(glid);
    if (theme && theme.scheduled_at) {
        // Перенос уже стоящего занятия на другой день: время и длительность те же.
        if (!await confirmMoveStarted(theme, cell) || data !== state.data || !cell.isConnected) { return; }
        const start = theme.scheduled_at.slice(11, 16);
        doPin(glid, day, `${day} ${start}:00`, endAfter(day, start, durationMinutes(theme)));
        return;
    }
    // Время подтягивается с прошлых занятий (тот же день недели, затем последнее занятие).
    const suggested = suggestLessonTime(state.data.themes, day);
    openOffScheduleModal({
        anchor: cell,
        day,
        individual: true,
        title: 'Занятие',
        saveLabel: 'Поставить',
        defaultTime: suggested?.start || '15:00',
        defaultEnd: suggested?.end || undefined,
        onConfirm: ({ scheduledAt, endsAt }) => data === state.data && cell.isConnected && doPin(glid, day, scheduledAt, endsAt),
    });
}

/* «⋮» → «Изменить дату и время»: модалка с датой и временем занятия. */
async function editLessonTime(glid, anchor) {
    const data = state.data;
    const theme = themeById(glid);
    if (!theme || !theme.scheduled_at) { return; }
    if (!await confirmMoveStarted(theme, anchor) || data !== state.data || !anchor.isConnected) { return; }
    openOffScheduleModal({
        anchor,
        day: theme.scheduled_at.slice(0, 10),
        individual: true,
        dateEditable: true,
        title: 'Дата и время занятия',
        saveLabel: 'Сохранить',
        defaultTime: theme.scheduled_at.slice(11, 16),
        defaultEnd: theme.ends_at ? theme.ends_at.slice(11, 16) : undefined,
        onConfirm: ({ day, scheduledAt, endsAt }) => data === state.data && anchor.isConnected && doPin(glid, day, scheduledAt, endsAt),
    });
}

/* Замена только по явно подтверждённому занятию. Остальные пересечения отклоняет сервер. */
async function replacePlacedTopic(placedId, poolId) {
    const data = state.data;
    const placed = themeById(placedId);
    const pool = themeById(poolId);
    if (!data || !placed?.scheduled_at || placed.can_replace === false || !pool || pool.scheduled_at || isLocked() || !canTeachCalendar()) return false;
    const confirmed = await confirmDialog(
        `На ${fmtDayMonth(placed.scheduled_at.slice(0, 10))} в ${placed.scheduled_at.slice(11, 16)} назначена тема «${placed.topic || placed.n}». Заменить её на «${pool.topic || pool.n}»?`,
        'Заменить'
    );
    if (!confirmed || data !== state.data) return false;
    let replaced = false;
    try {
        const res = await api('replaceTopic', {
            group_lesson_id: placedId,
            pool_group_lesson_id: poolId,
            expected_scheduled_at: placed.scheduled_at,
            expected_lesson_id: placed.lesson_id,
            expected_pool_lesson_id: pool.lesson_id,
        });
        const warnings = res?.warnings || [];
        toast(warnings.length
            ? `Тема занятия заменена — прежняя вернулась в пул. Внимание: ${warnings.join('; ')}`
            : 'Тема занятия заменена — прежняя вернулась в пул', warnings.length ? 'error' : 'ok');
        replaced = true;
    } catch (e) { toast(e.message, 'error'); }
    if (data === state.data) await reloadCalendar();
    return replaced;
}

async function doPin(glid, day, scheduledAt, endsAt) {
    const data = state.data;
    const dragged = themeById(glid);
    if (!data || !dragged || dragged.can_move === false || isLocked() || !canTeachCalendar()) return false;
    const occupied = (data.themes || []).filter(t => t.group_lesson_id !== dragged.group_lesson_id
        && t.scheduled_at === scheduledAt && !['cancelled', 'moved'].includes(t.status));
    if (occupied.length > 1) {
        toast('У занятия несколько тем. Сначала снимите лишнюю тему с расписания.', 'error');
        return false;
    }

    const [displaced] = occupied;
    if (displaced) {
        if (data.individual || displaced.status === 'held' || displaced.can_replace === false) {
            toast('Это время уже занято. Выберите другое время.', 'error');
            return false;
        }
        // Перетаскивание темы из банка на встречу — та же замена, что в меню карточки:
        // её дата, кабинет, преподаватель и результаты не теряются.
        if (!dragged.scheduled_at && displaced.lesson_id) {
            return replacePlacedTopic(displaced.group_lesson_id, dragged.group_lesson_id);
        }
        const confirmed = await confirmDialog(
            `На ${fmtDayMonth(day)} в ${scheduledAt.slice(11, 16)} назначена тема «${displaced.topic || displaced.n}». Заменить её на «${dragged.topic || dragged.n}»?`,
            'Заменить'
        );
        if (!confirmed || data !== state.data) return false;
    }

    try {
        const res = await api('pin', {
            group_lesson_id: glid,
            scheduled_at: scheduledAt,
            ends_at: endsAt || displaced?.ends_at || '',
            replace_group_lesson_id: displaced?.group_lesson_id || 0,
            expected_scheduled_at: dragged.scheduled_at || '',
            expected_lesson_id: dragged.lesson_id || 0,
            expected_replace_lesson_id: displaced?.lesson_id || 0,
        });
        if (data !== state.data) return true;
        const draggedLabel = data.individual ? 'Занятие' : `Тема ${dragged.n}`;
        const note = displaced ? ` · тема ${displaced.n} возвращена в список` : '';
        const warnings = (res && res.warnings) || [];
        const text = `${draggedLabel} ${state.data.individual ? 'поставлено' : 'закреплена'} на ${fmtDayMonth(day)}${note}`;
        toast(warnings.length ? `${text}. Внимание: ${warnings.join('; ')}` : text, warnings.length ? 'error' : 'ok');
        await reloadCalendar();
        return true;
    } catch (err) {
        toast(err.message, 'error');
        if (data === state.data) await reloadCalendar();
        return false;
    }
}

/* Возврат темы в банк не меняет даты остальных занятий. */
async function doUnpin(glid) {
    const data = state.data;
    const dragged = themeById(glid);
    if (!data || !dragged?.scheduled_at || dragged.can_move === false || isLocked() || !canTeachCalendar()) return;
    try {
        await api('unpin', {
            group_lesson_id: glid,
            expected_scheduled_at: dragged.scheduled_at,
            expected_lesson_id: dragged.lesson_id || 0,
        });
        toast(`Тема ${dragged.n} возвращена в пул`);
    } catch (err) {
        toast(err.message, 'error');
    }
    if (data === state.data) await reloadCalendar();
}

function attachBankDrop(bank) {
    bank.addEventListener('dragover', e => {
        // Тема из банка в банк — не операция: подсветку показываем только для календаря.
        if (!state.dragFromCalendar) return;
        e.preventDefault();
        bank.classList.add('drop-ok');
    });
    bank.addEventListener('dragleave', () => bank.classList.remove('drop-ok'));
    bank.addEventListener('drop', e => {
        if (!state.dragFromCalendar || !state.dragGlid) return;
        e.preventDefault();
        bank.classList.remove('drop-ok');
        doUnpin(state.dragGlid);
    });
}

function attachDrop(cell) {
    cell.addEventListener('dragover', e => { e.preventDefault(); cell.classList.add('drop-ok'); });
    cell.addEventListener('dragleave', () => cell.classList.remove('drop-ok'));
    cell.addEventListener('drop', e => {
        e.preventDefault();
        cell.classList.remove('drop-ok');
        if (!state.dragGlid) return;
        const glid = state.dragGlid;
        const data = state.data;
        const day = cell.dataset.day;
        if (state.data.individual) { dropIndividual(cell, glid, day); return; }
        const placed = themeById(e.target.closest('.placed-theme[data-glid]')?.dataset.glid);
        if (placed?.scheduled_at) {
            doPin(glid, day, placed.scheduled_at, placed.ends_at);
            return;
        }
        const target = e.target.closest('.kd-lesson[data-start]');
        if (target) {
            doPin(glid, day, target.dataset.start);
            return;
        }
        const slots = state.data.lessonSlots?.[day];
        if (slots?.length) {
            openCtxMenu(cell, slots.map(label => ({ v: label.slice(0, 5), label })), time => {
                if (cell.isConnected) doPin(glid, day, `${day} ${time}:00`);
            });
            return;
        }
        // Время слота — из расписания группы (lessonTimes: 'HH:MM–HH:MM').
        const start = (((state.data.lessonTimes || {})[day] || '').match(/\d{1,2}:\d{2}/) || [])[0];
        if (start) {
            doPin(glid, day, `${day} ${start}:00`);
            return;
        }
        // День без слота: время группового занятия задаёт преподаватель.
        openOffScheduleModal({
            anchor: cell,
            day,
            defaultTime: suggestLessonTime(state.data.themes, day)?.start || nearestMeetingTime(day),
            onConfirm: ({ scheduledAt, endsAt }) => data === state.data && cell.isConnected && doPin(glid, day, scheduledAt, endsAt),
        });
    });
}
