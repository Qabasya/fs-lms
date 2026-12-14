/** Confirmation shared by computer and hybrid exam stations. */
export function confirmExamFinish( answered, total, { kege = false, onlineOnly = false } = {} ) {
	return new Promise( ( resolve ) => {
		const previous = document.activeElement;
		const overlay = document.createElement( 'div' );
		overlay.className = kege ? 'kege-ovl' : 'fs-exam-finish-overlay';
		const card = document.createElement( 'div' );
		card.className = kege ? 'kege-mcard' : 'fs-exam-finish-card';
		card.setAttribute( 'role', 'dialog' );
		card.setAttribute( 'aria-modal', 'true' );
		card.setAttribute( 'aria-label', 'Завершить экзамен досрочно?' );
		const title = document.createElement( 'h4' );
		title.textContent = 'Завершить экзамен досрочно?';
		const message = document.createElement( 'p' );
		message.textContent = `${ onlineOnly ? 'Сохранено ответов на сайте' : 'Дано ответов' }: ${ answered } из ${ total }. После завершения изменить ответы будет невозможно.`;
		const row = document.createElement( 'div' );
		row.className = kege ? 'kege-m-row' : 'fs-exam-finish-actions';
		const cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = kege ? 'kege-m-ghost' : 'fs-btn';
		cancel.textContent = 'Отмена';
		const ok = document.createElement( 'button' );
		ok.type = 'button';
		ok.className = kege ? 'kege-btn kege-btn--red' : 'fs-btn fs-btn--danger';
		ok.textContent = 'Завершить экзамен';
		let closed = false;
		const close = ( confirmed ) => {
			if ( closed ) { return; }
			closed = true;
			overlay.remove();
			previous?.focus();
			resolve( confirmed );
		};
		cancel.addEventListener( 'click', () => close( false ) );
		ok.addEventListener( 'click', () => close( true ) );
		overlay.addEventListener( 'click', event => { if ( event.target === overlay ) { close( false ); } } );
		overlay.addEventListener( 'keydown', event => {
			if ( event.key === 'Escape' ) { event.preventDefault(); close( false ); }
			if ( event.key === 'Tab' && ( ( event.shiftKey && document.activeElement === cancel ) || ( ! event.shiftKey && document.activeElement === ok ) ) ) {
				event.preventDefault();
				( event.shiftKey ? ok : cancel ).focus();
			}
		} );
		row.append( cancel, ok );
		card.append( title, message, row );
		overlay.appendChild( card );
		document.body.appendChild( overlay );
		cancel.focus();
	} );
}
