/* ══════════════════════════════════════════════════════════════════════
   Этап 4 (Tasks.md): модалка урока вне расписания. Тот же drag-drop, что
   и закрепление на день со слотом (ktp.js:attachDrop), но день без штатной
   встречи группы. Преподаватель назначает время группового занятия вручную.
   Паттерн — indi-modal.js: общий поповер #profGradePop,
   позиционирование от ячейки-дня (anchor).

   Индивидуальная группа (`individual`): штатного расписания нет, любой день —
   обычный, поэтому предупреждения нет, а с `dateEditable` в модалке можно сменить
   дату — это перенос занятия (в т.ч. уже начавшегося).
   ══════════════════════════════════════════════════════════════════════ */

import { esc, toast, closeGradePop } from '../utils.js';
import { openProfileForm } from '../components/form-dismiss.js';
import { icoAlert, icoX } from '../../common/icons.js';

/**
 * @param {Object}   o
 * @param {Element}  o.anchor      Ячейка календаря, от которой позиционируется поповер
 * @param {string}   o.day         'YYYY-MM-DD' — день без слота в расписании (или текущий день занятия)
 * @param {string}   o.defaultTime 'HH:MM' — дефолт (время ближайшей встречи группы)
 * @param {string}   [o.defaultEnd] 'HH:MM' — дефолт конца (иначе начало + 1 час)
 * @param {boolean}  [o.individual] Индивидуальная группа: подсказка о штатном расписании скрыта
 * @param {boolean}  [o.dateEditable] Показать поле даты (перенос занятия на другой день)
 * @param {string}   [o.title]     Заголовок (по умолчанию — «Урок вне расписания»)
 * @param {string}   [o.saveLabel] Подпись кнопки (по умолчанию — «Назначить урок»)
 * @param {Function} o.onConfirm   ({ day, scheduledAt, endsAt }) => Promise<boolean>
 */
export function openOffScheduleModal( o ) {
    const pop = document.getElementById( 'profGradePop' );
    if ( ! pop ) { return; }

    const initTime = o.defaultTime || '15:00';
    const initTimeEnd = o.defaultEnd || addHour( initTime );
    const title = o.title || 'Урок вне расписания';
    const saveLabel = o.saveLabel || 'Назначить урок';

    pop.innerHTML = `
        <div class="gp-form gp-offsched">
        <div class="gp-form-head"><div class="gp-title">${ esc(title) }</div><button type="button" class="prof-icon-ghost" data-os="close" aria-label="Закрыть">${icoX(18)}</button></div>
        ${ o.individual ? '' : `<div class="gp-warn">${ icoAlert( 15 ) }<span>В этот день нет занятия по расписанию. Выберите время группового урока.</span></div>` }
        ${ o.dateEditable ? `<div class="gp-field"><span>Дата</span><input type="date" id="osDay" aria-label="Дата" value="${ esc(o.day) }"></div>` : '' }
        <div class="gp-field"><span>Время</span><div class="gp-time"><input type="time" id="osTime" aria-label="Время начала" value="${ esc(initTime) }"><span class="gp-dash">–</span><input type="time" id="osTimeEnd" aria-label="Время окончания" value="${ esc(initTimeEnd) }"></div></div>
        <div class="gp-row gp-form-actions">
            <button type="button" class="prof-btn prof-btn-sm" data-os="cancel">Отмена</button>
            <button type="button" class="prof-btn prof-btn-sm prof-btn-primary" data-os="save">${ esc(saveLabel) }</button>
        </div>
        </div>`;

    const $ = sel => pop.querySelector( sel );

    const closeAnchor = $('[data-os="close"]');
    let busy = false;
    const setBusy = value => {
        busy = value;
        ['save', 'cancel', 'close'].forEach(action => { $(`[data-os="${action}"]`).disabled = value; });
        ['osDay', 'osTime', 'osTimeEnd'].forEach(id => {
            const field = $(`#${id}`);
            if (field) field.disabled = value;
        });
    };
    const discard = openProfileForm(pop, o.anchor, { closeAnchor, busy: () => busy });
    $('[data-os="cancel"]').addEventListener('click', e => discard(e.currentTarget));
    closeAnchor.addEventListener('click', () => discard());
    $( '[data-os="save"]' ).addEventListener( 'click', async () => {
        if (busy) return;
        if (!o.anchor.isConnected) {
            toast('Расписание изменилось. Повторите выбор занятия.', 'error');
            closeGradePop();
            return;
        }
        const day = o.dateEditable ? $( '#osDay' ).value : o.day;
        const time = $( '#osTime' ).value;
        const timeEnd = $( '#osTimeEnd' ).value;
        if ( ! day ) { toast( 'Укажите дату', 'error' ); return; }
        if ( ! time || ! timeEnd ) { toast( 'Укажите время', 'error' ); return; }
        if ( timeEnd <= time ) { toast( 'Время окончания должно быть позже начала', 'error' ); return; }
        setBusy(true);
        try {
            const saved = await o.onConfirm({ day, scheduledAt: `${day} ${time}:00`, endsAt: `${day} ${timeEnd}:00` });
            if (saved && closeAnchor.isConnected) closeGradePop();
        } catch (err) {
            toast(err.message, 'error');
        } finally {
            if (closeAnchor.isConnected) setBusy(false);
        }
    } );

}

/** '15:00' → '16:00' — дефолт времени окончания (начало + 1 час). */
function addHour( time ) {
    const [ h, m ] = String( time ).split( ':' ).map( Number );
    if ( Number.isNaN( h ) ) { return '16:00'; }
    return `${ String( ( h + 1 ) % 24 ).padStart( 2, '0' ) }:${ String( m || 0 ).padStart( 2, '0' ) }`;
}
