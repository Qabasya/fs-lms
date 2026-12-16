/**
 * Interactive task widgets for the course player (Этап 6, Phase E; Эпик 14 T14.7).
 * Pure-JS, function pattern. No jQuery, no external deps.
 *
 * initTaskWidget(panel) reads .fs-task-widget data attributes, renders the
 * correct input widget and returns the widget API:
 *   collectAnswer() → JSON string — ответ для автоматической проверки (контракт чекеров, НЕ менять);
 *   setAnswer(value)              — восстановить ответ (черновики/повторная сдача работы);
 *   hasAnswer()     → bool        — есть ли что отправлять («Ответить» disabled без выбора);
 *   onChange(cb)                  — подписка на изменение ввода;
 *   applyVerdict(ok)              — пометить выбор ok/no после проверки (choice);
 *   resetAttempt()                — сброс выбора для «Попробовать ещё раз»;
 *   reveal(correct)               — подсветить эталон после исчерпания попыток (D20);
 *   revealResult(correctIds)      — экран результатов работы: подсветить только выбор
 *                                    ученика (зелёный+верный/красный+неверный, эталон
 *                                    ученику не раскрывается) и залочить (choice);
 *   lock()                        — задизейблить ввод;
 *   lockAnswer()                  — закрыть только поле ответа (поле кода остаётся
 *                                    доступным: код можно поправить после верного ответа).
 */

import { icoCheck, icoCross } from '../../common/icons.js';
import { bindTabIndent } from '../../common/utils.js';
import { createBoard } from '../../common/tile-board.js';
import { mountTileBoard } from '../../common/tile-board-view.js';
import { tileHtml } from '../../common/tile-html.js';

const CHECK_SVG = icoCheck( 13 );
const CROSS_SVG = icoCross( 12 );

/**
 * @param {HTMLElement} panel  — панель шага с .fs-task-widget внутри
 * @returns {object|null} widget API (см. шапку файла)
 */
export function initTaskWidget( panel, { freshSurvey = false, surveyLayout = null, random = Math.random } = {} ) {
	const container = panel.querySelector( '.fs-task-widget' );
	if ( ! container ) { return null; }

	const widgetData = parseWidgetData( container.dataset.widget );
	const isDone     = !! container.dataset.done;
	const fresh = freshSurvey && ! isDone;
	if ( fresh && widgetData.type === 'matching' ) {
		widgetData.rights = surveyPermutation( Array.isArray( widgetData.rights ) ? widgetData.rights : [], surveyLayout, value => value, random );
	}
	if ( fresh && widgetData.type === 'ordering' ) {
		const items = Array.isArray( widgetData.items ) ? widgetData.items : [];
		widgetData.items = surveyPermutation( items, surveyLayout, item => item.id, random );
		// IDs already supplied by the renderer encode the original order.
		// Avoid presenting the solved arrangement, including repeated texts.
		const original = [...items].sort( ( a, b ) => Number( a.id ) - Number( b.id ) );
		const normalize = item => String( item.text ).trim().toLowerCase();
		if ( new Set( original.map( normalize ) ).size > 1
			&& widgetData.items.every( ( item, i ) => normalize( item ) === normalize( original[i] ) ) ) {
			widgetData.items.push( widgetData.items.shift() );
		}
	}

	switch ( widgetData.type ) {
		case 'text_answer': return buildTextAnswerWidget( container, isDone, !! widgetData.with_code );
		case 'file_only':   return buildFileAnswerWidget( container, isDone );
		case 'code_answer': return buildCodeAnswerWidget( container, isDone );
		case 'audio':       return buildAudioWidget( container, widgetData, isDone );
		case 'triple':      return buildTripleWidget( container, isDone );
		case 'choice':      return buildChoiceWidget( container, widgetData, isDone );
		case 'matching':    return Object.assign( buildMatchingWidget( container, widgetData, isDone ), fresh ? { surveyLayout: widgetData.rights } : {} );
		case 'ordering':    return Object.assign( buildOrderingWidget( container, widgetData, isDone, fresh ), fresh ? { surveyLayout: widgetData.items.map( item => item.id ) } : {} );
		case 'fill':        return buildFillWidget( container, widgetData, isDone );
		case 'drag_fill':   return buildDragFillWidget( container, widgetData, isDone );
		default:            return null;
	}
}

/** Restore a valid permutation or create a fresh Fisher–Yates shuffle, preserving duplicates. */
function surveyPermutation( values, saved, key, random ) {
	const remaining = [...values];
	if ( Array.isArray( saved ) && saved.length === remaining.length ) {
		const restored = [];
		for ( const value of saved ) {
			const index = remaining.findIndex( item => key( item ) === value );
			if ( index < 0 ) break;
			restored.push( remaining.splice( index, 1 )[0] );
		}
		if ( restored.length === values.length ) return restored;
	}
	const shuffled = [...values];
	for ( let i = shuffled.length - 1; i > 0; i-- ) {
		const j = Math.floor( random() * ( i + 1 ) );
		[ shuffled[i], shuffled[j] ] = [ shuffled[j], shuffled[i] ];
	}
	return shuffled;
}

function buildFileAnswerWidget( container, isDone ) {
	const row = make( 'div', 'fs-widget-file-row' );
	const button = make( 'button', 'b' );
	button.type = 'button';
	button.disabled = isDone;

	const input = make( 'input', 'fs-widget-file' );
	input.type = 'file';
	input.accept = '.doc,.docx,.odt,.ppt,.pptx,.odp,.pdf,.zip,.rar';
	input.hidden = true;
	input.disabled = isDone;
	const status = make( 'span', 'fs-widget-file-status' );
	status.setAttribute( 'role', 'status' );
	let previousFile;
	let localFileUrl;

	function releaseFileUrl() {
		if ( ! localFileUrl ) { return; }
		URL.revokeObjectURL( localFileUrl );
		localFileUrl = undefined;
	}

	function updateFileStatus() {
		const selectedFile = input.files?.[ 0 ];
		const file = selectedFile ?? previousFile;
		releaseFileUrl();
		if ( selectedFile ) { localFileUrl = URL.createObjectURL( selectedFile ); }
		const href = localFileUrl ?? previousFile?.url;
		status.textContent = file ? 'Файл прикреплён: ' : 'Файл не выбран';
		if ( file && href ) {
			const link = make( 'a', 'fs-widget-file-link' );
			link.href = href;
			link.download = selectedFile?.name ?? '';
			link.textContent = file.name;
			status.append( link );
		} else if ( file ) {
			status.append( file.name );
		}
		status.classList.toggle( 'wnote', ! file );
		button.textContent = file ? 'Заменить файл' : 'Прикрепить файл';
		button.classList.toggle( 'b-pri', ! file );
	}

	button.addEventListener( 'click', () => input.click() );
	input.addEventListener( 'change', updateFileStatus );
	updateFileStatus();
	row.append( status, button, input );
	container.append( row );

	return widgetApi( {
		collectAnswer: () => JSON.stringify( '' ),
		selectedFile: () => input.files?.[ 0 ],
		hasAnswer: () => !! input.files?.[ 0 ] || !! previousFile,
		showPreviousFile: ( file ) => {
			previousFile = file;
			updateFileStatus();
		},
		onChange: ( callback ) => input.addEventListener( 'change', callback ),
		dispose: releaseFileUrl,
		lock: () => {
			button.disabled = true;
			input.disabled = true;
		},
	} );
}

function parseWidgetData( raw ) {
	try { return JSON.parse( raw || '{}' ); } catch { return {}; }
}

/** Базовый API виджета: билдеры переопределяют только то, что умеют. */
function widgetApi( overrides ) {
	return Object.assign(
		{
			setAnswer: () => {},
			hasAnswer: () => true,
			onChange: () => {},
			applyVerdict: () => {},
			resetAttempt: () => {},
			reveal: () => {},
			revealResult: () => {},
			lock: () => {},
		},
		overrides
	);
}

/** Текстовые контролы: общий API поверх списка инпутов/textarea. */
function inputsApi( inputs, collectAnswer, hasAnswer ) {
	return widgetApi( {
		collectAnswer,
		hasAnswer,
		onChange: ( cb ) => inputs.forEach( ( el ) => el.addEventListener( 'input', cb ) ),
		lock: () => inputs.forEach( ( el ) => { el.disabled = true; el.classList.add( 'lock' ); } ),
	} );
}

// ── Text answer (Standard / Common) ───────────────────────────────────────

function buildTextAnswerWidget( container, isDone, withCode ) {
	const textarea = make( 'textarea', 'fs-widget-text ansbox txt' );
	textarea.rows        = 1;
	textarea.placeholder = 'Введите ответ…';
	if ( isDone ) { textarea.disabled = true; }
	container.appendChild( textarea );
	const fitText = autoGrow( textarea );

	let codeArea = null;
	let fitCode  = null;
	if ( withCode ) {
		const label = make( 'label', 'fs-widget-code-label' );
		label.textContent = 'Код (необязательно)';
		container.appendChild( label );

		codeArea = make( 'textarea', 'fs-widget-code ansbox txt' );
		codeArea.rows        = 1;
		codeArea.placeholder = 'Вставьте свой код…';
		if ( isDone ) { codeArea.disabled = true; }
		container.appendChild( codeArea );
		fitCode = autoGrow( codeArea );
	}

	const inputs = codeArea ? [ textarea, codeArea ] : [ textarea ];

	return Object.assign(
		inputsApi(
			inputs,
			() => {
				const code = codeArea ? codeArea.value.trim() : '';
				return code
					? JSON.stringify( { text: textarea.value.trim(), code } )
					: JSON.stringify( textarea.value.trim() );
			},
			() => '' !== textarea.value.trim()
		),
		{
			lockAnswer: () => { textarea.disabled = true; textarea.classList.add( 'lock' ); },
			setAnswer: ( v ) => {
				if ( v && 'object' === typeof v ) {
					textarea.value = 'string' === typeof v.text ? v.text : '';
					if ( codeArea ) { codeArea.value = 'string' === typeof v.code ? v.code : ''; }
				} else {
					textarea.value = 'string' === typeof v ? v : '';
					if ( codeArea ) { codeArea.value = ''; }
				}
				fitText();
				if ( fitCode ) { fitCode(); }
			},
		}
	);
}

// ── Code answer («Задание Робо»: только код, проверяет преподаватель) ───────

function buildCodeAnswerWidget( container, isDone ) {
	// Без .txt: у .ansbox по умолчанию моноширинный шрифт — то, что нужно коду.
	const codeArea = make( 'textarea', 'fs-widget-code fs-widget-code--answer ansbox' );
	codeArea.rows        = 1;
	codeArea.placeholder = 'Вставьте код программы — его проверит преподаватель';
	codeArea.spellcheck  = false;
	codeArea.setAttribute( 'aria-label', 'Код программы' );
	if ( isDone ) { codeArea.disabled = true; }
	container.appendChild( codeArea );
	const fitCode = autoGrow( codeArea );

	bindTabIndent( codeArea );

	return Object.assign(
		// Тот же формат, что у поля «Код» заданий с кодом: {text, code} —
		// экран проверки показывает его блоком «Код ученика».
		inputsApi(
			[ codeArea ],
			() => JSON.stringify( { text: '', code: codeArea.value.replace( /\s+$/, '' ) } ),
			() => '' !== codeArea.value.trim()
		),
		{
			setAnswer: ( v ) => {
				codeArea.value = v && 'object' === typeof v
					? ( 'string' === typeof v.code ? v.code : '' )
					: ( 'string' === typeof v ? v : '' );
				fitCode();
			},
		}
	);
}

// ── Audio + text answer ────────────────────────────────────────────────────

function buildAudioWidget( container, data, isDone ) {
	if ( data.audio_url ) {
		const audio    = make( 'audio', 'fs-widget-audio' );
		audio.controls = true;
		audio.src      = data.audio_url;
		container.appendChild( audio );
	}

	const textarea       = make( 'textarea', 'fs-widget-text ansbox txt' );
	textarea.rows        = 1;
	textarea.placeholder = 'Введите ответ…';
	if ( isDone ) { textarea.disabled = true; }
	container.appendChild( textarea );
	const fitText = autoGrow( textarea );

	return Object.assign(
		inputsApi(
			[ textarea ],
			() => JSON.stringify( textarea.value.trim() ),
			() => '' !== textarea.value.trim()
		),
		{ setAnswer: ( v ) => { textarea.value = 'string' === typeof v ? v : ''; fitText(); } }
	);
}

// ── Triple (три отдельных инпута: задания 19, 20, 21) ──────────────────────

function buildTripleWidget( container, isDone ) {
	const keys   = [ '19', '20', '21' ];
	const inputs = {};

	keys.forEach( key => {
		const group       = make( 'div', 'fs-widget-triple-group' );
		const input       = make( 'input', 'fs-widget-triple-input ansbox txt' );
		input.type        = 'text';
		input.placeholder = `Ответ на задание ${ key }…`;
		if ( isDone ) { input.disabled = true; }
		inputs[ key ] = input;
		group.appendChild( input );
		container.appendChild( group );
	} );

	return Object.assign(
		inputsApi(
			Object.values( inputs ),
			() => JSON.stringify( {
				'19': inputs[ '19' ].value.trim(),
				'20': inputs[ '20' ].value.trim(),
				'21': inputs[ '21' ].value.trim(),
			} ),
			() => Object.values( inputs ).some( ( el ) => '' !== el.value.trim() )
		),
		{ setAnswer: ( v ) => keys.forEach( ( key ) => { inputs[ key ].value = String( v?.[ key ] ?? '' ); } ) }
	);
}

// ── Choice (radio / checkbox) — opt-строки по дизайну плеера ───────────────

let choiceWidgetSeq = 0;

function buildChoiceWidget( container, data, isDone ) {
	const multiple = !! data.multiple;
	const options  = Array.isArray( data.options ) ? data.options : [];
	const type     = multiple ? 'checkbox' : 'radio';
	const taskId   = container.closest( '[data-task-id]' )?.dataset.taskId ?? '';
	const name     = `fs-choice-${ taskId }-${ ++choiceWidgetSeq }`;

	const list = make( 'div', 'fs-widget-choice-list opt-list' );

	options.forEach( opt => {
		const row     = make( 'label', 'opt' );
		const input   = make( 'input', 'opt-input' );
		const radio   = make( 'span', 'radio' );
		const body    = make( 'span', 'opt-body' );

		input.type    = type;
		input.name    = name;
		input.value   = opt.id;
		input.hidden  = true;
		radio.classList.toggle( 'is-checkbox', multiple );
		if ( isDone ) { input.disabled = true; row.classList.add( 'dis' ); }

		body.textContent = opt.text;

		row.appendChild( input );
		row.appendChild( radio );
		row.appendChild( body );
		list.appendChild( row );
	} );

	const syncSel = () => {
		list.querySelectorAll( '.opt' ).forEach( ( row ) => {
			row.classList.toggle( 'sel', row.querySelector( 'input' ).checked );
		} );
	};
	list.addEventListener( 'change', syncSel );

	container.appendChild( list );

	const rows       = () => Array.from( list.querySelectorAll( '.opt' ) );
	const addTail    = ( row, ok, label ) => {
		row.querySelector( '.tail' )?.remove();
		const tail     = make( 'span', `tail ${ ok ? 't-ok' : 't-no' }` );
		tail.innerHTML = `${ ok ? CHECK_SVG : CROSS_SVG }<span>${ label }</span>`;
		row.appendChild( tail );
	};
	const lock = () => rows().forEach( ( row ) => {
		row.querySelector( 'input' ).disabled = true;
		row.classList.add( 'dis' );
	} );

	return widgetApi( {
		collectAnswer: () => JSON.stringify(
			Array.from( list.querySelectorAll( 'input:checked' ) ).map( el => el.value )
		),
		setAnswer: ( v ) => {
			const ids = ( Array.isArray( v ) ? v : [] ).map( String );
			rows().forEach( ( row ) => {
				const input   = row.querySelector( 'input' );
				input.checked = ids.includes( String( input.value ) );
			} );
			syncSel();
		},
		hasAnswer: () => !! list.querySelector( 'input:checked' ),
		onChange: ( cb ) => list.addEventListener( 'change', cb ),
		applyVerdict: ( ok ) => rows().forEach( ( row ) => {
			if ( ! row.querySelector( 'input' ).checked ) { return; }
			row.classList.remove( 'sel' );
			row.classList.add( ok ? 'ok' : 'no' );
			addTail( row, ok, 'Ваш ответ' );
		} ),
		resetAttempt: () => rows().forEach( ( row ) => {
			const input   = row.querySelector( 'input' );
			input.checked  = false;
			input.disabled = false;
			row.classList.remove( 'sel', 'ok', 'no', 'dis' );
			row.querySelector( '.tail' )?.remove();
		} ),
		reveal: ( correct ) => {
			const ids = ( Array.isArray( correct ) ? correct : [ correct ] ).map( String );
			rows().forEach( ( row ) => {
				const input = row.querySelector( 'input' );
				if ( ids.includes( String( input.value ) ) && ! input.checked ) {
					row.classList.add( 'ok' );
					addTail( row, true, 'Правильный ответ' );
				}
			} );
			lock();
		},
		revealResult: ( correctIds ) => {
			// D22: только выбор ученика — верный вариант, если он его НЕ выбрал,
			// на этом экране не подсвечивается (правильный ответ ученику не раскрывается).
			const correct = ( Array.isArray( correctIds ) ? correctIds : [] ).map( String );
			rows().forEach( ( row ) => {
				const input = row.querySelector( 'input' );
				if ( ! input.checked ) { return; }
				const isRight = correct.includes( String( input.value ) );
				row.classList.remove( 'sel' );
				row.classList.add( isRight ? 'ok' : 'no' );
				if ( isRight ) { addTail( row, true, 'Правильный ответ' ); }
			} );
			lock();
		},
		lock,
	} );
}

// ── Matching (select dropdowns) ────────────────────────────────────────────

function buildMatchingWidget( container, data, isDone ) {
	const lefts  = Array.isArray( data.lefts )  ? data.lefts  : [];
	const rights = Array.isArray( data.rights ) ? data.rights : [];

	const wrapper  = make( 'div', 'fs-widget-matching' );
	const selects  = [];

	lefts.forEach( left => {
		const row     = make( 'div', 'fs-widget-matching-row' );
		const leftEl  = make( 'span', 'fs-widget-matching-left' );
		const select  = make( 'select', 'fs-widget-matching-select' );

		leftEl.textContent = left.text;
		if ( isDone ) { select.disabled = true; }

		const ph         = document.createElement( 'option' );
		ph.value         = '';
		ph.textContent   = '— выбрать —';
		ph.selected      = true;
		select.appendChild( ph );

		rights.forEach( rightText => {
			const opt       = document.createElement( 'option' );
			opt.value       = rightText;
			opt.textContent = rightText;
			select.appendChild( opt );
		} );

		selects.push( { leftText: left.text, select } );
		row.appendChild( leftEl );
		row.appendChild( select );
		wrapper.appendChild( row );
	} );

	container.appendChild( wrapper );

	// Ёмкость варианта: сколько пар ждут именно его. Обычно 1, но у задания
	// может быть две пары с одинаковым правым текстом — тогда вариант остаётся
	// доступным, пока не разобраны все его слоты.
	const capacity = new Map();
	rights.forEach( ( text ) => capacity.set( text, ( capacity.get( text ) || 0 ) + 1 ) );

	/**
	 * Убирает из каждого дропдауна варианты, уже разобранные другими строками
	 * (сопоставление — биекция, повторно тот же вариант не выбирают).
	 * Свой выбор строка видит всегда, иначе `select` показал бы пустоту.
	 */
	const syncOptions = () => {
		selects.forEach( ( { select } ) => {
			const free = new Map( capacity );
			selects.forEach( ( other ) => {
				if ( other.select === select || '' === other.select.value ) { return; }
				free.set( other.select.value, ( free.get( other.select.value ) || 0 ) - 1 );
			} );

			Array.from( select.options ).forEach( ( opt ) => {
				if ( '' === opt.value ) {
					// Пустой вариант всегда доступен: освобождает занятую пару,
					// даже если все другие ответы уже выбраны в соседних строках.
					opt.textContent = select.value ? '— сбросить выбор —' : '— выбрать —';
					return;
				}
				if ( opt.value === select.value ) {
					opt.hidden   = false;
					opt.disabled = false;
					return;
				}
				const left = free.get( opt.value ) || 0;
				opt.hidden   = left <= 0;
				opt.disabled = left <= 0;
				if ( left > 0 ) { free.set( opt.value, left - 1 ); }
			} );
		} );
	};

	selects.forEach( ( { select } ) => select.addEventListener( 'change', syncOptions ) );
	syncOptions();

	return widgetApi( {
		collectAnswer: () => JSON.stringify(
			selects.map( ( { leftText, select } ) => ( { left: leftText, right: select.value } ) )
		),
		setAnswer: ( v ) => {
			const pairs = Array.isArray( v ) ? v : [];
			selects.forEach( ( { leftText, select } ) => {
				const pair   = pairs.find( ( p ) => p && p.left === leftText );
				select.value = pair ? String( pair.right ?? '' ) : '';
			} );
			syncOptions();
		},
		hasAnswer: () => selects.some( ( { select } ) => '' !== select.value ),
		onChange: ( cb ) => selects.forEach( ( { select } ) => select.addEventListener( 'change', cb ) ),
		lock: () => selects.forEach( ( { select } ) => { select.disabled = true; } ),
	} );
}

// ── Ordering (drag-and-drop list) ──────────────────────────────────────────

function buildOrderingWidget( container, data, isDone, requireInteraction = false ) {
	const items = Array.isArray( data.items ) ? data.items : [];
	const list  = make( 'ul', 'fs-widget-ordering' );
	let notifyChange = () => {};
	let answered = ! requireInteraction;

	items.forEach( item => {
		const li        = make( 'li', 'fs-widget-ordering-item' );
		li.dataset.text = item.text;

		if ( ! isDone ) {
			li.draggable      = true;
			const grip        = make( 'span', 'fs-widget-ordering-grip' );
			grip.setAttribute( 'aria-hidden', 'true' );
			grip.textContent  = '⠿';
			li.appendChild( grip );
		}

		const label       = make( 'span', 'fs-widget-ordering-text' );
		label.textContent = item.text;
		li.appendChild( label );
		list.appendChild( li );
	} );

	if ( ! isDone ) {
		attachOrderingDragDrop( list, () => { answered = true; notifyChange(); } );
	}

	container.appendChild( list );

	return widgetApi( {
		collectAnswer: () => JSON.stringify(
			answered ? Array.from( list.querySelectorAll( '.fs-widget-ordering-item' ) )
				.map( el => el.dataset.text ) : []
		),
		hasAnswer: () => answered,
		setAnswer: ( v ) => {
			if ( ! Array.isArray( v ) ) { return; }
			const remaining = Array.from( list.children );
			const ordered = [];
			for ( const text of v ) {
				const index = remaining.findIndex( el => el.dataset.text === text );
				if ( index < 0 ) return;
				ordered.push( remaining.splice( index, 1 )[0] );
			}
			if ( requireInteraction && remaining.length ) return;
			ordered.forEach( li => list.appendChild( li ) );
			if ( requireInteraction ) answered = ordered.length > 0;
		},
		onChange: ( cb ) => { notifyChange = cb; },
		lock: () => list.querySelectorAll( '.fs-widget-ordering-item' ).forEach( ( li ) => {
			li.draggable = false;
			li.querySelector( '.fs-widget-ordering-grip' )?.remove();
		} ),
	} );
}

function attachOrderingDragDrop( list, onDrop ) {
	let dragEl = null;

	list.addEventListener( 'dragstart', ( e ) => {
		dragEl = e.target.closest( '.fs-widget-ordering-item' );
		if ( dragEl ) {
			dragEl.classList.add( 'fs-dragging' );
			e.dataTransfer.effectAllowed = 'move';
		}
	} );

	list.addEventListener( 'dragover', ( e ) => {
		e.preventDefault();
		const over = e.target.closest( '.fs-widget-ordering-item' );
		if ( ! over || over === dragEl ) { return; }
		const rect  = over.getBoundingClientRect();
		const after = e.clientY > rect.top + rect.height / 2;
		list.insertBefore( dragEl, after ? over.nextSibling : over );
	} );

	list.addEventListener( 'dragend', () => {
		if ( ! dragEl ) return;
		dragEl.classList.remove( 'fs-dragging' );
		dragEl = null;
		onDrop();
	} );
}

// ── Fill (inline gap inputs) ───────────────────────────────────────────────

function buildFillWidget( container, data, isDone ) {
	if ( 'tiles' === data.answer_mode ) {
		return buildFillTilesWidget( container, data, isDone );
	}

	const segments  = Array.isArray( data.segments ) ? data.segments : [];
	const wrapper   = make( 'div', 'fs-widget-fill' );
	const gapInputs = [];

	segments.forEach( seg => {
		if ( seg.type === 'text' ) {
			const span       = make( 'span', 'fs-widget-fill-text' );
			span.textContent = seg.content || '';
			wrapper.appendChild( span );
		} else if ( seg.type === 'gap' ) {
			const input           = make( 'input', 'fs-widget-fill-gap' );
			input.type            = 'text';
			input.dataset.gapIndex = String( seg.index );
			input.size            = 12;
			if ( isDone ) { input.disabled = true; }
			gapInputs.push( input );
			wrapper.appendChild( input );
		}
	} );

	container.appendChild( wrapper );

	return Object.assign(
		inputsApi(
			gapInputs,
			() => {
				const answers = {};
				gapInputs.forEach( inp => {
					answers[ inp.dataset.gapIndex ] = inp.value.trim();
				} );
				return JSON.stringify( answers );
			},
			() => gapInputs.some( ( inp ) => '' !== inp.value.trim() )
		),
		{ setAnswer: ( v ) => gapInputs.forEach( ( inp ) => { inp.value = String( v?.[ inp.dataset.gapIndex ] ?? '' ); } ) }
	);
}

/**
 * Пропуски в тексте, режим плиток: вместо полей ввода — слоты в тексте и банк плиток под ним.
 * Ответ тот же, что у режима ввода (`{индекс пропуска: слово}`), поэтому проверка не меняется.
 */
function buildFillTilesWidget( container, data, isDone ) {
	return buildTilesWidget( container, data, isDone, {
		slotType:     'gap',
		wrapperClass: 'fs-widget-fill fs-widget-fill-tiles',
		textClass:    'fs-widget-fill-text',
		slotClass:    'fs-widget-fill-slot',
	} );
}

// ── Drag-fill (формула со слотами, плитки перетаскиванием) ─────────────────

/** «Перетаскивание пропусков»: формула крупно, плитки (в т.ч. лишние) — в слоты; порядок в группе проверяет сервер. */
function buildDragFillWidget( container, data, isDone ) {
	return buildTilesWidget( container, data, isDone, {
		slotType:     'slot',
		wrapperClass: 'fs-drag-fill-formula',
		textClass:    'fs-drag-fill-text',
		slotClass:    'fs-drag-fill-slot',
		richText:     true,
	} );
}

/**
 * Общая сборка «текст/формула со слотами + банк плиток» поверх `createBoard()`/`mountTileBoard()`.
 * `richText` — текст между слотами выводится через `tileHtml()` (индексы и степени).
 * Ответ — `{индекс слота: плитка}`, пустой слот — ''.
 */
function buildTilesWidget( container, data, isDone, { slotType, wrapperClass, textClass, slotClass, richText = false } ) {
	const segments = Array.isArray( data.segments ) ? data.segments : [];
	const wrapper  = make( 'div', wrapperClass );
	const slots    = [];

	segments.forEach( ( seg ) => {
		if ( slotType === seg.type ) {
			const slot = make( 'span', slotClass );
			slots[ seg.index ] = slot;
			wrapper.appendChild( slot );
			return;
		}
		const span = make( 'span', textClass );
		// Формула «Перетаскивания пропусков» допускает индексы и степени; обычный текст пропусков — только текстом.
		if ( richText ) { span.innerHTML = tileHtml( seg.content ); } else { span.textContent = seg.content || ''; }
		wrapper.appendChild( span );
	} );

	const bank = make( 'div', 'fs-tile-bank' );
	container.appendChild( wrapper );
	container.appendChild( bank );

	let notifyChange = () => {};
	const board      = createBoard( {
		tiles:    Array.isArray( data.tiles ) ? data.tiles : [],
		slots:    slots.length,
		onChange: () => notifyChange(),
	} );
	const view       = mountTileBoard( { board, bank, slots } );

	if ( isDone ) { view.lock(); }

	return widgetApi( {
		collectAnswer: () => JSON.stringify( board.collect() ),
		hasAnswer:     () => Object.values( board.collect() ).some( ( text ) => '' !== text ),
		setAnswer:     ( v ) => {
			board.restore( v );
			view.refresh();
		},
		onChange:      ( cb ) => { notifyChange = cb; },
		lock:          () => view.lock(),
	} );
}

// ── Helpers ────────────────────────────────────────────────────────────────

/**
 * Поле ответа высотой по содержимому: одна строка, пока ответ однострочный
 * (обычно это одно число), и рост вниз, когда ученик переносит строки.
 * Скроллбар появляется, только когда текст выше CSS `max-height`.
 *
 * Пересчёт — на ввод, при восстановлении ответа (возвращаемая функция) и
 * при смене ширины: ResizeObserver ловит и перенос строк на узком экране,
 * и момент, когда поле из скрытой панели шага становится видимым (пока
 * поле скрыто, `scrollHeight` равен нулю и мерить нечего).
 *
 * @param {HTMLTextAreaElement} textarea
 * @returns {Function} пересчитать высоту
 */
function autoGrow( textarea ) {
	const fit = () => {
		textarea.style.height = '';

		if ( ! textarea.scrollHeight ) { return; }

		const style  = getComputedStyle( textarea );
		const height = textarea.scrollHeight + parseFloat( style.borderTopWidth ) + parseFloat( style.borderBottomWidth );

		textarea.style.height    = `${ height }px`;
		textarea.style.overflowY = height > parseFloat( style.maxHeight ) ? 'auto' : '';
	};

	textarea.addEventListener( 'input', fit );

	if ( 'function' === typeof window.ResizeObserver ) {
		let width = 0;

		new window.ResizeObserver( ( [ entry ] ) => {
			const next = entry.contentRect.width;

			if ( next === width ) { return; }

			width = next;
			// rAF: высота меняется вне колбэка — без «ResizeObserver loop» в консоли.
			window.requestAnimationFrame( fit );
		} ).observe( textarea );
	}

	return fit;
}

function make( tag, className ) {
	const el     = document.createElement( tag );
	el.className = className;
	// Ответы восстанавливает плеер по ID работы/задания. Chrome при возврате
	// восстанавливает безымянные поля по позиции, а порядок ленивых виджетов
	// меняется с открытым шагом — так ответы попадали в другую работу.
	if ( [ 'input', 'textarea', 'select' ].includes( tag ) ) {
		el.setAttribute( 'autocomplete', 'off' );
	}
	return el;
}
