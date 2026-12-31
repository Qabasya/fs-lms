// Общие утилиты живут в common/utils.js — здесь только реэкспорт под привычными
// именами кабинета (esc ≡ escapeHtml) и профиль-специфика (тост, чипы, шкалы).
export { fmtDate, fmtDayMonth, fmtDateTime, fmtDuration, fmtClock, todayIso, initials, debounce } from '../common/utils.js';

// esc импортируется, а не реэкспортируется: `export ... from` не создаёт
// локального имени, а esc нужен здесь же — в emptyState() и openCtxMenuRaw().
import { escapeHtml as esc } from '../common/utils.js';
export { esc };

/* Shared utilities: toast, HTML escaping, formatting, context menu state */

import { showSlotToast } from '../common/components/toast.js';
import { closePopconfirmWithin } from '../common/components/popconfirm.js';
import { icoCheck } from '../common/icons.js';

/**
 * Последняя несданная работа среди дедлайнов ученика: с самым поздним сроком
 * и ссылкой в плеер (без ссылки к работе не перейти). Нет такой — null.
 */
export function lastDeadline(deadlines) {
    return (deadlines || [])
        .filter(d => d.player_url)
        .reduce((best, d) => (!best || String(d.due_at) > String(best.due_at) ? d : best), null);
}

export function toast(msg, type = 'ok') {
    showSlotToast(document.getElementById('profToast'), msg, { type });
}

/* ── Formatting (shared across screens) ────────────────────────── */

/** Короткое имя группы для чипа: «10 «А»» → «10 А» → первые 4 символа. */
export function shortName(name) {
    return String(name).replace(/[«»]/g, '').replace(/\s+/g, ' ').trim().slice(0, 4);
}


/** Первое слово ФИО (фамилия). */
export function firstWord(name) {
    return String(name).split(' ').filter(Boolean)[0] || '';
}

/** Кабинет для карточки занятия: онлайн-занятие кабинета не имеет — вместо «Онлайн» пусто. */
export function roomLabel(room) {
    const name = String(room || '').trim();
    return /^онлайн$/i.test(name) ? '' : name;
}

/** «Иванов Иван Иванович» → «Иванов И.И.»; одно слово остаётся как есть. */
export function surnameInitials(name) {
    const [surname = '', ...rest] = String(name).split(/\s+/).filter(Boolean);
    const dots = rest.slice(0, 2).map(part => part[0].toUpperCase() + '.').join('');
    return dots ? `${surname} ${dots}` : surname;
}

/** Русская плюрализация: plural(3, 'занятие', 'занятия', 'занятий'). Правило — в common/plural.js. */
export { pluralRu as plural } from '../common/plural.js';

/** Число с точностью до сотых, без хвостовых нулей. */
export function fmtNum(n) {
    return String(Math.round(Number(n) * 100) / 100);
}




/* ── Colors (shared) ───────────────────────────────────────────── */

/** Цвет предмета из настроек; серый, если цвет не задан. */
export function subjectColorClass(key) {
    const color = globalThis.window?.fsProfile?.subjectColors?.[key];
    return typeof color === 'string' && /^(dark|gray|red|pink|grape|violet|indigo|blue|cyan|teal|green|lime|yellow|orange)-[0-9]$/.test(color)
        ? `fs-color-${color}` : 'fs-color-gray-7';
}

export const chipBg = (key) => `chip-subject-bg ${subjectColorClass(key)}`;

/**
 * URL аватара: группа (Настройки → Аватары, window.fsProfile.avatars) → курс (обложка
 * из Конструктора курса, приходит в данных строки) → предмет. '' — не задан, чип цветной.
 *
 * @param {string} subjectKey
 * @param {?(string|number)} groupId   ID группы.
 * @param {string} [courseUrl]         Аватар курса группы/строки (поле `avatar` из данных).
 */
export function avatarUrl(subjectKey, groupId = null, courseUrl = '') {
    const map = (window.fsProfile && window.fsProfile.avatars) || {};
    const byGroup = groupId !== null && map.group ? map.group[String(groupId)] : '';
    return byGroup || courseUrl || (map.subject && map.subject[String(subjectKey || '')]) || '';
}

/**
 * Чип сущности: картинка-аватар либо цветной чип с буквами названия.
 *
 * @param {string} baseClass  Класс размера чипа (prof-group-chip / sc-chip / kp-chip).
 * @param {string} subjectKey Ключ предмета — цвет и аватар по умолчанию.
 * @param {string} label      Название, из которого берутся буквы цветного чипа.
 * @param {?(string|number)} groupId ID группы — её аватар главнее аватара курса и предмета.
 * @param {string} [courseUrl] Аватар курса (поле `avatar` строки).
 */
export function chipHtml(baseClass, subjectKey, label, groupId = null, courseUrl = '') {
    const url = avatarUrl(subjectKey, groupId, courseUrl);
    if (url) {
        return `<span class="${baseClass} chip-img"><img src="${esc(url)}" alt=""></span>`;
    }
    return `<span class="${baseClass} ${chipBg(subjectKey)}">${esc(shortName(label))}</span>`;
}
export const chipText = (key) => `chip-subject-text ${subjectColorClass(key)}`;
export const chipBorder = (key) => `chip-subject-border ${subjectColorClass(key)}`;
export const chipSoft = (key) => `chip-subject-soft ${subjectColorClass(key)}`;

/** Общая палитра направления; экзамен дополнительно помечается штриховкой. */
export function scheduleTone(kind, subjectKey) {
    const tone = subjectColorClass(subjectKey);
    return kind === 'exam' ? `tone-exam ${tone}` : tone;
}

/** Ключ предмета группы сайдбара по id (fallback — id, чтобы цвет был стабилен). */
export function groupSubjectKey(gid) {
    const groups = (window.fsProfile && window.fsProfile.groups) || [];
    const g = groups.find(x => String(x.id) === String(gid));
    return (g && (g.subject_key || g.subject)) || String(gid);
}


/* ── Empty state (shared markup) ───────────────────────────────── */

/**
 * Полноэкранное пустое состояние экрана.
 *
 * @param {string} wrapClass Класс обёртки экрана (prof-dash / prof-journal / …).
 * @param {string} iconSvg   SVG-иконка (готовая разметка).
 * @param {string} title
 * @param {string} [text]
 * @param {boolean} [danger] Красная иконка (состояние ошибки).
 */
export function emptyState(wrapClass, iconSvg, title, text, danger) {
    return `<div class="${wrapClass}"><div class="prof-ktp-empty">
        <div class="ke-ico${danger ? ' ke-ico--danger' : ''}">${iconSvg}</div>
        <h3>${esc(title)}</h3><p>${esc(text || '')}</p>
    </div></div>`;
}

/* ── Context menu (shared) ─────────────────────────────────────── */
/** Адрес экрана кабинета с заданными параметрами (`?screen=…`): для ссылок «в новой вкладке». */
export function profileUrl(params) {
    const url = new URL(window.location.href);
    const zone = url.searchParams.get('zone');
    url.search = '';
    url.hash = '';
    if (zone) url.searchParams.set('zone', zone);
    Object.entries(params).forEach(([k, v]) => url.searchParams.set(k, v));
    return url.href;
}

let ctxOnClose = null;

/** Больше стольких пунктов — меню получает прокрутку (Tasks.md п. 2: ученики группы). */
const CTX_SCROLL_AFTER = 14;

/** `opts.alignRight` — правый край меню по правому краю якоря (кнопки «⋯» у правого края строки). */
export function openCtxMenu(anchor, items, onPick, opts = {}) {
    const menu = document.getElementById('profCtxMenu');
    const backdrop = document.getElementById('profCtxBackdrop');
    if (!menu || !backdrop) return;

    menu.classList.toggle('prof-ctx-menu--scroll', items.length > CTX_SCROLL_AFTER);
    menu.innerHTML = items.map(it => `<div class="ctx-item ${it.active ? 'on' : ''}" data-v="${esc(it.v)}">
        <span class="ctx-check">${it.active ? icoCheck(15) : ''}</span>
        ${it.swatchImg ? `<span class="ctx-sw chip-img"><img src="${esc(it.swatchImg)}" alt=""></span>` : it.swatch || it.swatchClass ? `<span class="ctx-sw${it.swatchClass ? ' ' + esc(it.swatchClass) : ''}"${it.swatch ? ` style="background:${it.swatch}"` : ''}>${esc(it.chip || '')}</span>` : ''}
        <span class="ctx-lbl">${esc(it.label)}</span>
    </div>`).join('');

    menu.querySelectorAll('.ctx-item').forEach(el =>
        el.addEventListener('click', () => { onPick(el.dataset.v); closeCtxMenu(); })
    );

    const r = anchor.getBoundingClientRect();
    menu.classList.add('open');
    // Keep the existing white picker above a native Popconfirm layer.
    const withinPopconfirm = anchor.closest?.('.fs-popconfirm-form:popover-open');
    if (withinPopconfirm && typeof menu.showPopover === 'function') {
        menu.setAttribute('popover', 'manual');
        menu.setAttribute('data-popconfirm-menu', '');
        menu.showPopover();
    }
    menu.style.minWidth = Math.max(220, r.width) + 'px';
    menu.style.left = Math.max(10, Math.min(r.left, window.innerWidth - 300)) + 'px';
    menu.style.top = (r.bottom + 6) + 'px';
    backdrop.classList.add('open');
    // Реальная ширина известна только после показа: длинные пункты («⋯» в строках) уводили меню за правый край окна.
    if (opts.alignRight) {
        menu.style.left = Math.max(10, r.right - menu.getBoundingClientRect().width) + 'px';
    }
    keepMenuInViewport(menu, r, 6);
    ctxOnClose = null;
    if (opts.keyboard || anchor.getAttribute?.('aria-haspopup') === 'listbox') {
        const choices = [...menu.querySelectorAll('.ctx-item')];
        menu.setAttribute('role', 'listbox');
        menu.setAttribute('aria-label', anchor.getAttribute?.('aria-label') || anchor.textContent?.trim() || 'Выбор');
        anchor.setAttribute('aria-controls', 'profCtxMenu');
        anchor.setAttribute('aria-expanded', 'true');
        choices.forEach((choice, index) => {
            choice.tabIndex = -1;
            choice.setAttribute('role', 'option');
            choice.setAttribute('aria-selected', String(choice.classList.contains('on')));
            choice.addEventListener('keydown', e => {
                if (e.key === 'Escape' || e.key === 'Tab') {
                    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); }
                    closeCtxMenu();
                    return;
                }
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    choice.click();
                    return;
                }
                const next = { ArrowDown: index + 1, ArrowUp: index - 1, Home: 0, End: choices.length - 1 }[e.key];
                if (next === undefined) return;
                e.preventDefault();
                choices[Math.max(0, Math.min(next, choices.length - 1))].focus();
            });
        });
        (choices.find(choice => choice.classList.contains('on')) || choices[0])?.focus();
        ctxOnClose = () => {
            menu.removeAttribute('role');
            menu.removeAttribute('aria-label');
            anchor.removeAttribute('aria-controls');
            anchor.setAttribute('aria-expanded', 'false');
            if (anchor.isConnected && menu.contains(document.activeElement)) anchor.focus();
        };
    }
}

/**
 * Меню не должно выходить за окно (1280×720 и ниже): снизу не помещается — открываем вверх от якоря,
 * не помещается и там — прижимаем к нижнему краю (высоту ограничивает CSS, длинное меню прокручивается);
 * справа — сдвигаем влево. Общая для всех меню и поповеров у якоря.
 */
function keepMenuInViewport(menu, anchorRect, gap) {
    const height = menu.getBoundingClientRect().height;
    if (anchorRect.bottom + gap + height > window.innerHeight - 10) {
        const above = anchorRect.top - gap - height;
        menu.style.top = Math.max(10, above >= 10 ? above : window.innerHeight - 10 - height) + 'px';
    }
    const overflow = menu.getBoundingClientRect().right - (window.innerWidth - 10);
    if (overflow > 0) { menu.style.left = Math.max(10, parseFloat(menu.style.left) - overflow) + 'px'; }
}

/** `opts.up` — раскрыть вверх; `opts.alignRight` — правый край поповера по правому краю якоря (кнопка у правого края окна); Не помещается в окно — меню само открывается вверх или прижимается к краю. */
export function openCtxMenuRaw(html, anchor, onClose, opts = {}) {
    const menu = document.getElementById('profCtxMenu');
    const backdrop = document.getElementById('profCtxBackdrop');
    if (!menu || !backdrop) return;
    menu.classList.toggle('prof-ctx-menu--scroll', Boolean(opts.scroll));
    menu.innerHTML = html;
    const r = anchor.getBoundingClientRect();
    menu.classList.add('open');
    let left = Math.min(r.left, window.innerWidth - 220);
    menu.style.left = Math.max(10, left) + 'px';
    if (opts.alignRight) {
        // Естественная ширина — от левого края окна: у правого края поповер сжимался и после сдвига вылезал за якорь.
        menu.style.left = '0px';
        menu.style.left = Math.max(10, r.right - menu.getBoundingClientRect().width) + 'px';
    }
    // opts.up — раскрыть вверх (для нижних якорей, напр. шестерёнка профиля).
    menu.style.top = opts.up
        ? Math.max(10, r.top - menu.offsetHeight - 6) + 'px'
        : (r.bottom + 4) + 'px';
    if (!opts.up) { keepMenuInViewport(menu, r, 4); }
    backdrop.classList.add('open');
    ctxOnClose = onClose || null;
    return menu;
}

export function closeCtxMenu() {
    const menu = document.getElementById('profCtxMenu');
    const backdrop = document.getElementById('profCtxBackdrop');
    const onClose = ctxOnClose;
    ctxOnClose = null;
    if (onClose) onClose();
    if (menu) {
        if (menu.hasAttribute?.('data-popconfirm-menu')) {
            if (menu.matches(':popover-open')) menu.hidePopover();
            menu.removeAttribute('popover');
            menu.removeAttribute('data-popconfirm-menu');
        }
        menu.classList.remove('open');
    }
    const gradePop = document.getElementById('profGradePop');
    if (!gradePop || !gradePop.classList.contains('open')) {
        if (backdrop) backdrop.classList.remove('open');
    }
}

/* ── Grade popover (shared) ────────────────────────────────────── */
let positionedGradePop = null;
let gradeDrawerCloseTimer;
let gradePopDismiss;
let gradePopReturnFocus;

function resetGradeDrawerMotion(pop) {
    gradePopDismiss = undefined;
    gradePopReturnFocus = undefined;
    clearGradePopPositioning();
    if (gradeDrawerCloseTimer !== undefined) clearTimeout(gradeDrawerCloseTimer);
    gradeDrawerCloseTimer = undefined;
    pop.classList.remove('is-closing');
    document.getElementById('profCtxBackdrop')?.classList.remove('is-closing', 'is-drawer-backdrop');
}

function clearGradePopPositioning() {
    positionedGradePop = null;
    window.removeEventListener('resize', repositionGradePop);
}

function repositionGradePop() {
    if (!positionedGradePop) return;
    const { pop, anchor, alignEnd } = positionedGradePop;
    if (!pop.classList.contains('open')) {
        clearGradePopPositioning();
        return;
    }
    // Центрированная форма сама следует за экраном; её координаты не меняем.
    if (!pop.classList.contains('is-modal')) positionGradePop(pop, anchor, alignEnd);
}

/**
 * Поповер у якоря. По умолчанию центрируется на нём; `alignEnd` — правая граница формы по правой границе якоря
 * (кнопка у правого края панели: форма раскрывается влево, а не уходит за границу).
 *
 * @param {HTMLElement} pop
 * @param {HTMLElement} anchor
 * @param {{alignEnd?: boolean}} [options]
 */
export function openGradePopPositioned(pop, anchor, { alignEnd = false, onDismiss, restoreFocus = false } = {}) {
    resetGradeDrawerMotion(pop);
    gradePopDismiss = onDismiss;
    gradePopReturnFocus = restoreFocus ? anchor : undefined;
    pop.classList.remove('is-drawer', 'is-modal');
    pop.classList.add('open');
    positionedGradePop = { pop, anchor, alignEnd };
    window.addEventListener('resize', repositionGradePop);
    positionGradePop(pop, anchor, alignEnd);
    const backdrop = document.getElementById('profCtxBackdrop');
    if (backdrop) { backdrop.classList.remove('dim'); backdrop.classList.add('open'); }
}

function positionGradePop(pop, anchor, alignEnd = false) {
    const r = anchor.getBoundingClientRect();
    const pw = pop.offsetWidth, ph = pop.offsetHeight;
    let left = alignEnd ? r.left + r.width - pw : r.left + r.width / 2 - pw / 2;
    left = Math.max(10, Math.min(left, window.innerWidth - pw - 10));
    let top = r.bottom + 6;
    if (top + ph > window.innerHeight - 10) top = r.top - ph - 6;
    // НБ-8: верх/низ-clamp — высокий поповер (форма инд. занятия) у нижних/верхних
    // якорей не должен уходить за вьюпорт; при нехватке высоты прижимаем к верху
    // (переполнение гасит max-height/overflow на .prof-grade-pop).
    // Сверху — не выше нижнего края WP admin-bar (fixed, поверх поповера): иначе верх формы прячется под ней.
    const bar = document.getElementById('wpadminbar');
    const topLimit = 10 + (bar ? Math.max(0, bar.getBoundingClientRect().bottom) : 0);
    top = Math.max(topLimit, Math.min(top, window.innerHeight - ph - 10));
    pop.style.left = left + 'px';
    pop.style.top = top + 'px';
}

/* Тот же поповер, но по центру экрана с затемнением: для длинных форм, которым тесно у якоря (настройки проведения). */
export function openGradePopModal(pop, onDismiss) {
    resetGradeDrawerMotion(pop);
    pop.classList.remove('is-drawer');
    gradePopDismiss = onDismiss;
    pop.classList.add('open', 'is-modal');
    pop.style.left = '';
    pop.style.top = '';
    const backdrop = document.getElementById('profCtxBackdrop');
    if (backdrop) backdrop.classList.add('open', 'dim');
}

/* Тот же поповер боковой панелью справа с затемнением: для списков, которым тесно в модалке (ссылки школ). */
export function openGradePopDrawer(pop, onDismiss, anchor) {
    resetGradeDrawerMotion(pop);
    pop.classList.remove('is-modal');
    gradePopDismiss = onDismiss;
    gradePopReturnFocus = anchor;
    pop.classList.add('open', 'is-drawer');
    pop.style.left = '';
    pop.style.top = '';
    const backdrop = document.getElementById('profCtxBackdrop');
    if (backdrop) backdrop.classList.add('open', 'dim', 'is-drawer-backdrop');
}

export function requestGradePopClose() {
    if (gradePopDismiss) return gradePopDismiss();
    closeGradePop();
}

export function closeGradePop() {
    gradePopDismiss = undefined;
    clearGradePopPositioning();
    const pop = document.getElementById('profGradePop');
    const backdrop = document.getElementById('profCtxBackdrop');
    if (pop?.contains) closePopconfirmWithin(pop);
    function finish() {
        const returnFocus = gradePopReturnFocus;
        gradePopReturnFocus = undefined;
        gradeDrawerCloseTimer = undefined;
        pop?.classList.remove('open', 'is-modal', 'is-drawer', 'is-closing');
        backdrop?.classList.remove('is-closing', 'is-drawer-backdrop', 'dim');
        const menu = document.getElementById('profCtxMenu');
        if (!menu || !menu.classList.contains('open')) backdrop?.classList.remove('open');
        if (returnFocus?.isConnected && !returnFocus.disabled) returnFocus.focus({ preventScroll: true });
    }
    if (pop?.classList.contains('is-drawer') && pop.classList.contains('open')) {
        if (gradeDrawerCloseTimer !== undefined) return;
        if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) { finish(); return; }
        pop.classList.add('is-closing');
        backdrop?.classList.add('is-closing');
        gradeDrawerCloseTimer = setTimeout(finish, 320);
        return;
    }
    finish();
}


// Совместимый экспорт: единый расчёт позиции в общем Tooltip.
export { cursorTooltipPosition } from '../common/components/tooltip.js';
