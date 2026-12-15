/* ══════════════════════════════════════════════════════════════════════
   Расписание кабинета: «Сегодня / Неделя / Месяц» — общий механизм главной
   преподавателя (dashboard.js) и ученика/родителя (learner.js).

   Модуль знает только про даты: сетку недели (Пн–Вс, листается ‹ ›), календарный месяц
   (ряды по неделе, клик по числу открывает его неделю) и переключатель режимов. Что
   рисовать в строке «Сегодня» и в карточке недели/месяца, решает вызывающий — у
   преподавателя это журнал группы, у ученика урок и трансляция.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, fmtDayMonth, todayIso } from './utils.js';
import { DOW_JS, DOW_RU } from './constants.js';
import { compactSegmentHtml, bindCompactSegment, syncCompactSegment } from './segmented.js';

/**
 * Карточка «Расписание» с переключателем режимов в шапке и пустым телом, которое
 * заполняет {@link initSchedule}. Одна разметка на кабинет преподавателя и ученика.
 *
 * @returns {string}
 */
export function scheduleCardHtml(attrs = '', filters = false) {
    return `<div class="prof-card prof-sched-card"${attrs ? ' ' + attrs : ''}>
        <div class="prof-card-head">
            <h3>Расписание</h3>
            <div class="prof-seg ch-act" id="profSchedToggle">
                <button type="button" class="on" data-mode="today" aria-pressed="true">Сегодня</button>
                <button type="button" data-mode="week" aria-pressed="false">Неделя</button>
                <button type="button" data-mode="month" aria-pressed="false">Месяц</button>
            </div>
            ${filters ? '<div class="prof-sched-filters" hidden></div>' : ''}
            ${compactSegmentHtml('Выбрать режим расписания', 'Сегодня')}
        </div>
        <div id="profSchedBody" class="prof-swap"></div>
    </div>`;
}

/**
 * Подключает переключатель расписания.
 *
 * @param {object}   o
 * @param {Element}  o.toggle    Сегмент-переключатель с кнопками `data-mode="today|week|month"`.
 * @param {Element}  o.body      Контейнер, в который рисуется расписание.
 * @param {object[]} o.items     Все занятия; у каждого есть `date` ('Y-m-d').
 * @param {Function} o.todayHtml () => HTML режима «Сегодня».
 * @param {Function} o.cardHtml  (item, cssClass) => HTML карточки занятия в неделе/месяце.
 */
const MODES = ['today', 'week', 'month'];

export function readScheduleMode(userId) {
    try {
        const mode = localStorage.getItem(`fsProfScheduleMode:${userId}`);
        if (MODES.includes(mode)) return mode;
    } catch { /* Хранилище может быть недоступно. */ }
    return 'today';
}

function saveScheduleMode(userId, mode) {
    try { localStorage.setItem(`fsProfScheduleMode:${userId}`, mode); } catch { /* Без сохранения. */ }
}

export function initSchedule({ toggle, body, items, todayHtml, cardHtml, matches = () => true, onMode = () => {} }) {
    if (!toggle || !body) return () => {};
    const state = { weekOffset: 0, monthOffset: 0, date: new Date() };
    const compact = toggle.parentElement?.querySelector('.prof-compact-seg');
    const layout = toggle.closest('.prof-home-columns');
    const animations = [];
    const userId = window.fsProfile?.user?.id ?? '';
    let activeMode = null;

    bindCompactSegment(toggle, compact);

    function changeMode(mode, animate = true) {
        if (!MODES.includes(mode) || mode === activeMode) return;
        const resize = animate && layout && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const cards = resize ? [...layout.children] : [];
        const before = cards.map(card => card.getBoundingClientRect());
        const oldHeight = resize ? layout.getBoundingClientRect().height : 0;

        animations.splice(0).forEach(animation => animation.cancel());
        toggle.querySelectorAll('button').forEach(button => {
            const active = button.dataset.mode === mode;
            button.classList.toggle('on', active);
            button.setAttribute('aria-pressed', String(active));
        });
        syncCompactSegment(toggle, compact);
        onMode(mode);
        render(mode);
        activeMode = mode;
        if (animate) saveScheduleMode(userId, mode);

        if (!resize || !layout.animate) return;
        const height = layout.getBoundingClientRect().height;
        const timing = { duration: 360, easing: 'cubic-bezier(0.2, 0.7, 0.3, 1)' };
        // Высота сетки меняется плавно, текст карточек не масштабируется.
        const after = cards.map(card => card.getBoundingClientRect());
        if (height !== oldHeight) {
            animations.push(layout.animate([
                { height: `${oldHeight}px`, overflow: 'clip', alignContent: 'start' },
                { height: `${height}px`, overflow: 'clip', alignContent: 'start' },
            ], timing));
        }
        cards.forEach((card, index) => {
            const from = before[index];
            const to = after[index];
            if (!to.width || !to.height || !card.animate) return;
            const dx = from.left - to.left;
            const dy = from.top - to.top;
            const widthChanged = from.width !== to.width;
            if (!dx && !dy && !widthChanged) return;
            const first = { transform: `translate(${dx}px, ${dy}px)` };
            const last = { transform: 'none' };
            if (widthChanged) {
                Object.assign(first, { width: `${from.width}px`, boxSizing: 'border-box', overflow: 'clip' });
                Object.assign(last, { width: `${to.width}px`, boxSizing: 'border-box', overflow: 'clip' });
            }
            animations.push(card.animate([first, last], timing));
        });
    }

    const byDate = () => {
        const map = {};
        items.filter(matches).forEach((it) => { (map[it.date] = map[it.date] || []).push(it); });
        // Экзамены добавляются к занятиям отдельно, а занятия ученика могут прийти в обратном порядке.
        Object.values(map).forEach(dayItems => dayItems.sort((a, b) => String(a.start).localeCompare(String(b.start))));
        return map;
    };

    function render(mode) {
        if (mode === 'month') {
            renderMonth();
        } else if (mode === 'week') {
            renderWeek();
        } else {
            body.innerHTML = todayHtml();
        }
    }

    function renderWeek() {
        const map = byDate();
        // 7 дней недели (Пн–Вс), даже пустые. Опорный понедельник — текущая неделя
        // со сдвигом state.weekOffset (пагинация ‹ ›).
        const weekDates = datesFrom(state.weekOffset, 7);

        const grid = `<div class="prof-week-grid">${weekDates.map((date) => {
            const dayItems = map[date] || [];
            const cards = dayItems.length
                ? dayItems.map((it) => cardHtml(it, 'prof-week-card')).join('')
                : '<div class="prof-week-empty">Занятий нет</div>';
            return `<div class="prof-week-col">
                    <div class="prof-week-dow">${DOW_JS[new Date(date + 'T00:00:00').getDay()]} ${date.slice(8, 10)}.${date.slice(5, 7)}</div>
                    ${cards}
                </div>`;
        }).join('')}</div>`;

        body.innerHTML = schedNav('wnav', 'Предыдущая неделя', 'Следующая неделя', `${fmtDayMonth(weekDates[0])} – ${fmtDayMonth(weekDates[6])}`) + grid;
        body.querySelectorAll('.pwn-arrow[data-wnav]').forEach((btn) =>
            btn.addEventListener('click', () => {
                state.weekOffset += +btn.dataset.wnav;
                state.date = mondayOf(state.weekOffset);
                render('week');
            }));
    }

    /**
     * «Месяц»: календарный месяц (с 1-го по последнее число) рядами по неделе Пн–Вс;
     * хвосты соседних месяцев в крайних рядах — пустые клетки. ‹ › листают месяцы.
     * В ячейке — все занятия дня, ряд растягивается по самому загруженному дню; клик по
     * числу открывает эту неделю в режиме «Неделя».
     */
    function renderMonth() {
        const map   = byDate();
        const today = todayIso();
        const first = new Date();
        first.setHours(0, 0, 0, 0);
        first.setDate(1);
        first.setMonth(first.getMonth() + state.monthOffset);

        const year   = first.getFullYear();
        const month  = first.getMonth();
        const daysIn = new Date(year, month + 1, 0).getDate();
        const lead   = (first.getDay() + 6) % 7;            // пустые клетки до 1-го (неделя с Пн)
        const trail  = (7 - ((lead + daysIn) % 7)) % 7;     // и после последнего числа
        const prefix = `${year}-${String(month + 1).padStart(2, '0')}-`;

        const cells = [
            ...Array.from({ length: lead }, () => '<div class="prof-month-cell is-out"></div>'),
            ...Array.from({ length: daysIn }, (_, i) => {
                const date = prefix + String(i + 1).padStart(2, '0');
                const dayItems = (map[date] || []).map((it) => cardHtml(it, 'prof-month-item')).join('');

                return `<div class="prof-month-cell${date === today ? ' is-today' : ''}${date < today ? ' is-past' : ''}">
                <button type="button" class="pmc-day" data-day="${date}" aria-label="Открыть неделю ${esc(fmtDayMonth(date))}">${i + 1}</button>
                ${dayItems}
            </div>`;
            }),
            ...Array.from({ length: trail }, () => '<div class="prof-month-cell is-out"></div>'),
        ].join('');

        body.innerHTML = schedNav('mnav', 'Предыдущий месяц', 'Следующий месяц', monthLabel(first))
            + `<div class="prof-month-grid">
            ${DOW_RU.map((dow) => `<div class="prof-month-dow">${dow}</div>`).join('')}
            ${cells}
        </div>`;

        body.querySelectorAll('.pwn-arrow[data-mnav]').forEach((btn) =>
            btn.addEventListener('click', () => {
                state.monthOffset += +btn.dataset.mnav;
                state.date = new Date(year, month + Number(btn.dataset.mnav), 1);
                render('month');
            }));
        body.querySelectorAll('[data-day]').forEach((btn) => btn.addEventListener('click', () => openWeekOf(btn.dataset.day)));
    }

    /** Переключает расписание на «Неделю», в которой лежит дата. */
    function openWeekOf(date) {
        state.date = new Date(date + 'T00:00:00');
        const days = (state.date - mondayOf(0)) / 86400000;
        state.weekOffset = Math.floor(Math.round(days) / 7);

        changeMode('week');
    }

    toggle.querySelectorAll('button').forEach((b) => b.addEventListener('click', () => {
        if (b.dataset.mode === activeMode) return;
        if (b.dataset.mode === 'month') {
            const now = new Date();
            state.monthOffset = (state.date.getFullYear() - now.getFullYear()) * 12 + state.date.getMonth() - now.getMonth();
        } else if (b.dataset.mode === 'week') {
            const days = (new Date(state.date).setHours(0, 0, 0, 0) - mondayOf(0)) / 86400000;
            state.weekOffset = Math.floor(Math.round(days) / 7);
        }
        changeMode(b.dataset.mode);
    }));

    changeMode(readScheduleMode(userId), false);
    return () => render(activeMode);
}

/**
 * Строки режима «Сегодня»: идущее занятие закрепляется сверху и отделяется линией от остальных.
 * Остальные идут в прежнем порядке (по времени начала — сортирует вызывающий).
 *
 * @param {object[]} rows    Занятия дня (`live` у ученика, `state === 'now'` у преподавателя).
 * @param {Function} rowHtml (item) => HTML строки.
 */
export function todayRowsHtml(rows, rowHtml) {
    const isNow = (it) => it.live || 'now' === it.state;
    const now   = rows.filter(isNow);
    const rest  = rows.filter((it) => !isNow(it));

    return now.map(rowHtml).join('')
        + (now.length && rest.length ? '<hr class="prof-sched-now-divider">' : '')
        + rest.map(rowHtml).join('');
}

/** «Сентябрь 2026». */
function monthLabel(date) {
    const name = date.toLocaleDateString('ru-RU', { month: 'long' });
    return `${name.charAt(0).toUpperCase()}${name.slice(1)} ${date.getFullYear()}`;
}

/** Понедельник текущей недели со сдвигом на weekOffset недель. */
function mondayOf(weekOffset) {
    const monday = new Date();
    monday.setHours(0, 0, 0, 0);
    monday.setDate(monday.getDate() - ((monday.getDay() + 6) % 7) + weekOffset * 7);
    return monday;
}

/**
 * count дат подряд от понедельника недели со сдвигом weekOffset. Формат дат
 * локальный (без сдвига часового пояса, как у toISOString).
 */
function datesFrom(weekOffset, count) {
    const monday = mondayOf(weekOffset);
    const fmtIso = (dt) => `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}-${String(dt.getDate()).padStart(2, '0')}`;

    return Array.from({ length: count }, (_, i) => {
        const dt = new Date(monday);
        dt.setDate(monday.getDate() + i);
        return fmtIso(dt);
    });
}

/** Пагинатор (‹ подпись ›) над сеткой расписания. */
function schedNav(attr, prevLabel, nextLabel, label) {
    return `<div class="prof-week-nav">
        <button type="button" class="pwn-arrow" data-${attr}="-1" aria-label="${prevLabel}">‹</button>
        <div class="pwn-label">${esc(label)}</div>
        <button type="button" class="pwn-arrow" data-${attr}="1" aria-label="${nextLabel}">›</button>
    </div>`;
}
