import { fieldPickerHtml, beginFieldPickerLoad, pickerButtonHtml, beginPickerLoad, openMultiPicker } from './picker.js';
/* ══════════════════════════════════════════════════════════════════════
   Общая модалка индивидуального занятия (B2). Одно окно для создания и правки.
   Поля: группа, ученик, дата, время, кабинет, тема (урок банка → lesson_id).
   Часть полей фиксируется по контексту:
     • из «Группы»       — фиксированы группа и ученик (дата выбирается);
     • из календаря КТП  — фиксирована дата ячейки (группа/ученик выбираются);
     • правка слота      — группа фиксирована, остальное редактируется.
   Тема — выбор урока (lesson_id), не свободный текст (решение по B2).

   Режим `multi` — дополнительное занятие вне расписания для части группы: группа фиксирована,
   ученики — флажками из её состава, тема — только из курса группы; на каждого ученика
   создаётся своё занятие (`student_person_ids[]`).

   Режим `extra` — правка уже созданного дополнительного занятия (карточка календаря КТП): те же поля,
   состав учеников и тема предзаполнены, сохранение правит занятие целиком (`updateExtra`).
   `extra` = { extra_key, group_id, scheduled_at, ends_at, room_id, room, lesson_id, broadcast_url, students:[{person_id,name}] }.
   Ссылка на трансляцию (только `multi`/`extra`): подставляется ссылка группы (`groups[].broadcast_url`), преподаватель вправе её сменить.

   Вызов: openIndiModal({ api, anchor, groups, multi?, extra?, fixed:{date?,group?,student?},
                          edit?:{glid,group_id,student_person_id,student_name,
                                 date,time,room_id,room_name,lesson_id}, onSaved }).
   `api` — createApi(cfg) вызывающего экрана; его конфиг должен содержать действия
   getRoster / getFreeRooms / lessonCandidates / createIndividual / updateIndividual (+ updateExtra для `extra`).
   ══════════════════════════════════════════════════════════════════════ */

import { icoX } from '../common/icons.js';
import { openProfileForm } from './components/form-dismiss.js';
import { confirmPopover } from '../common/components/popconfirm.js';
import { esc, toast, todayIso, closeGradePop, fmtDate, closeCtxMenu } from './utils.js';

export function openIndiModal( o ) {
    const pop = document.getElementById( 'profGradePop' );
    if ( ! pop ) { return; }

    const api    = o.api;
    const edit   = o.edit || null;
    const extra  = o.extra || null;
    const fx     = o.fixed || {};
    const groups = o.groups || [];

    const initGroup   = edit ? edit.group_id : ( extra ? extra.group_id : ( fx.group ? fx.group.id : ( groups[ 0 ] && groups[ 0 ].id ) ) );
    const initStudent = edit ? edit.student_person_id : ( fx.student ? fx.student.person_id : 0 );
    const initDate    = edit ? edit.date : ( extra ? datePart( extra.scheduled_at ) : ( fx.date || todayIso() ) );
    const initTime    = edit ? ( edit.time || '15:00' ) : ( extra ? ( timePart( extra.scheduled_at ) || '15:00' ) : '15:00' );
    const initTimeEnd = edit ? ( edit.time_end || addHour( initTime ) ) : ( extra ? ( timePart( extra.ends_at ) || addHour( initTime ) ) : addHour( initTime ) );
    const initRoom    = edit ? String( edit.room_id || '' ) : ( extra ? String( extra.room_id || '' ) : '' );
    const initLesson  = edit ? String( edit.lesson_id || '' ) : ( extra ? String( extra.lesson_id || '' ) : '' );

    const multi        = ( !! o.multi || !! extra ) && ! edit; // доп. занятие для части группы
    // Ссылка на трансляцию: по умолчанию — ссылка группы; своя у занятия подменяет её.
    const groupStream  = ( groups.find( g => g.id === initGroup ) || {} ).broadcast_url || '';
    const initStream   = ( extra && extra.broadcast_url ) || groupStream;
    const groupFixed   = !! fx.group || !! edit || !! extra;   // группа не меняется
    const studentFixed = !! fx.student;            // ученик фиксирован (из «Группы»)
    const dateFixed    = !! fx.date && ! edit && ! extra; // дата фиксирована (ячейка календаря)

    pop.innerHTML = `
        <div class="gp-form gp-indi">
        <div class="gp-form-head"><div class="gp-title">${ edit ? 'Редактирование занятия' : ( extra ? 'Редактирование дополнительного занятия' : ( multi ? 'Дополнительное занятие' : 'Индивидуальное занятие' ) ) }</div><button type="button" class="prof-icon-ghost" data-gi="close" aria-label="Закрыть">${icoX(18)}</button></div>
        ${ groupFixed
            ? `<input type="hidden" id="giGroup" value="${ initGroup }">`
            : `<label class="gp-field"><span>Группа</span>${fieldPickerHtml(groups.map(g => ({ value: g.id, label: g.name })), initGroup, 'id="giGroup" aria-label="Группа"')}</label>` }
        ${ multi
            ? `<div class="gp-field"><span>Ученики</span>${pickerButtonHtml('Загрузка…', { id: 'giStudents', ariaLabel: 'Ученики', className: 'kp-field-picker', popup: 'dialog' })}</div>`
            : studentFixed
            ? `<div class="gp-field"><span>Ученик</span><b class="gp-fixed">${ esc( fx.student.name || '' ) }</b><input type="hidden" id="giStudent" value="${ initStudent }"></div>`
            : `<label class="gp-field"><span>Ученик</span>${fieldPickerHtml([{ value: '', label: '— загрузка… —' }], '', 'id="giStudent" aria-label="Ученик"')}</label>` }
        ${ dateFixed
            ? `<div class="gp-field"><span>Дата</span><b class="gp-fixed">${ esc( fmtDate( initDate ) ) }</b><input type="hidden" id="giDate" value="${ initDate }"></div>`
            : `<label class="gp-field"><span>Дата</span><input type="date" id="giDate" value="${ initDate }"></label>` }
        <div class="gp-field"><span>Время</span><div class="gp-time"><input type="time" id="giTime" aria-label="Время начала" value="${ initTime }"><span class="gp-dash">–</span><input type="time" id="giTimeEnd" aria-label="Время окончания" value="${ initTimeEnd }"></div></div>
        <label class="gp-field"><span>Кабинет</span>${fieldPickerHtml([{ value: '', label: 'Без кабинета' }], '', 'id="giRoom" aria-label="Кабинет"')}</label>
        <label class="gp-field"><span>Тема</span>${fieldPickerHtml([{ value: '', label: '— без темы —' }], '', 'id="giLesson" aria-label="Тема"')}</label>
        ${ multi ? `<label class="gp-field"><span>Ссылка на трансляцию</span><input type="url" id="giStream" value="${ esc( initStream ) }" placeholder="https://…"></label>` : '' }
        <div class="gp-row gp-form-actions">
            <button type="button" class="prof-btn prof-btn-sm" data-gi="cancel">Отмена</button>
            <div class="gp-session-buttons">
            ${ extra ? '<button type="button" class="prof-btn prof-btn-sm prof-btn-danger" data-gi="delete">Отменить занятие</button>' : '' }
            <button type="button" class="prof-btn prof-btn-sm prof-btn-primary" data-gi="save">${ edit || extra ? 'Сохранить' : 'Создать' }</button>
            </div>
        </div>
        </div>`;

    const $ = sel => pop.querySelector( sel );
    const studentPicker = $( '#giStudents' );
    const closeAnchor = $('[data-gi="close"]');
    let dirty = false;
    let busy = false;
    const fieldIds = ['giGroup', 'giStudent', 'giStudents', 'giDate', 'giTime', 'giTimeEnd', 'giRoom', 'giLesson', 'giStream'];
    let disabledBySave = [];
    const setBusy = value => {
        busy = value;
        if (value) {
            const controls = [
                ...fieldIds.map(id => $(`#${id}`)),
                ...['save', 'delete', 'close', 'cancel'].map(action => $(`[data-gi="${action}"]`)),
            ];
            disabledBySave = controls.filter(control => control && !control.disabled);
            disabledBySave.forEach(control => { control.disabled = true; });
        } else {
            disabledBySave.forEach(control => { control.disabled = false; });
            disabledBySave = [];
        }
    };
    fieldIds.filter(id => id !== 'giStudents').forEach(id => {
        const field = $(`#${id}`);
        field?.addEventListener('input', () => { dirty = true; });
        field?.addEventListener('change', () => { dirty = true; });
    });
    const closeStudentPicker = () => {
        if ( studentPicker?.getAttribute( 'aria-expanded' ) === 'true' ) { closeCtxMenu(); }
    };
    const groupId     = () => Number( $( '#giGroup' ).value ) || initGroup;
    const scheduledAt = () => {
        const date = $( '#giDate' ).value;
        const time = $( '#giTime' ).value;
        return date && time ? `${ date } ${ time }:00` : '';
    };
    const endsAt = () => {
        const date = $( '#giDate' ).value;
        const time = $( '#giTimeEnd' ).value;
        return date && time ? `${ date } ${ time }:00` : '';
    };

    // Свободные кабинеты по предмету группы + окну времени; текущий кабинет правки
    // добавляем принудительно (он «занят» самим этим занятием).
    const loadRooms = async () => {
        const sel = $( '#giRoom' );
        const finish = beginFieldPickerLoad(sel, loadRooms);
        const at  = scheduledAt();
        if ( ! at ) { finish([{ value: '0', label: 'Без кабинета' }]); return; }
        try {
            // Доп. занятия делят кабинет с другими занятиями (по 2 ученика из четырёх групп в одной аудитории): занятость экзаменом скрывает кабинет, занятость занятиями — нет.
            const d = await api( 'getFreeRooms', Object.assign( { group_id: groupId(), scheduled_at: at, ends_at: endsAt() }, multi ? { shared: 1 } : {} ) );
            const rooms = ( d && d.rooms ) || [];
            const options = [{ value: '0', label: 'Без кабинета' }, ...rooms.map(r => ({ value: r.id, label: r.name }))];
            if ((edit || extra) && initRoom && !rooms.some(r => String(r.id) === initRoom)) {
                options.push({ value: initRoom, label: (edit || extra).room_name || (edit || extra).room || 'Кабинет' });
            }
            finish(options, initRoom);
        } catch { finish([], '', 'Ошибка загрузки кабинетов'); }
    };

    // Темы (уроки предмета группы, курс-первыми).
    const loadLessons = async () => {
        const sel = $( '#giLesson' );
        const finish = beginFieldPickerLoad(sel, loadLessons);
        try {
            const d = await api( 'lessonCandidates', multi ? { group_id: groupId(), course_only: 1 } : { group_id: groupId() } );
            const lessons = ( d && d.lessons ) || [];
            finish([{ value: '', label: '— без темы —' }, ...lessons.map(l => ({ value: l.id, label: l.title || 'Без названия' }))], initLesson);
        } catch { finish([], '', 'Ошибка загрузки тем'); }
    };

    // Ученики выбранной группы (если ученик не фиксирован).
    const loadStudents = async () => {
        if ( multi ) { return loadStudentChecks(); }
        if ( studentFixed ) { return; }
        const sel = $( '#giStudent' );
        const finish = beginFieldPickerLoad(sel, loadStudents);
        try {
            const d = await api( 'getRoster', { group_id: groupId() } );
            const students = ( d && d.students ) || [];
            finish(students.length
                ? students.map(s => ({ value: s.person_id, label: s.name }))
                : [{ value: '', label: '— нет учеников —' }], initStudent);
        } catch { finish([], '', 'Ошибка загрузки учеников'); }
    };

    let selected = extra ? extra.students.map( s => Number( s.person_id ) ) : [];
    let roster = [];
    const studentSummary = ( options ) => {
        if ( ! options.length ) { return 'В группе нет учеников'; }
        const count = options.filter( option => selected.includes( option.value ) ).length;
        if ( ! count ) { return 'Выберите учеников'; }
        return count === options.length ? 'Все ученики' : `Выбрано: ${ count } из ${ options.length }`;
    };
    studentPicker?.addEventListener( 'click', () => {
        openMultiPicker( studentPicker, roster, selected, values => {
            const next = values.map(Number);
            if (next.length !== selected.length || next.some(id => !selected.includes(id))) dirty = true;
            selected = next;
            studentPicker.querySelector( '.kp-txt' ).textContent = studentSummary( roster );
        } );
    } );

    const loadStudentChecks = async () => {
        closeStudentPicker();
        studentPicker.disabled = false;
        const finish = beginPickerLoad( studentPicker, loadStudentChecks );
        try {
            const d = await api( 'getRoster', { group_id: groupId() } );
            const options = ( d?.students || [] ).map( s => ({ value: Number( s.person_id ), label: s.name }) );
            if ( ! pop.classList.contains( 'open' ) || ! finish( studentSummary( options ) ) ) { return; }
            roster = options;
            studentPicker.disabled = ! roster.length;
        } catch {
            if ( pop.classList.contains( 'open' ) ) { finish( '', 'Ошибка загрузки учеников' ); }
        }
    };

    if ( ! groupFixed ) {
        $( '#giGroup' ).addEventListener( 'change', () => { dirty = true; loadStudents(); loadRooms(); loadLessons(); } );
    }
    if ( ! dateFixed ) {
        $( '#giDate' ).addEventListener( 'change', () => { dirty = true; loadRooms(); } );
    }
    $( '#giTime' ).addEventListener( 'change', () => { dirty = true; loadRooms(); } );
    $( '#giTimeEnd' ).addEventListener( 'change', () => { dirty = true; loadRooms(); } );

    const discard = openProfileForm(pop, o.anchor, { busy: () => busy, closeAnchor, dirty: () => dirty });
    const cancel = event => { closeStudentPicker(); discard(event.currentTarget || closeAnchor); };
    $('[data-gi="cancel"]').addEventListener('click', cancel);
    closeAnchor.addEventListener('click', cancel);
    if ( extra ) {
        $( '[data-gi="delete"]' ).addEventListener( 'click', async () => {
            if ( ! await confirmPopover( $( '[data-gi="delete"]' ), 'Отменить дополнительное занятие? Ученики получат оповещение.', 'Отменить занятие', { danger: true } ) ) { return; }
            if (busy) return;
            setBusy(true);
            try {
                await api( 'deleteExtra', { group_id: groupId(), extra_key: extra.extra_key } );
                if (closeAnchor.isConnected) closeGradePop();
                toast( 'Дополнительное занятие отменено' );
                if ( o.onSaved ) { o.onSaved(); }
            } catch ( err ) { toast( err.message, 'error' ); }
            finally { if (closeAnchor.isConnected) setBusy(false); }
        } );
    }
    $( '[data-gi="save"]' ).addEventListener( 'click', async () => {
        if (busy) return;
        closeStudentPicker();
        if ($('.kp-field-picker[aria-busy="true"]')) { toast('Дождитесь загрузки списков', 'error'); return; }
        const failed = $('.kp-field-picker[aria-invalid="true"]');
        if (failed) { failed.focus(); toast('Повторите загрузку списка', 'error'); return; }
        const at        = scheduledAt();
        const chosen    = selected;
        const studentId = multi ? 0 : ( studentFixed ? initStudent : ( Number( $( '#giStudent' ).value ) || 0 ) );
        const roomVal   = $( '#giRoom' ).value;
        const lessonVal = $( '#giLesson' ).value;
        // Ссылка группы не копируется в занятие: пусто = «как у группы», и смена ссылки группы дойдёт до занятия.
        const streamVal = multi ? $( '#giStream' ).value.trim() : '';
        const stream    = streamVal === groupStream ? '' : streamVal;
        if ( ! at ) { toast( 'Укажите дату и время начала', 'error' ); return; }
        if (!endsAt() || endsAt() <= at) { toast('Время окончания должно быть позже начала', 'error'); return; }
        if ( multi && ( ! roster.length || ! chosen.length ) ) { toast( 'Выберите хотя бы одного ученика', 'error' ); return; }
        if ( ! multi && ! studentId ) { toast( 'Выберите ученика', 'error' ); return; }
        setBusy(true);
        try {
            if ( extra ) {
                await api( 'updateExtra', {
                    group_id:           groupId(),
                    extra_key:          extra.extra_key,
                    student_person_ids: chosen,
                    scheduled_at:       at,
                    ends_at:            endsAt(),
                    room_id:            roomVal,
                    lesson_id:          lessonVal,
                    broadcast_url:      stream,
                } );
                toast( 'Дополнительное занятие обновлено' );
            } else if ( edit ) {
                await api( 'updateIndividual', {
                    group_lesson_id:   edit.glid,
                    scheduled_at:      at,
                    ends_at:           endsAt(),
                    room_id:           roomVal,
                    student_person_id: studentId,
                    lesson_id:         lessonVal,
                } );
                toast( 'Занятие обновлено' );
            } else {
                await api( 'createIndividual', Object.assign( {
                    group_id:     groupId(),
                    scheduled_at: at,
                    ends_at:      endsAt(),
                    room_id:      roomVal,
                    lesson_id:    lessonVal,
                }, multi ? { student_person_ids: chosen, broadcast_url: stream } : { student_person_id: studentId } ) );
                toast( multi ? 'Дополнительное занятие создано' : 'Индивидуальное занятие создано' );
            }
            if (closeAnchor.isConnected) closeGradePop();
            if ( o.onSaved ) { o.onSaved(); }
        } catch ( err ) { toast( err.message, 'error' ); }
        finally { if (closeAnchor.isConnected) setBusy(false); }
    } );
    loadStudents();
    loadRooms();
    loadLessons();
}

/** 'YYYY-MM-DD HH:MM:SS' → 'YYYY-MM-DD'. */
function datePart( at ) { return String( at || '' ).slice( 0, 10 ); }

/** 'YYYY-MM-DD HH:MM:SS' → 'HH:MM' ('' — времени нет). */
function timePart( at ) { return String( at || '' ).split( ' ' )[ 1 ]?.slice( 0, 5 ) || ''; }

/** '15:00' → '16:00' — дефолт времени окончания (начало + 1 час). */
function addHour( time ) {
    const [ h, m ] = String( time ).split( ':' ).map( Number );
    if ( Number.isNaN( h ) ) { return '16:00'; }
    return `${ String( ( h + 1 ) % 24 ).padStart( 2, '0' ) }:${ String( m || 0 ).padStart( 2, '0' ) }`;
}
