import { fieldPickerHtml } from '../picker.js';
/* ══════════════════════════════════════════════════════════════════════
   Форма сеанса экзамена (этап 4.3): одна форма для кнопки «+ Сеанс», для перетаскивания варианта на день и для правки.
   Поповер `prof-grade-pop` + `gp-form` — как у индивидуального занятия (indi-modal.js).

   Поля: дата, время начала, вариант, кабинет. Окончание считается из длительности формата варианта и показывается рядом с временем начала.
   Число мест берётся из кабинета. Ответственного выбирает администратор из преподавателей предмета.
   «Отображать у учеников» (по умолчанию да): выключено — сеанс видят и записываются на него только гости; выключить можно, лишь когда
   в проведении включена запись гостей по ссылкам школ (иначе флажок заблокирован).
   Ошибка сервера показывается внутри формы, введённое не теряется.

   Вызов: openSessionForm({ api, anchor, event, variants, rooms, fixed:{date?, assessmentId?}, edit?, onSaved }).
   ══════════════════════════════════════════════════════════════════════ */

import { esc, toast, closeGradePop, fmtDate, plural } from '../utils.js';
import { icoX } from '../../common/icons.js';
import { openExamForm } from './exam-form-dismiss.js';
import { confirmPopover } from '../../common/components/popconfirm.js';
import { endTime } from './exam-common.js';
import { openMoveSessionForm, openCancelSessionForm } from './exam-session-actions.js';

const DEFAULT_TIME = '10:00';
import { variantAvailabilityHtml } from './exam-common.js';

const STALE_CODE = 'X-STALE';
const LOCKED_TEXT = 'Сеанс уже начат: время, вариант и кабинет менять нельзя, показ ученикам — можно.';
const PEOPLE_TEXT = 'В сеансе есть участники: перенос и отмена — с причиной, участники получат уведомление.';
const STALE_TEXT = 'Сеанс изменили в другой вкладке. Обновите календарь.';

function variantOptions(variants) {
    return variants.map(v => ({ value: v.id, label: v.title }));
}

/* Кабинет сеанса, который уже нельзя выбрать (отключён, без вместимости), остаётся в списке. */
function roomOptions(rooms, edit) {
    const list = rooms.map(r => ({ value: r.id, label: `${r.name} · ${r.seats} ${plural(r.seats, 'место', 'места', 'мест')}` }));
    if (edit && edit.room_id && !rooms.some(r => String(r.id) === String(edit.room_id))) {
        list.push({ value: edit.room_id, label: edit.room_name || 'Кабинет' });
    }
    return [{ value: '', label: '— выберите кабинет —' }, ...list];
}

export function openSessionForm(o) {
    const pop = document.getElementById('profGradePop');
    if (!pop) { return; }

    const { api, event, variants = [], rooms = [], responsibleChoices = [], canAssignResponsible = false, onSaved } = o;
    const edit = o.edit || null;
    const fixed = o.fixed || {};
    const completed = !!edit && (edit.status === 'completed' || event.status === 'completed');
    const locked = !!(edit && edit.is_locked) || completed;
    const cancelled = event.status === 'cancelled' || !!(edit && 'cancelled' === edit.status);
    // Заморожен: сеанс отменён — сохранить нельзя. Начатый сеанс сохраняется, но только показ ученикам: время, вариант и кабинет заблокированы. Удалить можно отменённый сеанс и сеанс без записанных
    // (в том числе если все записавшиеся отменили записи). Участники: есть записанные на живой сеанс.
    const frozen = cancelled;
    const hasPeople = !!edit && !cancelled && !completed && Number(edit.occupied) > 0;

    const initDate = edit ? edit.date : (fixed.date || event.period_from);
    const initTime = edit ? edit.time_start : DEFAULT_TIME;
    const initVariant = edit ? edit.assessment_id : (fixed.assessmentId || event.default_assessment_id || (variants[0] && variants[0].id) || '');
    const initRoom = edit ? edit.room_id : (rooms.length === 1 ? rooms[0].id : '');
    const responsibleOptions = responsibleChoices.map(teacher => ({ value: teacher.id, label: teacher.name }));
    const currentResponsible = edit?.responsible_user_id || '';
    if (currentResponsible && !responsibleChoices.some(teacher => String(teacher.id) === String(currentResponsible))) {
        responsibleOptions.push({ value: currentResponsible, label: `${edit.responsible_name || 'Прежний ответственный'} (требуется назначить)` });
    }
    const initResponsible = edit ? currentResponsible : (responsibleChoices.length === 1 ? responsibleChoices[0].id : '');
    const dateFixed = !!fixed.date && !edit;
    const lockAttr = locked ? ' disabled' : '';
    const guestsOn = !!event.guest_registration_enabled;
    const initVisible = edit ? edit.visible_to_students !== false : true;

    pop.innerHTML = `
        <div class="gp-form gp-indi gp-exam">
        <div class="gp-form-head"><div class="gp-title">${edit ? 'Правка сеанса' : 'Сеанс экзамена'}</div><button type="button" class="prof-icon-ghost" data-es="close" aria-label="Закрыть">${icoX(18)}</button></div>
        ${locked ? `<div class="gp-warn">${esc(completed ? 'Сеанс завершён. Можно передать проверку работ другому преподавателю.' : LOCKED_TEXT)}</div>` : ''}
        ${hasPeople ? `<div class="gp-warn">${esc(PEOPLE_TEXT)}</div>` : ''}
        ${dateFixed
            ? `<div class="gp-field"><span>Дата</span><b class="gp-fixed">${esc(fmtDate(initDate))}</b><input type="hidden" id="esDate" value="${esc(initDate)}"></div>`
            : `<label class="gp-field"><span>Дата</span><input type="date" id="esDate" value="${esc(initDate)}" min="${esc(event.period_from)}" max="${esc(event.period_to)}"${lockAttr}></label>`}
        <div class="gp-field"><span>Время</span><div class="gp-time"><input type="time" id="esTime" value="${esc(initTime)}" aria-label="Время начала"${lockAttr}><span class="gp-dash">–</span><b class="gp-fixed" id="esEnd" title="Окончание: по длительности варианта"></b></div></div>
        <label class="gp-field"><span>Вариант</span>${fieldPickerHtml(variantOptions(variants), initVariant, 'id="esVariant" aria-label="Вариант"' + lockAttr)}</label>
        ${variantAvailabilityHtml(o.unavailableVariants)}
        <div class="gp-field" id="esAdditionalRow" hidden><span>Дополнительные варианты</span><div id="esAdditional"></div></div>
        <label class="gp-field"><span>Кабинет</span>${fieldPickerHtml(roomOptions(rooms, edit), initRoom, 'id="esRoom" aria-label="Кабинет"' + lockAttr)}</label>
        ${canAssignResponsible ? `<label class="gp-field"><span>Ответственный преподаватель</span>${fieldPickerHtml([{ value: '', label: '— выберите преподавателя —' }, ...responsibleOptions], initResponsible, 'id="esResponsible" aria-label="Ответственный преподаватель"' + (cancelled ? ' disabled' : ''))}</label>` : ''}
        ${canAssignResponsible && !responsibleChoices.length ? '<div class="gp-hint">У предмета нет действующих преподавателей с правом проведения экзамена.</div>' : ''}
        <label class="gp-field"><span>Отображать у учеников</span><input type="checkbox" id="esVisible" ${initVisible || !guestsOn ? 'checked' : ''}${!guestsOn || cancelled || completed ? ' disabled' : ''}></label>
        ${guestsOn ? '' : '<div class="gp-hint">Скрыть сеанс от учеников можно, когда в настройках проведения включена запись гостей по ссылкам школ.</div>'}
        <div class="gp-error" id="esError" role="alert" hidden></div>
        <div class="gp-row gp-form-actions gp-session-actions">
            <button type="button" class="prof-btn prof-btn-sm" data-es="cancel">${frozen ? 'Закрыть' : 'Отмена'}</button>
            <div class="gp-session-buttons">
            ${frozen || (completed && !canAssignResponsible) ? '' : `<button type="button" class="prof-btn prof-btn-sm prof-btn-primary" data-es="save">${edit ? 'Сохранить' : 'Добавить'}</button>`}
            ${hasPeople ? '<button type="button" class="prof-btn prof-btn-sm prof-btn-primary" data-es="move">Перенести сеанс</button><button type="button" class="prof-btn prof-btn-sm" data-es="cancel-session">Отменить сеанс</button>' : ''}
            ${edit && !locked && !hasPeople ? '<button type="button" class="prof-btn prof-btn-sm" data-es="delete">Удалить сеанс</button>' : ''}
            </div>
        </div>
        </div>`;

    const $ = sel => pop.querySelector(sel);
    const durationOf = () => {
        const v = variants.find(x => String(x.id) === $('#esVariant').value);
        return v ? Number(v.duration_minutes) : NaN;
    };
    let additional = new Set((edit?.additional_assessment_ids || []).map(String));
    const refreshAdditional = () => {
        const main = variants.find(v => String(v.id) === $('#esVariant').value);
        const isHybrid = main?.hybrid === true;
        $('#esAdditionalRow').hidden = !isHybrid;
        const options = isHybrid ? variants.filter(v => v.kind === main.kind && String(v.id) !== String(main.id)) : [];
        additional = new Set(options.filter(v => additional.has(String(v.id))).map(v => String(v.id)));
        $('#esAdditional').innerHTML = options.map(v => `<label class="gp-field"><input type="checkbox" value="${esc(v.id)}" ${additional.has(String(v.id)) ? 'checked' : ''}${lockAttr}><span>${esc(v.title)}</span></label>`).join('');
    };
    $('#esAdditional').addEventListener('change', () => { additional = new Set(Array.from($('#esAdditional').querySelectorAll('input:checked'), input => input.value)); });
    const refreshDerived = () => {
        const end = endTime($('#esTime').value, durationOf());
        $('#esEnd').textContent = end || '—';
    };
    const showError = (text, withRefresh = false) => {
        const box = $('#esError');
        box.hidden = false;
        box.innerHTML = esc(text) + (withRefresh ? ' <button type="button" class="prof-btn prof-btn-sm" data-es="refresh">Обновить</button>' : '');
        const refresh = box.querySelector('[data-es="refresh"]');
        if (refresh) { refresh.addEventListener('click', () => { closeGradePop(); onSaved(); }); }
    };
    const setBusy = busy => pop.querySelectorAll('[data-es]').forEach(btn => { btn.disabled = busy; });
    const fail = err => {
        setBusy(false);
        showError(STALE_CODE === err.code ? STALE_TEXT : err.message, STALE_CODE === err.code);
    };

    $('#esTime').addEventListener('input', refreshDerived);
    $('#esVariant').addEventListener('change', () => { refreshAdditional(); refreshDerived(); });
    $('#esRoom').addEventListener('change', refreshDerived);
    refreshAdditional();
    refreshDerived();



    const peopleAction = (selector, open) => $(selector)?.addEventListener('click', e => discard(e.currentTarget, () => open({ api, anchor: o.anchor, session: edit, rooms, onDone: onSaved })));
    peopleAction('[data-es="move"]', openMoveSessionForm);
    peopleAction('[data-es="cancel-session"]', openCancelSessionForm);

    const save = $('[data-es="save"]');
    if (save) {
        save.addEventListener('click', async () => {
            const params = {
                event_id: event.id,
                date: $('#esDate').value,
                time: $('#esTime').value,
                assessment_id: $('#esVariant').value,
                room_id: $('#esRoom').value,
                visible_to_students: $('#esVisible').checked ? 1 : 0,
            };
            const responsible = $('#esResponsible')?.value;
            const changingResponsible = canAssignResponsible && String(responsible || '') !== String(currentResponsible);
            if (canAssignResponsible && (!edit || changingResponsible) && !responsible) { showError('Выберите ответственного преподавателя.'); return; }
            if (!$('#esAdditionalRow').hidden) params.additional_assessment_ids = additional.size ? [...additional] : [0];
            if (edit) { params.session_id = edit.id; params.version = edit.version; }
            const otherChanges = edit && (String(params.date) !== String(edit.date) || String(params.time) !== String(edit.time_start)
                || String(params.assessment_id) !== String(edit.assessment_id) || String(params.room_id) !== String(edit.room_id)
                || JSON.stringify([...additional]) !== JSON.stringify((edit.additional_assessment_ids || []).map(String)));
            const visibilityChanged = !$('#esVisible').disabled && params.visible_to_students !== Number(initVisible);
            const responsibleOnly = edit && changingResponsible && !visibilityChanged && (locked || !otherChanges);
            if (completed && !responsibleOnly) { showError('Выберите нового ответственного преподавателя.'); return; }
            if (!responsibleOnly) {
                if (!params.date || !params.time) { showError('Укажите дату и время начала.'); return; }
                if (!params.assessment_id) { showError('Выберите вариант.'); return; }
                if (!params.room_id) { showError('Выберите кабинет.'); return; }
            }
            if (canAssignResponsible && (!edit || changingResponsible)) params.responsible_user_id = responsible;

            setBusy(true);
            try {
                await api('saveSession', responsibleOnly ? { event_id: event.id, session_id: edit.id, version: edit.version, responsible_user_id: responsible, responsible_only: 1 } : params);
            } catch (err) { fail(err); return; }
            closeGradePop();
            toast(edit ? 'Сеанс сохранён' : 'Сеанс добавлен');
            onSaved();
        });
    }

    const del = $('[data-es="delete"]');
    if (del) {
        del.addEventListener('click', async () => {
            const ok = await confirmPopover(del, 'Удалить сеанс? Он будет удалён без возможности восстановления.', 'Удалить сеанс', { danger: true });
            if (!ok) { return; }
            setBusy(true);
            try {
                await api('deleteSession', { session_id: edit.id });
            } catch (err) { fail(err); return; }
            closeGradePop();
            toast('Сеанс удалён');
            onSaved();
        });
    }

    const discard = openExamForm(pop, o.anchor, {
        busy: () => $('[data-es="close"]').disabled,
        closeAnchor: $('[data-es="close"]'),
    });
    $('[data-es="close"]').addEventListener('click', e => discard(e.currentTarget));
    $('[data-es="cancel"]').addEventListener('click', e => discard(e.currentTarget));
}
