import { escapeHtml } from '../../common/utils.js';

let nextMenu = 0;

/** Dynamic table rows use the same command attributes and markup as render_fs_row_actions(). */
export function renderRowActions( commands ) {
    const buttons = commands.filter( Boolean ).map( ( { label, ...attributes } ) => {
        const attrs = Object.entries( attributes )
            .filter( ( [ key ] ) => key === 'class' || /^data-[a-z0-9-]+$/.test( key ) )
            .map( ( [ key, value ] ) => `${ key }="${ escapeHtml( value ) }"` ).join( ' ' );
        return `<button type="button" ${ attrs }>${ escapeHtml( label ) }</button>`;
    } );
    const primary = buttons.shift();
    if ( ! primary ) return '';
    const id = `fs-row-menu-js-${ ++nextMenu }`;
    const more = buttons.length ? `<button type="button" class="fs-row-actions__more" popovertarget="${ id }" aria-label="Дополнительные действия">…</button><div id="${ id }" class="fs-row-menu" popover>${ buttons.join( '' ) }</div>` : '';
    return `<div class="fs-row-actions">${ primary }${ more }</div>`;
}

export function menuPlacement( rect, height, width, viewport ) {
    const gap = 4;
    const bottom = viewport.top + viewport.height;
    const below = bottom - rect.bottom - gap;
    const above = rect.top - viewport.top - gap;
    const upwards = height > below && ( height <= above || above >= below );
    const maxHeight = Math.max( 0, upwards ? above : below );
    return {
        top: upwards ? rect.top - gap - Math.min( height, maxHeight ) : rect.bottom + gap,
        left: Math.max( viewport.left, Math.min( rect.right, viewport.left + viewport.width ) - width ),
        maxHeight,
    };
}

export const RowActions = {
    init() {
        let active;
        const viewport = window.visualViewport;
        function place() {
            if ( ! active?.matches( ':popover-open' ) ) return;
            const bounds = {
                top: viewport?.offsetTop ?? 0,
                left: viewport?.offsetLeft ?? 0,
                width: viewport?.width ?? document.documentElement.clientWidth,
                height: viewport?.height ?? document.documentElement.clientHeight,
            };
            const trigger = active.previousElementSibling;
            const rect = trigger.getBoundingClientRect();
            if ( rect.bottom < bounds.top || rect.top > bounds.top + bounds.height ||
                rect.right < bounds.left || rect.left > bounds.left + bounds.width ) {
                active.hidePopover();
                return;
            }
            active.style.maxWidth = bounds.width + 'px';
            active.style.maxHeight = 'none';
            const { top, left, maxHeight } = menuPlacement( rect, active.offsetHeight, active.offsetWidth, bounds );
            Object.assign( active.style, { top: top + 'px', left: left + 'px', maxHeight: maxHeight + 'px' } );
        }
        document.addEventListener( 'fs-menu-resize', ( event ) => {
            if ( event.target === active ) place();
        } );
        // Capture also covers menus inserted by AJAX and closes the menu before a modal opens.
        document.addEventListener( 'beforetoggle', ( event ) => {
            if ( ! event.target.matches( '.fs-row-menu' ) ) return;
            if ( event.newState === 'open' ) {
                active = event.target;
                requestAnimationFrame( place );
            } else if ( active === event.target ) {
                active = null;
            }
        }, true );
        document.addEventListener( 'click', ( event ) => {
            event.target.closest( '.fs-row-menu button:not([data-keep-open]), .fs-row-menu a' )?.closest( '.fs-row-menu' ).hidePopover();
        }, true );
        window.addEventListener( 'scroll', ( event ) => {
            if ( event.target !== active ) place();
        }, true );
        window.addEventListener( 'resize', place );
        viewport?.addEventListener( 'resize', place );
        viewport?.addEventListener( 'scroll', place );
    },
};
