/* ══════════════════════════════════════════════════════════════════════
   Карточка работы (Tasks.md, п. 7) — одна вёрстка на два экрана: список
   сдач в «Работах» (шаг 2, .wk-sub-list) и вкладка «Работы» в «Сводке по
   ученику». Одна строка: цветной бейдж типа (СР/ПР/ДЗ/КР/ЭКЗ), заголовок с
   подписью (ученик · группа или работа · статус), полоска вердиктов по
   заданиям (галочка / крестик / часы / прочерк у несданной; до 27 в ряд, размер тянется по месту),
   справа дата и время сдачи и сколько ученик потратил на работу. Колонки
   фиксированной ширины — отметки у всех карточек списка стоят друг под другом.
   Стили — profile/components/_work-card.scss.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, fmtDateTime, fmtDuration } from './utils.js';
import { icoCheck, icoCross, icoClock } from '../common/icons.js';
import { workLessonResultText } from '../common/work-lesson-result.js';

/** Бейдж → модификатор цвета (палитра — _work-card.scss). */
const BADGE_MOD = { 'СР': 'sr', 'ПР': 'pr', 'ДЗ': 'dz', 'КР': 'kr', 'ЭКЗ': 'ex' };

const MARK_ICON = {
    correct:   () => icoCheck(12),
    corrected: () => icoCheck(12),
    accepted:  () => icoCheck(12),
    incorrect: () => icoCross(11),
    pending:   () => icoClock(12),
    missed:    () => '–',
    unanswered: () => '–',
    remaining: () => '–',
};

const MARK_TITLE = { correct: 'Решено', corrected: 'Решено с исправлением', accepted: 'Принято преподавателем', incorrect: 'Не решено', pending: 'На проверке', missed: 'Не сдано', unanswered: 'Нерешено', remaining: 'К этому занятию ещё не решено' };

/**
 * @param {Object}   card
 * @param {string}   card.title       Заголовок карточки (название работы или ФИО ученика)
 * @param {string}  [card.badge]      Короткая метка типа работы (СР/ПР/ДЗ/КР/ЭКЗ)
 * @param {string[]}[card.marks]      Вердикты заданий: correct | corrected | incorrect | pending | missed
 * @param {string}  [card.subtitle]   Строка под заголовком (группа, статус и т.п.)
 * @param {Array}   [card.lessonResults] Решено за занятие и всего по теме, в порядке дат
 * @param {string}  [card.date]       ISO-дата сдачи
 * @param {number}  [card.duration]   Секунд от открытия работы до сдачи (нет замера — не выводится)
 * @param {string}  [card.sourceType] submission | attempt — для перехода в деталь (кабинет преподавателя)
 * @param {number}  [card.sourceId]   0 — сдачи нет (ДЗ с прошедшим дедлайном)
 * @param {string}  [card.url]        Ссылка на саму работу (кабинет ученика) — карточка становится ссылкой
 * @param {string}  [card.rowClass]   Класс строки (совместимость со старыми обработчиками)
 * @param {string}  [card.action]     HTML действия в колонке справа, под временем (кнопка «Засчитать» / «Отменить зачёт»)
 * @returns {string} HTML карточки; без ссылки и без сдачи — некликабельна
 */
export function workCardHtml(card) {
    const tag = card.url ? 'a' : 'div';
    const cls = ['wcard', card.rowClass, (card.url || card.sourceId) ? '' : 'wcard--static'].filter(Boolean).join(' ');
    let act = '';
    if (card.url) {
        act = ` href="${esc(card.url)}"`;
    } else if (card.sourceId) {
        act = ` role="button" tabindex="0" data-src-type="${esc(card.sourceType)}" data-src-id="${card.sourceId}"`;
    }

    const results = card.lessonResults || [];
    return `<${tag} class="${cls}"${act}>
        <span class="wcard-type">${badgeHtml(card.badge)}</span>
        <div class="wcard-main" data-tooltip-placement="anchor" data-tooltip="${esc([card.title, card.subtitle].filter(Boolean).join(' · '))}">
            <span class="wcard-title">${esc(card.title || '—')}</span>
            ${card.subtitle ? `<span class="wcard-sub">${esc(card.subtitle)}</span>` : ''}
        </div>
        ${marksHtml(card.marks)}
        <div class="wcard-when">
            <span class="wcard-date" data-tooltip-placement="anchor" data-tooltip="Последняя сдача работы">${card.date ? esc(fmtDateTime(card.date)) : '—'}</span>
            ${durationHtml(card.duration)}
            ${card.action || ''}
        </div>
        ${results.length ? `<div class="wcard-progress">${results.map(r => `<div>${esc(workLessonResultText(r, results.length > 1))}</div>`).join('')}</div>` : ''}
    </${tag}>`;
}

/**
 * Бейдж типа работы (СР/ПР/ДЗ/КР/ЭКЗ) — общий для карточек и списка «Работы».
 *
 * @param {string} badge Короткая метка типа
 * @returns {string} HTML бейджа; пустая строка без метки
 */
export function badgeHtml(badge) {
    return badge ? `<span class="wcard-badge wcard-badge--${BADGE_MOD[badge] || 'df'}">${esc(badge)}</span>` : '';
}

/**
 * Подпись статуса работы под заголовком карточки: результат, «На проверке»,
 * «Просрочено · 3/5» (сдано после срока), «Не сдано · срок …» или «Нет сдачи».
 *
 * @param {{display: string, value: string, overdue?: boolean, due_at?: string}} w
 * @returns {string}
 */
export function workStatusText(w) {
    if ('missed' === w.display) { return w.due_at ? `Не сдано · срок ${fmtDateTime(w.due_at)}` : 'Нет сдачи'; }
    if ('pending' === w.display) { return 'На проверке'; }
    const value = w.lesson_result ? `Баллы за всю работу ${w.value}` : w.value;
    return w.overdue ? `Просрочено · ${value}` : value;
}

/**
 * Чип работы в строке занятия: «ПР 3/5», «ДЗ -/3» (не приступали), «на проверке» + метка
 * «просрочено». Одна вёрстка для сводки преподавателя и посещаемости ученика.
 *
 * @param {{title: string, badge?: string, value: string, display: string, overdue?: boolean, due_at?: string|null, max_score?: number|null}} w
 * @param {string} [attrs] Атрибуты кликабельного чипа (href или role/data-*); пусто — просто подпись
 * @param {'span'|'a'} [tag]
 * @returns {string}
 */
export function workChipHtml(w, attrs = '', tag = 'span') {
    const missed = 'missed' === w.display;
    const cls    = ['sum-work', 'pending' === w.display ? 'pending' : '', w.overdue ? 'overdue' : '', missed ? 'missed' : ''].filter(Boolean).join(' ');
    let text = esc(w.value);
    if (missed) { text = `-/${w.max_score ?? '?'}`; } else if ('pending' === w.display) { text = 'на проверке'; }
    let hint = w.title;
    if (missed) { hint += w.due_at ? ` — не сдано, срок ${fmtDateTime(w.due_at)}` : ' — не приступали'; } else if (w.overdue) { hint += ' — сдано после дедлайна'; }
    if (w.lesson_result) {
        text = esc(workLessonResultText(w.lesson_result));
        hint = `${w.title} · ${workStatusText(w)}`;
        if ('pending' === w.display) { text += ' · на проверке'; }
    }

    return `<${tag} class="${cls}"${attrs ? ' ' + attrs : ''} data-tooltip-placement="anchor" data-tooltip="${esc(hint)}">${w.badge ? `<b>${esc(w.badge)}</b> ` : ''}${text}${w.overdue ? ' <span class="sum-work-late">просрочено</span>' : ''}</${tag}>`;
}

/** Затраченное время: у сдач до появления замера его нет — тогда ничего. */
function durationHtml(sec) {
    const text = fmtDuration(sec);
    return text
        ? `<span class="wcard-dur" data-tooltip-placement="anchor" data-tooltip="Всего затрачено на работу (все попытки)">${icoClock(12)}${esc(text)}</span>`
        : '';
}

export function workMarkHtml(mark, hint, attrs = '', interactive = false) {
    const kind = MARK_ICON[mark] ? mark : 'remaining';
    const tag = interactive ? 'button' : 'span';
    const title = hint || MARK_TITLE[kind];
    return `<${tag}${interactive ? ' type="button"' : ''} class="wmark wmark--${kind}" ${attrs} data-tooltip-placement="anchor" data-tooltip="${esc(title)}"${interactive ? ` aria-label="${esc(title)}"` : ''}>${MARK_ICON[kind]()}</${tag}>`;
}

export function workMarkText(mark) { return MARK_TITLE[mark] || MARK_TITLE.remaining; }

/** Полоска заданий: по значку на задание, в порядке работы. */
function marksHtml(marks) {
    // Пустой контейнер тоже нужен: он держит колонку, иначе дата съедет влево.
    if (!Array.isArray(marks) || !marks.length) { return '<div class="wcard-marks"></div>'; }

    return `<div class="wcard-marks">${marks.map((m, i) => {
        const kind = MARK_ICON[m] ? m : 'pending';
        return `<span class="wmark wmark--${kind}" data-tooltip-placement="anchor" data-tooltip="${esc(`Задание ${i + 1}: ${MARK_TITLE[kind]}`)}">${MARK_ICON[kind]()}</span>`;
    }).join('')}</div>`;
}
