import { esc } from '../utils.js';

/** The body and optional actions are trusted markup supplied by settings screens. */
export function settingsCard(title, body, actions = '') {
    return `<section class="prof-card">
        ${title ? `<div class="prof-card-head"><h2>${esc(title)}</h2>${actions}</div>` : ''}
        <div class="prof-card-body">${body}</div>
    </section>`;
}

function storageKey(url) {
    // Keep the existing directory preferences when extending the accordion to other cards.
    return `fsManageDirectories:v1:${url.pathname}:${window.fsProfile?.user?.id || 0}`;
}

function savedCards(url) {
    if (!url) return new Set();
    try {
        const values = JSON.parse(localStorage.getItem(storageKey(url)) || '[]');
        return new Set(Array.isArray(values) ? values.filter(value => typeof value === 'string') : []);
    } catch { return new Set(); }
}

function attributeHtml(attrs) {
    return Object.entries(attrs).filter(([name]) => name === 'id' || name === 'hidden' || /^data-[a-z0-9-]+$/.test(name))
        .map(([name, value]) => ` ${name}="${esc(value)}"`).join('');
}

/** Same header/body and +/- for every expandable settings section. */
export function settingsAccordion(key, title, body, actions = '', { url, expanded = true, remember = true, attrs = {}, bodyAttrs = {}, form = false } = {}) {
    const open = expanded && (!remember || !savedCards(url).has(key));
    const id = 'fs-settings-card-' + key;
    const tag = form ? 'form' : 'section';
    return `<${tag} class="prof-card" data-settings-card="${esc(key)}"${remember ? '' : ' data-settings-card-temporary'}${attributeHtml(attrs)}>
        <div class="prof-card-head"><h2><button type="button" class="fs-settings-card-toggle" data-settings-card-toggle aria-expanded="${open}" aria-controls="${esc(id)}">${esc(title)}</button></h2>${actions}${remember ? `<button type="button" class="fs-settings-card-move" data-settings-card-move aria-label="Переместить: ${esc(title)}" title="Перетащите или используйте стрелки вверх и вниз"></button>` : ''}</div>
        <div class="prof-card-body" id="${esc(id)}" data-settings-card-body${open ? '' : ' hidden'}${attributeHtml(bodyAttrs)}>${body}</div>
    </${tag}>`;
}

export function setSettingsCardExpanded(card, expanded) {
    if (!card) return;
    const trigger = card.querySelector(':scope > .prof-card-head [data-settings-card-toggle]');
    const body = card.querySelector(':scope > [data-settings-card-body]');
    if (!trigger || !body) return;
    if (!expanded && body.contains(document.activeElement)) trigger.focus({ preventScroll: true });
    body.hidden = !expanded;
    trigger.setAttribute('aria-expanded', String(expanded));
}

/** Delegate once for the whole Manage panel, including cards inserted after AJAX. */
export function initSettingsAccordions(root, url) {
    const click = event => {
        let trigger = event.target.closest('[data-settings-card-toggle]');
        if (!trigger) {
            const head = event.target.closest('.prof-card-head');
            if (!head) return;
            const interactive = event.target.closest('button, a, input, select, textarea, label, [role="button"], [contenteditable], [tabindex]');
            if (interactive && head.contains(interactive)) return;
            trigger = head.querySelector(':scope > h2 [data-settings-card-toggle]');
        }
        if (!trigger || !root.contains(trigger)) return;
        const card = trigger.closest('[data-settings-card]');
        const expanded = trigger.getAttribute('aria-expanded') !== 'true';
        setSettingsCardExpanded(card, expanded);
        if (card.hasAttribute('data-settings-card-temporary')) return;
        const collapsed = savedCards(url);
        if (expanded) collapsed.delete(card.dataset.settingsCard);
        else collapsed.add(card.dataset.settingsCard);
        try { localStorage.setItem(storageKey(url), JSON.stringify([...collapsed])); } catch { /* private mode */ }
    };
    // A collapsed form stays mounted and participates in constraint validation.
    const invalid = event => {
        let card = event.target.closest('[data-settings-card]');
        while (card) {
            setSettingsCardExpanded(card, true);
            card = card.parentElement?.closest('[data-settings-card]');
        }
    };
    root.addEventListener('click', click);
    root.addEventListener('invalid', invalid, true);
    return () => {
        root.removeEventListener('click', click);
        root.removeEventListener('invalid', invalid, true);
    };
}
