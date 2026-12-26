/**
 * Работа-шаг (D19, T14.10/T14.11): прохождение стеком карточек задач с
 * виджетами, чипы «Ответ сохранён / Нет ответа», черновики в localStorage,
 * модалка подтверждения → SubmitBatchWork; экран результатов с per-task
 * вердиктами (без эталонов — D19) и кнопкой «Пройти заново».
 *
 * «Проверить ответ» (.docs/Tasks.md, п. 3): у текстовых автозадач ученик может до сдачи
 * проверить ответ (3 раза на задачу за раунд, CheckWorkTask). Верно — поле закрыто,
 * чип «Решено верно»; неверно — чип «Решено неверно» до следующей правки ответа.
 * Верный итог после неверной проверки на экране результатов получает жёлтую отметку.
 *
 * Пересдача: в обычных работах ответы прошлой сдачи остаются в полях,
 * в опросах новый раунд начинается с чистых полей. Засчитанные задания закрыты
 * для правки — ученик исправляет только неверные
 * и нерешённые. Лимит сдач — настройка работы (0 — без ограничений).
 *
 * Замер времени: отсчёт идёт с открытия шага (или «Пройти заново») до сдачи,
 * плюс момент последней правки ответа на каждое задание. Хранится рядом с
 * черновиком, поэтому перезагрузка страницы отсчёт не сбрасывает. На сервер
 * уходят секунды ДО сдачи — сервер откладывает их от своих часов.
 */
import { mountPractice } from './step-practice.js';
import { restoreWorkAnswer, retryAvailable, workEntryMode, surveyRoundKey, readSurveyRound } from './work-retry.js';
import { workLessonResultText } from '../common/work-lesson-result.js';
import { highlightWiring } from '../common/wiring-highlight.js';
import { icoFile } from '../common/icons.js';
import { workPointsLabel, workTaskMaximum, pendingWorkPoints, workResultSummary, workTaskVerdictHtml, workSubmissionFromResponse, mergeWorkTaskResult } from './work-result.js';
import { initTaskWidget } from '../frontend/components/task-widget.js';
import { getCore, onPanelShow, isPreview, isTeacherMode } from './core.js';
import { esc, ICO } from './icons.js';
import { toast } from './shell.js';
import { playerPost, PlayerRequestError } from './request.js';

const vars = window.fs_lms_player_vars;
const mounted = new WeakSet();

export function initStepWork() {
	if ( ! vars ) { return; }
	onPanelShow( setup );
	const core = getCore();
	if ( core ) { setup( core.panels[ core.activeIndex() ] ); }
}

function setup( panel ) {
	const st = panel.dataset.stepType;
	// #5: step-work.js драйвит и работу, и контрольную-в-предпросмотре — у обеих
	// одинаковый инлайн-UI (.work-root). У реальной контрольной .work-root нет:
	// она уходит на отдельный attempt-флоу, поэтому просто пропускаем панель.
	if ( ( 'work' !== st && 'assessment' !== st ) || mounted.has( panel ) ) { return; }
	const root = panel.querySelector( '.work-root' );
	if ( ! root ) { return; } // .work-root нет — статичная карточка / attempt-флоу
	mounted.add( panel );
	mountWork( panel, root );
}

function mountWork( panel, root ) {
	const core   = getCore();
	const workId = root.dataset.workId;
	const survey = panel.dataset.stepType === 'work' && panel.dataset.workType === 'survey';
	const persistentSurvey = survey && ! isPreview() && ! isTeacherMode();

	let state;
	try { state = JSON.parse( root.dataset.state || '{}' ); } catch { state = {}; }
	if ( state.practice ) {
		mountPractice( panel, root, core, state, vars );
		return;
	}
	state.task_results    = state.task_results || {};
	// Решения вопросов опроса: task_id → HTML; сервер кладёт сюда только открытые (после верного ответа или исчерпания попыток).
	state.solutions       = state.solutions && 'object' === typeof state.solutions ? state.solutions : {};
	// Лимит сдач работы (0 = без ограничения).
	state.attempts_used   = Number( state.attempts_used ) || 0;
	state.max_attempts    = Number( state.max_attempts ) || 0;
	state.locked_task_ids = Array.isArray( state.locked_task_ids ) ? state.locked_task_ids : [];
	// Проверки текущего раунда: taskId → { status: correct|wrong, used, answer }.
	const checks    = ! survey && state.checks && 'object' === typeof state.checks && ! Array.isArray( state.checks ) ? state.checks : {};
	const checksMax = Number( state.checks_max ) || 0;
	const checking  = new Set();

	const progressRoot = root.querySelector( '[data-work-progress-root]' );
	const resultsRoot  = root.querySelector( '[data-work-results-root]' );
	const cards        = Array.from( root.querySelectorAll( '.a-task[data-task-id]' ) );
	const legacyDraftKey = `fsWorkDraft:${ core.groupLessonId }:${ workId }`;
	const legacyTimingKey = `fsWorkTiming:${ core.groupLessonId }:${ workId }`;
	const roundKey = () => surveyRoundKey( {
		owner: state.draft_owner, groupLessonId: core.groupLessonId, workId,
		attemptsUsed: state.attempts_used, submittedAt: state.submission?.submitted_at,
	} );
	const draftKey = () => survey ? roundKey() : legacyDraftKey;
	const timingKey = () => survey ? roundKey() + ':timing' : legacyTimingKey;
	let round = readSurveyRound( persistentSurvey ? readDrafts( draftKey() ) : null );
	let drafts = survey ? round.answers : readDrafts( draftKey() );

	function persistDraft() {
		if ( survey ) {
			round.active = true;
			if ( persistentSurvey ) writeDrafts( draftKey(), round );
		} else {
			writeDrafts( draftKey(), drafts );
		}
	}

	function mountWidget( card, locked = false ) {
		const taskId = card.dataset.taskId;
		const widget = initTaskWidget( card, { freshSurvey: survey && ! locked, surveyLayout: round.layouts[taskId] } );
		if ( survey && ! locked && widget?.surveyLayout ) round.layouts[taskId] = widget.surveyLayout;
		return widget;
	}

	// ── Замер времени: { started: ms, first: { taskId: ms }, answered: { taskId: ms } } ──
	// first — первый ответ на задание, answered — последнее изменение ответа.
	let timing = null;

	/** fresh — новый раунд («Пройти заново»): прошлый замер не продолжаем. */
	function startTiming( fresh ) {
		if ( isPreview() || isTeacherMode() ) { return; }
		const saved = fresh ? null : readDrafts( timingKey() );
		timing = saved && saved.started
			? { started: saved.started, first: saved.first || {}, answered: saved.answered || {} }
			: { started: Date.now(), first: {}, answered: {} };
		writeDrafts( timingKey(), timing );
	}

	// Антидребезг: ответ «дан», когда ученик замолчал на ANSWER_SETTLE_MS (пока печатает, автосохранение
	// и правки не считаются ответами), а правка в пределах ANSWER_MERGE_MS от прошлой отметки не даёт
	// второго времени — это уточнение того же ответа.
	const ANSWER_SETTLE_MS = 7000;
	const ANSWER_MERGE_MS  = 30000;
	const settleTimers     = new Map(); // taskId → { timer, at } (at — момент последней правки)

	function commitAnswered( taskId, at ) {
		if ( ! timing ) { return; }
		if ( ! timing.first[ taskId ] ) {
			timing.first[ taskId ]    = at;
			timing.answered[ taskId ] = at;
		} else if ( at - timing.answered[ taskId ] >= ANSWER_MERGE_MS ) {
			timing.answered[ taskId ] = at;
		}
		writeDrafts( timingKey(), timing );
	}

	/** Сразу фиксирует отложенные отметки (перед отправкой замера). */
	function flushAnswered() {
		settleTimers.forEach( ( { timer, at }, taskId ) => {
			clearTimeout( timer );
			commitAnswered( taskId, at );
		} );
		settleTimers.clear();
	}

	function markAnswered( taskId ) {
		if ( ! timing ) { return; }
		clearTimeout( settleTimers.get( taskId )?.timer );
		const at    = Date.now();
		const timer = setTimeout( () => {
			settleTimers.delete( taskId );
			commitAnswered( taskId, at );
		}, ANSWER_SETTLE_MS );
		settleTimers.set( taskId, { timer, at } );
	}

	function timingPayload() {
		if ( ! timing ) { return '{}'; }
		flushAnswered();
		const now  = Date.now();
		const ago  = ( ms ) => Math.max( 0, Math.round( ( now - ms ) / 1000 ) );
		const answered = {};
		Object.entries( timing.answered ).forEach( ( [ taskId, ms ] ) => { answered[ taskId ] = ago( ms ); } );
		const first = {};
		Object.entries( timing.first ).forEach( ( [ taskId, ms ] ) => { first[ taskId ] = ago( ms ); } );
		return JSON.stringify( { elapsed: ago( timing.started ), answered, first } );
	}

	// ── Виджеты + восстановление ответов (черновик > прошлая сдача) ──────
	const widgets = new Map(); // taskId(string) → widget API

	cards.forEach( ( card ) => {
		const taskId = card.dataset.taskId;
		if ( survey && state.submission ) return;
		const widget = mountWidget( card );
		if ( ! widget ) { return; }
		widgets.set( taskId, widget );
		widget.showPreviousFile?.( state.task_results[ taskId ]?.files?.[ 0 ] );

		// Приоритет: верная проверка > черновик > последняя проверка > прошлая сдача.
		const check = checks[ taskId ];
		const saved = restoreWorkAnswer( { survey, check, draft: drafts[ taskId ], submitted: parseAnswer( state.task_results[ taskId ]?.answer ) } );
		if ( saved !== undefined && saved !== null ) { widget.setAnswer( saved ); }
		if ( check && 'correct' === check.status ) { solveByCheck( card, widget ); }

		const checkBtn = card.querySelector( '[data-task-check]' );
		checkBtn?.addEventListener( 'click', () => runCheck( card ) );
		placeCheckBeside( card, checkBtn );

		widget.onChange( () => {
			drafts[ taskId ] = parseAnswer( widget.collectAnswer() );
			persistDraft();
			markAnswered( taskId );
			updateChip( card, widget );
			updateProgress();
		} );
		updateChip( card, widget );
	} );

	/** «Проверить ответ» стоит справа от поля ответа, в одной строке и равной ширины. */
	function placeCheckBeside( card, btn ) {
		const field = card.querySelector( '.fs-widget-text' );
		if ( ! btn || ! field ) { return; }
		const row = document.createElement( 'div' );
		row.className = 'answer-row';
		field.before( row );
		row.append( field, btn );
	}

	const answeredCount = () =>
		Array.from( widgets.values() ).filter( ( w ) => w.hasAnswer() ).length;

	/** Засчитанные задания прошлой сдачи — при пересдаче закрыты для правки. */
	const lockedIds = () => new Set( state.locked_task_ids.map( String ) );

	function sameAnswer( a, b ) {
		return JSON.stringify( a ?? null ) === JSON.stringify( b ?? null );
	}

	/** Проверка, относящаяся к ответу в поле прямо сейчас (после правки ответа — null). */
	function activeCheck( card, widget ) {
		const check = checks[ card.dataset.taskId ];
		if ( ! check ) { return null; }
		return 'correct' === check.status || sameAnswer( check.answer, parseAnswer( widget.collectAnswer() ) ) ? check : null;
	}

	/** Верная проверка закрывает задачу так же, как зачёт при пересдаче. */
	function solveByCheck( card, widget ) {
		// Закрывается только поле ответа: поле кода остаётся активным — код можно поправить.
		( widget.lockAnswer || widget.lock )();
		card.classList.add( 'is-checked' );
	}

	function updateCheckButton( card, widget ) {
		const btn = card.querySelector( '[data-task-check]' );
		if ( ! btn ) { return; }

		const taskId = card.dataset.taskId;
		const used   = checks[ taskId ]?.used || 0;
		// Лимита нет в предпросмотре (checks_max = 0): dry-run ничего не расходует.
		const left   = checksMax > 0 ? Math.max( 0, checksMax - used ) : Infinity;
		const solved = 'correct' === checks[ taskId ]?.status;

		btn.hidden = solved || card.classList.contains( 'is-locked' );
		// Повторять проверку того же неверного ответа бессмысленно — тратит попытку впустую.
		const blocked = ! widget.hasAnswer() || 0 === left || checking.has( taskId )
			|| 'wrong' === activeCheck( card, widget )?.status;
		btn.disabled = blocked;
		btn.classList.toggle( 'b-dis', blocked );
		btn.classList.toggle( 'b-pri', ! blocked ); // активная кнопка — синяя
		btn.textContent = 0 === left
			? 'Проверки закончились'
			: ( used > 0 && Infinity !== left ? `Проверить ответ · осталось ${ left }` : 'Проверить ответ' );
	}

	async function runCheck( card ) {
		const taskId = card.dataset.taskId;
		const widget = widgets.get( taskId );
		if ( ! widget || checking.has( taskId ) ) { return; }

		const answer = widget.collectAnswer();
		const fd     = new FormData();
		if ( isPreview() ) {
			// Предпросмотр: dry-run по ref задачи — без занятия, ученика и записи.
			fd.append( 'action', vars.actions.previewCheckTask );
			fd.append( 'security', vars.nonces.previewSolve );
			fd.append( 'ref', taskId );
		} else {
			fd.append( 'action', vars.actions.checkWorkTask );
			fd.append( 'security', vars.nonces.submitBatchWork );
			fd.append( 'group_lesson_id', core.groupLessonId );
			fd.append( 'work_id', workId );
			fd.append( 'task_id', taskId );
		}
		fd.append( 'answer', answer );

		checking.add( taskId );
		updateCheckButton( card, widget );

		let d = null;
		try {
			d = await playerPost( fd );
		} catch ( err ) {
			const text = err instanceof PlayerRequestError
				? err.toUserText()
				: 'Не удалось проверить ответ. Попробуйте ещё раз.';
			toast( text, 'error' );
			// Сервер считает проверки точнее: если лимит там уже выбран — синхронизируем кнопку.
			if ( err instanceof PlayerRequestError && 'W-CHECK-LIMIT' === err.code ) {
				checks[ taskId ] = Object.assign( { status: 'wrong', answer: undefined }, checks[ taskId ], { used: checksMax } );
			}
		}
		checking.delete( taskId );

		if ( d ) {
			checks[ taskId ] = {
				status: d.is_correct ? 'correct' : 'wrong',
				// Предпросмотр счётчика не возвращает — считаем сами (на лимит он не влияет).
				used  : Number( d.checks_used ) || ( ( checks[ taskId ]?.used || 0 ) + 1 ),
				answer: parseAnswer( answer ),
			};
			if ( d.is_correct ) { solveByCheck( card, widget ); }
		}

		updateChip( card, widget );
	}

	function updateChip( card, widget ) {
		updateCheckButton( card, widget );

		const chip = card.querySelector( '[data-task-chip]' );
		if ( ! chip ) { return; }
		if ( card.classList.contains( 'is-locked' ) ) {
			// «Засчитано» — зелёный: задание принято и правке закрыто.
			chip.className = 'stc stc-ok';
			const result = state.task_results[ card.dataset.taskId ];
			chip.innerHTML = `${ ICO.check( 11 ) }<span>Засчитано · +${ esc( workPointsLabel( result?.score ?? state.submission?.verdicts?.[ card.dataset.taskId ]?.score ?? 0 ) ) }</span>`;
			return;
		}
		const verdict = activeCheck( card, widget );
		if ( verdict ) {
			const ok       = 'correct' === verdict.status;
			chip.className = `stc ${ ok ? 'stc-ok' : 'stc-no' }`;
			chip.innerHTML = ok
				? `${ ICO.check( 11 ) }<span>Решено верно</span>`
				: `${ ICO.cross( 10 ) }<span>Решено неверно</span>`;
			return;
		}
		const has = widget.hasAnswer();
		chip.className = `stc ${ has ? 'stc-saved' : 'stc-none' }`;
		const label = widget.selectedFile ? 'Файл прикреплён' : 'Ответ сохранён';
		chip.innerHTML = has ? `${ ICO.check( 11 ) }<span>${ label }</span>` : 'Нет ответа';
	}

	function updateProgress() {
		const n   = answeredCount();
		const txt = root.querySelector( '[data-work-prog-txt]' );
		const bar = root.querySelector( '[data-work-prog-bar]' );
		if ( txt ) { txt.textContent = `Отвечено ${ n } из ${ cards.length }`; }
		if ( bar ) { bar.style.setProperty( '--progress', cards.length ? `${ ( n / cards.length ) * 100 }%` : '0%' ); }
	}

	updateProgress();

	root.querySelector( '[data-work-finish]' )?.addEventListener( 'click', openConfirm );

	// ── Лимит пересдач (Tasks.md, п. 8) ───────────────────────────────────
	/** Осталось сдач; Infinity — лимита нет. */
	function attemptsLeft() {
		return state.max_attempts > 0 ? Math.max( 0, state.max_attempts - state.attempts_used ) : Infinity;
	}

	/** Пересдавать нечего: все задания засчитаны. */
	function allLocked() {
		const locked = lockedIds();
		return cards.length > 0 && cards.every( ( card ) => locked.has( card.dataset.taskId ) );
	}

	/** Предупреждение перед сдачей: предпоследняя / последняя попытка. */
	function attemptWarning() {
		const left = attemptsLeft();
		if ( 2 === left ) { return 'Это предпоследняя попытка сдачи — останется ещё одна.'; }
		if ( 1 === left ) { return 'Осторожно, это последняя попытка сдачи.'; }
		return '';
	}

	/** Строка счётчика попыток для воркбара и экрана результатов. */
	function attemptsMeta() {
		return state.max_attempts > 0
			? `Попытка ${ Math.min( state.attempts_used + 1, state.max_attempts ) } из ${ state.max_attempts }`
			: '';
	}

	function renderAttemptsMeta() {
		const el = root.querySelector( '[data-work-attempts]' );
		if ( ! el ) { return; }
		const text  = attemptsMeta();
		el.textContent = text;
		el.hidden      = '' === text;
	}

	renderAttemptsMeta();

	// ── Модалка подтверждения ─────────────────────────────────────────────
	function openConfirm() {
		const n     = answeredCount();
		const total = cards.length;
		const warn  = attemptWarning();
		const dim   = document.createElement( 'div' );
		dim.className = 'cp-dim';
		dim.innerHTML = '<div class="cp-modal">' +
			`<div class="mi">${ ICO.flag( 20 ) }</div>` +
			'<h3>Завершить работу?</h3>' +
			'<p>После завершения изменить ответы будет нельзя. Задачи с автопроверкой оценятся сразу, развёрнутые ответы проверит преподаватель.</p>' +
			( warn ? `<p class="cp-warn">${ esc( warn ) }</p>` : '' ) +
			'<div class="mm">' +
				`${ attemptsMeta() ? `<span class="chip">${ esc( attemptsMeta() ) }</span>` : '' }` +
				`<span class="chip">${ ICO.check( 12 ) }<span>Отвечено ${ n } из ${ total }</span></span>` +
				( n < total ? `<span class="chip warn">Без ответа: ${ total - n }</span>` : '' ) +
			'</div>' +
			'<div class="macts">' +
				'<button type="button" class="b" data-m-back>Вернуться к работе</button>' +
				`<button type="button" class="b b-pri" data-m-go>${ ICO.flag( 14 ) }<span>Завершить</span></button>` +
			'</div></div>';
		document.body.appendChild( dim );

		dim.addEventListener( 'click', ( e ) => { if ( e.target === dim ) { dim.remove(); } } );
		dim.querySelector( '[data-m-back]' ).addEventListener( 'click', () => dim.remove() );
		dim.querySelector( '[data-m-go]' ).addEventListener( 'click', () => {
			dim.remove();
			submit();
		} );
	}

	// ── Сдача одной кнопкой (SubmitBatchWork) ─────────────────────────────
	let submitting = false;
	async function submit() {
		if ( submitting ) { return; }
		// Teacher-режим сдаёт так же, как предпросмотр: проверка есть, записи нет.
		const dryRun  = isPreview() || isTeacherMode();
		const answers = {};
		widgets.forEach( ( widget, taskId ) => {
			answers[ taskId ] = parseAnswer( widget.collectAnswer() ) ?? '';
		} );

		const fd = new FormData();
		if ( dryRun ) {
			// #5: dry-run проверка — работа или контрольная (по типу шага), без сохранения.
			const isAssessment = 'assessment' === panel.dataset.stepType;
			fd.append( 'action', isAssessment ? vars.actions.previewCheckAssessment : vars.actions.previewCheckWork );
			fd.append( 'security', vars.nonces.previewSolve );
			fd.append( 'ref', workId );
			fd.append( 'answers', JSON.stringify( answers ) );
		} else {
			fd.append( 'action', vars.actions.submitBatchWork );
			fd.append( 'security', vars.nonces.submitBatchWork );
			fd.append( 'group_lesson_id', core.groupLessonId );
			fd.append( 'work_id', workId );
			fd.append( 'answers', JSON.stringify( answers ) );
			fd.append( 'timing', timingPayload() );
			widgets.forEach( ( widget, taskId ) => {
				const file = widget.selectedFile?.();
				if ( file ) { fd.append( `answer_file_${ taskId }`, file ); }
			} );
		}

		let d;
		submitting = true;
		try {
			d = await playerPost( fd );
		} catch ( err ) {
			const text = err instanceof PlayerRequestError
				? err.toUserText()
				: 'Не удалось отправить работу. Попробуйте ещё раз.';
			toast( `Работа не отправлена. ${ text }`, 'error' );
			return;
		} finally {
			submitting = false;
		}

		// Only an accepted submission consumes the current draft and timing.
		if ( ! survey || persistentSurvey ) {
			clearDrafts( draftKey() );
			clearDrafts( timingKey() );
		}
		settleTimers.forEach( ( { timer } ) => clearTimeout( timer ) );
		settleTimers.clear();
		round = readSurveyRound( null );
		drafts = survey ? round.answers : {};
		timing = null;

		if ( undefined !== d.attempts_used ) { state.attempts_used = Number( d.attempts_used ) || 0; }
		if ( undefined !== d.max_attempts ) { state.max_attempts = Number( d.max_attempts ) || 0; }
		if ( Array.isArray( d.locked_task_ids ) ) { state.locked_task_ids = d.locked_task_ids; }
		state.solutions = d.solutions && 'object' === typeof d.solutions && ! Array.isArray( d.solutions ) ? d.solutions : {};
		state.submission = workSubmissionFromResponse( d );
		// Ответы и баллы последней сдачи восстанавливаются из доверенного серверного снимка.
		widgets.forEach( ( widget, taskId ) => {
			state.task_results[ taskId ] = d.task_results?.[ taskId ]
				?? mergeWorkTaskResult( state.task_results[ taskId ], d.per_task?.[ taskId ], widget.collectAnswer() );
		} );
		// Новый раунд — проверки считаются заново; закрытое верной проверкой
		// теперь закрывает сервер (зачёт), а не карточка.
		Object.keys( checks ).forEach( ( k ) => delete checks[ k ] );

		const idx = core.panels.indexOf( panel );
		core.setStatus( idx, 'completed' );
		core.unlockNext();

		toast( 'Работа завершена. Автопроверка выполнена' );
		renderResults();
	}

	// ── Экран результатов (T14.11): вердикты без эталонов (D19) ──────────
	function renderResults() {
		const sub      = state.submission;
		const verdicts = sub?.verdicts || {};

		const summary = workResultSummary( cards.map( card => ( {
			id: card.dataset.taskId,
			manual: card.dataset.auto === '0',
			maximum: card.dataset.maxScore ?? 1,
		} ) ), verdicts, state.task_results );
		const manualCount = summary.pending;
		const manualMax = pendingWorkPoints( verdicts, state.task_results, Object.fromEntries( cards.map( card => [ card.dataset.taskId, card.dataset.maxScore ] ) ) );

		// «Исправить и сдать заново» — вверху, справа от баллов: пока есть что исправлять, остались попытки.
		const canRetry = retryAvailable( {
			left:      attemptsLeft(),
			allLocked: allLocked(),
			verdicts,
			taskIds:   cards.map( ( card ) => card.dataset.taskId ),
		} );

		const summaryIcon = summary.allCorrect ? ICO.check : manualCount ? ICO.clock : icoFile;
		let h = `<div class="res${ summary.allCorrect ? '' : ' res--neutral' }">` +
			`<span class="ri" aria-hidden="true">${ summaryIcon( 22 ) }</span>` +
			`<span class="rt"><b>${ summary.title }</b>` +
				`<span>${ summary.correct } из ${ summary.total } задач решено верно` +
				( manualCount ? ' · развёрнутые ответы на проверке у преподавателя' : '' ) + '</span>' +
				( sub?.lesson_results || [] ).map( r => `<span>${ esc( workLessonResultText( r, true ) ) }</span>` ).join( '' ) + '</span>' +
			'<span class="rstats">' +
				`<span class="rs"><b>${ sub?.score ?? 0 } / ${ sub?.max_score ?? 0 }</b><span>баллов</span></span>` +
				( manualCount ? `<span class="rs"><b>до ${ esc( workPointsLabel( manualMax ) ) }</b><span>за ручную проверку</span></span>` : '' ) +
			'</span>' +
			( canRetry ? '<button type="button" class="b" data-work-retry>Исправить и сдать заново</button>' : '' ) +
			'</div>';

		h += '<div class="wstack">';
		cards.forEach( ( card, i ) => {
			const taskId  = card.dataset.taskId;
			const verdict = verdicts[ taskId ] || null;
			const result  = state.task_results[ taskId ] || null;
			if ( card.dataset.maxScore !== undefined ) {
				card.dataset.maxScore = String( workTaskMaximum( verdict, result, card.dataset.maxScore ) );
				const points = card.querySelector( '[data-task-points]' );
				if ( points ) points.textContent = workPointsLabel( card.dataset.maxScore );
			}
			h += resultCard( i + 1, card, verdict, result );
		} );
		h += '</div>';

		// Подпись под результатами: сколько попыток осталось или почему кнопки нет (иначе клик молча падал бы на сервере).
		const left = attemptsLeft();
		h += '<div class="work-resfoot">' +
			( Infinity !== left
				? `<span class="work-attempts-note">${ esc( left > 0
					? `Осталось попыток: ${ left } из ${ state.max_attempts }`
					: `Попытки исчерпаны (${ state.max_attempts } из ${ state.max_attempts }). Сбросить их может преподаватель.` ) }</span>`
				: '' ) +
			'</div>';

		resultsRoot.innerHTML = h;
		progressRoot.hidden   = true;
		resultsRoot.hidden    = false;

		// Choice-задачи: показать все варианты с подсветкой (не текст ответа) —
		// требует живого DOM, поэтому монтируется отдельно, после вставки h.
		cards.forEach( ( card ) => {
			const taskId  = card.dataset.taskId;
			const verdict = verdicts[ taskId ] || null;
			if ( ! verdict || ! Array.isArray( verdict.correctOptionIds ) ) { return; }

			const resultPanel = resultsRoot.querySelector( `[data-result-task-id="${ taskId }"]` );
			const widget       = resultPanel ? initTaskWidget( resultPanel ) : null;
			if ( ! widget ) { return; }

			const studentIds = parseAnswer( state.task_results[ taskId ]?.answer );
			widget.setAnswer( Array.isArray( studentIds ) ? studentIds : [] );
			widget.revealResult( verdict.correctOptionIds );
		} );

		resultsRoot.querySelector( '[data-work-retry]' )?.addEventListener( 'click', retry );
	}

	function resultCard( n, card, verdict, result ) {
		const title         = card.dataset.title;
		const taskId        = card.dataset.taskId;
		const conditionEl   = card.querySelector( '.q.wpc' );
		const conditionHtml = conditionEl ? conditionEl.outerHTML : '';
		const widgetEl      = card.querySelector( '.fs-task-widget' );
		const isChoice      = verdict && Array.isArray( verdict.correctOptionIds );
		const solution = state.solutions[ taskId ] || '';
		const vd = workTaskVerdictHtml( verdict, result, solution, card.dataset.auto === '0', card.dataset.maxScore ?? 1 );
		const maximum = workTaskMaximum( verdict, result, card.dataset.maxScore ?? 1 );
		const points = card.dataset.maxScore !== undefined ? `<span class="stc">${ esc( workPointsLabel( maximum ) ) }</span>` : '';

		// Choice: варианты ответа с подсветкой (revealResult() в renderResults()) —
		// вместо текста выбранных id. Для остальных типов — как раньше, текстом.
		const answerHtml = isChoice
			? `<div class="fs-task-widget" data-template="${ esc( widgetEl?.dataset.template || '' ) }" data-widget="${ esc( widgetEl?.dataset.widget || '{}' ) }"></div>`
			: result?.files?.length
				? result.files.map( ( file ) => `<p><a href="${ esc( file.url ) }" download="${ esc( file.name ) }">${ esc( file.name ) }</a></p>` ).join( '' )
				: answerBlock( result?.answer, widgetEl?.dataset.template === 'robo_task' );

		return `<div class="a-task" data-result-task-id="${ esc( taskId ) }">` +
			`<div class="th"><span class="tkn">${ n }</span><b>${ esc( title ) }</b>${ points }</div>` +
			conditionHtml +
			answerHtml +
			vd +
			'</div>';
	}

	/** Засчитанное задание: над закрытым полем ответа — подпись «Ваш ответ:» (поле на зелёном фоне, см. стили). */
	function markLockedAnswer( card ) {
		const container = card.querySelector( '.fs-task-widget' );
		if ( ! container || card.querySelector( '.fs-locked-answer-label' ) ) { return; }

		const label       = document.createElement( 'div' );
		// Тот же вид подписи, что у «Код (необязательно)»: шрифт, цвет и отступы общего класса.
		label.className   = 'fs-widget-code-label fs-locked-answer-label';
		label.textContent = 'Ваш ответ:';
		container.before( label );
	}

	// ── «Исправить и сдать заново» (.docs/Tasks.md, п. 1) ─────────────────
	// В обычных работах ответы прошлой сдачи остаются; в опросах редактируемые поля пустые. Засчитанные задания (верные и
	// оценённые преподавателем) закрыты — сервер их всё равно не перепроверит.
	// Виджеты пересоздаются с нуля:
	// это универсально работает для всех типов (Choice/Matching/Ordering/Fill).
	function retry() {
		if ( 0 === attemptsLeft() ) { toast( 'Попытки сдачи исчерпаны', 'error' ); return; }
		if ( allLocked() ) { toast( 'Все задания уже засчитаны' ); return; }

		openRetryForm();
		toast( lockedIds().size ? 'Засчитанные задания закрыты — исправьте остальные' : 'Исправьте ответы и сдайте работу заново' );
	}

	function openRetryForm() {
		resultsRoot.hidden  = true;
		progressRoot.hidden = false;
		renderAttemptsMeta();

		const locked = lockedIds();

		cards.forEach( ( card ) => {
			const taskId    = card.dataset.taskId;
			const container = card.querySelector( '.fs-task-widget' );
			const checkBtn = card.querySelector( '[data-task-check]' );
			widgets.get( taskId )?.dispose?.();
			if ( container ) {
				if ( checkBtn && container.contains( checkBtn ) ) { container.before( checkBtn ); }
				container.removeAttribute( 'data-done' );
				container.innerHTML = '';
			}

			const widget = mountWidget( card, locked.has( taskId ) );
			if ( ! widget ) { return; }
			widgets.set( taskId, widget );
			placeCheckBeside( card, checkBtn );
			widget.showPreviousFile?.( state.task_results[ taskId ]?.files?.[ 0 ] );

			const previous = restoreWorkAnswer( {
				locked: locked.has( taskId ),
				survey,
				check: checks[ taskId ],
				draft: drafts[ taskId ],
				submitted: parseAnswer( state.task_results[ taskId ]?.answer ),
			} );
			if ( undefined !== previous && null !== previous && '' !== previous ) { widget.setAnswer( previous ); }

			card.classList.remove( 'is-checked' );
			card.classList.toggle( 'is-locked', locked.has( taskId ) );
			if ( locked.has( taskId ) ) {
				widget.lock();
				markLockedAnswer( card );
				updateChip( card, widget );
				return;
			}
			if ( 'correct' === checks[ taskId ]?.status ) { solveByCheck( card, widget ); }

			widget.onChange( () => {
				drafts[ taskId ] = parseAnswer( widget.collectAnswer() );
				persistDraft();
				markAnswered( taskId );
				updateChip( card, widget );
				updateProgress();
			} );
			updateChip( card, widget );
		} );

		if ( survey ) persistDraft();
		startTiming( false );

		updateProgress();
	}


	const entryMode = workEntryMode( {
		resume: state.resume_work || ( survey && round.active ),
		submission: state.submission,
		left: attemptsLeft(),
		allLocked: allLocked(),
		taskIds: cards.map( ( card ) => card.dataset.taskId ),
	} );
	if ( 'resume' === entryMode ) { openRetryForm(); }
	else if ( 'results' === entryMode ) { renderResults(); }
	else {
		if ( survey ) persistDraft();
		startTiming( false );
	}

	// Переход с плитки дедлайна (`?task=ID`): работа открывается на первом нерешённом задании — при возможности сразу в режиме
	// исправления, с прокруткой и фокусом на нём.
	focusRequestedTask();

	function focusRequestedTask() {
		const taskId = new URLSearchParams( window.location.search ).get( 'task' );
		if ( ! taskId ) { return; }

		if ( state.submission && ! resultsRoot.hidden && root.querySelector( '[data-work-retry]' ) ) { retry(); }

		const card = cards.find( ( c ) => c.dataset.taskId === taskId );
		if ( ! card || card.hidden ) { return; }

		card.scrollIntoView( { block: 'start', behavior: 'smooth' } );
		card.querySelector( 'textarea, input:not([type="hidden"]), button, [tabindex]' )?.focus( { preventScroll: true } );
	}
}

/* ── Вспомогательные ──────────────────────────────────────────────────── */

/** Ответ хранится JSON-строкой (или сырой строкой) — вернуть значение. */
function parseAnswer( raw ) {
	if ( undefined === raw || null === raw ) { return undefined; }
	if ( 'string' !== typeof raw ) { return raw; }
	try { return JSON.parse( raw ); } catch { return raw; }
}

/**
 * Разметка ответа ученика на экране результатов.
 *
 * Составной ответ «текст + код» (Code/FileCode) показывается двумя блоками:
 * текст — как обычный ответ, код — моноширинным <pre>, где переводы строк и
 * отступы сохраняются (в .ansbox они схлопывались в одну строку).
 */
function answerBlock( raw, wiring ) {
	const v = parseAnswer( raw );

	if ( wiring ) {
		const code = typeof v?.code === 'string' ? v.code
			: typeof v === 'string' ? v : typeof v === 'number' ? String( v ) : '';
		return code.trim()
			? `<pre class="a-task-code fs-code-highlight" data-fs-highlighted="1"><code>${ highlightWiring( code ) }</code></pre>`
			: '<p class="wnote">Ответ не был дан</p>';
	}

	if ( v && 'object' === typeof v && ! Array.isArray( v )
		&& ( 'string' === typeof v.code || 'string' === typeof v.text ) ) {
		const text = ( v.text || '' ).trim();
		const code = ( v.code || '' ).trim();

		if ( '' === text && '' === code ) { return '<p class="wnote">Ответ не был дан</p>'; }

		return ( text ? `<div class="ansbox txt lock">${ esc( text ) }</div>` : '' )
			+ ( code ? `<pre class="a-task-code"><code>${ esc( code ) }</code></pre>` : '' );
	}

	const answerText = displayAnswer( raw );

	return answerText
		? `<div class="ansbox txt lock">${ esc( answerText ) }</div>`
		: '<p class="wnote">Ответ не был дан</p>';
}

/** Человекочитаемый ответ для экрана результатов. */
function displayAnswer( raw ) {
	const v = parseAnswer( raw );
	if ( undefined === v || null === v || '' === v ) { return ''; }
	if ( 'string' === typeof v ) { return v; }
	// Сопоставление — пары «левое → правое» (незаполненные показываем явно),
	// сортировка — нумерованный порядок: тот же вид, что видит преподаватель
	// в проверке (CorrectAnswerResolver::formatStudentAnswer). Элементы — по
	// строке на каждый (Tasks.md, пп. 2-3); переносы держит .ansbox (pre-wrap).
	if ( Array.isArray( v ) ) {
		if ( v.some( ( item ) => item && 'object' === typeof item ) ) {
			return v.map( ( item ) => `${ item?.left ?? '' } → ${ item?.right || '— не выбрано' }` ).join( '\n' );
		}
		// Нумеруем только там, где порядок и есть ответ (сортировка); одиночное
		// значение — это выбор варианта, номер ему только мешает.
		return v.length > 1
			? v.map( ( item, i ) => `${ i + 1 }. ${ String( item ) }` ).join( '\n' )
			: v.map( String ).join( ', ' );
	}
	if ( 'object' === typeof v ) {
		return Object.entries( v ).map( ( [ k, val ] ) => `${ k }: ${ val }` ).join( '\n' );
	}
	return String( v );
}

function readDrafts( key ) {
	try { return JSON.parse( localStorage.getItem( key ) || '{}' ) || {}; } catch { return {}; }
}

function writeDrafts( key, drafts ) {
	try { localStorage.setItem( key, JSON.stringify( drafts ) ); } catch {}
}

function clearDrafts( key ) {
	try { localStorage.removeItem( key ); } catch {}
}
