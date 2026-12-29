import { esc } from '../utils.js';
import { icoBook, icoCamera, icoClock, icoDocCheck, icoFile, icoHome, icoJournal, icoPlus, icoX, icoGear, icoChevronLeft, icoChevronRight, icoPencil, icoSwap, icoMenu, icoEye, icoCheck, icoCopy } from '../../common/icons.js';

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

export const button = (cmd, label, value = '', cls = '', tip = '') =>
    `<button type="button" class="prof-btn ${cls}" data-cmd="${cmd}" data-value="${esc(String(value))}"
        ${tip ? `aria-label="${esc(tip)}" data-tooltip="${esc(tip)}" data-tooltip-placement="top"` : ''}>${label}</button>`;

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
    const header = (section, i) => `<div class="mc-section"><strong>${esc(section.title)}</strong>${readOnly ? '' : button('editSection', icoPencil(14), i, 'mc-tools', 'Настроить раздел: ' + section.title) + button('removeSection', icoX(12), i, 'mc-tools', 'Убрать раздел')}</div>`;
    return `<aside class="mc-tree"><div class="mc-row"><strong>Структура курса</strong>
        ${button('compact', compact ? icoChevronRight() : icoChevronLeft(), '', 'mc-desktop-tree-toggle', compact ? 'Развернуть структуру' : 'Свернуть структуру')}${button('treeToggle', icoX(16), '', 'mc-mobile-tree-close', 'Закрыть структуру курса')}</div>
        ${c.modules.map((m, n) => {
            const sectionIndex = sections.findIndex(s => s.id === m.section_id);
            const label = sectionIndex >= 0 && c.modules[n - 1]?.section_id !== m.section_id ? header(sections[sectionIndex], sectionIndex)
                : m.supplementary && !c.modules[n - 1]?.supplementary ? '<div class="mc-section"><strong>Дополнительные темы</strong></div>' : '';
            return label + `<div class="mc-module" data-index="${n}">
            <div class="mc-row">${button('fold', `${n+1}<span>${esc(m.title)}</span>`, n, 'mc-module-title', m.title)}
            ${readOnly ? '' : button('moduleActions', '⋯', n, 'mc-module-actions', 'Действия модуля: ' + m.title)}</div>
            ${folded.has(m.id) ? '' : `<div class="mc-lessons">${m.lessons.map((l,i) =>
                button('lesson', `${n+1}.${i+1}<span>${esc(l.title)}</span><small>${l.steps.length}</small>`,
                    l.id, l === active ? 'mc-selected' : '', l.title)).join('')}</div>
            ${readOnly ? '' : button('addLesson', icoPlus(14), n, 'mc-add-lesson', 'Добавить урок в ' + m.title)}`}</div>`; }).join('')}
        ${sections.map((section,i) => c.modules.some(m => m.section_id === section.id) ? '' : header(section,i)).join('')}
        ${readOnly ? '' : '<div class="mc-tree-footer">' + button('addStructure', icoPlus()+'<span>Добавить</span>', '', '', 'Добавить в структуру курса') + '</div>'}</aside>`;
}

function editor(lesson, current, maxSteps, readOnly = false) {
    const s = lesson.steps[current];
    const chips = lesson.steps.map((x, i) => {
        const [label, icon] = types[x.work_type || x.type] || types.practice;
        const tip = `${i+1}. ${label}${x.title && x.title !== label ? ' · '+x.title : ''}`;
        return `<div class="mc-chip mc-type-${visualType(x.work_type || x.type)}" data-index="${i}">${button('step', `<small>${i+1}</small>${icon(18)}`, i, i === current ? 'mc-selected' : '', tip)}
            ${readOnly ? '' : button('remove', icoX(12), i, 'mc-remove', 'Удалить шаг')}</div>`;
    }).join('');
    const row = `<div class="mc-steps">${chips}${!readOnly && lesson.steps.length < maxSteps ? button('picker', icoPlus(17), '', 'mc-plus', 'Добавить шаг') : ''}</div>`;
    if (!s) return row + (readOnly ? '<p>В уроке пока нет шагов.</p>' : '<p>Добавьте первый шаг урока.</p>');
    if (s.type === 'text' || s.type === 'video' || s.type === 'broadcast') {
        if (readOnly) {
            const title = esc(s.payload.title || s.title || '');
            const body = s.type === 'text'
                ? '<iframe class="mc-read-lecture" title="Материалы лекции" sandbox srcdoc="' + esc(s.payload.content || '') + '"></iframe>'
                : '<p>' + esc(s.payload.description || '') + '</p><p>' + esc(s.payload.url || '') + '</p>';
            return row + '<h3>' + title + '</h3>' + body;
        }
        return row + (s.type === 'text' ? `<label class="mc-field mc-step-title" data-lecture-title><span>Название шага</span><input name="title" value="${esc(s.payload.title || s.title || '')}"></label>` : field('title', 'Название шага', s.payload.title || s.title)) + '<div class="mc-inline" data-inline-step></div>';
    }
    const label = types[s.work_type || s.type]?.[0] || 'Работа';
    if (s.payload.ref) return row + '<div data-ref></div>';
    if (readOnly) return row + `<p>${esc(label)} ещё не выбрана.</p>`;
    if (s.type === 'work') {
        return row + `<div class="mc-work-empty"><h3>${esc(label)}</h3>${field('workTitle', 'Название работы', s.draftWorkTitle || '')}
            <div class="mc-row">${button('createWork', 'Создать работу', '', 'prof-btn-primary')}${button('bank', 'Выбрать из банка')}</div></div>`;
    }
    return row + `<div class="mc-row"><strong>${esc(label)}</strong>${button('bank', 'Выбрать из банка', '', 'prof-btn-primary')}</div>`;
}

export function courseActionOptions(course, lesson, mobile = false, currentStep = false) {
    const writable = course.access_mode !== 'view';
    return [
        ...(mobile ? [{value:'settings',label: writable ? 'Настройка курса' : 'О курсе'}] : []),
        ...(mobile && lesson && writable && lesson.can_edit !== false ? [{value:'lessonSettings',label:'Настроить урок'}] : []),
        ...(mobile && lesson ? [{value:'preview',label:'Просмотр урока'}] : []),
        ...(mobile && lesson && writable && lesson.can_edit !== false && currentStep ? [{value:'remove',label:'Удалить текущий шаг'}] : []),
        ...(lesson && writable && course.modules.length > 1 ? [{value:'moveLesson',label:'Переместить урок'}] : []),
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
    return `<div class="mc-layout ${compact ? 'mc-compact' : ''}">
        <header class="mc-row mc-course-header">${button('treeToggle', icoMenu(), '', 'mc-mobile-tree-toggle', 'Структура курса')}
        <div class="mc-title"><small>${esc(c.title)}${module ? ' / '+esc(module.title) : ''}</small><strong>${esc(lesson?.title || 'Структура курса')}</strong></div>
        <span class="mc-lesson-status">${readOnly || lessonReadOnly ? 'Только чтение' : lesson ? (lesson.published ? 'Опубликован' : 'Черновик') : ''}</span>
        ${lesson && !lessonReadOnly ? button('lessonSettings', icoPencil(16), '', '', 'Настроить урок') : ''}
        ${button('settings', icoGear() + `<span class="mc-action-label">${readOnly ? 'О курсе' : 'Настройка курса'}</span>`, '', '', readOnly ? 'О курсе' : 'Настройка курса')}
        ${lesson ? `<a class="prof-btn" data-cmd="preview" href="${esc(url.href)}" target="_blank" rel="noopener" aria-label="Просмотр">${icoEye(16)}<span class="mc-action-label">Просмотр</span></a>` : ''}
        ${!lessonReadOnly ? button('save', icoCheck(16) + `<span class="mc-action-label">${dirty ? 'Сохранить *' : 'Сохранено'}</span>`, '', 'prof-btn-primary', 'Сохранить') : readOnly && lesson ? button('copyLessons', icoCopy(16) + '<span class="mc-action-label">Скопировать уроки</span>', '', 'prof-btn-primary', 'Скопировать уроки') : ''}
        ${button('courseActions', '⋯', '', '', 'Действия курса и урока')}</header>
        <button type="button" class="mc-tree-backdrop" data-cmd="treeToggle" aria-label="Закрыть структуру курса"></button>
        ${tree(c, lesson, compact, folded)}
        <article class="mc-editor">${c.open_warning ? `<p>${esc(c.open_warning)}</p>` : ''}
        ${lesson ? editor(lesson, index, config.maxSteps, lessonReadOnly) : readOnly ? '<p>В курсе пока нет уроков.</p>' : c.modules.length
            ? button('addLesson', '+ Добавить первый урок', 0) : button('addModule', '+ Добавить первый модуль')}</article>
    </div>`;
}
