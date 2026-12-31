import { renderChapterRows, renderAttachmentRows } from './video-editor.js';
import { registerBlockButtons } from '../../../tinymce/editor-blocks.js';

/**
 * inline-editor.js — тело инлайнового шага (text / video):
 * TinyMCE/wp.editor с кнопками блоков и LaTeX, поля видео-шага, ссылка
 * трансляции. Вынесено из step-editor.js без изменения поведения: связки с
 * инстансом редактора передаются через `ctx` — `tinyState` (держатель id
 * активного TinyMCE, общий с destroyTiny), `scheduleSave`.
 *
 * Таблица, блок кода и формула — общие с редактором задания кнопки
 * (`tinymce/editor-blocks.js`). Регистрируются прямо в `setup`, а не внешним
 * плагином: редактор шага поднимает `wp.editor.initialize()` из JS, и
 * `mce_external_plugins` до него не доезжает. Плагин `table` из комплекта
 * TinyMCE не используется — в сборке WordPress его нет, а с CDN он терялся
 * вместе с кнопкой.
 *
 * Делимитеры формулы здесь мэтджаксовые (`\(…\)` / `\[…\]`): шаг урока
 * рендерит MathJax, настроенный в `Core\Assets\BundleLoader`.
 */

/**
 * Разворачивает произвольно вложенные <div>/<span>-обёртки без семантики —
 * их приносит вставка из внешних редакторов (Google Colab, Jupyter export
 * и т.п.), а модель лекции держит только плоские блочные теги (p/h1-h4/
 * ul/ol/pre/blockquote/table/img — см. _step-text.scss). Строки кода,
 * скопированные построчно как отдельные `<div><code>…</code></div>`,
 * склеиваются в один `<pre><code>` — иначе каждая строка рендерится своим
 * блоком с рамкой.
 */
function cleanPastedNode( root ) {
	// Разворачивать div/span, пока не останется ни одного — глубина
	// исходной вложенности произвольна (у Colab бывает 4-5 уровней).
	let wrapper;
	while ( ( wrapper = root.querySelector( 'div, span' ) ) ) {
		while ( wrapper.firstChild ) {
			wrapper.parentNode.insertBefore( wrapper.firstChild, wrapper );
		}
		wrapper.remove();
	}

	// Соседние «голые» <code> на верхнем уровне (по одной строке кода на
	// исходный div) — склеить в один <pre><code>, разделив переносами.
	const children = Array.from( root.childNodes );
	let i = 0;
	while ( i < children.length ) {
		const node = children[ i ];
		if ( node.nodeType === 1 && 'CODE' === node.tagName ) {
			let j = i;
			const lines = [];
			while ( j < children.length && children[ j ].nodeType === 1 && 'CODE' === children[ j ].tagName ) {
				lines.push( children[ j ].textContent );
				j++;
			}
			const pre  = document.createElement( 'pre' );
			const code = document.createElement( 'code' );
			code.textContent = lines.join( '\n' );
			pre.appendChild( code );
			root.insertBefore( pre, children[ i ] );
			for ( let k = i; k < j; k++ ) {
				root.removeChild( children[ k ] );
			}
			i = j;
		} else {
			i++;
		}
	}
}

let editorSequence = 0;

/** Read the active mode, including changes made in WordPress's HTML tab. */
export function readInlineContent( textarea, editor ) {
	return editor && ! editor.isHidden() ? editor.getContent() : textarea.value;
}

export function destroyTiny( tinyState ) {
	if ( tinyState.id ) {
		tinyState.flush?.();
		const id = tinyState.id;
		tinyState.id = null;
		tinyState.flush = null;
		if ( window.wp?.editor ) {
			window.wp.editor.remove( id );
		} else if ( window.tinymce?.get( id ) ) {
			window.tinymce.get( id ).remove();
		}
	}
}

export function inlineEditor( ed, step, ctx ) {
	const { tinyState, scheduleSave, registerLectureBlocks, compact, titleField, contentCss } = ctx;
	if ( 'text' === step.type ) {
		const tid = `fs-se-rte-${ ++editorSequence }`;
		tinyState.id = tid;
		ed.innerHTML ='<textarea id="' + tid + '" class="fs-cb-rte-target"></textarea>';
		const area = ed.querySelector( '#' + tid );
		area.value = step.payload.content || '';
		area.rows = 16;
		area.setAttribute( 'aria-label', 'Текст лекции' );
		let lastContent = area.value;
		let ready = false;
		ed.classList.add( 'fs-rte-loading' ); // анти-флэш: снимется по событию init редактора

		function onEditorChange() {
			if ( tinyState.id !== tid ) { return; }
			const mc = window.tinymce?.get( tid );
			if ( mc && ! ready && ! mc.isHidden() ) { return; }
			const value = readInlineContent( area, mc );
			if ( value === lastContent ) { return; }
			lastContent = value;
			step.payload.content = value;
			scheduleSave();
		}
		tinyState.flush = onEditorChange;
		area.addEventListener( 'input', onEditorChange );

		// Добавляет кнопки плагина в тулбар TinyMCE 4: блоки (таблица, код,
		// формула) — общие с редактором задания, остальное — своё.
		function setupButtons( editor ) {
			// Таблица и формула — общие с заданием; «Код» и «Изображение» — блоки
			// как в статье, со своими модалками (lecture-blocks.js).
			registerBlockButtons( editor, { latex: 'mathjax', code: ! registerLectureBlocks } );
			registerLectureBlocks?.( editor );

			editor.addButton( 'code_inline', {
				text   : '</>',
				tooltip: 'Инлайн-код',
				onclick() {
					editor.formatter.toggle( 'code_inline' );
				},
				onPostRender() {
					const btn = this;
					editor.on( 'NodeChange', () => btn.active( editor.formatter.match( 'code_inline' ) ) );
				},
			} );
			editor.on( 'init', () => {
				if ( contentCss ) editor.dom.loadCSS( contentCss );
				editor.formatter.register( 'code_inline', { inline: 'code' } );
				lastContent = readInlineContent( area, editor );
				ready = true;
				ed.classList.remove( 'fs-rte-loading' );
			} );
			// Медиатека целиком (файлы, видео, картинка «как есть»); картинку как в
			// статье — с размером и подписью — вставляет кнопка «Изображение».
			editor.addButton( 'fs_media', {
				icon   : 'dashicon dashicons-admin-media',
				tooltip: 'Добавить медиафайл',
				disabled: ! window.wp?.media,
				onclick() {
					window.wp?.media?.editor?.open( editor.id );
				},
			} );
			editor.on( 'NodeChange change input undo redo', onEditorChange );
		}

		// TinyMCE вычищает класс у `<pre>` и `<table>` при переключении вкладок
		// «Визуально»/«Текст», а без него блок кода на фронте остаётся
		// неподсвеченным (`frontend/components/code-block.js` ищет именно класс).
		// У листинга класс и язык висят на `<code>`, у картинки — класс на `<figure>`:
		// их тоже бережём.
		const extendedElements = 'pre[class|id|style],code[class|data-lang],table[class|id|style],figure[class],figcaption';
		const blocks = `fs_table fs_code_block ${ registerLectureBlocks ? 'fs_image ' : '' }fs_formula`;

		if ( window.wp?.editor ) {
			window.wp.editor.initialize( tid, {
				tinymce: {
					wpautop                : true,
					plugins                : 'charmap colorpicker fullscreen hr lists paste tabfocus textcolor wordpress wpautoresize wpeditimage wplink wptextpattern',
					toolbar1               : compact ? 'formatselect bold italic underline | bullist numlist | link | fs_table fs_code_block fs_formula fs_media | fullscreen | wp_adv' : 'bold italic underline strikethrough code_inline | formatselect | forecolor | bullist numlist | blockquote hr | alignleft aligncenter alignright | link unlink | fs_media | removeformat | undo redo | fullscreen',
					toolbar2               : compact ? 'strikethrough code_inline forecolor | blockquote hr alignleft aligncenter alignright | unlink removeformat charmap ' + ( registerLectureBlocks ? 'fs_image ' : '' ) + '| undo redo' : blocks + ' | charmap',
					// Второй ряд WordPress прячет до нажатия «Показать/скрыть панель», а
					// этой кнопки у нас нет — без флага блоки было не достать вовсе.
					wordpress_adv_hidden   : Boolean(compact),
					height                 : compact ? 440 : 400,
					extended_valid_elements: extendedElements,
					paste_postprocess      : ( plugin, args ) => cleanPastedNode( args.node ),
					setup                  : setupButtons,
				},
				quicktags   : { buttons: 'strong,em,link,ul,ol,li,code,close' },
				mediaButtons: false,
			} );
			if ( compact && titleField ) ed.querySelector( '.wp-editor-tools' )?.prepend( titleField );
		} else if ( window.tinymce ) {
			window.tinymce.init( {
				selector               : '#' + tid,
				toolbar                : 'bold italic underline strikethrough code_inline | formatselect | bullist numlist | blockquote hr | alignleft aligncenter alignright | link | charmap | ' + blocks + ' | removeformat | undo redo | fullscreen',
				menubar                : false,
				statusbar              : false,
				plugins                : 'link lists hr charmap fullscreen',
				height                 : 400,
				skin_url               : window.tinymce?.baseURL + '/skins/lightgray',
				extended_valid_elements: extendedElements,
				paste_postprocess      : ( plugin, args ) => cleanPastedNode( args.node ),
				setup                  : setupButtons,
			} );
		} else {
			ed.classList.remove( 'fs-rte-loading' );
		}
	} else if ( 'broadcast' === step.type ) {
		ed.innerHTML = '<div class="field-row"><label>Ссылка на трансляцию</label><input class="field-input" data-stream-url placeholder="https://…"></div>';
		const url = ed.querySelector( '[data-stream-url]' );
		url.value = step.payload.stream_url || '';
		url.addEventListener( 'input', () => { step.payload.stream_url = url.value; scheduleSave(); } );
	} else if ( 'video' === step.type ) {
		ed.innerHTML = `
			<div class="field-row"><label>Ссылка на видео</label><input class="field-input" data-url placeholder="https://…mp4 (нативный плеер) или YouTube/VK/Rutube (встраивание)"></div>
			<div class="field-row"><label>Описание под видео</label><textarea class="field-input" data-desc placeholder="Краткое описание…"></textarea></div>
			<div class="field-row"><label>Таймкоды с главами</label>
				<div class="fs-cb-chapters" data-chapters></div>
				<button type="button" class="button prof-btn" data-chapter-add>+ Глава</button>
			</div>
			<div class="field-row"><label>Вложения-конспекты (скачивание под плеером)</label>
				<div class="fs-cb-attachments" data-attach-list></div>
				<button type="button" class="button prof-btn" data-attach-add>+ Файл из медиабиблиотеки</button>
			</div>`;
		const url  = ed.querySelector( '[data-url]' );
		const desc = ed.querySelector( '[data-desc]' );
		url.value  = step.payload.url || '';
		desc.value = step.payload.description || '';
		url.addEventListener( 'input', () => { step.payload.url = url.value; scheduleSave(); } );
		desc.addEventListener( 'input', () => { step.payload.description = desc.value; scheduleSave(); } );

		renderChapterRows( ed.querySelector( '[data-chapters]' ), step, scheduleSave );
		renderAttachmentRows( ed.querySelector( '[data-attach-list]' ), step, scheduleSave );

		ed.querySelector( '[data-chapter-add]' ).addEventListener( 'click', () => {
			step.payload.chapters = step.payload.chapters || [];
			step.payload.chapters.push( { t: 0, title: '' } );
			renderChapterRows( ed.querySelector( '[data-chapters]' ), step, scheduleSave );
			scheduleSave();
		} );

		const attach = ed.querySelector( '[data-attach-add]' );
		attach.disabled = ! window.wp?.media;
		attach.addEventListener( 'click', () => {
			if ( ! window.wp?.media ) { return; }
			const frame = window.wp.media( { title: 'Вложения к видео', multiple: true } );
			frame.on( 'select', () => {
				if ( ! ed.isConnected ) { return; }
				const picked = frame.state().get( 'selection' ).toJSON().map( ( a ) => a.id );
				const ids    = ( step.payload.attachments || [] ).concat( picked );
				step.payload.attachments = ids.filter( ( v, i ) => ids.indexOf( v ) === i );
				renderAttachmentRows( ed.querySelector( '[data-attach-list]' ), step, scheduleSave );
				scheduleSave();
			} );
			frame.open();
		} );
	}
}
