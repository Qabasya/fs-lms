import { escapeHtml } from '../utils.js';
import { icoChevronDown, icoActionView, icoActionEdit, icoActionDelete, icoActionEnroll, icoActionExpel, icoActionTransfer, icoActionMore } from '../icons.js';

let nextMenu = 0;

const rowIcons = new Map([
    ['view', icoActionView], ['edit', icoActionEdit], ['enroll', icoActionEnroll],
    ['transfer', icoActionTransfer], ['expel', icoActionExpel], ['delete', icoActionDelete],
]);

function renderCommand({ label, href, icon, ...attributes }, iconOnly = false) {
    const glyph = iconOnly && rowIcons.get(icon);
    if (glyph) {
        attributes.class = [...new Set([...(attributes.class || '').split(/\s+/), 'fs-row-actions__icon', ['delete', 'expel'].includes(icon) && 'fs-text-danger'].filter(Boolean))].join(' ');
        // Our delegated Tooltip handles hover and keyboard focus.
        delete attributes.title;
        attributes['aria-label'] = label;
        attributes['data-tooltip'] = label;
        attributes['data-tooltip-placement'] = 'anchor';
    }
    const attrs = Object.entries(attributes)
        .filter(([key]) => ['class', 'title', 'target', 'aria-label'].includes(key) || /^data-[a-z0-9-]+$/.test(key))
        .map(([key, value]) => ` ${key}="${escapeHtml(value)}"`).join('');
    const content = glyph ? glyph(19) : escapeHtml(label);
    if (href !== undefined && href !== null) {
        // Navigation only. Reject executable URLs even when the caller uses server data.
        const url = String(href).trim().replace(/[\u0000-\u001f]/g, '').replace(/ /g, '%20');
        const scheme = url.match(/^([a-z][a-z0-9+.-]*):/i)?.[1];
        const safe = !scheme || ['http', 'https', 'mailto', 'tel'].includes(scheme.toLowerCase());
        return `<a href="${escapeHtml(safe ? url : '')}"${attrs}>${content}</a>`;
    }
    return `<button type="button"${attrs}>${content}</button>`;
}

/** Explicit icon variant for table actions; split remains the default for other consumers. */
export function renderRowActions(commands, { moreLabel = 'Дополнительные действия', moreData = {}, variant = 'split' } = {}) {
    const available = commands.filter(Boolean);
    if (!available.length) return '';
    const icons = variant === 'icons';
    const isDanger = command => ['delete', 'expel'].includes(command.icon);
    // Keep at most one primary and one destructive icon; everything else belongs in the menu.
    const primary = icons ? available.findIndex(command => rowIcons.has(command.icon) && !isDanger(command)) : 0;
    const danger = icons ? available.findIndex(isDanger) : -1;
    const direct = primary >= 0 ? [available[primary]] : [];
    const destructive = danger >= 0 ? [available[danger]] : [];
    const secondary = icons ? available.filter((command, index) => index !== primary && index !== danger) : available.slice(1);
    const before = direct.map(command => renderCommand(command, icons)).join('');
    const after = destructive.map(command => renderCommand(command, true)).join('');
    let more = '';
    if (secondary.length) {
        const id = `fs-row-menu-js-${++nextMenu}`;
        const moreAttrs = Object.entries(moreData)
            .filter(([key]) => /^data-[a-z0-9-]+$/.test(key) && !['data-tooltip', 'data-tooltip-placement'].includes(key))
            .map(([key, value]) => ` ${key}="${escapeHtml(value)}"`).join('');
        const tip = icons ? ` data-tooltip="${escapeHtml(moreLabel)}" data-tooltip-placement="anchor"` : '';
        more = `<button type="button" class="fs-row-actions__more" popovertarget="${id}" aria-label="${escapeHtml(moreLabel)}"${tip}${moreAttrs}>${icons ? icoActionMore(19) : icoChevronDown(16)}</button><div id="${id}" class="fs-row-menu" popover>${secondary.map(command => renderCommand(command)).join('')}</div>`;
    }
    return `<div class="fs-row-actions${icons ? ' fs-row-actions--icons' : ''}">${before}${more}${after}</div>`;
}

/** A command in a closing menu must anchor its next overlay to the visible trigger. */
export function rowActionAnchor(command) {
    return command.closest('.fs-row-menu')?.previousElementSibling || command;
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

let rowActionsController;

export const RowActions = {
    init() {
        if (rowActionsController) return;
        rowActionsController = new AbortController();
        const { signal } = rowActionsController;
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
        }, { signal } );
        // Capture also covers menus inserted by AJAX and closes the menu before a modal opens.
        document.addEventListener( 'beforetoggle', ( event ) => {
            if ( ! event.target.matches( '.fs-row-menu' ) ) return;
            if ( event.newState === 'open' ) {
                active = event.target;
                requestAnimationFrame( place );
            } else if ( active === event.target ) {
                active = null;
            }
        }, { capture: true, signal } );
        document.addEventListener( 'click', ( event ) => {
            event.target.closest( '.fs-row-menu button:not([data-keep-open]), .fs-row-menu a' )?.closest( '.fs-row-menu' ).hidePopover();
        }, { capture: true, signal } );
        window.addEventListener( 'scroll', ( event ) => {
            if ( event.target !== active ) place();
        }, { capture: true, signal } );
        window.addEventListener( 'resize', place, { signal } );
        viewport?.addEventListener( 'resize', place, { signal } );
        viewport?.addEventListener( 'scroll', place, { signal } );
    },
    destroy() {
        rowActionsController?.abort();
        rowActionsController = undefined;
    },
};
