import '../../_types.js';
import { AlertModal } from '../../modals/alert-modal.js';
import { showNotice } from '../../modules/utils.js';

const $ = jQuery;

function bindSubjectColors() {
	const menu = document.getElementById( 'fs-color-menu' );
	if ( ! menu ) return;
	const names = JSON.parse( menu.dataset.families );
	let trigger;

	function describe( button, value, label ) {
		button.textContent = label;
		if ( value ) {
			const square = document.createElement( 'span' );
			square.className = 'fs-color-square fs-color-' + value;
			button.prepend( square );
		}
	}

	function update( row ) {
		const value = row.dataset.color;
		const [ family, shade ] = value.split( '-' );
		describe( row.querySelector( '.fs-color-trigger' ), value, value ? names[ family ] + ' ' + shade : 'По умолчанию' );
		row.querySelector( '.fs-color-reset' ).hidden = ! value;
	}

	function save( row, value ) {
		const controls = $( row ).find( 'button' ).prop( 'disabled', true );
		$.post( fs_lms_vars.ajaxurl, {
			action: fs_lms_vars.ajax_actions.saveSubjectColor,
			security: fs_lms_vars.nonces.avatar,
			key: row.dataset.key,
			color: value,
		} ).done( ( res ) => {
			if ( ! res.success ) {
				showNotice( res.data || 'Не удалось сохранить цвет.', 'error' );
				return;
			}
			row.dataset.color = res.data.color || '';
			update( row );
		} ).fail( () => showNotice( 'Не удалось сохранить цвет.', 'error' ) )
			.always( () => {
				controls.prop( 'disabled', false );
				if ( document.activeElement === document.body ) row.querySelector( '.fs-color-trigger' ).focus();
			} );
	}

	function render( family = '' ) {
		const row = trigger.closest( '.fs-subject-color' );
		const [ current, shade ] = row.dataset.color.split( '-' );
		menu.replaceChildren();
		function option( label, value, active, onClick ) {
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.dataset.keepOpen = '';
			describe( button, value, label );
			if ( active ) button.setAttribute( 'aria-current', 'true' );
			button.addEventListener( 'click', onClick );
			menu.append( button );
		}
		if ( family ) {
			option( '‹ ' + names[ family ], '', false, () => render() );
			for ( let i = 0; i < 10; i++ ) {
				const value = family + '-' + i;
				option( String( i ), value, current === family ? Number( shade ) === i : i === 6, () => {
					menu.hidePopover();
					save( row, value );
				} );
			}
		} else {
			Object.entries( names ).forEach( ( [ key, name ] ) => {
				option( name + ' ›', key + '-6', current === key, () => render( key ) );
			} );
		}
		if ( ! menu.matches( ':popover-open' ) ) menu.showPopover();
		menu.dispatchEvent( new Event( 'fs-menu-resize', { bubbles: true } ) );
		( menu.querySelector( '[aria-current]' ) || menu.firstElementChild ).focus( { preventScroll: true } );
		menu.scrollTop = Math.max( 0, document.activeElement.offsetTop - menu.clientHeight / 2 );
	}

	document.querySelectorAll( '.fs-subject-color' ).forEach( ( row ) => {
		update( row );
		row.querySelector( '.fs-color-trigger' ).addEventListener( 'click', ( event ) => {
			if ( menu.matches( ':popover-open' ) ) menu.hidePopover();
			trigger = event.currentTarget;
			trigger.after( menu );
			trigger.setAttribute( 'aria-expanded', 'true' );
			render();
		} );
		row.querySelector( '.fs-color-reset' ).addEventListener( 'click', () => save( row, 'default' ) );
	} );
	menu.addEventListener( 'beforetoggle', ( event ) => {
		if ( event.newState === 'closed' ) {
			trigger.setAttribute( 'aria-expanded', 'false' );
			if ( menu.contains( document.activeElement ) ) trigger.focus( { preventScroll: true } );
		}
	} );
	menu.addEventListener( 'keydown', ( event ) => {
		if ( ! [ 'ArrowDown', 'ArrowUp' ].includes( event.key ) ) return;
		event.preventDefault();
		const next = event.key === 'ArrowDown' ? event.target.nextElementSibling : event.target.previousElementSibling;
		next?.focus();
	} );
}

/**
 * Вкладка «Настройки → Аватары»: выбор картинки из медиатеки для предмета, группы, кабинета.
 * Сохраняется сразу по выбору (одна сущность = один запрос), отдельной кнопки «Сохранить» нет.
 */
export const AvatarSettings = {

	init() {
		if ( ! $( '#tab-avatars' ).length ) {
			return;
		}
		this.bindEvents();
		bindSubjectColors();
	},

	bindEvents() {
		$( document ).on( 'click', '.js-avatar-pick', ( e ) => this.pick( $( e.currentTarget ).closest( '.js-avatar-row' ) ) );
		$( document ).on( 'click', '.js-avatar-clear', ( e ) => this.save( $( e.currentTarget ).closest( '.js-avatar-row' ), 0 ) );
	},

	/** Открывает медиатеку; выбранная картинка уходит на сервер. */
	pick( $row ) {
		if ( ! window.wp || ! wp.media ) {
			AlertModal.show( { title: 'Ошибка', message: 'Медиатека недоступна на этой странице.' } );
			return;
		}

		const frame = wp.media( {
			title:    'Аватар',
			button:   { text: 'Выбрать' },
			library:  { type: 'image' },
			multiple: false,
		} );

		frame.on( 'select', () => {
			const att = frame.state().get( 'selection' ).first().toJSON();
			this.save( $row, att.id );
		} );

		frame.open();
	},

	save( $row, attachmentId ) {
		const $status = $row.find( '.js-avatar-status' );
		$status.text( '' ).removeClass( 'fs-config-status--ok fs-config-status--err' );
		$row.find( 'button' ).prop( 'disabled', true );

		$.post( fs_lms_vars.ajaxurl, {
			action:        fs_lms_vars.ajax_actions.saveAvatar,
			security:      fs_lms_vars.nonces.avatar,
			entity:        $row.data( 'entity' ),
			key:           $row.data( 'key' ),
			attachment_id: attachmentId,
		} )
			.done( ( res ) => {
				if ( ! res.success ) {
					$status.text( res.data || 'Ошибка.' ).addClass( 'fs-config-status--err' );
					return;
				}
				const url = res.data.url || '';
				$row.find( '.js-avatar-preview' ).attr( 'src', url ).prop( 'hidden', '' === url );
				$row.find( '.js-avatar-clear' ).prop( 'hidden', '' === url );
				$status.text( 'Сохранено.' ).addClass( 'fs-config-status--ok' );
			} )
			.fail( () => {
				$status.text( 'Ошибка сети.' ).addClass( 'fs-config-status--err' );
			} )
			.always( () => {
				$row.find( 'button' ).prop( 'disabled', false );
			} );
	},
};
