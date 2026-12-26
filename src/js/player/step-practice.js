/** A practice stays on its task cards; only the server can accept a real answer. */
import { initTaskWidget } from '../frontend/components/task-widget.js';
import { workPointsLabel } from './work-result.js';
import { isPreview, isTeacherMode } from './core.js';
import { playerPost, PlayerRequestError } from './request.js';
import { toast } from './shell.js';

export function practiceTaskState( verdict = {}, whole = false ) {
	if ( whole ) return { locked: true, label: 'Проверено', color: 'stc-saved', note: 'Работа оценена преподавателем.' };
	if ( verdict.accepted ) return { locked: true, label: 'Проверено', color: 'stc-ok', note: `Задание засчитано · ${ workPointsLabel( verdict.score ?? 0 ) }` };
	if ( verdict.verdict === 'correct' ) return { locked: true, label: 'Верно', color: 'stc-ok', note: `Задание засчитано · ${ workPointsLabel( verdict.score ?? 0 ) }` };
	if ( verdict.verdict === 'pending' ) return { locked: true, label: 'На проверке', color: 'stc-saved', note: 'Ответ отправлен преподавателю.' };
	if ( verdict.verdict === 'returned' ) return { locked: false, label: 'На доработке', color: 'stc-no', note: 'Исправьте ответ и отправьте его снова.' };
	if ( verdict.verdict === 'incorrect' ) return { locked: false, label: 'Неверно', color: 'stc-no', note: 'Неверный ответ. Попробуйте ещё раз. Количество попыток не ограничено.' };
	return { locked: false, label: '', color: '', note: '' };
}

export function previewPracticeProgress( verdicts ) {
	const entries = Object.values( verdicts );
	const completed = entries.filter( v => v.accepted || v.verdict === 'correct' ).length;
	const pending = entries.filter( v => v.verdict === 'pending' ).length;
	const total = entries.length;
	const remaining = total - completed - pending;
	return {
		per_task: verdicts, completed, pending, remaining, total,
		score: entries.reduce( ( n, v ) => n + Number( v.score || 0 ), 0 ),
		max_score: entries.reduce( ( n, v ) => n + Number( v.maxScore || 0 ), 0 ),
		step_status: total && ! remaining ? ( pending ? 'awaiting_review' : 'completed' ) : 'available',
	};
}

function answerValue( raw ) {
	if ( typeof raw !== 'string' ) return raw;
	try { return JSON.parse( raw ); } catch { return raw; }
}

// Submission rows store text verbatim, structured answers as JSON. A numeric
// text such as "42" must remain a string when restored into a textarea.
export function storedPracticeAnswer( raw, widgetData = null ) {
	if ( widgetData?.type === 'text_answer' && ! widgetData.with_code ) return raw;
	if ( typeof raw !== 'string' ) return raw;
	if ( ! ( raw.trim().startsWith( '{' ) || raw.trim().startsWith( '[' ) ) ) return raw;
	const parsed = answerValue( raw );
	return parsed && typeof parsed === 'object' ? parsed : raw;
}

export function mountPractice( panel, root, core, initial, vars ) {
	const dry = isPreview() || isTeacherMode();
	const cards = [...root.querySelectorAll( '.a-task[data-task-id]' )];
	const key = `fsPracticeDraft:${ initial.draft_owner }:${ core.groupLessonId }:${ root.dataset.workId }`;
	let drafts = {};
	if ( ! dry ) {
		try { drafts = JSON.parse( localStorage.getItem( key ) || '{}' ) || {}; } catch { /* unavailable */ }
	}
	const persist = () => {
		if ( dry ) return;
		try { localStorage.setItem( key, JSON.stringify( drafts ) ); } catch { /* unavailable */ }
	};
	const widgets = new Map();
	const codeDrafts = new Map();
	const widgetData = new Map( cards.map( card => {
		try { return [card.dataset.taskId, JSON.parse( card.querySelector( '.fs-task-widget' ).dataset.widget )]; } catch { return [card.dataset.taskId, null]; }
	} ) );
	const stored = ( id, raw ) => storedPracticeAnswer( raw, widgetData.get( id ) );
	const status = root.querySelector( '[data-practice-status]' );
	const retry = root.querySelector( '[data-practice-reload]' );
	let data = null;
	let ready = false;
	let busy = false;

	function codeRevision( id ) {
		const verdict = data?.per_task?.[id];
		if ( data?.read_only || data?.whole_decision || verdict?.verdict !== 'correct' || verdict.accepted || ! widgetData.get( id )?.with_code ) return null;
		return dry ? 'preview' : data?.task_results?.[id]?.code_revision;
	}

	function savedCode( id ) {
		return stored( id, data?.task_results?.[id]?.answer )?.code ?? '';
	}

	function renderCard( card ) {
		const id = card.dataset.taskId;
		const widget = widgets.get( id );
		const button = card.querySelector( '[data-practice-submit]' );
		const badge = card.querySelector( '[data-practice-badge]' );
		const note = card.querySelector( '[data-practice-note]' );
		const verdict = data?.per_task?.[id] || {};
		const changed = verdict.verdict === 'incorrect' && Object.hasOwn( drafts, id ) && JSON.stringify( drafts[id] ) !== JSON.stringify( stored( id, data?.task_results?.[id]?.answer ) );
		const ui = practiceTaskState( changed ? {} : verdict, data?.whole_decision );
		button.disabled = ! ready || busy || data?.read_only || ! widget?.hasAnswer() || ui.locked;
		badge.hidden = ! ui.label;
		badge.className = `stc ${ ui.color }`;
		badge.textContent = ui.label;
		const invalid = ! changed && ! ui.locked && verdict.verdict === 'incorrect';
		const field = card.querySelector( '.fs-widget-text' );
		if ( invalid ) field?.setAttribute( 'aria-invalid', 'true' );
		else field?.removeAttribute( 'aria-invalid' );
		note.classList.toggle( 'is-error', invalid );
		note.classList.toggle( 'is-success', ui.color === 'stc-ok' );
		const feedback = data?.task_results?.[id]?.feedback;
		note.textContent = ui.note;
		if ( feedback ) {
			// SafeHtml from the server; display as text so markup cannot affect the player.
			const fragment = new DOMParser().parseFromString( feedback, 'text/html' );
			note.append( document.createTextNode( ` ${ fragment.body.textContent }` ) );
		}
		const codeButton = card.querySelector( '.practice-code-save' );
		const code = card.querySelector( '.fs-widget-code' );
		const editableCode = Boolean( codeButton && codeRevision( id ) );
		if ( ( ui.locked || data?.read_only ) && widget && ! card.dataset.practiceLocked ) {
			card.dataset.practiceLocked = '1';
			if ( editableCode ) widget.lockAnswer();
			else widget.lock();
		}
		if ( codeButton && code ) {
			const changedCode = code.value !== savedCode( id );
			codeButton.hidden = ! editableCode || ! changedCode;
			codeButton.disabled = ! ready || busy || ! editableCode || ! changedCode;
			if ( ui.locked || data?.read_only ) {
				code.disabled = ! editableCode;
				code.classList.toggle( 'lock', ! editableCode );
			}
		}
		if ( verdict.maxScore != null ) {
			card.querySelector( '[data-task-points]' ).textContent = workPointsLabel( verdict.maxScore );
		}
	}

	function updateProgress() {
		if ( ! data ) return;
		const { completed, pending, total, score, max_score: maximum } = data;
		root.querySelector( '[data-work-prog-txt]' ).textContent = data.whole_decision
			? `${ score ?? 0 } / ${ maximum ?? 0 } баллов`
			: `Выполнено: ${ completed }/${ total } · ${ score }/${ maximum } баллов${ pending ? ` · На проверке: ${ pending }` : '' }`;
		const bar = root.querySelector( '[data-work-prog-bar]' );
		bar.style.setProperty( '--progress', total ? `${ ( data.step_status === 'completed' ? 1 : completed / total ) * 100 }%` : '0%' );
		const index = core.panels.indexOf( panel );
		core.setStatus( index, data.step_status );
		if ( ['completed', 'awaiting_review'].includes( data.step_status ) ) core.unlockNext( index );
	}

	function applyState( next, submitted = null ) {
		data = next;
		for ( const card of cards ) {
			const id = card.dataset.taskId;
			const result = data.task_results?.[id];
			const ui = practiceTaskState( data.per_task?.[id], data.whole_decision );
			let widget = widgets.get( id );
			const first = ! widget;
			const actions = card.querySelector( '.practice-task-actions' );
			const note = card.querySelector( '[data-practice-note]' );
			// A second tab or teacher may have changed a previously locked task.
			if ( widget && ( ( card.dataset.practiceLocked && ! ui.locked ) || ( ! dry && ui.locked && ! card.dataset.practiceLocked && widget.selectedFile ) ) ) {
				widget.dispose?.();
				card.querySelector( '.fs-task-widget' ).replaceChildren();
				delete card.dataset.practiceLocked;
				widgets.delete( id );
				widget = null;
			}
			if ( ! widget ) {
				widget = initTaskWidget( card );
				if ( ! widget ) continue;
				widgets.set( id, widget );
				// Keep the check beside the answer and its feedback directly below, even after remount.
				const field = card.dataset.auto === '1' ? card.querySelector( '.fs-widget-text' ) : null;
				if ( field && actions ) {
					const row = document.createElement( 'div' );
					row.className = 'practice-answer-row';
					field.before( row );
					row.appendChild( field );
					row.appendChild( actions );
					if ( note ) row.appendChild( note );
				}
				const code = card.querySelector( '.fs-widget-code' );
				const label = card.querySelector( '.fs-widget-code-label' );
				if ( code && label && widget.lockAnswer && card.dataset.auto === '1' ) {
					const heading = document.createElement( 'div' );
					heading.className = 'practice-code-heading';
					const save = document.createElement( 'button' );
					save.type = 'button';
					save.className = 'b b-sm practice-code-save';
					save.textContent = 'Сохранить';
					save.setAttribute( 'aria-label', 'Сохранить код' );
					save.hidden = true;
					save.addEventListener( 'click', () => saveCode( card ) );
					label.before( heading );
					heading.appendChild( label );
					heading.appendChild( save );
				}
				widget.onChange( () => {
					const revision = codeRevision( id );
					if ( revision && code ) {
						codeDrafts.set( id, { revision, code: code.value } );
						renderCard( card );
						return;
					}
					drafts[id] = answerValue( widget.collectAnswer() );
					persist();
					renderCard( card );
				} );
			}
			if ( first || id === submitted || ui.locked || ! Object.hasOwn( drafts, id ) ) {
				const saved = ui.locked || id === submitted
					? stored( id, result?.answer )
					: drafts[id] ?? stored( id, result?.answer ) ?? initial.checks?.[id]?.answer;
				if ( saved != null ) widget.setAnswer( saved );
				if ( ! dry ) widget.showPreviousFile?.( result?.files?.[0] );
			}
			if ( ui.locked || id === submitted ) delete drafts[id];
			const draft = codeDrafts.get( id );
			if ( draft && codeRevision( id ) === draft.revision && id !== submitted ) {
				const answer = stored( id, result?.answer );
				widget.setAnswer( { text: typeof answer === 'string' ? answer : answer?.text ?? '', code: draft.code } );
			} else if ( draft ) {
				codeDrafts.delete( id );
				if ( id !== submitted ) toast( 'Код или результат изменились в другой вкладке.', 'error' );
			}
			renderCard( card );
		}
		persist();
		updateProgress();
	}

	function requestForm( action ) {
		const fd = new FormData();
		fd.append( 'action', action );
		fd.append( 'security', vars.nonces.submitBatchWork );
		fd.append( 'group_lesson_id', core.groupLessonId );
		fd.append( 'work_id', root.dataset.workId );
		return fd;
	}

	async function prepare() {
		if ( busy ) return;
		busy = true;
		ready = false;
		retry.hidden = true;
		status.textContent = 'Загрузка практики…';
		try {
			const next = dry
				? previewPracticeProgress( Object.fromEntries( cards.map( c => [c.dataset.taskId, { verdict: 'unanswered', score: 0, maxScore: Number( c.dataset.maxScore ) }] ) ) )
				: await playerPost( requestForm( vars.actions.preparePractice ) );
			ready = true;
			applyState( next );
			status.textContent = next.read_only ? 'Практика доступна только для просмотра.' : '';
			const id = new URLSearchParams( window.location.search ).get( 'task' );
			cards.find( c => c.dataset.taskId === id )?.scrollIntoView( { block: 'start' } );
		} catch ( error ) {
			status.textContent = error instanceof PlayerRequestError ? error.toUserText() : 'Не удалось загрузить практику.';
			retry.hidden = false;
		} finally {
			busy = false;
			cards.forEach( renderCard );
		}
	}

	async function saveCode( card ) {
		const id = card.dataset.taskId;
		const revision = codeRevision( id );
		const field = card.querySelector( '.fs-widget-code' );
		if ( ! ready || busy || ! revision || ! field || field.value === savedCode( id ) ) return;
		const code = field.value;
		busy = true;
		cards.forEach( renderCard );
		field.disabled = true;
		try {
			let result;
			if ( dry ) {
				const answer = stored( id, data.task_results[id].answer );
				result = { answer: { text: typeof answer === 'string' ? answer : answer.text, code } };
			} else {
				const fd = requestForm( vars.actions.savePracticeCode );
				fd.append( 'task_id', id );
				fd.append( 'code', JSON.stringify( code ) );
				fd.append( 'revision', revision );
				result = await playerPost( fd );
			}
			data.task_results[id] = { ...data.task_results[id], ...result };
			codeDrafts.delete( id );
			widgets.get( id ).setAnswer( stored( id, result.answer ) );
			toast( 'Код сохранён' );
		} catch ( error ) {
			toast( error instanceof PlayerRequestError ? error.toUserText() : 'Не удалось сохранить код. Повторите попытку.', 'error' );
		} finally {
			busy = false;
			cards.forEach( renderCard );
		}
	}

	async function submit( card ) {
		const id = card.dataset.taskId;
		const widget = widgets.get( id );
		const manual = card.dataset.auto === '0';
		if ( ! ready || busy || data.read_only || ! widget?.hasAnswer() || practiceTaskState( data.per_task?.[id], data.whole_decision ).locked ) return;
		const answer = widget.collectAnswer();
		busy = true;
		const container = card.querySelector( '.fs-task-widget' );
		container.inert = true;
		cards.forEach( renderCard );
		try {
			let next;
			if ( dry ) {
				const fd = new FormData();
				fd.append( 'action', vars.actions.previewCheckWork );
				fd.append( 'security', vars.nonces.previewSolve );
				fd.append( 'ref', root.dataset.workId );
				fd.append( 'answers', JSON.stringify( { [id]: answerValue( answer ) } ) );
				const verdict = manual ? { verdict: 'pending', score: 0, maxScore: Number( card.dataset.maxScore ) } : ( await playerPost( fd ) ).per_task[id];
				next = { ...previewPracticeProgress( { ...data.per_task, [id]: verdict } ), task_results: { ...data.task_results, [id]: { answer: answerValue( answer ) } } };
			} else {
				const fd = requestForm( vars.actions.submitPracticeTask );
				fd.append( 'task_id', id );
				fd.append( 'answer', answer );
				fd.append( 'manual', manual ? '1' : '0' );
				const file = widget.selectedFile?.();
				if ( file ) fd.append( `answer_file_${ id }`, file );
				next = await playerPost( fd );
			}
			container.inert = false;
			applyState( next, id );
		} catch ( error ) {
			toast( error instanceof PlayerRequestError ? error.toUserText() : 'Не удалось отправить ответ. Повторите попытку.', 'error' );
		} finally {
			busy = false;
			container.inert = false;
			cards.forEach( renderCard );
		}
	}

	for ( const card of cards ) card.querySelector( '[data-practice-submit]' ).addEventListener( 'click', () => submit( card ) );
	retry.addEventListener( 'click', prepare );
	prepare();
}
