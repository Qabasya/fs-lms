/**
 * Единственный источник SVG-иконок для всех JS-бандлов
 * (admin / frontend / profile / player / common).
 *
 * Правила:
 * - НЕ писать `<svg>` в шаблонных строках модулей — импортировать фабрику отсюда;
 *   нет нужной иконки — добавить её здесь, а не по месту.
 * - Именованные экспорты-функции (tree-shaking): `icoCheck( 16 )` → строка `<svg>…</svg>`.
 * - Штриховые иконки: viewBox 20×20, stroke="currentColor" (цвет наследуется от родителя);
 *   у шевронов второй аргумент — цвет обводки (например, 'var(--muted-2)').
 * - Заливочные иконки (fill="currentColor"): кареты/грипы (viewBox 12/14) и
 *   admin-экшены (viewBox 20/24 — исторические глифы Material).
 * - Глифы типов шагов (STEP_GLYPHS, viewBox 24) едины для курс-билдера (stepIcon)
 *   и плеера (player/icons.js → typeIco).
 * - PHP-зеркало для шаблонов — enum `Inc\Enums\Ui\Icon` (глифы check/chevron/lock
 *   должны визуально совпадать с этим файлом).
 */

/* ── Пути-константы (для swap атрибута d на живом DOM, см. profile/utils.js toast) ── */
export const PATH_CHECK = 'M4 10.5 8 14l8-8.5';
export const PATH_CROSS = 'M5 5l10 10M15 5 5 15';

/* ── Штриховые, viewBox 20×20 ─────────────────────────────────────────── */
const stroke20 = ( body, s, c = 'currentColor' ) =>
	`<svg width="${ s }" height="${ s }" viewBox="0 0 20 20" fill="none">${ body.split( '{c}' ).join( c ) }</svg>`;

/** Меню выбора. */
export const icoMenu = ( s = 18 ) =>
	stroke20( '<path d="M4 5h12M4 10h12M4 15h12" stroke="{c}" stroke-width="1.8" stroke-linecap="round"/>', s );

/** Сброс: круговая стрелка. */
export const icoReset = ( s = 16 ) =>
	stroke20( '<path d="M16 8a6.5 6.5 0 1 0 0 4M16 3v5h-5" stroke="{c}" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>', s );

/** Ручка перетаскивания: две горизонтальные черты. */
export const icoHandle = ( s = 16 ) =>
	stroke20( '<path d="M4 7.5h12M4 12.5h12" stroke="{c}" stroke-width="1.8" stroke-linecap="round"/>', s );

/** Стрелки «выше / ниже» (перестановка на телефоне в режиме «Кастомизация»). */
export const icoArrowUp = ( s = 14 ) =>
	stroke20( '<path d="M5 12.5l5-5 5 5" stroke="{c}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoArrowDown = ( s = 14 ) =>
	stroke20( '<path d="M5 7.5l5 5 5-5" stroke="{c}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoMinus = ( s = 14 ) =>
	stroke20( '<path d="M5 10h10" stroke="{c}" stroke-width="2" stroke-linecap="round"/>', s );

export const icoCheck = ( s = 14 ) =>
	stroke20( `<path d="${ PATH_CHECK }" stroke="{c}" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>`, s );

export const icoCross = ( s = 12 ) =>
	stroke20( `<path d="${ PATH_CROSS }" stroke="{c}" stroke-width="1.8" stroke-linecap="round"/>`, s );

export const icoLock = ( s = 13 ) =>
	stroke20( '<rect x="4.5" y="8.5" width="11" height="8" rx="2" stroke="{c}" stroke-width="1.5"/><path d="M7 8.5V6.5a3 3 0 0 1 6 0v2" stroke="{c}" stroke-width="1.5"/>', s );

export const icoChevronRight = ( s = 15, c = 'currentColor' ) =>
	stroke20( '<path d="M8 4.5 13.5 10 8 15.5" stroke="{c}" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>', s, c );

export const icoChevronLeft = ( s = 15, c = 'currentColor' ) =>
	stroke20( '<path d="M12 4.5 6.5 10l5.5 5.5" stroke="{c}" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>', s, c );

export const icoChevronDown = ( s = 13, c = 'currentColor' ) =>
	stroke20( '<path d="M4.5 8 10 13.5 15.5 8" stroke="{c}" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>', s, c );

export const icoFlag = ( s = 14 ) =>
	stroke20( '<path d="M5 17V3.5M5 4h9.5l-2 3 2 3H5" stroke="{c}" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoClock = ( s = 16 ) =>
	stroke20( '<circle cx="10" cy="10" r="7.5" stroke="{c}" stroke-width="1.5"/><path d="M10 6v4.2l2.8 1.6" stroke="{c}" stroke-width="1.5" stroke-linecap="round"/>', s );

export const icoVolume = ( s = 20 ) =>
	stroke20( '<path d="M3 8h3l4-3v10l-4-3H3zM13 7a4 4 0 0 1 0 6M15 4a8 8 0 0 1 0 12" stroke="{c}" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoVolumeOff = ( s = 20 ) =>
	stroke20( '<path d="M3 8h3l4-3v10l-4-3H3zM13 7l5 6M18 7l-5 6" stroke="{c}" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoPictureInPicture = ( s = 20 ) =>
	stroke20( '<rect x="2" y="4" width="16" height="12" rx="2" stroke="{c}" stroke-width="1.5"/><rect x="10" y="10" width="6" height="4" rx="1" fill="{c}"/>', s );

export const icoCalendar = ( s = 16 ) =>
	stroke20( '<path d="M4 6h12v10H4zM4 9h12M7 4v3M13 4v3" stroke="{c}" stroke-width="1.6" stroke-linecap="round"/>', s );

export const icoAlert = ( s = 16 ) =>
	stroke20( '<path d="M10 4v7M10 14.5v.5" stroke="{c}" stroke-width="1.8" stroke-linecap="round"/>', s );

/** Информация «i» в круге — подсказки и легенды. */
export const icoInfo = ( s = 16 ) =>
	stroke20( '<circle cx="10" cy="10" r="7" stroke="{c}" stroke-width="1.6"/><path d="M10 9v5M10 6.3v.4" stroke="{c}" stroke-width="1.8" stroke-linecap="round"/>', s );

/** Колокольчик уведомлений — зеркало Icon::Bell (inc/Enums/Ui/Icon.php). */
export const icoBell = ( s = 20 ) =>
	stroke20( '<path d="M10 3a4 4 0 0 0-4 4c0 4-1.5 5-1.5 5h11S14 11 14 7a4 4 0 0 0-4-4zM8.5 15a1.5 1.5 0 0 0 3 0" stroke="{c}" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoBookmark = ( s = 18 ) =>
	stroke20( '<path d="M5 4h10v12l-5-2.5L5 16z" stroke="{c}" stroke-width="1.5" stroke-linejoin="round"/>', s );

export const icoShield = ( s = 18 ) =>
	stroke20( '<path d="M10 2l7 3v5c0 4-3 7-7 8-4-1-7-4-7-8V5z" stroke="{c}" stroke-width="1.5" stroke-linejoin="round"/>', s );

export const icoSearch = ( s = 14 ) =>
	stroke20( '<circle cx="9" cy="9" r="5.5" stroke="{c}" stroke-width="1.6"/><path d="m13.5 13.5 3.2 3.2" stroke="{c}" stroke-width="1.6" stroke-linecap="round"/>', s );

/** Файл-вложение задания (зеркало PHP Icon::File). */
export const icoFile = ( s = 16 ) =>
	stroke20( '<path d="M5 2.5h6.2L15.5 6.8V17.5H5V2.5z" stroke="{c}" stroke-width="1.5" stroke-linejoin="round"/><path d="M11 3v4.3h4.3" stroke="{c}" stroke-width="1.5" stroke-linejoin="round"/>', s );

/** Скачивание вложения (зеркало PHP Icon::Download). */
export const icoDownload = ( s = 17 ) =>
	stroke20( '<path d="M10 3v9m0 0 3.5-3.5M10 12 6.5 8.5M4 16h12" stroke="{c}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>', s );

/** Стрелка-вправо в кнопке действия (зеркало PHP Icon::ArrowRight). */
export const icoArrowRight = ( s = 16 ) =>
	stroke20( '<path d="M4 10h11m0 0-4-4m4 4-4 4" stroke="{c}" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoCopy = ( s = 14 ) =>
	stroke20( '<rect x="7" y="7" width="9" height="9" rx="1.5" stroke="{c}" stroke-width="1.6"/><path d="M4 13V5a1 1 0 0 1 1-1h8" stroke="{c}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoSwap = ( s = 15 ) =>
	stroke20( '<path d="M4 7h9m0 0-3-3m3 3-3 3M16 13H7m0 0 3-3m-3 3 3 3" stroke="{c}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoContinue = ( s = 16 ) =>
	stroke20( '<path d="M4 10h9m0 0-3-3m3 3-3 3M16 10h.01" stroke="{c}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>', s );

/** Индикатор записи занятия (КТП): зелёная — запись есть, красная — занятие прошло без записи. */
export const icoCamera = ( s = 14, c = 'currentColor' ) =>
	stroke20( '<rect x="2.5" y="6" width="10" height="8" rx="1.5" stroke="{c}" stroke-width="1.5"/><path d="M12.5 9.2 17 6.5v7l-4.5-2.7" stroke="{c}" stroke-width="1.5" stroke-linejoin="round"/>', s, c );

export const icoLogout = ( s = 16 ) =>
	stroke20( '<path d="M8 5V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H9a1 1 0 0 1-1-1v-1M11 10H3m0 0 3-3m-3 3 3 3" stroke="{c}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoHome = ( s = 19 ) =>
	stroke20( '<path d="M3 9.5 10 4l7 5.5M5 8.5V16h10V8.5" stroke="{c}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoUsers = ( s = 19 ) =>
	stroke20( '<circle cx="7.5" cy="7" r="2.5" stroke="{c}" stroke-width="1.6"/><path d="M3 16c0-2.5 2-4.5 4.5-4.5S12 13.5 12 16M13 5.2a2.5 2.5 0 0 1 0 4.6M17 16c0-2-1.2-3.7-3-4.3" stroke="{c}" stroke-width="1.6" stroke-linecap="round"/>', s );

export const icoJournal = ( s = 19 ) =>
	stroke20( '<rect x="3" y="3.5" width="14" height="13" rx="2" stroke="{c}" stroke-width="1.6"/><path d="M3 7.5h14M8 7.5v9" stroke="{c}" stroke-width="1.6"/>', s );

export const icoDocCheck = ( s = 19 ) =>
	stroke20( '<path d="M5 3h8l3 3v11H5z" stroke="{c}" stroke-width="1.6" stroke-linejoin="round"/><path d="M7.5 10l2 2 4-4.5" stroke="{c}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>', s );

/* D3 (.docs/Tasks.md): вкладка «Работы» — входящий лоток («на проверку»). */
export const icoInbox = ( s = 19 ) =>
	stroke20( '<path d="M3 11.5 5.5 4h9l2.5 7.5v4.5a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z" stroke="{c}" stroke-width="1.6" stroke-linejoin="round"/><path d="M3 11.5h4.5l1 2h3l1-2H17" stroke="{c}" stroke-width="1.6" stroke-linejoin="round"/>', s );

export const icoCalendarBoard = ( s = 19 ) =>
	stroke20( '<rect x="3" y="4" width="14" height="13" rx="2" stroke="{c}" stroke-width="1.6"/><path d="M3 8h14M7 2.5v3M13 2.5v3" stroke="{c}" stroke-width="1.6" stroke-linecap="round"/>', s );

export const icoBook = ( s = 19 ) =>
	stroke20( '<path d="M4 4h7v12H4zM11 4h5v12h-5" stroke="{c}" stroke-width="1.6" stroke-linejoin="round"/>', s );

export const icoSliders = ( s = 19 ) =>
	stroke20( '<path d="M3 5h14M3 10h14M3 15h14" stroke="{c}" stroke-width="1.6" stroke-linecap="round"/><path d="M7 3v4m6 1v4m-5 1v4" stroke="{c}" stroke-width="2.4" stroke-linecap="round"/>', s );

export const icoPrinter = ( s = 19 ) =>
	stroke20( '<path d="M6 7V3h8v4M6 14H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2h-2M6 12h8v5H6zM15 10h.5" stroke="{c}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>', s );

export const icoStar = ( s = 19 ) =>
	stroke20( '<path d="M10 3 12 7l4.5.6-3.3 3.2.8 4.5L10 13.2 6 15.5l.8-4.5L3.5 7.7 8 7z" stroke="{c}" stroke-width="1.5" stroke-linejoin="round"/>', s );

/** Маркер кабинета/аудитории (map-pin), viewBox 16×16. */
export const icoMapPin = ( s = 13 ) =>
	`<svg width="${ s }" height="${ s }" viewBox="0 0 16 16" fill="none"><path d="M8 2C5.5 2 4 3.8 4 6c0 3 4 8 4 8s4-5 4-8c0-2.2-1.5-4-4-4z" stroke="currentColor" stroke-width="1.3"/><circle cx="8" cy="6" r="1.4" fill="currentColor"/></svg>`;

/** Шестерёнка настроек (заливочная), viewBox 20×20. */
export const icoGear = ( s = 18 ) =>
	`<svg width="${ s }" height="${ s }" viewBox="0 0 20 20" fill="none"><path fill="currentColor" fill-rule="evenodd" clip-rule="evenodd" d="M8.94 2.5a1 1 0 0 0-.98.8l-.24 1.19a5.6 5.6 0 0 0-1.28.74l-1.15-.4a1 1 0 0 0-1.19.45L3.04 7.11a1 1 0 0 0 .2 1.25l.9.79a5.7 5.7 0 0 0 0 1.5l-.9.79a1 1 0 0 0-.2 1.25l1.06 1.84a1 1 0 0 0 1.19.45l1.15-.4c.39.3.82.55 1.28.74l.24 1.19a1 1 0 0 0 .98.8h2.12a1 1 0 0 0 .98-.8l.24-1.19c.46-.19.89-.44 1.28-.74l1.15.4a1 1 0 0 0 1.19-.45l1.06-1.84a1 1 0 0 0-.2-1.25l-.9-.79a5.7 5.7 0 0 0 0-1.5l.9-.79a1 1 0 0 0 .2-1.25l-1.06-1.84a1 1 0 0 0-1.19-.45l-1.15.4a5.6 5.6 0 0 0-1.28-.74l-.24-1.19a1 1 0 0 0-.98-.8H8.94zM10 12.8a2.8 2.8 0 1 1 0-5.6 2.8 2.8 0 0 1 0 5.6z"/></svg>`;

/* ── Заливочные мелкие (кареты, грипы, пин) ───────────────────────────── */

/** Карет-треугольник вниз, viewBox 12×12; cls — класс на <svg> (напр. 'kp-caret'). */
export const icoCaret = ( s = 12, cls = '' ) =>
	`<svg${ cls ? ` class="${ cls }"` : '' } width="${ s }" height="${ s }" viewBox="0 0 12 12"><path d="M3 4.5 6 8l3-3.5z" fill="currentColor"/></svg>`;

/** Грип перетаскивания (6 точек), viewBox 12×12. */
export const icoGrip = ( s = 12 ) =>
	`<svg width="${ s }" height="${ s }" viewBox="0 0 12 12"><path fill="currentColor" d="M4 2.5h1v1H4zm3 0h1v1H7zM4 5.5h1v1H4zm3 0h1v1H7zM4 8.5h1v1H4zm3 0h1v1H7z"/></svg>`;

/** Пин закреплённой темы (заливочный), viewBox 14×14. */
export const icoPinFilled = ( s = 11 ) =>
	`<svg width="${ s }" height="${ s }" viewBox="0 0 14 14" fill="currentColor"><path d="M9.5 1.5 12.5 4.5 10 7l.5 3-3-2-3.5 3.5L4.5 8 2 7.5 4.5 5 7 4z"/></svg>`;

/* ── Заливочные admin-экшены (fill="currentColor") ────────────────────── */
const fill20 = ( body, s ) =>
	`<svg width="${ s }" height="${ s }" viewBox="0 0 20 20" fill="currentColor">${ body }</svg>`;
const fill24 = ( body, s ) =>
	`<svg width="${ s }" height="${ s }" viewBox="0 0 24 24" fill="currentColor">${ body }</svg>`;

export const icoPlus = ( s = 13 ) =>
	fill20( '<path d="M10 4v6H4v2h6v6h2v-6h6v-2h-6V4z"/>', s );

export const icoX = ( s = 13 ) =>
	fill24( '<path d="M19 6.41 17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/>', s );

export const icoPencil = ( s = 13 ) =>
	fill24( '<path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1 1 0 0 0 0-1.41l-2.34-2.34a1 1 0 0 0-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/>', s );

export const icoReplace = ( s = 13 ) =>
	fill24( '<path d="M16 17.01V10h-2v7.01h-3L15 21l4-3.99h-3zM9 3 5 6.99h3V14h2V6.99h3L9 3z"/>', s );

export const icoImport = ( s = 13 ) =>
	fill20( '<path d="M10 2 5 7h3v5h4V7h3l-5-5zM3 14h14v3a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-3z"/>', s );

export const icoTrash = ( s = 13 ) =>
	fill24( '<path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/>', s );

export const icoModule = ( s = 13 ) =>
	fill20( '<path d="M3 3h6v6H3V3zm8 0h6v6h-6V3zM3 11h6v6H3v-6zm8 4h6v2h-6v-2zm2-2h2v-2h-2v2z"/>', s );

export const icoEye = ( s = 14 ) =>
	fill20( '<path d="M10 4C5.5 4 2 10 2 10s3.5 6 8 6 8-6 8-6-3.5-6-8-6zm0 10a4 4 0 1 1 0-8 4 4 0 0 1 0 8zm0-6a2 2 0 1 0 0 4 2 2 0 0 0 0-4z"/>', s );

export const icoEyeOff = ( s = 14 ) =>
	stroke20( '<path d="M2 2l16 16M8 4.2A8 8 0 0 1 10 4c4.5 0 8 6 8 6a19 19 0 0 1-3 3.7M5.2 5.2A20 20 0 0 0 2 10s3.5 6 8 6a8 8 0 0 0 4-.9M8.2 8.2a2.5 2.5 0 0 0 3.6 3.6" stroke="{c}" stroke-width="1.5" stroke-linecap="round"/>', s );

/* ── Глифы типов шагов урока (viewBox 24×24) ──────────────────────────────
   Ключи — UI-типы конструктора (step-editor.js TYPE_UI): lecture, video,
   practice, assessment, task. Маппинг StepType → UI: text→lecture, video→video,
   task→task, work→practice, assessment→assessment (см. player/icons.js). */
export const STEP_GLYPHS = {
	lecture:    '<path d="M6 3h9l5 5v13a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1zm8 1.5V8h3.5L14 4.5zM8 12h8v1.6H8V12zm0 3.4h8V17H8v-1.6zM8 8.6h4v1.6H8V8.6z"/>',
	video:      '<path d="M4 5h16a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm6 3.2v7.6l6-3.8-6-3.8z"/>',
	broadcast:  '<path d="M19 12A7 7 0 1 1 5 12A7 7 0 1 1 19 12Z"/>',
	practice:   '<path d="M9.4 16.6 4.8 12l4.6-4.6L8 6l-6 6 6 6 1.4-1.4zm5.2 0L19.2 12l-4.6-4.6L16 6l6 6-6 6-1.4-1.4z"/>',
	assessment: '<path d="M4 5h7v2H4V5zm0 6h7v2H4v-2zm0 6h7v2H4v-2zm14.3-9.3 1.4 1.4-5 5-3-3 1.4-1.4 1.6 1.6 3.6-3.6zm0 6 1.4 1.4-5 5-3-3 1.4-1.4 1.6 1.6 3.6-3.6z"/>',
	// Типы работ (WorkType): `practice` — выше (скобки кода); самостоятельная — таймер, домашняя — дом.
	independent: '<path d="M15 1H9v2h6V1zm-4 13h2V8h-2v6zm8.03-6.61 1.42-1.42c-.43-.51-.9-.99-1.41-1.41l-1.42 1.42C16.07 4.74 14.12 4 12 4c-4.97 0-9 4.03-9 9s4.02 9 9 9 9-4.03 9-9c0-2.12-.74-4.07-1.97-5.61zM12 20c-3.87 0-7-3.13-7-7s3.13-7 7-7 7 3.13 7 7-3.13 7-7 7z"/>',
	homework:   '<path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/>',
	// Опрос: «голый» знак вопроса (у шага «Задача» тот же знак в круге). Контур знака из глифа `task`, увеличенный на весь холст.
	survey:     '<path transform="translate(-6 -6.75) scale(1.5)" d="M15.07 11.25l-.9.92C13.45 12.9 13 13.5 13 15h-2v-.5c0-1.1.45-2.1 1.17-2.83l1.24-1.26c.37-.36.59-.86.59-1.41 0-1.1-.9-2-2-2s-2 .9-2 2H8c0-2.21 1.79-4 4-4s4 1.79 4 4c0 .88-.36 1.68-.93 2.25zM11 17h2v2h-2z"/>',
	task:       '<path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 17h-2v-2h2v2zm2.07-7.75-.9.92C13.45 12.9 13 13.5 13 15h-2v-.5c0-1.1.45-2.1 1.17-2.83l1.24-1.26c.37-.36.59-.86.59-1.41 0-1.1-.9-2-2-2s-2 .9-2 2H8c0-2.21 1.79-4 4-4s4 1.79 4 4c0 .88-.36 1.68-.93 2.25z"/>',
};

/** Глиф типа шага для админки (fill наследуется из CSS, как в конструкторе). */
export const stepIcon = ( ui, s = 22 ) =>
	`<svg viewBox="0 0 24 24" width="${ s }" height="${ s }">${ STEP_GLYPHS[ ui ] || STEP_GLYPHS.lecture }</svg>`;

// Контурные иконки действий в таблицах; зеркало Inc\Enums\Ui\Icon.
export const icoActionView = (s = 19) => stroke20('<g stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"><path d="M2 10s3-5.8 8-5.8 8 5.8 8 5.8-3 5.8-8 5.8S2 10 2 10Z"/><circle cx="10" cy="10" r="2.5"/></g>', s);
export const icoActionEdit = (s = 19) => stroke20('<g stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"><path d="m3.5 13.5 10-10 3 3-10 10-4 .8.8-3.8ZM12.3 4.7l3 3"/></g>', s);
export const icoActionDelete = (s = 19) => stroke20('<g stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"><path d="M3.5 5.5h13M7.5 5.5V3h5v2.5M5 5.5l.8 11h8.4l.8-11M8.2 8.5v5M11.8 8.5v5"/></g>', s);
export const icoActionEnroll = (s = 19) => stroke20('<g stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"><path d="M10 3.5h6.5v13H10M2.5 10h10m-3.8-3.8 3.8 3.8-3.8 3.8"/></g>', s);
export const icoActionExpel = (s = 19) => stroke20('<g stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"><path d="M10 3.5h6.5v13H10M12.5 10h-10m3.8-3.8L2.5 10l3.8 3.8"/></g>', s);
export const icoActionTransfer = (s = 19) => stroke20('<g stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6.5h14m-3.5-3.5L17 6.5 13.5 10M17 13.5H3m3.5-3.5L3 13.5 6.5 17"/></g>', s);
export const icoActionMore = (s = 19) => stroke20('<g stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"><circle cx="4.5" cy="10" r="1"/><circle cx="10" cy="10" r="1"/><circle cx="15.5" cy="10" r="1"/></g>', s);
