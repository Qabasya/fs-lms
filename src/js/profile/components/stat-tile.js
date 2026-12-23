import { escapeHtml as esc } from '../../common/utils.js';
import { renderToggle } from '../../common/components/toggle.js';
import { icoCalendar, icoBook, icoCheck, icoAlert, icoStar } from '../../common/icons.js';

const icons = { book: icoBook, cal: icoCalendar, check: icoCheck, alert: icoAlert, star: icoStar };
const tones = ['primary', 'info', 'success', 'warning', 'danger', 'violet'];

/** Text is escaped here. The before/after slots accept trusted component markup only. */
export function renderStatTile({ label, value, note, tone = 'primary', icon, href = '', urgent = false,
    className = '', tileId, controlId, toggle, before = '', after = '' }) {
    const tag = href && !toggle ? 'a' : 'div';
    const classes = ['prof-stat-tile', className, tag === 'a' && 'is-link', urgent && 'is-urgent',
        toggle && 'prof-stat-tile--toggle'].filter(Boolean).join(' ');
    const data = (tileId !== undefined ? ` data-tile-id="${esc(tileId)}"` : '')
        + (controlId !== undefined ? ` data-control-id="${esc(controlId)}"` : '');
    const ico = icons[icon] ? `<span class="st-ico st-ico--${tones.includes(tone) ? tone : 'primary'}">${icons[icon](16)}</span>` : '';
    return `<${tag} class="${esc(classes)}"${tag === 'a' ? ` href="${esc(href)}"` : ''}${data}>${before}
        <div class="st-top">${ico}${esc(label)}${toggle ? renderToggle(toggle) : ''}</div>
        ${value !== undefined ? `<div class="st-val">${esc(value)}</div>` : ''}
        ${note !== undefined ? `<div class="st-delta">${esc(note)}</div>` : ''}${after}
    </${tag}>`;
}
