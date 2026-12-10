/**
 * Когда у работы показывается «Исправить и сдать заново»: пока есть что исправлять, остались попытки.
 * Нерешённое задание — то, на которое дан неверный ответ или ответа нет; верное и ждущее ручной проверки не считаются.
 */

/**
 * @param {Object<string, {verdict?: string}>} verdicts Вердикты по ID задания
 * @param {string[]}                           taskIds  ID заданий работы
 */
export function hasUnsolved( verdicts, taskIds ) {
	return taskIds.some( ( id ) => {
		const verdict = verdicts?.[ id ]?.verdict;
		return 'correct' !== verdict && 'pending' !== verdict;
	} );
}

/**
 * @param {{left: number, allLocked: boolean, verdicts: Object, taskIds: string[]}} state
 *        left — осталось попыток (Infinity — без лимита); allLocked — все задания уже засчитаны
 */
export function retryAvailable( { left, allLocked, verdicts, taskIds } ) {
	return left > 0 && ! allLocked && hasUnsolved( verdicts, taskIds );
}

export function workEntryMode( { resume, submission, left, allLocked, taskIds } ) {
	if ( ! submission ) return 'solve';
	return resume && retryAvailable( { left, allLocked, verdicts: submission.verdicts, taskIds } )
		? 'resume'
		: 'results';
}

export function restoreWorkAnswer( { locked, check, draft, submitted, survey = false } ) {
	if ( locked ) return submitted;
	if ( survey ) return draft;
	if ( check && 'correct' === check.status ) {
		const checked = check.answer;
		const text = 'string' === typeof checked ? checked : checked?.text;
		if ( draft && 'object' === typeof draft && 'string' === typeof draft.code && draft.text === text ) {
			return { text, code: draft.code };
		}
		return checked;
	}
	return draft !== undefined ? draft : ( check ? check.answer : submitted );
}


/** Separate rounds and users so a stale tab cannot restore or overwrite the current draft. */
export function surveyRoundKey( { owner, groupLessonId, workId, attemptsUsed, submittedAt } ) {
	return [ 'fsSurveyRound', owner, groupLessonId, workId, attemptsUsed, submittedAt ?? '' ]
		.map( value => encodeURIComponent( String( value ?? '' ) ) ).join( ':' );
}

export function readSurveyRound( stored ) {
	const object = value => value && typeof value === 'object' && ! Array.isArray( value );
	return {
		active: stored?.active === true,
		answers: object( stored?.answers ) ? stored.answers : {},
		layouts: object( stored?.layouts ) ? stored.layouts : {},
	};
}
