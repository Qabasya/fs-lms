import { icoReplace } from '../../../common/icons.js';
import { escapeHtml as esc } from '../../../common/utils.js';
import { showToast } from '../../modules/toast.js';
import { ajax, acts } from '../step-ajax.js';
import { loadRefPreview, loadTaskPreview } from '../step-preview.js';

/**
 * ref-editor.js — тело ссылочного шага (task / work / assessment): выбор из
 * библиотеки, создание в новой вкладке с поллингом, превью, настройки попыток.
 * Вынесено из step-editor.js без изменения поведения: связки с инстансом
 * редактора (stepMeta, adminBase, subjectKey, openLibraryPicker,
 * renderStepsRow, renderStepBody, saveSteps, scheduleSave) передаются через `ctx`.
 */

export function refEditor( ed, step, ctx ) {
	const { stepMeta, adminBase, subjectKey, openLibraryPicker, renderStepsRow, renderStepBody, saveSteps, scheduleSave, expandStepToBundle, workTitle } = ctx;
	const meta     = stepMeta( step );
	const candKind = meta.candKind; // task | work | assessment
	const refId    = parseInt( step.payload.ref || 0, 10 );
	const isTask   = 'task' === candKind;
	const isWork   = 'work' === candKind;

	// ── Задача: отдельный UI ──────────────────────────────────────
	if ( isTask ) {
		if ( ! refId ) {
			ed.innerHTML =
				'<div class="fs-cb-task-pick">' +
				'<button type="button" class="button" data-pick>Выбрать существующую</button>' +
				'<button type="button" class="button" data-pick-public>Выбрать из публичных задач</button>' +
				'<button type="button" class="button button-primary" data-create>Добавить новую</button>' +
				'</div>';
		} else {
			const attVal  = parseInt( ( step.payload.settings || {} ).max_attempts ?? 0, 10 );
			const hintVal = parseInt( ( step.payload.settings || {} ).hint_after_errors ?? 0, 10 );
			ed.innerHTML =
				'<div class="fs-cb-ref">' +
				'<span class="fs-cb-ref-title">' + esc( step._title || step.title ) + '</span>' +
				'<a class="button" href="' + adminBase + 'post.php?post=' + refId + '&action=edit" target="_blank" rel="noopener">Редактировать ↗</a>' +
				'<button type="button" class="button fs-sb-btn-danger" data-pick>' + icoReplace( 13 ) + ' Заменить</button>' +
				'<button type="button" class="button" data-pick-public>' + icoReplace( 13 ) + ' Из публичных</button>' +
				'</div>' +
				'<div class="fs-cb-task-preview" data-task-preview></div>' +
				'<div class="fs-cb-step-attempts">' +
				'<div class="fs-cb-ss-row">' +
				'<label class="fs-cb-ss-label">Попыток (0 = ∞)' +
				'<input type="number" min="0" class="fs-cb-ss-num" data-attempts value="' + attVal + '">' +
				'</label>' +
				'<label class="fs-cb-ss-label">Отображать подсказку после ошибок (0 = сразу)' +
				'<input type="number" min="0" class="fs-cb-ss-num" data-hint value="' + hintVal + '">' +
				'</label>' +
				'</div>' +
				'</div>';

			const attInput  = ed.querySelector( '[data-attempts]' );
			const hintInput = ed.querySelector( '[data-hint]' );
			// Число ошибок для показа подсказки всегда меньше числа попыток
			// (max_attempts = 0 = ∞ — ограничения нет).
			const clampHint = () => {
				const mx = parseInt( attInput.value, 10 ) || 0;
				let h    = parseInt( hintInput.value, 10 ) || 0;
				if ( h < 0 ) { h = 0; }
				if ( mx > 0 && h >= mx ) { h = mx - 1; }
				hintInput.value = h;
				return h;
			};
			attInput.addEventListener( 'change', () => {
				step.payload.settings                   = step.payload.settings || {};
				step.payload.settings.max_attempts      = parseInt( attInput.value, 10 ) || 0;
				step.payload.settings.hint_after_errors = clampHint();
				scheduleSave();
			} );
			hintInput.addEventListener( 'change', () => {
				step.payload.settings                   = step.payload.settings || {};
				step.payload.settings.hint_after_errors = clampHint();
				scheduleSave();
			} );

			loadTaskPreview( ed, refId );
		}

		// Один обработчик пика на оба пикера: выбранная задача ложится в шаг
		// одинаково, различается только источник кандидатов.
		const applyPick = ( id, title, source, item ) => {
			// Связка 19-21: parent разворачивается в 3 отдельных шага вместо ref = parent.
			if ( item && Array.isArray( item.bundle_children ) && item.bundle_children.length ) {
				expandStepToBundle( step, item.bundle_children );
				return;
			}
			step.payload.ref    = id;
			step._title         = title;
			step.title          = title;
			step.work_type      = item && item.work_type ? item.work_type : '';
			step.payload.source = 'bank' === source ? 'bank' : 'subject';
			renderStepsRow(); renderStepBody(); saveSteps();
		};

		const pickBtn = ed.querySelector( '[data-pick]' );
		if ( pickBtn ) {
			pickBtn.addEventListener( 'click', ( e ) => openLibraryPicker( e, candKind, applyPick ) );
		}

		// Публичные задачи предмета — те, что опубликованы в тренажёре. Отдельная
		// кнопка, а не пункт внутри общего списка: там они тонут в банке.
		const pickPublicBtn = ed.querySelector( '[data-pick-public]' );
		if ( pickPublicBtn ) {
			pickPublicBtn.addEventListener( 'click', ( e ) => openLibraryPicker( e, candKind, applyPick, 'public' ) );
		}

		const createBtn = ed.querySelector( '[data-create]' );
		if ( createBtn ) {
			createBtn.addEventListener( 'click', () => {
				const params = new URLSearchParams( { post_type: 'fs_lms_problems' } );
				if ( subjectKey ) {
					params.set( 'fs_lms_subject', subjectKey );
				}
				const newWin = window.open( adminBase + 'post-new.php?' + params.toString(), '_blank' );
				let lastHref    = '';
				const poll = setInterval( () => {
					if ( newWin && ! newWin.closed ) {
						try { lastHref = newWin.location.href; } catch ( e ) { /* навигация — ждём */ }
					}
					const urlSearch = lastHref.includes( '?' ) ? lastHref.split( '?' )[ 1 ] : '';
					const params    = new URLSearchParams( urlSearch );
					const postId    = params.get( 'post' );
					if ( postId && params.get( 'action' ) === 'edit' ) {
						clearInterval( poll );
						ajax( acts().getTaskPreview, { task_id: postId } )
							.then( ( data ) => {
								step.payload.ref    = parseInt( postId, 10 );
								step.payload.source = 'bank';
								step._title         = data.title || ( 'Задача #' + postId );
								step.title          = data.title || ( 'Задача #' + postId );
								renderStepsRow(); renderStepBody(); saveSteps();
								showToast( 'Задача добавлена в шаг', 'success' );
							} )
							.catch( () => {
								step.payload.ref    = parseInt( postId, 10 );
								step.payload.source = 'bank';
								step._title         = 'Задача #' + postId;
								step.title          = 'Задача #' + postId;
								renderStepsRow(); renderStepBody(); saveSteps();
								showToast( 'Задача добавлена в шаг', 'success' );
							} );
						return;
					}
					if ( newWin && newWin.closed ) { clearInterval( poll ); }
				}, 800 );
			} );
		}
		return;
	}

	// ── Работа / Контрольная: 2-кнопочный UI (аналог Задачи) ────
	if ( ! refId ) {
		ed.innerHTML =
			'<div class="fs-cb-task-pick">' +
			'<button type="button" class="button" data-pick>Выбрать существующую</button>' +
			'<button type="button" class="button button-primary" data-create>Добавить новую</button>' +
			'</div>';
	} else {
		ed.innerHTML =
			'<div class="fs-cb-ref">' +
			'<span class="fs-cb-ref-title">' + esc( step._title || step.title ) + '</span>' +
			'<a class="button" href="' + adminBase + 'post.php?post=' + refId + '&action=edit" target="_blank" rel="noopener">Редактировать ↗</a>' +
			'<span class="fs-cb-ref-preview" data-ref-preview></span>' +
			'<button type="button" class="button fs-sb-btn-danger" data-pick>' + icoReplace( 13 ) + ' Заменить</button>' +
			( step.shared ? '<button type="button" class="button" data-copy title="Эта ' + ( isWork ? 'работа' : 'контрольная' ) + ' стоит и в другом уроке: копию можно менять, не задевая оригинал">Сделать копию</button>' : '' ) +
			'</div>' +
			( isWork && step.shared ? '<p class="description">При повторной выдаче этой работы в группе ответы сохранятся. Копия начнётся с чистого листа.</p>' : '' ) +
			'<div class="fs-cb-ref-tasks"></div>';
		loadRefPreview(
			ed.querySelector( '.fs-cb-ref-tasks' ),
			refId,
			isWork ? 'work' : 'assessment',
			ed.querySelector( '[data-ref-preview]' )
		);
	}

	const pickBtn = ed.querySelector( '[data-pick]' );
	if ( pickBtn ) {
		pickBtn.addEventListener( 'click', ( e ) => openLibraryPicker( e, candKind, ( id, title, source, item ) => {
			step.payload.ref = id; step._title = title; step.title = title;
			step.work_type = item && item.work_type ? item.work_type : '';
			delete step.shared; // общая ли выбранная, узнаем при следующей загрузке конструктора
			renderStepsRow(); renderStepBody(); saveSteps();
		} ) );
	}

	// «Сделать копию»: работа/контрольная клонируется вместе с составом, шаг переключается на копию.
	const copyBtn = ed.querySelector( '[data-copy]' );
	if ( copyBtn ) {
		copyBtn.addEventListener( 'click', () => {
			copyBtn.disabled = true;
			const params = isWork ? { work_id: refId } : { assessment_id: refId };
			ajax( isWork ? acts().cloneWork : acts().cloneAssessment, params )
				.then( ( data ) => {
					step.payload.ref = parseInt( data.id, 10 );
					step._title      = ( step._title || step.title ) + ' (копия)';
					step.title       = step._title;
					delete step.shared;
					renderStepsRow(); renderStepBody(); saveSteps();
					showToast( 'Создана копия — её можно менять, оригинал не изменится', 'success' );
				} )
				.catch( ( msg ) => { copyBtn.disabled = false; showToast( msg, 'error' ); } );
		} );
	}

	const createBtn = ed.querySelector( '[data-create]' );
	if ( createBtn ) {
		createBtn.addEventListener( 'click', () => {
			const postType  = isWork
				? subjectKey + '_works'
				: subjectKey + '_assessments';
			let typeArg = ( isWork && step.work_type ) ? '&fs_lms_work_type=' + encodeURIComponent( step.work_type ) : '';
			// Новая работа открывается с названием «Тема. Тип работы» — автору остаётся поправить.
			const title = ( isWork && step.work_type && workTitle ) ? workTitle( step.work_type ) : '';
			if ( title ) { typeArg += '&fs_lms_work_title=' + encodeURIComponent( title ); }
			const newWin  = window.open( adminBase + 'post-new.php?post_type=' + encodeURIComponent( postType ) + typeArg, '_blank' );
			let lastHref = '';
			const poll = setInterval( () => {
				if ( newWin && ! newWin.closed ) {
					try { lastHref = newWin.location.href; } catch ( e ) { /* навигация — ждём */ }
				}
				const urlSearch = lastHref.includes( '?' ) ? lastHref.split( '?' )[ 1 ] : '';
				const params    = new URLSearchParams( urlSearch );
				const postId    = params.get( 'post' );
				if ( postId && params.get( 'action' ) === 'edit' ) {
					clearInterval( poll );
					step.payload.ref = parseInt( postId, 10 );
					step._title      = meta.name + ' #' + postId;
					step.title       = step._title;
					delete step.shared;
					renderStepsRow(); renderStepBody(); saveSteps();
					showToast( meta.name + ' добавлена в шаг', 'success' );
					return;
				}
				if ( newWin && newWin.closed ) { clearInterval( poll ); }
			}, 800 );
		} );
	}
}
