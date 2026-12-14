/** Explicit hybrid-exam saves; only confirmed values count towards progress. */
export function bindHybridAnswers( form, save, updateProgress ) {
	const rows = Array.from( form.querySelectorAll( '[data-hybrid-save]' ) ).map( ( button ) => {
		const card = button.closest( '[data-task-id]' );
		const input = card.querySelector( '.fs-attempt-answer' );
		const chip = card.querySelector( '[data-hybrid-chip]' );
		const status = card.querySelector( '.fs-save-status' );
		return { button, card, input, chip, status, saved: input.value.trim(), editing: ! input.readOnly, pending: false };
	} );
	let submitting = false;
	const dirty = ( row ) => row.input.value.trim() !== row.saved;
	const answerCount = () => rows.filter( ( row ) => row.saved.trim() !== '' ).length;
	const progress = () => updateProgress( answerCount(), rows.length );
	function render( row ) {
		const { button, input, chip, saved, editing, pending } = row;
		input.readOnly = ! editing || pending || submitting;
		button.disabled = pending || submitting || ( editing && ! dirty( row ) && saved === '' );
		button.classList.toggle( 'b-pri', editing );
		button.classList.toggle( 'b-dis', button.disabled );
		button.textContent = editing ? 'Сохранить ответ' : 'Изменить ответ';
		const answered = saved.trim() !== '';
		chip.classList.toggle( 'stc-saved', answered );
		chip.classList.toggle( 'stc-none', ! answered );
		chip.textContent = editing && dirty( row ) ? 'Не сохранён' : ( answered ? 'Ответ сохранён' : 'Нет ответа' );
	}
	async function activate( row ) {
		if ( row.pending || submitting ) { return; }
		if ( ! row.editing ) {
			row.editing = true;
			row.status.textContent = '';
			render( row );
			row.input.focus();
			return;
		}
		if ( ! dirty( row ) ) {
			row.editing = row.saved === '';
			render( row );
			return;
		}
		const value = row.input.value.trim();
		row.pending = true;
		row.status.textContent = '';
		render( row );
		try {
			if ( await save( row.card.dataset.taskId, value, row.status ) ) {
				row.saved = value;
				row.input.value = value;
				row.editing = value.trim() === '';
				row.status.textContent = '';
				progress();
			}
		} finally {
			row.pending = false;
			render( row );
		}
	}
	for ( const row of rows ) {
		row.input.addEventListener( 'input', () => render( row ) );
		row.input.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Enter' ) { event.preventDefault(); }
		} );
		row.button.addEventListener( 'click', () => activate( row ) );
		render( row );
	}
	progress();
	return {
		counts: () => ( { answered: answerCount(), total: rows.length } ),
		canSubmit: () => rows.every( ( row ) => ! row.pending && ! dirty( row ) ),
		setSubmitting: ( value ) => { submitting = value; rows.forEach( render ); },
	};
}
