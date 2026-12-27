import '../_types.js';
import { icoGrip, icoCaret, icoPlus, icoImport, icoModule, icoEye, icoChevronLeft } from '../../common/icons.js';
import { escapeHtml as esc } from '../modules/utils.js';
import { openPicker } from '../modules/picker.js';
import { createStepEditor } from './step-editor.js';
import { ajax, tmpKey } from './step-ajax.js';
import { createPersistence } from './course-persistence.js';
import { CourseAccess } from './course-access.js';
import { showToast } from '../modules/toast.js';
import { ConfirmModal } from '../modals/confirm-modal.js';
import { BulkPickModal } from '../modals/bulk-pick-modal.js';

/* global jQuery, fs_lms_vars */
const $ = jQuery;

/**
 * CourseBuilder — Stepik-style конструктор курса (канон: design_handoff_course_builder/).
 * Дерево «модули → уроки» слева + редактор шагов выбранного урока справа.
 * Монтируется на #fs-lms-course-builder. Сохранение — AJAX (см. CourseBuilderCallbacks
 * + reuse SaveLessonSteps). Контент шага хранится в нашей модели LessonDTO.steps[].
 *
 * Типы шага (наш StepType): text, video, task (ссылка), work (ссылка), assessment (ссылка).
 */

// Редактор шагов (лента чипов + редактор шага + автосейв) вынесен в общий
// `step-editor.js` — единый источник UI для курс-билдера и метабокса урока.
const acts = () => fs_lms_vars.ajax_actions;

const GRIP_SVG = icoGrip( 12 );
const RAIL_KEY = 'fs_lms_cb_tree_rail'; // localStorage: структура курса свёрнута до номеров

export const CourseBuilder = {
	init() {
		const mount = document.getElementById( 'fs-lms-course-builder' );
		if ( mount ) {
			createApp( mount );
		}
	},
};

// ══════════════════════════════════════════════════════════════
function createApp( mount ) {
	const courseId = parseInt( mount.dataset.courseId, 10 ) || 0;
	const subject  = String( mount.dataset.subject || '' );

	const state = { course: null, activeLessonId: null, activeModuleId: null };
	let stepEditor    = null; // активный экземпляр createStepEditor() для выбранного урока
	let initialStepRef = 0;  // step_ref из URL — используется однократно при первом renderLessonEditor
	let initialStepKey = ''; // step_key из URL (#15-E, deep-link на text/video-шаг без ref)
	const persist  = createPersistence( { courseId, mount, state, onPublishToggle: () => renderEditor() } );

	if ( courseId > 0 ) {
		mount.innerHTML = '<p class="fs-cb-loading">Загрузка курса…</p>';
		ajax( acts().getCourseBuilder, { course_id: courseId } )
			.then( ( tree ) => { state.course = tree; bootstrap(); } )
			.catch( ( msg ) => { mount.innerHTML = `<div class="notice notice-error"><p>${ esc( msg ) }</p></div>`; } );
	} else if ( subject ) {
		renderCreateCourse();
	} else {
		mount.innerHTML = '<div class="notice notice-warning"><p>Откройте конструктор из библиотеки «Курсы» или укажите предмет.</p></div>';
	}

	// ── создание курса ──
	function renderCreateCourse() {
		mount.innerHTML = `
			<div class="fs-cb-create">
				<h2>Новый курс</h2>
				<input type="text" class="fs-cb-create-title" placeholder="Название курса">
				<button type="button" class="button button-primary fs-cb-create-btn">Создать курс</button>
			</div>`;
		mount.querySelector( '.fs-cb-create-btn' ).addEventListener( 'click', () => {
			const title = mount.querySelector( '.fs-cb-create-title' ).value.trim();
			ajax( acts().createCourseDraft, { subject_key: subject, title } )
				.then( ( data ) => {
					const url = new URL( window.location.href );
					url.searchParams.set( 'course', data.id );
					url.searchParams.delete( 'subject' );
					window.location.href = url.toString();
				} )
				.catch( ( msg ) => showToast( msg, 'error' ) );
		} );
	}

	// ── каркас приложения ──
	function bootstrap() {
		const params       = new URLSearchParams( window.location.search );
		const lessonParam  = parseInt( params.get( 'lesson' ), 10 ) || 0;
		initialStepRef     = parseInt( params.get( 'step_ref' ), 10 ) || 0;
		initialStepKey     = String( params.get( 'step_key' ) || '' );

		const first = firstLesson();
		state.activeLessonId = lessonParam > 0 ? lessonParam : ( first ? first.id : null );

		renderShell();
		renderTree();
		renderEditor();
		autoHideNotices();

		// Прокручиваем дерево к активному уроку при навигации из внешней ссылки.
		if ( lessonParam > 0 ) {
			mount.querySelector( '.lesson.active' )?.scrollIntoView( { block: 'center', behavior: 'smooth' } );
		}
	}

	function autoHideNotices() {
		document.querySelectorAll( '.wrap > .notice, .wrap > .updated, .wrap > .error, .wrap > #message' )
			.forEach( ( n ) => {
				const isSave = n.id === 'message'
					|| n.classList.contains( 'notice-success' )
					|| n.classList.contains( 'notice-error' );

				if ( isSave ) {
					const type = n.classList.contains( 'notice-error' ) || n.classList.contains( 'error' )
						? 'error' : 'success';
					const text = ( n.querySelector( 'p' )?.textContent ?? n.textContent ).trim();
					if ( text ) { showToast( text, type ); }
				}

				n.remove();
			} );
	}

	function renderShell() {
		mount.innerHTML = `
			${ renderCourseStrip() }
			${ CourseAccess.markup( state.course, fs_lms_vars.subjects || [] ) }
			${ state.course.open_warning ? `
			<div class="notice notice-warning inline fs-cb-open-warning">
				<p>${ esc( state.course.open_warning ) }</p>
			</div>` : '' }
			<div class="builder">
				<div class="tree-pane">
					<div class="tree-top">
						<button type="button" class="button tree-collapse" data-tree-collapse>
							<span class="tree-collapse__ico">${ icoChevronLeft( 12 ) }</span>
							<span class="tree-collapse__text">Свернуть</span>
						</button>
						<div class="tree-head">
							<span class="th-icon" title="Структура курса">${ icoModule( 16 ) }</span>
							<span class="th-title">Структура курса</span>
							<span class="th-count" data-tree-count></span>
						</div>
					</div>
					<div class="tree-body">
						<div class="tree-scroll" data-tree></div>
						<div class="tree-add">
							<div class="add-wrap" data-add-wrap>
								<div class="add-menu">
									<div class="add-menu-box">
										<button type="button" class="add-opt" data-add-kind="lesson">${ icoPlus( 13 ) }Урок</button>
										<button type="button" class="add-opt" data-add-kind="module">${ icoModule( 13 ) }Модуль</button>
										<button type="button" class="add-opt" data-add-kind="import">${ icoImport( 13 ) }Импорт урока</button>
										<button type="button" class="add-opt" data-add-kind="import-subject">${ icoImport( 13 ) }Импорт из другого предмета</button>
									</div>
								</div>
								<button type="button" class="button add-main" data-add-main>
									${ icoPlus( 13 ) }
									<span class="add-main__text">Добавить</span>
									${ icoCaret( 10, 'add-caret' ) }
								</button>
							</div>
						</div>
					</div>
				</div>
				<div class="editor-pane" data-editor></div>
			</div>`;

		// Свёрнутая структура: остаются номера модулей/уроков, «Добавить» — один плюс.
		const builderEl = mount.querySelector( '.builder' );
		const collapseBtn = mount.querySelector( '[data-tree-collapse]' );
		const setRail = ( on ) => {
			builderEl.classList.toggle( 'is-rail', on );
			collapseBtn.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			collapseBtn.title = on ? 'Развернуть структуру' : '';
			try { localStorage.setItem( RAIL_KEY, on ? '1' : '0' ); } catch ( e ) { /* без памяти — не критично */ }
		};
		let railOn = false;
		try { railOn = '1' === localStorage.getItem( RAIL_KEY ); } catch ( e ) { /* ignore */ }
		setRail( railOn );
		collapseBtn.addEventListener( 'click', () => setRail( ! builderEl.classList.contains( 'is-rail' ) ) );

		const addWrap = mount.querySelector( '[data-add-wrap]' );
		const addMain = addWrap.querySelector( '[data-add-main]' );
		// Меню раскрывается по :hover/:focus-within; после выбора прячем его до ухода курсора.
		const closeAddMenu = () => {
			addWrap.classList.add( 'is-closed' );
			document.activeElement?.blur?.();
			addWrap.addEventListener( 'mouseleave', () => addWrap.classList.remove( 'is-closed' ), { once: true } );
		};
		const addActions = {
			lesson: addLesson,
			module: addModule,
			import: () => importLessonFlow( addMain ),
			'import-subject': importFromSubjectFlow,
		};
		addMain.addEventListener( 'click', () => { closeAddMenu(); addActions.lesson(); } );
		addWrap.querySelectorAll( '[data-add-kind]' ).forEach( ( btn ) => {
			btn.addEventListener( 'click', () => { closeAddMenu(); addActions[ btn.dataset.addKind ](); } );
		} );

		// Блокируем нативный submit формы — сохранение только через AJAX
		document.getElementById( 'post' )?.addEventListener( 'submit', ( e ) => e.preventDefault() );

		// Strip: "Опубликовать курс" (только у черновика) → AJAX, без перезагрузки
		mount.querySelector( '[data-strip-publish]' )?.addEventListener( 'click', () => {
			const prevStatus = state.course.status;
			state.course.status = 'publish';

			const done = () => {
				showToast( 'Курс опубликован', 'success' );
				// Опубликованный курс дальше сохраняется автосейвом — кнопка больше не нужна.
				mount.querySelector( '[data-strip-publish]' )?.remove();
			};

			persist.saveCourseMeta().then( done ).catch( () => { state.course.status = prevStatus; } );
		} );

		// Strip: аватар курса — картинка из медиатеки (используется чипом курса в кабинетах)
		mount.querySelector( '[data-strip-thumb]' )?.addEventListener( 'click', pickCourseAvatar );
		mount.querySelector( '[data-strip-thumb-clear]' )?.addEventListener( 'click', () => setCourseAvatar( 0, '' ) );

		CourseAccess.bind( mount, {
			state,
			save: ( patch ) => ajax( acts().saveCourseMeta, { course_id: courseId, ...patch } ),
		} );

		// Strip title: click-to-edit inline
		bindStripTitleEdit();
	}

	/** Открывает медиатеку; выбранная картинка становится аватаром курса. */
	function pickCourseAvatar() {
		if ( ! window.wp || ! wp.media ) {
			showToast( 'Медиатека недоступна на этой странице.', 'error' );
			return;
		}
		const frame = wp.media( {
			title:    'Аватар курса',
			button:   { text: 'Выбрать' },
			library:  { type: 'image' },
			multiple: false,
		} );
		frame.on( 'select', () => {
			const att = frame.state().get( 'selection' ).first().toJSON();
			const url = ( att.sizes && att.sizes.medium ? att.sizes.medium.url : att.url ) || '';
			setCourseAvatar( att.id, url );
		} );
		frame.open();
	}

	/** Обновляет миниатюру в шапке и сохраняет мету курса. `id` = 0 — снять аватар. */
	function setCourseAvatar( id, url ) {
		state.course.thumbnail_id = id;
		state.course.thumbnail    = url;

		const thumb = mount.querySelector( '[data-strip-thumb]' );
		if ( thumb ) {
			thumb.innerHTML = url
				? `<img class="course-thumb-img" src="${ esc( url ) }" alt="">`
				: `<div class="course-thumb-initials">${ esc( state.course.title.slice( 0, 2 ).toUpperCase() ) }</div>`;
		}
		mount.querySelector( '[data-strip-thumb-clear]' )?.toggleAttribute( 'hidden', ! url );

		persist.saveCourseMeta();
	}

	function bindStripTitleEdit() {
		const el = mount.querySelector( '[data-strip-title]' );
		if ( ! el ) { return; }
		el.addEventListener( 'click', startTitleEdit );
	}

	function startTitleEdit() {
		const el = mount.querySelector( '[data-strip-title]' );
		if ( ! el ) { return; }

		const prev  = state.course.title;
		const input = document.createElement( 'input' );
		input.type      = 'text';
		input.className = 'cs-title-input';
		input.value     = prev;
		el.replaceWith( input );
		input.focus();
		input.select();

		function commit() {
			const val = input.value.trim() || prev;
			state.course.title = val;

			// Keep WP native title field in sync (for form-save fallback)
			const wpTitle = document.getElementById( 'title' );
			if ( wpTitle ) { wpTitle.value = val; }

			// Restore text node
			const next = document.createElement( 'div' );
			next.className        = 'cs-title';
			next.dataset.stripTitle = '';
			next.textContent      = val;
			input.replaceWith( next );
			next.addEventListener( 'click', startTitleEdit );

			if ( val !== prev ) { persist.saveCourseMeta(); }
		}

		input.addEventListener( 'blur', commit );
		input.addEventListener( 'keydown', ( e ) => {
			if ( e.key === 'Enter' )  { e.preventDefault(); input.blur(); }
			if ( e.key === 'Escape' ) { input.value = prev; input.blur(); }
		} );
	}

	function renderCourseStrip() {
		const c         = state.course;
		const modCount  = c.modules.length;
		const lesCount  = totalLessons();
		const statusMap = { publish: 'Опубликован', draft: 'Черновик', private: 'Приватный' };
		const statusLabel = statusMap[ c.status ] || 'Черновик';

		// Thumbnail: img if available, otherwise 2-char initials badge
		const thumbHtml = c.thumbnail
			? `<img class="course-thumb-img" src="${ esc( c.thumbnail ) }" alt="">`
			: `<div class="course-thumb-initials">${ esc( c.title.slice( 0, 2 ).toUpperCase() ) }</div>`;

		return `
			<div class="course-strip">
				<div class="course-avatar">
					<button type="button" class="course-thumb" data-strip-thumb title="Аватар курса: выбрать из медиатеки">${ thumbHtml }</button>
					<button type="button" class="course-avatar-clear" data-strip-thumb-clear title="Убрать аватар" ${ c.thumbnail ? '' : 'hidden' }>×</button>
				</div>
				<div class="course-strip-main">
					<div class="cs-title" data-strip-title>${ esc( c.title ) }</div>
					<div class="cs-meta">
						<span><b data-module-count>${ modCount }</b> ${ modCount === 1 ? 'модуль' : 'модуля' }</span>
						<span><b data-lesson-count>${ lesCount }</b> ${ lesCount === 1 ? 'урок' : 'уроков' }</span>
						<span>Статус: <b>${ esc( statusLabel ) }</b></span>
						${ c.author_name ? `<span>Автор: <b>${ esc( c.author_name ) }</b></span>` : '' }
					</div>
				</div>
				<div class="course-strip-actions">
					<button type="button" class="button" data-strip-access aria-expanded="false" aria-controls="fs-course-access">Доступ</button>
					${ 'publish' === c.status ? '' : '<button type="button" class="button button-green" data-strip-publish>Опубликовать курс</button>' }
				</div>
			</div>`;
	}

	// ── helpers ──
	function totalLessons() {
		return state.course.modules.reduce( ( n, m ) => n + m.lessons.length, 0 );
	}
	function firstLesson() {
		for ( const m of state.course.modules ) {
			if ( m.lessons.length ) { return m.lessons[ 0 ]; }
		}
		return null;
	}
	function findLesson( id ) {
		for ( const m of state.course.modules ) {
			const l = m.lessons.find( ( x ) => x.id === id );
			if ( l ) { return { lesson: l, module: m }; }
		}
		return null;
	}
	function findModule( id ) {
		return state.course.modules.find( ( m ) => m.id === id ) || null;
	}
	// Куда класть новый/импортируемый урок: открыт урок → в его модуль сразу после него;
	// открыта страница модуля → в конец этого модуля; иначе — в конец последнего модуля.
	function insertionPoint() {
		const f = state.activeLessonId ? findLesson( state.activeLessonId ) : null;
		if ( f ) { return { mod: f.module, afterId: f.lesson.id }; }

		const byPage = state.activeModuleId ? findModule( state.activeModuleId ) : null;
		const mod    = byPage || state.course.modules[ state.course.modules.length - 1 ] || null;
		return mod ? { mod, afterId: 0 } : null;
	}

	// Позиция вставки в mod.lessons: после урока afterId, а если его там нет — в конец.
	function insertIndex( mod, afterId ) {
		const i = afterId ? mod.lessons.findIndex( ( l ) => l.id === afterId ) : -1;
		return i < 0 ? mod.lessons.length : i + 1;
	}

	// ══════════ TREE ══════════
	function renderTree() {
		const root = mount.querySelector( '[data-tree]' );
		root.innerHTML = '';

		state.course.modules.forEach( ( mod, mi ) => {
			if ( typeof mod.collapsed === 'undefined' ) { mod.collapsed = false; }
			const modEl = document.createElement( 'div' );
			modEl.className = 'module' + ( mod.collapsed ? ' collapsed' : '' ) + ( mod.id === state.activeModuleId ? ' active' : '' );

			const head = document.createElement( 'div' );
			head.className = 'module-head';
			head.innerHTML = `
				<span class="mod-grip">${ GRIP_SVG }</span>
				<span class="mod-caret">${ icoCaret( 12 ) }</span>
				<span class="mod-num">${ mi + 1 }</span>
				<span class="mod-main"><span class="mod-title"></span><span class="mod-desc"></span></span>
				<span class="mod-lessons">${ mod.lessons.length }</span>`;
			head.title = mod.title;
			head.querySelector( '.mod-title' ).textContent = mod.title;
			const descEl = head.querySelector( '.mod-desc' );
			if ( mod.description ) { descEl.textContent = mod.description; } else { descEl.remove(); }
			head.querySelector( '.mod-caret' ).addEventListener( 'click', ( e ) => { e.stopPropagation(); mod.collapsed = ! mod.collapsed; renderTree(); } );
			head.addEventListener( 'click', () => selectModule( mod.id ) );
			modEl.appendChild( head );
			modEl.draggable = true;
			attachModuleDrag( modEl, mod );

			const wrap = document.createElement( 'div' );
			wrap.className = 'module-lessons';
			mod.lessons.forEach( ( les ) => {
				const el = document.createElement( 'div' );
				el.className = 'lesson' + ( les.id === state.activeLessonId ? ' active' : '' );
				el.draggable = true;
				el.innerHTML = `
					<span class="les-grip">${ GRIP_SVG }</span>
					<span class="les-num">${ mi + 1 }.${ mod.lessons.indexOf( les ) + 1 }</span>
					<span class="les-title"></span>
					<span class="les-steps">${ les.steps.length }</span>`;
				el.title = les.title;
				el.querySelector( '.les-title' ).textContent = les.title;
				el.addEventListener( 'click', () => selectLesson( les.id ) );
				attachLessonDrag( el, les, mod );
				wrap.appendChild( el );
			} );
			modEl.appendChild( wrap );
			root.appendChild( modEl );
		} );

		mount.querySelector( '[data-tree-count]' ).textContent =
			`${ state.course.modules.length } модулей · ${ totalLessons() } уроков`;
	}

	// ── drag&drop ──
	let dragLessonId = null;
	let dragModuleId = null;

	const DROP_CLASSES = [ 'drop-before', 'drop-after', 'drop-into' ];

	function clearDropMarks( el ) {
		el.classList.remove( ...DROP_CLASSES );
	}

	// dropMode: 'edge' — вставка до/после цели, 'into' — вложение внутрь цели
	// (урок, брошенный на модуль: шапка, свёрнутый или пустой модуль).
	function attachDnD( el, { onStart, onEnd, isValidTarget, onDrop, containsCheck = false, dropMode = () => 'edge' } ) {
		el.addEventListener( 'dragstart', ( e ) => {
			onStart();
			el.classList.add( 'dragging' );
			e.dataTransfer.effectAllowed = 'move';
			e.stopPropagation();
		} );
		el.addEventListener( 'dragend', () => {
			if ( onEnd ) { onEnd(); }
			el.classList.remove( 'dragging' );
			mount.querySelectorAll( '.drop-before,.drop-after,.drop-into' ).forEach( clearDropMarks );
		} );
		el.addEventListener( 'dragover', ( e ) => {
			if ( ! isValidTarget() ) { return; }
			e.preventDefault(); e.stopPropagation();
			clearDropMarks( el );
			if ( 'into' === dropMode() ) {
				el.classList.add( 'drop-into' );
				return;
			}
			const r = el.getBoundingClientRect();
			const after = ( e.clientY - r.top ) > r.height / 2;
			el.classList.toggle( 'drop-after', after );
			el.classList.toggle( 'drop-before', ! after );
		} );
		el.addEventListener( 'dragleave', ( ev ) => {
			if ( containsCheck && el.contains( ev.relatedTarget ) ) { return; }
			clearDropMarks( el );
		} );
		el.addEventListener( 'drop', ( e ) => {
			if ( ! isValidTarget() ) { return; }
			e.preventDefault(); e.stopPropagation();
			const r = el.getBoundingClientRect();
			const after = ( e.clientY - r.top ) > r.height / 2;
			clearDropMarks( el );
			onDrop( after );
		} );
	}

	function attachLessonDrag( el, les, mod ) {
		attachDnD( el, {
			onStart:       () => { dragLessonId = les.id; dragModuleId = null; },
			onEnd:         () => { dragLessonId = null; },
			isValidTarget: () => ! dragModuleId && dragLessonId !== les.id,
			onDrop:        ( after ) => moveLesson( dragLessonId, mod.id, les.id, after ),
		} );
	}

	function attachModuleDrag( el, mod ) {
		// Модуль — цель и для модуля (порядок), и для урока (перенос в конец модуля):
		// иначе в пустой или свёрнутый модуль урок положить нечем.
		attachDnD( el, {
			onStart:       () => { dragModuleId = mod.id; dragLessonId = null; },
			onEnd:         () => { dragModuleId = null; },
			isValidTarget: () => ( !! dragModuleId && dragModuleId !== mod.id ) || !! dragLessonId,
			dropMode:      () => ( dragLessonId ? 'into' : 'edge' ),
			onDrop:        ( after ) => {
				if ( dragLessonId ) { moveLessonToModule( dragLessonId, mod.id ); return; }
				moveModule( dragModuleId, mod.id, after );
			},
			containsCheck: true,
		} );
	}

	function moveModule( fromId, toId, after ) {
		if ( fromId === toId ) { return; }
		const fromIdx = state.course.modules.findIndex( ( m ) => m.id === fromId );
		if ( fromIdx < 0 ) { return; }
		const [ moved ] = state.course.modules.splice( fromIdx, 1 );
		const toIdx = state.course.modules.findIndex( ( m ) => m.id === toId );
		state.course.modules.splice( toIdx >= 0 && after ? toIdx + 1 : Math.max( 0, toIdx ), 0, moved );
		renderTree();
		persist.saveStructure( 'Модуль перемещён' );
	}

	function moveLesson( lessonId, targetModuleId, targetLessonId, after ) {
		if ( ! lessonId || lessonId === targetLessonId ) { return; }
		let moved = null;
		for ( const m of state.course.modules ) {
			const i = m.lessons.findIndex( ( l ) => l.id === lessonId );
			if ( i > -1 ) { moved = m.lessons.splice( i, 1 )[ 0 ]; break; }
		}
		if ( ! moved ) { return; }
		const tm = state.course.modules.find( ( m ) => m.id === targetModuleId );
		let ti = tm.lessons.findIndex( ( l ) => l.id === targetLessonId );
		if ( ti < 0 ) { ti = tm.lessons.length - 1; }
		tm.lessons.splice( after ? ti + 1 : ti, 0, moved );
		renderTree();
		persist.saveStructure( 'Урок перемещён' );
	}

	// Урок брошен на модуль целиком (шапка / пустой / свёрнутый) — в конец модуля.
	function moveLessonToModule( lessonId, targetModuleId ) {
		const tm = findModule( targetModuleId );
		if ( ! tm ) { return; }

		const src = state.course.modules.find( ( m ) => m.lessons.some( ( l ) => l.id === lessonId ) );
		if ( ! src ) { return; }
		if ( src === tm && tm.lessons[ tm.lessons.length - 1 ]?.id === lessonId ) { return; }

		const [ moved ] = src.lessons.splice( src.lessons.findIndex( ( l ) => l.id === lessonId ), 1 );
		tm.lessons.push( moved );
		tm.collapsed = false;
		renderTree();
		persist.saveStructure( 'Урок перемещён' );
	}

	// ══════════ EDITOR ══════════
	function selectLesson( id ) {
		state.activeLessonId = id;
		state.activeModuleId = null;
		renderTree();
		renderEditor();
	}

	function selectModule( id ) {
		state.activeModuleId = id;
		state.activeLessonId = null;
		renderTree();
		renderEditor();
	}

	function renderEditor() {
		if ( stepEditor ) { stepEditor.destroy(); stepEditor = null; }
		const pane = mount.querySelector( '[data-editor]' );

		const f = state.activeLessonId ? findLesson( state.activeLessonId ) : null;
		if ( f ) { renderLessonEditor( pane, f ); return; }

		const mod = state.activeModuleId ? state.course.modules.find( ( m ) => m.id === state.activeModuleId ) : null;
		if ( mod ) { renderModuleEditor( pane, mod ); return; }

		pane.innerHTML = '<div class="editor-empty">Выберите урок или модуль слева</div>';
	}

	function renderLessonEditor( pane, f ) {
		const { lesson, module } = f;
		const mi = state.course.modules.indexOf( module ) + 1;
		const li = module.lessons.indexOf( lesson ) + 1;

		pane.innerHTML = `
			<div class="editor-top">
				<div class="editor-breadcrumb">
					<span>${ esc( state.course.title ) }</span><span>›</span>
					<span>Модуль ${ mi }: ${ esc( module.title ) }</span><span>›</span>
					<b>Урок ${ mi }.${ li }</b>
				</div>
				<div class="lesson-title-row">
					<input class="lesson-title-input" data-lesson-title value="${ esc( lesson.title ) }" placeholder="Название урока">
					<button type="button" class="lesson-flag ${ lesson.published ? 'published' : '' }" data-toggle-publish>
						${ lesson.published ? 'Опубликован' : 'Черновик' }
					</button>
					<button type="button" class="lesson-flag lesson-flag--preview" data-les-preview>${ icoEye( 13 ) } Просмотр</button>
					<button type="button" class="lesson-flag danger" data-les-del>Убрать урок</button>
				</div>
			</div>
			<div class="editor-body" data-step-mount></div>`;

		const titleInput = pane.querySelector( '[data-lesson-title]' );
		titleInput.addEventListener( 'input', () => {
			lesson.title = titleInput.value;
			mount.querySelectorAll( '.lesson.active .les-title' ).forEach( ( n ) => { n.textContent = lesson.title; } );
			persist.scheduleLessonMeta( lesson );
		} );
		pane.querySelector( '[data-toggle-publish]' ).addEventListener( 'click', () => persist.togglePublish( lesson ) );
		// Предпросмотр урока в preview-плеере (Фаза 5, D3/D4): свой маршрут, не зависит
		// от статуса поста — черновик открывается так же, как публикация.
		pane.querySelector( '[data-les-preview]' ).addEventListener( 'click', () => {
			const url = new URL( fs_lms_vars.coursePreviewUrl );
			url.searchParams.set( 'course', state.course.id );
			url.searchParams.set( 'lesson', lesson.id );
			window.open( url.toString(), '_blank' );
		} );
		pane.querySelector( '[data-les-del]' ).addEventListener( 'click', () => removeLesson( lesson, module ) );

		// Единый редактор шагов (общий модуль). Статус автосейва — в подвал курс-билдера.
		const stepRef  = initialStepRef;
		const stepKey  = initialStepKey;
		initialStepRef = 0;  // однократное потребление
		initialStepKey = ''; // однократное потребление

		stepEditor = createStepEditor( {
			mount:          pane.querySelector( '[data-step-mount]' ),
			lesson,
			subjectKey:     state.course.subject_key,
			setStatus:      persist.setStatus,
			initialStepRef: stepRef || undefined,
			initialStepKey: stepKey || undefined,
			// Прошлая тема — предыдущий урок курса (через границы модулей).
			previousTitle:  () => {
				const all = state.course.modules.flatMap( ( m ) => m.lessons );
				const i   = all.findIndex( ( l ) => l.id === lesson.id );
				return i > 0 ? String( all[ i - 1 ].title || '' ) : '';
			},
		} );
	}

	// Страница модуля (как у урока, но без шагов): имя + описание + удаление.
	function renderModuleEditor( pane, mod ) {
		const mi = state.course.modules.indexOf( mod ) + 1;

		pane.innerHTML = `
			<div class="editor-top">
				<div class="editor-breadcrumb">
					<span>${ esc( state.course.title ) }</span><span>›</span>
					<b>Модуль ${ mi }</b>
				</div>
				<div class="lesson-title-row">
					<input class="lesson-title-input" data-mod-title value="${ esc( mod.title ) }" placeholder="Название модуля">
					<button type="button" class="lesson-flag danger" data-mod-del>Удалить модуль</button>
				</div>
			</div>
			<div class="editor-body">
				<div class="module-page">
					<label class="sb-label"><input type="checkbox" data-mod-supplementary ${ mod.supplementary ? 'checked' : '' }> Дополнительные темы</label>
					<p class="description">Эти уроки можно выбрать вручную. КТП пропустит их при подсказке следующей темы.</p>
					<div class="sb-label">Описание модуля (необязательно)</div>
					<textarea class="field-input module-desc" data-mod-desc rows="5" placeholder="Кратко о модуле…">${ esc( mod.description || '' ) }</textarea>
				</div>
			</div>`;

		const titleInput = pane.querySelector( '[data-mod-title]' );
		titleInput.addEventListener( 'input', () => {
			mod.title = titleInput.value;
			mount.querySelectorAll( '.module.active .mod-title' ).forEach( ( n ) => { n.textContent = mod.title; } );
			persist.scheduleStructure();
		} );
		pane.querySelector( '[data-mod-supplementary]' ).addEventListener( 'change', ( event ) => {
			mod.supplementary = event.target.checked;
			persist.scheduleStructure();
		} );
		const descInput = pane.querySelector( '[data-mod-desc]' );
		descInput.addEventListener( 'input', () => {
			mod.description = descInput.value;
			persist.scheduleStructure();
		} );
		pane.querySelector( '[data-mod-del]' ).addEventListener( 'click', () => deleteModule( mod ) );
	}

	// ══════════ ADD lesson / module ══════════
	function addLesson() {
		const point = insertionPoint();
		if ( ! point ) { showToast( 'Сначала добавьте модуль', 'error' ); return; }
		const { mod, afterId } = point;
		// Модуль мог быть создан только что — ждём, пока структура доедет до сервера.
		mount.inert = true;
		persist.flushStructure()
			.then( ok => {
				if ( ! ok ) throw 'Сначала устраните ошибку сохранения структуры.';
				return persist.mutateStructure( revision => ajax( acts().createLessonInModule, { course_id: courseId, module_id: mod.id, title: 'Новый урок', after_lesson_id: afterId, expected_structure_revision: revision } ) );
			} )
			.then( ( node ) => {
				mod.lessons.splice( insertIndex( mod, afterId ), 0, node );
				mod.collapsed = false;
				selectLesson( node.id );
				showToast( 'Урок добавлен', 'success' );
			} )
			.catch( ( msg ) => showToast( msg, 'error' ) )
			.finally( () => { mount.inert = false; } );
	}
	function addModule() {
		const mod = { id: tmpKey( 'm' ), title: 'Новый модуль', description: '', collapsed: false, lessons: [] };
		state.course.modules.push( mod );
		selectModule( mod.id ); // открыть страницу модуля — задать имя/описание
		persist.saveStructure( 'Модуль добавлен' );
	}

	async function removeLesson( lesson, module ) {
		try {
			await ConfirmModal.confirm( {
				title:       `Убрать урок «${ lesson.title }» из курса?`,
				message:     'Урок останется в библиотеке.',
				isDanger:    true,
				confirmText: 'Убрать',
			} );
		} catch { return; }

		module.lessons = module.lessons.filter( ( l ) => l.id !== lesson.id );
		if ( state.activeLessonId === lesson.id ) {
			const fl = firstLesson();
			state.activeLessonId = fl ? fl.id : null;
		}
		renderTree();
		renderEditor();
		persist.saveStructure( 'Урок убран из курса' );
	}

	async function deleteModule( mod ) {
		const note = mod.lessons.length
			? `Удалить модуль «${ mod.title }»? Уроки останутся в библиотеке, но будут убраны из курса.`
			: `Удалить модуль «${ mod.title }»?`;
		try {
			await ConfirmModal.confirm( { title: note, isDanger: true, confirmText: 'Удалить' } );
		} catch {
			return;
		}

		const idx = state.course.modules.findIndex( ( m ) => m.id === mod.id );
		if ( idx < 0 ) { return; }
		const removed = mod.lessons.map( ( l ) => l.id );
		state.course.modules.splice( idx, 1 );
		if ( state.activeModuleId === mod.id ) { state.activeModuleId = null; }
		if ( removed.includes( state.activeLessonId ) ) {
			const fl = firstLesson();
			state.activeLessonId = fl ? fl.id : null;
		}
		renderTree();
		renderEditor();
		persist.saveStructure( 'Модуль удалён' );
	}

	// ── импорт готового урока из библиотеки ──
	function importLessonFlow( anchor ) {
		const point = insertionPoint();
		if ( ! point ) { showToast( 'Сначала добавьте модуль', 'error' ); return; }
		openLessonPicker( anchor, ( lessonId ) => importLesson( point.mod, lessonId, point.afterId ) );
	}

	function importLesson( mod, lessonId, afterId = 0 ) {
		if ( mod.lessons.some( ( l ) => l.id === lessonId ) ) {
			showToast( 'Урок уже в этом модуле', 'info' );
			return;
		}
		mount.inert = true;
		mod.lessons.splice( insertIndex( mod, afterId ), 0, { id: lessonId, title: '…', published: false, steps: [] } );
		mod.collapsed = false;
		renderTree();
		persist.saveStructure()
			.then( ok => { if ( ! ok ) throw 'Структура не сохранена.'; return reloadTree( lessonId ); } )
			.then( () => showToast( 'Урок добавлен в курс', 'success' ) )
			.catch( ( msg ) => showToast( msg, 'error' ) )
			.finally( () => { mount.inert = false; } );
	}

	// ── импорт уроков из другого предмета: копии с работами и контрольными ──
	function importFromSubjectFlow() {
		const point = insertionPoint();
		if ( ! point ) { showToast( 'Сначала добавьте модуль', 'error' ); return; }

		const others = ( fs_lms_vars.subjects || [] ).filter( ( s ) => s.key !== state.course.subject_key );
		if ( ! others.length ) { showToast( 'Других предметов нет', 'info' ); return; }

		BulkPickModal.open( {
			title:             'Импорт уроков из другого предмета',
			confirmText:       'Импортировать',
			searchPlaceholder: 'Поиск урока…',
			emptyText:         'В этом предмете нет уроков',
			subjects:          others,
			// Эндпоинт отдаёт уроки предмета целиком: вторая страница пуста — конец списка.
			fetchFn:           ( search, source, fromSubject, page ) => ( page > 1
				? Promise.resolve( [] )
				: ajax( acts().getStepCandidates, { subject_key: fromSubject, kind: 'lesson', source: 'subject', search } ) ),
		} ).then(
			( items ) => importLessonsFromSubject( point, items.map( ( it ) => parseInt( it.id, 10 ) ), false ),
			() => {}
		);
	}

	function importLessonsFromSubject( point, lessonIds, force ) {
		mount.inert = true;
		return persist.flushStructure().then( ok => {
			if ( ! ok ) throw 'Сначала устраните ошибку сохранения структуры.';
			return persist.mutateStructure( revision => ajax( acts().importLessonsFromSubject, {
			course_id:       courseId,
			module_id:       point.mod.id,
			lesson_ids:      lessonIds,
			after_lesson_id: point.afterId,
			force:           force ? 1 : 0,
			expected_structure_revision: revision,
			} ) );
		} ).then( ( res ) => {
			if ( 'duplicates' === res.status ) {
				mount.inert = false;
				return confirmRepeatedImport( point, lessonIds, res.duplicates );
			}

			const first = res.nodes[ 0 ]?.id;
			// Retain the acknowledged additions even if the follow-up tree read fails.
			point.mod.lessons.splice( insertIndex( point.mod, point.afterId ), 0, ...res.nodes );
			if ( first ) selectLesson( first );
			return reloadTree( first ).then( () => showToast(
				`Импортировано уроков: ${ res.nodes.length } (копии работ: ${ res.works }, контрольных: ${ res.assessments })`,
				'success'
			) );
		} ).catch( ( msg ) => showToast( msg, 'error' ) ).finally( () => { mount.inert = false; } );
	}

	// Урок уже импортировался в этот предмет — копия получится ещё одна, спрашиваем автора.
	function confirmRepeatedImport( point, lessonIds, duplicates ) {
		const names = duplicates.map( ( d ) => `«${ d.title }»` ).join( ', ' );

		return ConfirmModal.confirm( {
			title:       'Эти уроки уже импортировались',
			message:     `${ names } — уже есть копии в этом предмете. Импортировать ещё раз? Получатся новые независимые копии.`,
			confirmText: 'Импортировать',
			cancelText:  'Отмена',
			isDanger:    false,
		} ).then(
			() => importLessonsFromSubject( point, lessonIds, true ),
			() => {}
		);
	}

	// Перезагрузка дерева с сервера (после импорта — чтобы подтянуть шаги урока).
	function reloadTree( selectLessonId ) {
		return ajax( acts().getCourseBuilder, { course_id: courseId } ).then( ( tree ) => {
			state.course = tree;
			if ( selectLessonId ) { state.activeLessonId = selectLessonId; }
			renderTree();
			renderEditor();
			const mc = mount.querySelector( '[data-module-count]' );
			const lc = mount.querySelector( '[data-lesson-count]' );
			if ( mc ) { mc.textContent = state.course.modules.length; }
			if ( lc ) { lc.textContent = totalLessons(); }
		} );
	}

	// ── пикер готового урока (reuse GetStepCandidates kind=lesson) ──
	function openLessonPicker( anchor, onPick ) {
		const inCourseIds = () => {
			const s = new Set();
			state.course.modules.forEach( ( m ) => m.lessons.forEach( ( l ) => s.add( l.id ) ) );
			return s;
		};
		openPicker( anchor, {
			placeholder: 'Поиск урока в библиотеке…',
			emptyText:   'Нет доступных уроков',
			placement:   'above',
			fetchFn:     ( search ) => ajax( acts().getStepCandidates, { subject_key: state.course.subject_key, kind: 'lesson', source: 'subject', search } )
				.then( ( items ) => items.filter( ( it ) => ! inCourseIds().has( parseInt( it.id, 10 ) ) ) ),
			onPick:      ( id ) => onPick( id ),
		} );
	}

}
