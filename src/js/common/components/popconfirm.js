import { menuPlacement } from './row-actions.js';
import { confirmDialog } from './confirm-dialog.js';

let active;
let activeAnchor;

export function hasOpenPopconfirm() {
    return Boolean(active);
}

export function closePopconfirmWithin(root) {
    if (activeAnchor && root.contains(activeAnchor)) active?.(false, true);
}

/** Shared anchored layer: supports a transient question or an existing form. */
export function openPopconfirmPanel(anchor, panel, {
    onClose = () => {}, canClose = () => true, focus = null, manual = false,
} = {}) {
    if (!anchor?.isConnected || typeof panel.showPopover !== 'function') return null;
    if (active && !active(false)) return null;
    panel.setAttribute('popover', manual ? 'manual' : 'auto');
    const controller = new AbortController();
    const { signal } = controller;
    const viewport = window.visualViewport;
    let done = false;
    const observer = new MutationObserver(() => { if (!anchor.isConnected) finish(false, true); });
    function finish(value = false, force = false) {
        if (done) return true;
        if (!force && !canClose()) return false;
        done = true;
        const restore = panel.contains(document.activeElement) || document.activeElement === document.body;
        controller.abort();
        observer.disconnect();
        if (panel.matches(':popover-open')) panel.hidePopover();
        panel.removeAttribute('popover');
        if (active === finish) { active = undefined; activeAnchor = undefined; }
        onClose(value);
        if (restore && anchor.isConnected && !anchor.disabled) anchor.focus({ preventScroll: true });
        return true;
    }
    active = finish;
    activeAnchor = anchor;
    function place() {
        if (!anchor.isConnected) { finish(false, true); return; }
        const bounds = {
            top: viewport?.offsetTop ?? 0, left: viewport?.offsetLeft ?? 0,
            width: viewport?.width ?? document.documentElement.clientWidth,
            height: viewport?.height ?? document.documentElement.clientHeight,
        };
        const rect = anchor.getBoundingClientRect();
        if (rect.bottom < bounds.top || rect.top > bounds.top + bounds.height ||
            rect.right < bounds.left || rect.left > bounds.left + bounds.width) { finish(false); return; }
        panel.style.maxWidth = Math.max(0, bounds.width - 16) + 'px';
        panel.style.maxHeight = 'none';
        const placement = menuPlacement(rect, panel.offsetHeight, panel.offsetWidth, bounds);
        if (placement.maxHeight < Math.min(panel.offsetHeight, 140)) {
            placement.maxHeight = Math.max(0, bounds.height - 16);
            placement.top = bounds.top + 8;
        }
        Object.assign(panel.style, { top: placement.top + 'px', left: placement.left + 'px', maxHeight: placement.maxHeight + 'px' });
    }
    panel.addEventListener('toggle', event => { if (event.newState === 'closed') finish(false, true); }, { signal });
    if (manual) {
        document.addEventListener('pointerdown', event => {
            if (!panel.contains(event.target) && !anchor.contains(event.target) && !event.target.closest?.('[data-popconfirm-menu]')) finish(false);
        }, { signal, capture: true });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !event.defaultPrevented && !event.target.closest?.('[data-popconfirm-menu]')) {
                event.preventDefault();
                event.stopPropagation();
                finish(false);
            }
        }, { signal, capture: true });
    }
    window.addEventListener('scroll', event => { if (event.target !== panel) place(); }, { signal, capture: true });
    window.addEventListener('resize', place, { signal });
    viewport?.addEventListener('resize', place, { signal });
    viewport?.addEventListener('scroll', place, { signal });
    observer.observe(document.body, { childList: true, subtree: true });
    try {
        panel.showPopover();
        place();
        if (!done) focus?.focus({ preventScroll: true });
    } catch { finish(false, true); }
    return done ? null : { close: finish, place };
}

/** One anchored, non-modal confirmation; every dismissal resolves false. */
export function confirmPopover(anchor, message, confirmText = 'Подтвердить', { danger = false, run = null } = {}) {
    if (!anchor?.isConnected) return Promise.resolve(false);
    const panel = document.createElement('div');
    if (typeof panel.showPopover !== 'function') {
        return (async () => {
            let question = message;
            while (anchor.isConnected && await confirmDialog(question, confirmText)) {
                if (!run) return true;
                try { await run(); return true; }
                catch (failure) { question = (failure?.message || 'Не удалось выполнить действие.') + '\n' + message; }
            }
            return false;
        })();
    }
    panel.className = 'fs-popconfirm';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', message);
    const text = document.createElement('p');
    text.textContent = message;
    const actions = document.createElement('div');
    actions.className = 'fs-popconfirm-actions';
    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.className = 'prof-btn prof-btn-sm';
    cancel.textContent = 'Отмена';
    const ok = document.createElement('button');
    ok.type = 'button';
    ok.className = 'prof-btn prof-btn-sm prof-btn-primary' + (danger ? ' fs-popconfirm-danger' : '');
    ok.textContent = confirmText;
    actions.append(cancel, ok);
    const error = document.createElement('p');
    error.setAttribute('role', 'alert');
    error.className = 'fs-text-danger';
    error.hidden = true;
    panel.append(text, error, actions);
    (anchor.closest?.('dialog[open]') || document.body).append(panel);
    return new Promise(resolve => {
        let saving = false;
        const handle = openPopconfirmPanel(anchor, panel, {
            manual: Boolean(run), canClose: () => !saving, focus: cancel,
            onClose: result => { panel.remove(); resolve(result); },
        });
        if (!handle) { panel.remove(); resolve(false); return; }
        cancel.addEventListener('click', () => handle.close(false));
        ok.addEventListener('click', async () => {
            if (saving) return;
            if (!run) { handle.close(true); return; }
            saving = true;
            ok.disabled = cancel.disabled = true;
            error.hidden = true;
            panel.setAttribute('aria-busy', 'true');
            try {
                await run();
                handle.close(true, true);
            } catch (failure) {
                error.textContent = failure?.message || 'Не удалось выполнить действие.';
                error.hidden = false;
                handle.place();
            } finally {
                saving = false;
                ok.disabled = cancel.disabled = false;
                panel.removeAttribute('aria-busy');
            }
        });
    });
}

/** Reuse an existing form without duplicating markup or business logic. */
export function openExistingPopconfirm(anchor, panel, options = {}) {
    if (!anchor?.isConnected || typeof panel.showPopover !== 'function') return null;
    const original = new Map(['aria-modal', 'aria-hidden', 'role', 'aria-label'].map(name => [name, panel.getAttribute(name)]));
    const cleanup = () => {
        panel.classList.add('hidden');
        panel.classList.remove('fs-popconfirm', 'fs-popconfirm-form');
        for (const [name, value] of original) {
            if (value === null) panel.removeAttribute(name);
            else panel.setAttribute(name, value);
        }
        for (const prop of ['top', 'left', 'max-width', 'max-height']) panel.style.removeProperty(prop);
    };
    panel.classList.remove('hidden');
    panel.classList.add('fs-popconfirm', 'fs-popconfirm-form');
    panel.setAttribute('aria-modal', 'false');
    panel.removeAttribute('aria-hidden');
    panel.setAttribute('role', 'dialog');
    if (!panel.hasAttribute('aria-labelledby') && !panel.hasAttribute('aria-label')) {
        panel.setAttribute('aria-label', panel.querySelector('h2')?.textContent || 'Подтверждение');
    }
    const handle = openPopconfirmPanel(anchor, panel, {
        ...options, manual: true,
        onClose: result => { cleanup(); options.onClose?.(result); },
    });
    if (!handle) cleanup();
    return handle;
}
