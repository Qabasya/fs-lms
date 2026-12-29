import { renderStatTile } from '../components/stat-tile.js';
import { fieldPickerHtml } from '../picker.js';
/* ══════════════════════════════════════════════════════════════════════
   Раздел «Статистика» (этап 10): показатели проведения и таблица «ученики × задания».
   Все числа приходят с сервера — клиент ничего не усредняет и не складывает. Таблица (баллы за задания, первичный и вторичный балл,
   средние первичного и вторичного балла внизу) строится из `data.table`; поиск, группа и школа фильтруют её строки на клиенте по полям строки.
   Разметка — существующая: prof-seg (сегменты), prof-stat-tile (плитки), stu-search (поиск). Сеть — createApi(window.fsProfile.exams).
   ══════════════════════════════════════════════════════════════════════ */

import { esc, emptyState, plural } from '../utils.js';
import { ajaxErrorText } from '../../common/utils.js';
import { icoCalendarBoard, icoAlert } from '../../common/icons.js';
import { createApi } from '../api.js';
import { audienceSegHtml, searchHtml, groupSelectHtml, schoolSelectHtml, rowMatches } from './exam-row-filters.js';
import {
    examConfig, examSubjects, currentSubject, setCurrentSubject, subjectPickerHtml, wireSubjectPicker, noSubjectsHtml, sessionPickerLabel,
} from './exam-common.js';


/** Порог цвета процента в сводной: от 70 — зелёный, от 40 — жёлтый, ниже — красный (как в таблице преподавателей). */
function shareClass(value) {
    if (null === value || undefined === value) { return ''; }
    if (value >= 70) { return ' exam-cell--correct'; }
    return value >= 40 ? ' exam-cell--partial' : ' exam-cell--incorrect';
}

/** Подписи вердиктов для подсказки ячейки таблицы. */
const CELL_TITLES = { correct: 'верно', partial: 'частично', incorrect: 'неверно', pending: 'на проверке' };

let root = null;
let api = null;
let data = null;
let handlers = {};
const query = { event_id: 0, session_id: 0, audience: 'all' };
// По умолчанию выбрано последнее добавленное проведение; после выбора «Все проведения» вручную оно не возвращается (до смены предмета).
let eventDefaulted = false;
// Клиентские фильтры таблицы; сбрасываются при смене проведения, сеанса и участников.
const view = { search: '', group: '', school: '' };

export function renderExamStats(r, h = {}) {
    root = r;
    handlers = h;
    const cfg = examConfig();
    if (!cfg) {
        root.innerHTML = emptyState('prof-ktp', icoAlert(30), 'Данные экзаменов недоступны', '', true);
        return;
    }
    if (!examSubjects().length) {
        root.innerHTML = noSubjectsHtml();
        return;
    }
    // Кеш чтения отключён (решение 2026-11): переключение «ученики / гости / все» и возврат на экран каждый раз читают свежие данные.
    api = createApi(cfg);
    load();
}

async function load() {
    try {
        // Первый заход: самое новое проведение выбирает сервер — один запрос вместо двух (список, потом выбранное).
        const first = !eventDefaulted;
        data = await api('getStats', { subject_key: currentSubject(), ...query, ...(examConfig().anonymousStats ? { anonymous: 1 } : {}), ...(first && !query.event_id ? { newest_event: 1 } : {}) });
        eventDefaulted = true;
        if (first && !query.event_id && data.filters.selected_event_id) {
            query.event_id = data.filters.selected_event_id;
        }
    } catch (err) {
        data = null;
        root.innerHTML = emptyState('prof-ktp', icoAlert(30), 'Не удалось загрузить статистику', ajaxErrorText(err, 'Ошибка загрузки'), true);
        return;
    }
    render();
}

function options(list, labelOf, allLabel) {
    return [{ value: 0, label: allLabel }, ...list.map(x => ({ value: x.id, label: labelOf(x) }))];
}

/** Среднее или «—»; подпись под ним — размер выборки («по 5 работам»). */
function avgTile(label, value, sample, suffix = '') {
    const hasValue = null !== value && undefined !== value;
    const note = hasValue ? `по ${sample} ${plural(sample, 'работе', 'работам', 'работам')}` : 'нет проверенных работ';
    return tile(label, hasValue ? `${value}${suffix}` : '—', note);
}

function tile(label, value, note = '') {
    return renderStatTile({ label, value, note, className: 'exam-stat-tile' });
}

function render() {
    const f = data.filters;
    const k = data.kpi;
    const fmt = data.format;

    if (!f.events.length && !data.anonymous) {
        root.innerHTML = emptyState('prof-ktp', icoCalendarBoard(34), 'Нет проведений', 'По этому предмету пока нет опубликованных проведений.');
        return;
    }

    const averages = [avgTile('Средний первичный балл', k.avg_primary, k.sample)];
    if (null !== k.avg_secondary && undefined !== k.avg_secondary) { averages.push(avgTile('Средний вторичный балл', k.avg_secondary, k.sample)); }
    if (null !== k.avg_grade && undefined !== k.avg_grade) { averages.push(avgTile('Средняя отметка', k.avg_grade, k.sample)); }

    root.innerHTML = `
        <div class="exam-stats">
            ${subjectPickerHtml(examSubjects(), currentSubject(), 'examStatsSubjectBtn')}
            <div class="exam-results-filters">
                ${data.anonymous ? '' : fieldPickerHtml(options(f.events, e => e.title, 'Все проведения'), query.event_id, 'data-filter="event_id" aria-label="Проведение"')}
                ${f.sessions.length ? `${fieldPickerHtml(options(f.sessions, s => sessionPickerLabel(s), 'Все сеансы'), query.session_id, 'data-filter="session_id" aria-label="Сеанс"')}` : ''}
                ${data.anonymous ? '' : audienceSegHtml(query.audience)}
                ${data.anonymous ? '' : searchHtml(query.audience, view.search, 'examStatsSearch') + groupSelectHtml(tableRows(), query.audience, view.group) + schoolSelectHtml(tableRows(), query.audience, view.school)}
            </div>
            ${0 === k.registered ? '<div class="exam-conduct-empty">В выбранном проведении пока нет записей.</div>' : ''}
            <div class="prof-stat-tiles exam-stat-tiles">
                ${tile('Записано', k.registered)}${tile('Начали', k.started)}${tile('Сдали', k.submitted)}${tile('Не явились', k.missed)}${tile('Ожидают проверки', k.pending_review)}
                ${data.anonymous ? '' : averages.join('')}
            </div>
            ${!data.anonymous && fmt && fmt.mixed ? '<div class="sc-notice exam-notice">В выборке работы разных форматов: средние посчитаны только по одному из них.</div>' : ''}
            <div class="prof-card exam-stats-table" id="examStatsTable">${data.anonymous ? anonymousTableHtml() : tableHtml()}</div>
        </div>`;
    wire();
}

/** Строки таблицы — из них берутся варианты групп и школ. */
function tableRows() {
    return data.table ? data.table.rows : [];
}

function visibleRows() {
    return tableRows().filter(r => rowMatches(r, { audience: 'all', search: view.search, group: view.group, school: view.school }));
}

/** Балл без лишнего «.0»; пусто — для отсутствующего значения. */
function num(value) {
    return null === value || undefined === value ? '' : String(Number(value));
}

function cellHtml(unit) {
    if (!unit || 'unanswered' === unit.status) { return '<td class="exam-cell"></td>'; }
    const text = 'pending' === unit.status ? '…' : num(unit.score);
    return `<td class="exam-cell exam-cell--${unit.status}" title="${esc(CELL_TITLES[unit.status] || '')}">${text}</td>`;
}

/** Таблица «ученики × задания»; под ней строка средних. Пустой выбор — подсказка вместо пустой рамки. */
function tableHtml() {
    const t = data.table;
    if (!t || !t.rows.length) {
        return '<div class="exam-conduct-empty">В выбранных проведениях пока нет сданных работ.</div>';
    }
    const rows = visibleRows();
    if (!rows.length) { return '<div class="exam-conduct-empty">Никого не нашли: измените поиск или фильтры.</div>'; }

    const head = `<tr><th class="exam-grid-name">ФИО</th>${t.columns.map(c => `<th>${esc(c)}</th>`).join('')}<th class="exam-grid-sum">Первичный балл</th><th class="exam-grid-sum">${esc(t.secondary_label)}</th></tr>`;
    // Строка целиком открывает проверку работы этого ученика (если есть, куда переходить).
    const body = rows.map(r => `<tr${r.attempt_id && handlers.openWorkReview ? ` class="exam-grid-row" data-attempt="${r.attempt_id}" tabindex="0"` : ''}>
            <td class="exam-grid-name">${esc(r.name)}</td>
            ${t.columns.map(c => cellHtml(r.units[c])).join('')}
            <td class="exam-grid-sum">${r.primary}</td>
            <td class="exam-grid-sum">${r.pending ? '…' : num(r.secondary)}</td>
        </tr>`).join('');
    const f = t.footer;
    const foot = `<tr class="exam-grid-foot"><td class="exam-grid-name">Средний</td>
            ${t.columns.map(() => '<td></td>').join('')}
            <td class="exam-grid-sum">${num(f.primary)}</td><td class="exam-grid-sum">${num(f.secondary)}</td></tr>`;

    const summary = summaryRows(t.columns, data.summary);
    return `<div class="exam-grid-scroll"><table class="exam-grid"><thead>${head}</thead><tbody>${body}</tbody><tfoot>${foot}${summary}</tfoot></table></div>`;
}

function anonymousTableHtml() {
    if (!data.variants?.length) { return '<div class="exam-conduct-empty">Недостаточно данных для обезличенной статистики по вариантам.</div>'; }
    return data.variants.map(variant => {
        const columns = variant.tasks.map(task => String(task.number));
        const head = `<tr><th>Задание</th>${columns.map(number => `<th>${esc(number)}</th>`).join('')}<th></th><th></th></tr>`;
        const bounds = ['0–19%', '20–39%', '40–59%', '60–79%', '80–100%'];
        const distribution = variant.distribution.length ? `<div class="prof-stat-tiles exam-stat-tiles">${variant.distribution.map((count, i) => tile(bounds[i], count)).join('')}</div>` : '';
        return `<div class="prof-card-head"><h3>${esc(variant.title)}</h3><span>${variant.kpi.submitted} ${plural(variant.kpi.submitted, 'работа', 'работы', 'работ')}</span></div>
            <div class="prof-stat-tiles exam-stat-tiles">${avgTile('Средний первичный балл', variant.kpi.avg_primary, variant.kpi.sample)}${variant.kpi.avg_grade != null ? avgTile('Средняя отметка', variant.kpi.avg_grade, variant.kpi.sample) : avgTile('Средний вторичный балл', variant.kpi.avg_secondary, variant.kpi.sample)}</div>
            ${distribution ? `<div class="prof-card-head"><h3>Распределение первичных баллов, % от максимума</h3></div>${distribution}` : ''}
            <div class="exam-grid-scroll"><table class="exam-grid"><thead>${head}</thead><tbody>${summaryRows(columns, variant.summary)}</tbody></table></div>`;
    }).join('');
}

/** Summary uses the same task columns as the student table. */
export function summaryRows(columns, summary) {
    if (!summary || !summary.works) { return ''; }
    const byNumber = new Map(summary.columns.map(c => [String(c.number), c]));
    const row = (label, field, colored = false) => `<tr class="exam-grid-foot"><th class="exam-grid-name" scope="row">${label}</th>${columns.map(number => {
        const value = byNumber.get(String(number))?.[field];
        return `<td class="exam-cell${colored ? shareClass(value) : ''}">${value == null ? '—' : esc(String(value))}</td>`;
    }).join('')}<td class="exam-grid-sum"></td><td class="exam-grid-sum"></td></tr>`;
    return row('Попытки', 'attempts') + row('Верные решения', 'correct')
        + row('Процент попыток, %', 'attempts_share', true) + row('Процент верных, %', 'correct_share', true);
}

/** Перерисовывает только таблицу: поле поиска не теряет фокус на каждой букве. */
function redrawTable() {
    const box = document.getElementById('examStatsTable');
    if (box) { box.innerHTML = tableHtml(); }
}

function wire() {
    wireSubjectPicker('examStatsSubjectBtn', examSubjects(), currentSubject(), key => {
        setCurrentSubject(key);
        Object.assign(query, { event_id: 0, session_id: 0 });
        Object.assign(view, { group: '', school: '' });
        eventDefaulted = false;
        load();
    });
    root.querySelectorAll('[data-filter]').forEach(sel => sel.addEventListener('change', () => {
        query[sel.dataset.filter] = Number(sel.value);
        if ('event_id' === sel.dataset.filter) { query.session_id = 0; }
        Object.assign(view, { group: '', school: '' });
        load();
    }));
    root.querySelectorAll('[data-audience]').forEach(btn => btn.addEventListener('click', () => {
        query.audience = btn.dataset.audience;
        Object.assign(view, { group: '', school: '' });
        load();
    }));
    const table = root.querySelector('#examStatsTable');
    const openRow = e => {
        const row = e.target.closest('tr[data-attempt]');
        if (row) { handlers.openWorkReview?.('attempt', Number(row.dataset.attempt)); }
    };
    table?.addEventListener('click', openRow);
    table?.addEventListener('keydown', e => {
        if ('Enter' === e.key || ' ' === e.key) { e.preventDefault(); openRow(e); }
    });
    root.querySelector('#examStatsSearch')?.addEventListener('input', e => { view.search = e.target.value; redrawTable(); });
    root.querySelectorAll('[data-view]').forEach(sel => sel.addEventListener('change', () => { view[sel.dataset.view] = sel.value; redrawTable(); }));
}
