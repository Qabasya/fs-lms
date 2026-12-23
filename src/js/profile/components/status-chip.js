import { esc } from '../utils.js';

export function statusChip(label, tone = 'none') {
    const variant = ['ok', 'no', 'saved', 'wait', 'none'].includes(tone) ? tone : 'none';
    return `<span class="stc stc-${variant}">${esc(label)}</span>`;
}

export function configuredChip(configured) {
    return statusChip(configured ? 'Задан' : 'Не задан', configured ? 'ok' : 'no');
}
