import { escapeHtml } from '../utils.js';

/** Navigation tabs with real links; activation is owned by the consuming router. */
export function tabsHtml({ label, items, active, panelId, idPrefix }) {
    return `<nav class="fs-tabs" role="tablist" aria-label="${escapeHtml(label)}">${items.map(item => {
        const selected = item.key === active;
        return `<a class="fs-tab" role="tab" id="${escapeHtml(idPrefix + item.key)}" href="${escapeHtml(String(item.href))}" aria-controls="${escapeHtml(panelId)}" aria-selected="${selected}" tabindex="${selected ? 0 : -1}"${Object.entries(item.data || {}).filter(([key]) => /^[a-z0-9-]+$/.test(key)).map(([key, value]) => ` data-${escapeHtml(key)}="${escapeHtml(value)}"`).join('')}>${escapeHtml(item.label)}</a>`;
    }).join('')}</nav>`;
}

/** Manual activation: arrows move focus, Enter activates the native link, Space also activates. */
export function initTabs(root) {
    const keydown = event => {
        const target = event.target.closest('[role="tab"]');
        if (!target || !root.contains(target)) return;
        const tabs = [...root.querySelectorAll('[role="tab"]')];
        const index = tabs.indexOf(target);
        let next;
        switch (event.key) {
        case 'ArrowLeft': next = (index + tabs.length - 1) % tabs.length; break;
        case 'ArrowRight': next = (index + 1) % tabs.length; break;
        case 'Home': next = 0; break;
        case 'End': next = tabs.length - 1; break;
        case ' ': event.preventDefault(); target.click(); return;
        default: return;
        }
        event.preventDefault();
        tabs.forEach((tab, i) => { tab.tabIndex = i === next ? 0 : -1; });
        tabs[next].focus();
    };
    root.addEventListener('keydown', keydown);
    return () => root.removeEventListener('keydown', keydown);
}
