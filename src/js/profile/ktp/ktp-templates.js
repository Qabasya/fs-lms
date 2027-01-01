import { fieldPickerHtml } from '../picker.js';
/* ══════════════════════════════════════════════════════════════════════
   КТП: HTML-шаблоны карточек и состояний. Без DOM-манипуляций и стейта:
   всё нужное (флаги, выбранный слот) приходит параметрами от ядра.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, emptyState, surnameInitials, plural } from '../utils.js';
import { icoGrip, icoCalendarBoard, icoAlert, icoCamera, icoCalendar, icoActionEdit, icoJournal } from '../../common/icons.js';

export function groupBankHeadHtml(picker) {
    return `<div class="tb-group-head"><span class="tb-group-label">Группа:</span>${picker}</div>`;
}

/** Одна кнопка публикации с общей шириной и разным состоянием. */
export function publicationButtonHtml({ assigned, open, individual, locked }) {
    if (!assigned || open || individual) return '';
    return `<button type="button" class="prof-btn prof-btn-sm ktp-publish-btn${locked ? '' : ' prof-btn-primary'}" id="ktpPublication">${locked ? 'Снять публикацию' : 'Опубликовать'}</button>`;
}

export function changeCourseButtonHtml(canAssignCourse, locked) {
    if (!canAssignCourse) return '';
    const button = `<button type="button" class="prof-btn prof-btn-sm" id="ktpChangeCourse" ${locked ? 'disabled' : ''}>Сменить курс</button>`;
    return locked ? `<span class="ktp-disabled-control" tabindex="0" data-tooltip-placement="anchor" data-tooltip="Снимите публикацию КТП, чтобы сменить курс">${button}</span>` : button;
}

/* T12.6 (D14): «1/2 · 2/2» — origin+continuation считаются одной темой. */
function partLabel(t) {
    return (t.total_parts && t.total_parts > 1) ? ` · ${t.part}/${t.total_parts}` : '';
}

/* Урок курса ещё черновик: по дате ученикам не откроется, пока его не опубликуют. */
function draftBadge(t) {
    return t.lesson_draft
        ? '<span class="tc-draft" data-tooltip-placement="anchor" data-tooltip="Урок курса не опубликован — ученикам не откроется, пока его не опубликуют">черновик</span>'
        : '';
}

export function themeCardHtml(t, draggable = true, locked = false, showDate = false) {
    draggable = draggable && !locked;
    return `<div class="prof-theme-card${locked ? ' ktp-drag-locked' : ''}" draggable="${draggable}" data-glid="${t.group_lesson_id}"${locked ? ' data-tooltip="Сначала снимите публикацию КТП" data-tooltip-placement="cursor" tabindex="0"' : ''}>
        <span class="tc-num">${esc(t.n)}${partLabel(t)}</span>
        <div class="tc-body">
            <div class="tc-title">${esc(t.topic || 'Без названия')}</div>
            <div class="tc-meta">${t.is_pinned ? '<span class="tc-pinned">закреплено</span>' : ''}${draftBadge(t)}${showDate ? '<span>' + esc(t.scheduled_at ? t.scheduled_at.slice(0, 10).split('-').reverse().join('.') : 'Не назначено') + '</span>' : ''}</div>
        </div>
        ${draggable ? `<span class="tc-grip">${icoGrip(14)}</span>` : ''}
    </div>`;
}

/** Индикатор записи занятия: зелёная камера — запись есть, красная — занятие прошло, записи нет.
    Ручная правка ссылки доступна ВСЕГДА: `group_lessons.recording_url` — поле ядра, модуль
    «Видеозаписи занятий» лишь разворачивает указатель `s3://…` в presigned-ссылку и приносит
    авто-привязку. Пряча иконку под videoEnabled, мы отбирали у преподавателя единственный
    способ добавить запись руками ровно тогда, когда хранилище недоступно (Tasks.md, п. 5) —
    флаг остался только в подсказке. */
function recordingIconHtml(t, videoEnabled) {
    if (t.recording_url || t.recording_link) {
        return `<button type="button" class="pt-recording pt-recording--ok" data-glid="${t.group_lesson_id}" data-url="${esc(t.recording_url || '')}" data-link="${esc(t.recording_link || '')}" data-tooltip-placement="anchor" data-tooltip="Есть запись занятия — изменить ссылку" aria-label="Запись занятия есть">${icoCamera(13, 'var(--ok)')}</button>`;
    }
    // Шаг «Трансляция» отменён: записи не будет, красная камера не нужна.
    if ('held' === t.status && t.is_over !== false && !t.recording_skipped && !t.broadcast_disabled) {
        const hint = videoEnabled
            ? 'Занятие прошло, записи нет — дождитесь авто-привязки или добавьте ссылку вручную'
            : 'Занятие прошло, записи нет — добавить ссылку вручную';
        return `<button type="button" class="pt-recording pt-recording--err" data-glid="${t.group_lesson_id}" data-url="" data-link="" data-tooltip-placement="anchor" data-tooltip="${esc(hint)}" aria-label="Записи нет">${icoCamera(13, 'var(--err)')}</button>`;
    }
    return '';
}

export function lessonTimesHtml(day, times, themes, editable) {
    if (!times.length) return '<span class="kd-lesson">урок</span>';
    const items = times.map(time => {
        const start = `${day} ${time.slice(0, 5)}:00`;
        const occupied = themes.some(t => t.scheduled_at === start && !['cancelled', 'moved'].includes(t.status));
        if (!editable || occupied) return `<span class="kd-lesson" data-slot="${esc(start)}">${esc(time)}</span>`;
        return `<button type="button" class="kd-lesson" data-start="${esc(start)}" aria-label="Выбрать тему на ${esc(time)}" data-tooltip-placement="anchor" data-tooltip="Выбрать тему">+ ${esc(time)}</button>`;
    });
    return `<div class="kd-times">${items.join('')}</div>`;
}

export function placedThemeHtml(t, videoEnabled, individual = false, canTeach = true, locked = false, journalLink = false) {
    const offSchedule = t.off_schedule ? ' off-schedule' : '';
    const draft = t.lesson_draft ? ' is-draft' : '';
    const isContinuation = t.part > 1;
    const canRemoveContinuation = isContinuation && t.can_move !== false;
    const canReplace = !individual && !isContinuation && (t.total_parts || 1) === 1 && !!t.lesson_id && t.can_replace !== false;
    const moreKind = !locked && canRemoveContinuation ? 'remove' : 'none';
    const canToggleBroadcast = !!t.scheduled_at && !['cancelled', 'moved'].includes(t.status);
    // #16: карточка урока = тема (жирная) / кабинет / преподаватель, друг под другом.
    // Номер убран; метка продолжения (part/total) прикреплена к теме.
    // Этап 2 (★): клик по карточке ведёт в плеер курса (teacher-режим) — карточка
    // кликабельна, только если у занятия есть контент (player_url из getCalendar).
    return `<div class="placed-theme${offSchedule}${draft}" draggable="${canTeach && !locked && t.can_move !== false}" data-glid="${t.group_lesson_id}"${canTeach && t.player_url ? ` data-url="${esc(t.player_url)}"` : ''}>
        <div class="pt-bar">
            ${journalLink ? `<button type="button" class="pt-journal" data-glid="${t.group_lesson_id}" data-tooltip="Открыть в журнале" aria-label="Открыть в журнале">${icoJournal(12)}</button>` : ''}
            ${canTeach ? `<button type="button" class="pt-deadlines" data-glid="${t.group_lesson_id}" data-tooltip-placement="anchor" data-tooltip="Дедлайны работ" aria-label="Дедлайны работ">${icoCalendar(12)}</button>` : ''}
            ${canTeach ? recordingIconHtml(t, videoEnabled) : ''}
            ${t.off_schedule ? `<span class="pt-off-schedule" data-tooltip-placement="anchor" data-tooltip="Групповой урок вне расписания">${icoAlert(11)}</span>` : ''}
            ${canTeach && (canToggleBroadcast || (!locked && (canReplace || canRemoveContinuation || individual))) ? `<button type="button" class="pt-more" data-glid="${t.group_lesson_id}" data-kind="${moreKind}"${!locked && canReplace ? ' data-replace="1"' : ''}${canToggleBroadcast ? ` data-broadcast-disabled="${t.broadcast_disabled ? 1 : 0}"` : ''} aria-label="Действия">⋮</button>` : ''}
        </div>
        <span class="pt-title">${esc(t.topic || 'Без названия')}${partLabel(t)}</span>
        ${draftBadge(t)}
        ${t.broadcast_disabled ? '<span class="pt-meta">Без трансляции</span>' : ''}
        ${t.room ? `<span class="pt-meta">${esc(t.room)}</span>` : ''}
        ${t.teacher ? `<span class="pt-meta pt-teacher">${esc(surnameInitials(t.teacher))}</span>` : ''}
    </div>`;
}

/** Карточка дополнительного занятия для части группы: одна на занятие; «⋮» открывает модалку правки. */
export function extraCardHtml(x, canTeach = true) {
    const time = (at) => String(at || '').split(' ')[1]?.slice(0, 5) || '';
    const span = x.ends_at ? `${time(x.scheduled_at)}–${time(x.ends_at)}` : time(x.scheduled_at);
    const names = (x.students || []).map(s => s.name).join(', ');
    const count = x.student_count ?? (x.students || []).length;
    return `<div class="placed-theme placed-extra" data-extra="${esc(x.extra_key)}"${canTeach && x.player_url ? ` data-url="${esc(x.player_url)}"` : ''} data-tooltip-placement="anchor" data-tooltip="${esc(x.topic || 'Доп. занятие')}${names ? ` · ${esc(names)}` : ''}">
        <div class="pt-bar">
            <span class="pt-extra-tag">доп.</span>
            ${canTeach ? `<button type="button" class="pt-more pt-extra-more" data-extra="${esc(x.extra_key)}" aria-label="Изменить дополнительное занятие">⋮</button>` : ''}
        </div>
        <span class="pt-title">${esc(x.topic || 'Без темы')}</span>
        ${x.broadcast_disabled ? '<span class="pt-meta">Без трансляции</span>' : ''}
        <span class="pt-meta">${esc(span)}${x.room ? ` · ${esc(x.room)}` : ''}</span>
        <span class="pt-meta">${count} ${plural(count, 'ученик', 'ученика', 'учеников')}</span>
    </div>`;
}

/**
 * Справка по КТП — поповер по кнопке «i» в шапке календаря: все действия с занятиями.
 * Индивидуальная группа и опубликованная КТП (правки заблокированы) получают свои наборы пунктов.
 */
export function ktpHelpHtml({ individual = false, locked = false, indiMode = false, canAssignCourse = true, canTeach = true } = {}) {
    const item = (title, text) => `<div class="kh-item"><b>${title}</b><span>${text}</span></div>`;

    if (!canTeach) {
        return `<div class="j-legend-pop ktp-help">
            ${item('Сменить курс', 'Выберите курс группы. Если КТП опубликована, сначала снимите публикацию.')}
            ${item('Расписание', 'Темы на даты назначает преподаватель.')}
        </div>`;
    }

    // Режим «Индивидуальные занятия»: сквозной календарь занятий на одного ученика по всем группам.
    if (indiMode) {
        return `<div class="j-legend-pop ktp-help">
            <span class="jlb-label">Индивидуальные занятия</span>
            ${item('Добавить', 'Клик по дню календаря: выберите группу, ученика, время, кабинет и тему.')}
            ${item('Изменить', 'Значок ✎ на занятии: дата, время, кабинет, ученик и тема.')}
            ${item('Назначить урок', 'Выберите занятие в календаре — слева появятся уроки; клик по уроку назначает его занятию. Занятия сразу видны ученику.')}
        </div>`;
    }

    if (individual) {
        return `<div class="j-legend-pop ktp-help">
            <span class="jlb-label">Занятия</span>
            ${item('Поставить занятие', 'Перетащите тему из «Темы курса» на любой день и выберите время. Занятия ученикам видны сразу.')}
            ${item('Изменить дату и время', '«⋮» на карточке → «Изменить дату и время».')}
            ${item('Открыть урок', 'Клик по карточке открывает урок в режиме преподавателя.')}
            ${item('Дедлайны и запись', 'Значок календаря — дедлайны работ; камера — ссылка на запись занятия (зелёная — запись есть, красная — занятие прошло без записи).')}
        </div>`;
    }

    return `<div class="j-legend-pop ktp-help">
        ${locked ? item('КТП опубликована', 'Чтобы менять курс, темы и даты, снимите публикацию. Дополнительные занятия, записи и дедлайны доступны всегда.') : ''}
        ${locked ? '' : `<span class="jlb-label">Темы</span>
        ${item('Назначить тему', 'Нажмите на свободное время и выберите тему или перетащите её из списка на нужный день.')}
        ${item('Перенести', 'Перетащите карточку на другой день. Для дня без занятия по расписанию выберите время группового урока.')}
        ${item('Если время занято', 'На одно занятие можно поставить одну тему. Подтвердите замену, чтобы вернуть прежнюю тему в список.')}
        ${item('Снять тему', 'Перетащите карточку обратно в «Темы курса» — даты остальных тем не изменятся.')}
        ${item('Заменить тему', 'На карточке нажмите «⋮» → «Заменить тему занятия…». Дата, посещаемость и запись сохранятся. Ответы и оценки останутся у своих тем.')}`}
        <span class="jlb-label">Дополнительные занятия</span>
        ${item('Поставить', 'Клик по любому дню календаря: выберите учеников из группы, время, кабинет и тему курса. Это одна карточка в календаре группы; программу и расписание она не меняет.')}
        ${item('Изменить', '«⋮» на карточке: состав учеников, дата, время, кабинет и тема. Ученика с решениями или отметками посещаемости убрать нельзя.')}
        <span class="jlb-label">Работа с занятием</span>
        ${item('Открыть урок', 'Клик по карточке открывает урок в режиме преподавателя.')}
        ${item('Дедлайны работ', 'Значок календаря на карточке — срок сдачи каждой работы занятия.')}
        ${item('Запись занятия', 'Значок камеры: зелёная — запись есть, красная — занятие прошло, записи нет. Клик — вставить ссылку.')}
        <span class="jlb-label">Расписание</span>
        ${item('Опубликовать', 'Фиксирует КТП: перенос и замена тем блокируются. «Снять публикацию» возвращает правки.')}
        ${canAssignCourse ? item('Сменить курс', 'Кнопка вверху: назначает группе другой курс (при опубликованной КТП недоступна).') : ''}
    </div>`;
}

/* Эпик 15: открытая группа — программа опубликована целиком и доступна ученикам
   сразу; дат/drag-drop/публикации нет, показываем темы курса списком. */
export function openProgramHtml(themes, groupHead, changeCourse, open = true) {
    return `
        <div class="prof-theme-bank ktp-open-program">
            ${groupHead}
            <div class="tb-head">
                <h3>Темы курса</h3>
                ${changeCourse}
                <span class="tbh-count">${themes.length} тем${open ? ' · открыто ученикам сразу, расписание не ведётся' : ''}</span>
            </div>
            <div class="prof-theme-list">${themes.length
                ? themes.map(t => themeCardHtml(t, false, false, !open)).join('')
                : '<div class="tb-empty">В курсе нет уроков.</div>'}</div>
        </div>`;
}

/** Чип слота инд. занятия; selectedGlid — выбранный в календаре слот (подсветка). */
export function indiSlotChip(it, selectedGlid) {
    const t = String(it.scheduled_at || '').split(' ')[1];
    const time = t ? t.slice(0, 5) : '';
    const has = !!it.lesson_id;
    const sel = String(it.group_lesson_id) === String(selectedGlid) ? ' selected' : '';
    const sub = has ? esc(it.topic || 'Без названия') : 'Урок не назначен';
    return `<div class="placed-theme indi-slot${has ? '' : ' unassigned'}${sel}" data-glid="${it.group_lesson_id}" data-tooltip-placement="anchor" data-tooltip="${esc(it.student_name || '')} · ${esc(sub)}">
        <button class="indi-edit" data-glid="${it.group_lesson_id}" data-tooltip-placement="anchor" data-tooltip="Изменить занятие" aria-label="Изменить занятие">${icoActionEdit(14)}</button>
        <span class="pt-num">${esc(time)} · ${esc(it.student_name || '—')}</span>
        <span class="pt-title">${sub}</span>
    </div>`;
}

/* ── States ───────────────────────────────────────────────────────────── */
export function emptyStateHtml(g, canAssignCourse = false) {
    if (!canAssignCourse) {
        return `<div class="prof-ktp-empty">
            <div class="ke-ico">${icoCalendarBoard(34)}</div>
            <h3>Курс данной группе еще не назначен</h3>
        </div>`;
    }
    return `<div class="prof-ktp-empty">
        <div class="ke-ico">
            ${icoCalendarBoard(34)}
        </div>
        <h3>Для группы ${esc(g.name)} не назначен курс</h3>
        <p>Выберите курс предмета — появятся темы и календарь для ручного размещения.</p>
        <div class="ke-assign">
            ${fieldPickerHtml([{ value: '', label: '— загрузка курсов… —' }], '', 'id="ktpCourseSel" aria-label="Курс"', 'ke-course-sel')}
            <button class="prof-btn prof-btn-primary" id="ktpAssignBtn" disabled>Назначить курс</button>
        </div>
    </div>`;
}

export function changeCourseHtml() {
    return `<div class="ktp-change-course">
        <p>Выберите новый курс. Темы без данных учеников будут заменены; занятия с посещаемостью и решениями останутся в КТП и журнале.</p>
        <div class="ke-assign">
            ${fieldPickerHtml([{ value: '', label: '— загрузка курсов… —' }], '', 'id="ktpCourseSel" aria-label="Новый курс"', 'ke-course-sel')}
            <button type="button" class="prof-btn prof-btn-primary" id="ktpAssignBtn" disabled>Сменить курс</button>
            <button type="button" class="prof-btn" id="ktpCancelChange">Отмена</button>
        </div>
    </div>`;
}

export function noGroupsHtml() {
    return emptyState('prof-ktp', icoCalendarBoard(34), 'Нет групп', 'За вами пока не закреплены группы.');
}

export function errorHtml(msg) {
    return emptyState('prof-ktp', icoAlert(30), 'Не удалось загрузить КТП', msg || '', true);
}
