import { copyToClipboard } from '../utils.js';
import { icoCheck, icoCopy } from '../icons.js';

const $ = jQuery;

const BTN_HTML =
    '<button type="button" class="fs-copy-field__btn" aria-label="Копировать">' +
        '<span class="fs-copy-field__label">Скопировано</span>' +
        '<span class="dashicons dashicons-clipboard fs-copy-field__icon"></span>' +
    '</button>';

export const CopyButton = {
    /**
     * Оборачивает все input.js-copy-target в .fs-copy-field и добавляет кнопку.
     * Безопасно вызывать повторно после динамической вставки контента.
     */
    inject(root = document) {
        $( root ).find( 'input.js-copy-target' ).each( ( _, el ) => {
            if ( $( el ).closest( '.fs-copy-field' ).length ) return;
            $( el ).wrap( '<div class="fs-copy-field"></div>' );
            $( el ).after( BTN_HTML );
        } );
    },

    init(root = document, { svgIcons = false } = {}) {
        this.inject(root);
        const $root = $(root);
        if (svgIcons) $root.find('.fs-copy-field__icon').html(icoCopy(16));

        $root.off('click.fsCopyButton').on( 'click.fsCopyButton', '.fs-copy-field__btn', async ( e ) => {
            const $btn   = $( e.currentTarget );
            const $input = $btn.prev( 'input' );
            if ( ! $input.length ) return;
            if ($btn.closest('.fs-pfield--pii').length && !$btn.closest('.is-pii-revealed').length) return;

            const text = $input.val().trim();
            if ( ! text ) return;

            if ( await copyToClipboard( text ) ) {
                this._succeed( $btn, svgIcons );
            }
        } );
        return () => $root.off('click.fsCopyButton');
    },

    _succeed( $btn, svgIcons = false ) {
        if ( $btn.hasClass( 'is-copied' ) ) return;

        $btn.addClass( 'is-copied' )
            .find( '.fs-copy-field__icon' )
            .removeClass( 'dashicons-clipboard' )
            .addClass( 'dashicons-yes' );
        if (svgIcons) $btn.find('.fs-copy-field__icon').html(icoCheck(16));

        setTimeout( () => {
            $btn.removeClass( 'is-copied' )
                .find( '.fs-copy-field__icon' )
                .removeClass( 'dashicons-yes' )
                .addClass( 'dashicons-clipboard' );
            if (svgIcons) $btn.find('.fs-copy-field__icon').html(icoCopy(16));
        }, 2000 );
    },
};
