import { esc } from '../utils.js';
import { icoBook, icoCamera, icoClock, icoDocCheck, icoFile, icoHome, icoJournal, icoPlus, icoX, icoGear, icoChevronLeft, icoChevronRight, icoPencil, icoSwap, icoMenu, icoEye, icoCheck, icoCopy, icoCaret } from '../../common/icons.js';

export const types = {
    text: ['Лекция', icoFile, 'Текст и формулы'],
    independent: ['Самостоятельная работа', icoClock, 'Проверка знаний'],
    survey: ['Опрос', icoJournal, 'Вопросы с вариантами'],
    practice: ['Практика', icoBook, 'Проверка каждого ответа'],
    homework: ['Домашняя работа', icoHome, 'Самостоятельное выполнение'],
    video: ['Видео', icoCamera, 'Ссылка на видео'],
    broadcast: ['Трансляция', icoCamera, 'Прямой эфир или запись занятия'],
    assessment: ['Экзамен', icoDocCheck, 'Из банка контрольных'],
};

export const button = (cmd, label, value = '', cls = '', tip = '', attrs = '') =>
    `<button type="button" class="prof-btn ${cls}" data-cmd="${cmd}" data-value="${esc(String(value))}"
        ${cmd === 'step' ? `aria-pressed="${cls.includes('mc-selected')}"` : cmd === 'lesson' && cls.includes('mc-selected') ? 'aria-current="page"' : ''}
        ${tip ? `aria-label="${esc(tip)}" data-tooltip="${esc(tip)}" data-tooltip-placement="top"` : ''} ${attrs}>${label}</button>`;

export const field = (name, label, value = '', multiline = false) =>
    `<label class="mc-field">${esc(label)}${multiline
        ? `<textarea name="${name}" rows="12">${esc(value)}</textarea>`
        : `<input name="${name}" value="${esc(value)}">`}</label>`;

const visualType = key => key === 'text' ? 'lecture' : Object.hasOwn(types, key) ? key : 'practice';

export function stepPicker() {
    return `<div class="mc-pick">${Object.entries(types).filter(([key]) => key !== 'broadcast').map(([key, [title, icon, hint]]) =>
        button('insert', `${icon(19)}<span>${title}<small>${hint}</small></span>`, key, 'mc-type-' + visualType(key))).join('')}</div>`;
}

function tree(c, active, compact, folded) {
    const readOnly = c.access_mode === 'view';
    const sections = c.sections || [];
    const lessonCount = c.modules.reduce((total, module) => total + module.lessons.length, 0);
    const header = (section, i) => `<div class="mc-section"><strong>${esc(section.title)}</strong>${readOnly ? '' : button('editSection', icoPencil(14), i, 'mc-tools', 'Настроить раздел: ' + section.title) + button('removeSection', icoX(12), i, 'mc-tools', 'Убрать раздел')}</div>`;
    return `<aside class="mc-tree" aria-label="Структура курса"><div class="mc-row mc-tree-head"><div class="mc-tree-heading"><strong>Структура курса</strong><small>Модулей: ${c.modules.length} · Уроков: ${lessonCount}</small></div>
        ${button('compact', compact ? icoChevronRight() : icoChevronLeft(), '', 'mc-desktop-tree-toggle', compact ? 'Развернуть структуру' : 'Свернуть структуру', `aria-expanded="${!compact}"`)}${button('treeToggle', icoX(16), '', 'mc-mobile-tree-close', 'Закрыть структуру курса')}</div><div class="mc-tree-body">
        ${c.modules.map((m, n) => {
            const sectionIndex = sections.findIndex(s => s.id === m.section_id);
            const label = sectionIndex >= 0 && c.modules[n - 1]?.section_id !== m.section_id ? header(sections[sectionIndex], sectionIndex)
                : m.supplementary && !c.modules[n - 1]?.supplementary ? '<div class="mc-section"><strong>Дополнительные темы</strong></div>' : '';
            return label + `<div class="mc-module${m.lessons.includes(active) ? ' mc-module-active' : ''}" data-index="${n}">
            <div class="mc-row">${button('fold', `<i class="mc-module-caret">${icoCaret(14)}</i><small class="mc-module-number">${n+1}</small><span>${esc(m.title)}</span>`, n, 'mc-module-title', m.title, `aria-expanded="${!folded.has(m.id)}"`)}
            ${readOnly ? '' : button('addLesson', icoPlus(14), n, 'mc-add-lesson', 'Добавить урок в ' + m.title) + button('moduleActions', '⋯', n, 'mc-module-actions', 'Действия модуля: ' + m.title)}</div>
            <div class="mc-lessons"${folded.has(m.id) ? ' hidden' : ''}>${m.lessons.map((l,i) =>
                button('lesson', `<small class="mc-lesson-number">${n+1}.${i+1}</small><span>${esc(l.title)}</span><small class="mc-lesson-count" aria-hidden="true">${l.steps.length}</small>`,
                    l.id, l === active ? 'mc-selected' : '', `${l.title} · Шагов: ${l.steps.length}`)).join('')}</div></div>`; }).join('')}
        ${sections.map((section,i) => c.modules.some(m => m.section_id === section.id) ? '' : header(section,i)).join('')}
        </div>${readOnly ? '' : '<div class="mc-tree-footer">' + button('addStructure', icoPlus()+'<span>Добавить</span>', '', '', 'Добавить в структуру курса') + '</div>'}</aside>`;
}

function editor(lesson, current, maxSteps, readOnly = false, lectureStyle = '') {
    const s = lesson.steps[current];
    const chips = lesson.steps.map((x, i) => {
        const key = x.work_type || x.type;
        const [label, icon] = types[key] || types.practice;
        const tip = `${i+1}. ${label}${x.title && x.title !== label ? ' · '+x.title : ''}`;
        return `<div class="mc-chip mc-type-${visualType(key)}" data-index="${i}">${button('step', `<small>${i+1}</small>${icon(22)}`, i, i === current ? 'mc-selected' : '', tip)}
            ${readOnly ? '' : button('remove', icoX(12), i, 'mc-remove', 'Удалить шаг')}</div>`;
    }).join('');
    const activeType = s?.work_type || s?.type;
    const [activeLabel, activeIcon] = types[activeType] || ['Работа', icoBook];
    const row = `<div class="mc-step-navigation">
        <div class="mc-step-nav-heading"><strong>Шаги урока</strong><span>Шаг ${current + 1} из ${lesson.steps.length}</span></div>
        <div class="mc-step-strip"><div class="mc-steps" role="group" aria-label="Шаги урока">${chips}</div>${!readOnly && lesson.steps.length < maxSteps ? button('picker', icoPlus(23), '', 'mc-plus', 'Добавить шаг') : ''}</div>
        </div><div class="mc-active-step mc-type-${visualType(activeType)}"><span class="mc-step-kind">${activeIcon(16)}${esc(activeLabel)}</span>
        ${readOnly ? '<span class="mc-mobile-readonly">Только чтение</span>' : button('stepActions', '⋯', current, 'mc-step-actions', 'Действия текущего шага')}</div>`;
    if (!s) return readOnly ? '<p>В уроке пока нет шагов.</p>' : `<div class="mc-empty-state"><h3>В уроке пока нет шагов</h3>${button('picker', icoPlus(16) + ' Добавить шаг', '', 'prof-btn-primary')}</div>`;
    if (s.type === 'text' || s.type === 'video' || s.type === 'broadcast') {
        if (readOnly) {
            const title = esc(s.payload.title || s.title || '');
            const body = s.type === 'text'
                ? '<iframe class="mc-read-lecture" title="Материалы лекции" sandbox srcdoc="' + esc((lectureStyle ? `<link rel="stylesheet" href="${esc(lectureStyle)}">` : '') + (s.payload.content || '')) + '"></iframe>'
                : '<p>' + esc(s.payload.description || '') + '</p><p>' + esc(s.payload.url || '') + '</p>';
            return row + '<h3>' + title + '</h3>' + body;
        }
        return row + (s.type === 'text' ? `<label class="mc-field mc-step-title" data-lecture-title><span>Название шага</span><input name="title" aria-label="Название шага" placeholder="Название шага" value="${esc(s.payload.title || s.title || '')}"></label>` : field('title', 'Название шага', s.payload.title || s.title)) + '<div class="mc-inline" data-inline-step></div>';
    }
    const label = types[s.work_type || s.type]?.[0] || 'Работа';
    if (s.payload.ref) return row + '<div data-ref></div>';
    if (readOnly) return row + `<p>${esc(label)} ещё не выбрана.</p>`;
    if (s.type === 'work') {
        return row + `<div class="mc-work-empty"><h3>Создать или выбрать работу</h3>${field('workTitle', 'Название работы', s.draftWorkTitle || '')}
            <div class="mc-row">${button('createWork', 'Создать работу', '', 'prof-btn-primary')}${button('bank', 'Выбрать из банка')}</div></div>`;
    }
    return row + `<div class="mc-row"><strong>${esc(label)}</strong>${button('bank', 'Выбрать из банка', '', 'prof-btn-primary')}</div>`;
}

export function courseActionOptions(course, lesson, mobile = false) {
    const writable = course.access_mode !== 'view';
    const lessons = course.modules.find(m => m.lessons.includes(lesson))?.lessons || [];
    const position = lessons.indexOf(lesson);
    return [
        ...(mobile ? [{value:'settings',label: writable ? 'Настройка курса' : 'О курсе'}] : []),
        ...(lesson && writable && lesson.can_edit !== false ? [{value:'lessonSettings',label:'Настроить урок'}] : []),
        ...(mobile && lesson ? [{value:'preview',label:'Просмотр урока'}] : []),
        ...(writable && position > 0 ? [{value:'lessonUp',label:'Поднять урок выше'}] : []),
        ...(writable && position >= 0 && position < lessons.length - 1 ? [{value:'lessonDown',label:'Опустить урок ниже'}] : []),
        ...(lesson && writable && course.modules.some(m => !m.lessons.some(l => l.id === lesson.id)) ? [{value:'moveLesson',label:'Переместить урок'}] : []),
        ...(lesson && writable ? [{value:'removeLesson',label:'Убрать урок из курса'}] : []),
        ...(course.modules.some(m => m.lessons.length) ? [{value:'copyLessons',label:'Скопировать уроки'}] : []),
        ...(!course.online_source_id && course.modules.some(m => m.lessons.length) ? [{value:'createOnline',label:'Создать онлайн-версию'}] : []),
        {value:'reloadCourse',label:'Обновить с сервера'},
    ];
}

export function builderView(c, lesson, index, compact, folded, config, dirty) {
    const module = c.modules.find(m => m.lessons.includes(lesson));
    if (config.scheduledDraft) return `<div class="mc-layout mc-schedule-layout">
        <header class="mc-row"><div class="mc-title"><small>${esc(c.title)} / ${esc(module?.title || '')} · ${esc(config.scheduledDraft.start)}</small><strong>${esc(lesson.title)}</strong></div>
        ${button('scheduleBack', 'К расписанию')}
        ${button('save', dirty ? 'Сохранить черновик *' : 'Сохранить черновик')}
        ${button('scheduleFinish', 'Сохранить в курс и назначить группе')}
        ${button('schedulePublish', 'Опубликовать и назначить', '', 'prof-btn-primary')}</header>
        <article class="mc-editor">${editor(lesson, index, config.maxSteps)}</article></div>`;
    const url = new URL(config.preview, window.location.href);
    url.searchParams.set('course', c.id);
    if (lesson) {
        url.searchParams.set('lesson', lesson.id);
        if (lesson.steps[index]?.key) url.searchParams.set('step', lesson.steps[index].key);
    }
    const readOnly = c.access_mode === 'view';
    const lessonReadOnly = readOnly || lesson?.can_edit === false;
    const hasLessons = c.modules.some(m => m.lessons.length > 0);
    return `<div class="mc-layout ${compact ? 'mc-compact' : ''}">
        <header class="mc-row mc-course-header">${button('treeToggle', icoMenu(), '', 'mc-mobile-tree-toggle', 'Структура курса')}
        <div class="mc-title"><small data-tooltip="${esc(c.title + (module ? ' / ' + module.title : ''))}">${esc(c.title)}${module ? ' / '+esc(module.title) : ''}</small><strong data-tooltip="${esc(lesson?.title || c.title)}">${esc(lesson?.title || 'Структура курса')}</strong></div>
        ${lesson || readOnly ? `<span class="mc-lesson-status" data-lesson-status="${lessonReadOnly ? 'readonly' : lesson.published ? 'published' : 'draft'}">${lessonReadOnly ? 'Только чтение' : lesson.published ? 'Опубликован' : 'Черновик'}</span>` : ''}
        ${button('settings', icoGear(), '', 'mc-secondary-action', readOnly ? 'О курсе' : 'Настройка курса')}
        ${lesson ? `<a class="prof-btn" data-cmd="preview" href="${esc(url.href)}" target="_blank" rel="noopener" aria-label="Просмотр">${icoEye(16)}<span class="mc-action-label">Просмотр</span></a>` : ''}
        ${!lessonReadOnly && lesson ? button('save', icoCheck(16) + `<span class="mc-action-label">${dirty ? 'Сохранить *' : 'Сохранено'}</span>`, '', `mc-save${dirty ? ' prof-btn-primary' : ''}`, dirty ? 'Сохранить изменения' : 'Все изменения сохранены', `data-save-state="${dirty ? 'dirty' : 'clean'}"`) : readOnly && lesson ? button('copyLessons', icoCopy(16) + '<span class="mc-action-label">Скопировать уроки</span>', '', 'prof-btn-primary', 'Скопировать уроки') : ''}
        ${button('courseActions', '⋯', '', '', 'Действия курса и урока')}</header>
        <button type="button" class="mc-tree-backdrop" data-cmd="treeToggle" aria-label="Закрыть структуру курса"></button>
        ${tree(c, lesson, compact, folded)}
        <article class="mc-editor">${c.open_warning ? `<p>${esc(c.open_warning)}</p>` : ''}
        ${lesson ? editor(lesson, index, config.maxSteps, lessonReadOnly, config.lectureStyle) : hasLessons ? `<div class="mc-empty-state"><h3>Выберите урок в структуре курса</h3>${button('treeToggle', 'Выбрать урок', '', 'mc-mobile-tree-toggle prof-btn-primary')}</div>` : `<div class="mc-empty-state"><h3>${c.modules.length ? 'В курсе пока нет уроков' : 'В курсе пока нет модулей'}</h3>${readOnly ? '' : c.modules.length
            ? button('addLesson', icoPlus(16) + ' Добавить первый урок', 0, 'prof-btn-primary') : button('addModule', icoPlus(16) + ' Добавить первый модуль', '', 'prof-btn-primary')}</div>`}</article>
    </div>`;
}
