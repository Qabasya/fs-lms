/**
 * Минимальная заглушка DOM для тестов виджетов без jsdom: элементы с className/classList, dataset,
 * атрибутами, детьми и обработчиками событий (`emit`).
 */
export class FakeElement {
	constructor( tag = 'div' ) {
		this.tagName    = tag.toUpperCase();
		this.className  = '';
		this.dataset    = {};
		this.attributes = {};
		this.children   = [];
		this.listeners  = {};
		this.parent     = null;
		this.disabled   = false;
		this.draggable  = false;
		this.hidden     = false;
		this.type       = '';
		this.value      = '';
		this.checked    = false;
		this.style      = {};
		this._text      = '';
		this._html      = null;
		const element   = this;
		this.classList  = {
			contains: ( name ) => element.className.split( /\s+/ ).includes( name ),
			add:      ( name ) => { if ( ! element.classList.contains( name ) ) { element.className = `${ element.className } ${ name }`.trim(); } },
			remove:   ( ...names ) => { element.className = element.className.split( /\s+/ ).filter( c => c && ! names.includes( c ) ).join( ' ' ); },
			toggle:   ( name, on ) => ( on ?? ! element.classList.contains( name ) ) ? element.classList.add( name ) : element.classList.remove( name ),
		};
	}

	get textContent() {
		return this.children.length ? this.children.map( ( c ) => c.textContent ).join( '' ) : this._text;
	}

	set textContent( value ) {
		this.children = [];
		this._text    = String( value );
		this._html    = null;
	}

	/** HTML-разметка: сохраняется как есть, `textContent` — та же строка без тегов и с раскрытыми сущностями. */
	get innerHTML() {
		return this._html ?? this.textContent;
	}

	set innerHTML( value ) {
		this.children = [];
		this._html    = String( value );
		this._text    = this._html.replace( /<[^>]*>/g, '' ).replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' ).replace( /&amp;/g, '&' );
	}

	appendChild( child ) {
		if ( child.parent ) child.remove();
		child.parent = this;
		this.children.push( child );
		return child;
	}

	before( node ) {
		if ( ! this.parent ) return;
		if ( node.parent ) node.remove();
		node.parent = this.parent;
		this.parent.children.splice( this.parent.children.indexOf( this ), 0, node );
	}

	replaceChildren( ...nodes ) {
		this.children = [];
		this._text    = '';
		nodes.forEach( ( node ) => this.appendChild( node ) );
	}

	setAttribute( name, value ) {
		this.attributes[ name ] = String( value );
	}

	removeAttribute( name ) {
		delete this.attributes[ name ];
		if ( name === 'data-done' ) delete this.dataset.done;
	}

	remove() {
		if ( ! this.parent ) return;
		this.parent.children = this.parent.children.filter( child => child !== this );
		this.parent = null;
	}

	matches( selector ) {
		if ( selector.startsWith( '.' ) ) return this.classList.contains( selector.slice( 1 ) );
		if ( selector === '[data-task-id]' ) return this.dataset.taskId !== undefined;
		if ( selector === 'input:checked' ) return this.tagName === 'INPUT' && this.checked;
		return this.tagName.toLowerCase() === selector.toLowerCase();
	}

	closest( selector ) {
		return this.matches( selector ) ? this : this.parent?.closest( selector ) ?? null;
	}

	querySelectorAll( selector ) {
		return this.children.flatMap( c => [ ...( c.matches( selector ) ? [ c ] : [] ), ...c.querySelectorAll( selector ) ] );
	}

	querySelector( selector ) {
		return this.querySelectorAll( selector )[0] ?? null;
	}

	get options() {
		return this.children.filter( child => child.tagName === 'OPTION' );
	}

	addEventListener( name, listener ) {
		( this.listeners[ name ] ??= [] ).push( listener );
	}

	/** Вызывает обработчики события; `event` дополняется заглушками preventDefault/dataTransfer. */
	emit( name, event = {} ) {
		const e = { target: this, preventDefault() {}, dataTransfer: { setData() {}, effectAllowed: '' }, ...event };
		( this.listeners[ name ] ?? [] ).forEach( ( listener ) => listener( e ) );
	}

	/** Все потомки (в глубину), подходящие под класс. */
	byClass( name ) {
		return this.children.flatMap( ( c ) => [ ...( c.classList.contains( name ) ? [ c ] : [] ), ...c.byClass( name ) ] );
	}
}

export function installFakeDocument() {
	globalThis.window   = globalThis.window ?? {};
	globalThis.document = { createElement: ( tag ) => new FakeElement( tag ) };
}
