import { esc } from '../utils.js';
import { icoBook, icoCamera, icoClock, icoDocCheck, icoFile, icoHome, icoJournal, icoPlus, icoX, icoGear, icoChevronLeft, icoChevronRight, icoPencil } from '../../common/icons.js';

export const types = {
    text: ['Лекция', icoFile, 'Текст и формулы'],
    independent: ['Самостоятельная работа', icoClock, 'Проверка знаний'],
    survey: ['Опрос', icoJournal, 'Вопросы с вариантами'],
    practice: ['Практика', icoBook, 'Проверка каждого ответа'],
    homework: ['Домашняя работа', icoHome, 'Самостоятельное выполнение'],
    video: ['Видео', icoCamera, 'Ссылка на видео'],
    assessment: ['Экзамен', icoDocCheck, 'Из банка контрольных'],
};

export const button = (cmd, label, value = '', cls = '', tip = '') =>
    `<button type="button" class="prof-btn ${cls}" data-cmd="${cmd}" data-value="${esc(String(value))}"
        ${tip ? `aria-label="${esc(tip)}" data-tooltip="${esc(tip)}" data-tooltip-placement="top"` : ''}>${label}</button>`;

export const field = (name, label, value = '', multiline = false) =>
    `<label class="mc-field">${esc(label)}${multiline
        ? `<textarea name="${name}" rows="12">${esc(value)}</textarea>`
        : `<input name="${name}" value="${esc(value)}">`}</label>`;

export function stepPicker() {
    return `<div class="mc-pick">${Object.entries(types).map(([key, [title, icon, hint]]) =>
        button('insert', `${icon(19)}<span>${title}<small>${hint}</small></span>`, key)).join('')}</div>`;
}

function tree(c, active, compact, folded) {
    return `<aside class="mc-tree"><div class="mc-row"><strong>Структура курса</strong>
        ${button('compact', compact ? icoChevronRight() : icoChevronLeft(), '', '', compact ? 'Развернуть структуру' : 'Свернуть структуру')}</div>
        ${c.modules.map((m, n) => `<div class="mc-module" data-index="${n}">
            <div class="mc-row">${button('fold', `${n+1}<span>${esc(m.title)}</span>`, n, 'mc-module-title', m.title)}
            ${button('editModule', icoPencil(), n, 'mc-tools', 'Настроить модуль')}</div>
            ${folded.has(m.id) ? '' : `<div class="mc-lessons">${m.lessons.map((l,i) =>
                button('lesson', `${n+1}.${i+1}<span>${esc(l.title)}</span><small>${l.steps.length}</small>`,
                    l.id, l === active ? 'mc-selected' : '', l.title)).join('')}</div>
            ${button('addLesson', '+ Урок', n, 'mc-tools')}`}</div>`).join('')}
        ${button('addModule', icoPlus()+'<span>Модуль</span>', '', '', 'Добавить модуль')}</aside>`;
}

function editor(lesson, current, maxSteps) {
    const s = lesson.steps[current];
    const chips = lesson.steps.map((x, i) => {
        const [label, icon] = types[x.work_type || x.type] || types.practice;
        const tip = `${i+1}. ${label}${x.title && x.title !== label ? ' · '+x.title : ''}`;
        return `<div class="mc-chip" data-index="${i}">${button('step', `<small>${i+1}</small>${icon(18)}`, i, i === current ? 'mc-selected' : '', tip)}
            ${button('remove', icoX(12), i, 'mc-remove', 'Удалить шаг')}</div>`;
    }).join('');
    const row = `<div class="mc-steps">${chips}${lesson.steps.length < maxSteps ? button('picker', icoPlus(17), '', 'mc-plus', 'Добавить шаг') : ''}</div>`;
    if (!s) return row + '<p>Добавьте первый шаг урока.</p>';
    if (s.type === 'text' || s.type === 'video') {
        return row + field('title', 'Название шага', s.payload.title) + (s.type === 'text'
            ? field('content', 'Текст лекции · HTML', s.payload.content, true)
            : field('url', 'Ссылка на видео', s.payload.url) + field('description', 'Описание', s.payload.description, true));
    }
    const label = types[s.work_type || s.type]?.[0] || 'Работа';
    return row + `<div class="mc-row"><strong>${esc(label)}</strong>
        ${button('bank', s.payload.ref ? 'Заменить из банка' : 'Выбрать из банка')}</div>` +
        (s.payload.ref ? `<div data-ref>${esc(s.title)} · Загрузка…</div>` : s.type === 'work'
            ? field('workTitle', 'Название новой работы') + button('createWork', 'Создать работу', '', 'prof-btn-primary') : '');
}

export function builderView(c, lesson, index, compact, folded, config, dirty) {
    const module = c.modules.find(m => m.lessons.includes(lesson));
    const url = new URL(config.preview, window.location.href);
    url.searchParams.set('course', c.id);
    if (lesson) url.searchParams.set('lesson', lesson.id);
    return `<div class="mc-layout ${compact ? 'mc-compact' : ''}">
        <header class="mc-row"><div class="mc-title"><small>${esc(c.title)}${module ? ' / '+esc(module.title) : ''}</small>
        <strong>${esc(lesson?.title || 'Структура курса')}</strong></div>
        ${lesson ? button('lessonSettings', lesson.published ? 'Опубликован' : 'Черновик', '', '', 'Настроить урок') : ''}
        ${button('settings', icoGear()+' Настройка курса')}
        ${lesson ? `<a class="prof-btn" href="${esc(url.href)}" target="_blank" rel="noopener">Просмотр</a>` : ''}
        ${button('save', dirty ? 'Сохранить *' : 'Сохранить', '', 'prof-btn-primary')}</header>
        ${tree(c, lesson, compact, folded)}
        <article class="mc-editor">${c.open_warning ? `<p>${esc(c.open_warning)}</p>` : ''}
        ${lesson ? editor(lesson, index, config.maxSteps) : c.modules.length
            ? button('addLesson', '+ Добавить первый урок', 0) : button('addModule', '+ Добавить первый модуль')}</article>
    </div>`;
}
