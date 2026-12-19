import { escapeHtml } from '../utils.js';

// Keep in parity with the PHP badge renderer and the common SCSS variants.
export const BADGE_COLORS = Object.freeze(['green', 'blue', 'gray', 'yellow', 'red', 'purple']);

export function badgeColor(color) {
    return BADGE_COLORS.includes(color) ? color : 'gray';
}

/** Text is unescaped input; callers must not escape it a second time. */
export function renderBadge(text, color = 'gray', className = '') {
    const classes = ['fs-badge', `is-${badgeColor(color)}`, className].filter(Boolean).join(' ');
    return `<span class="${escapeHtml(classes)}">${escapeHtml(text)}</span>`;
}

export const BadgeComponent = {
    init() {},
    update($el, text, color) {
        $el.text(text)
            .removeClass(BADGE_COLORS.map(value => `is-${value}`).join(' '))
            .addClass(`is-${badgeColor(color)}`);
    },
};
