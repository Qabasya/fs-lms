const selector = '.fs-tip[data-tooltip], [data-tooltip-placement][data-tooltip], .fs-lms-tooltip-wrap';
const tableActionSelector = '.prof-app :is(table, .pr-row, .fs-row-actions) :is(button, a):is([aria-label], [title])';
const controllers = new WeakMap();
const gap = 12;
const margin = 10;

function clamp(value, max) {
    return Math.max(margin, Math.min(value, max - margin));
}

/** Viewport geometry only; shared by anchored and cursor tooltips. */
export function cursorTooltipPosition(x, y, width, height, viewportWidth, viewportHeight) {
    const left = x + gap + width <= viewportWidth - margin ? x + gap : x - gap - width;
    const top = y + gap + height <= viewportHeight - margin ? y + gap : y - gap - height;
    return { left: clamp(left, viewportWidth - width), top: clamp(top, viewportHeight - height) };
}

export function anchorTooltipPosition(rect, width, height, viewportWidth, viewportHeight) {
    const left = rect.left + (rect.width - width) / 2;
    const above = rect.top - height - 6;
    return {
        left: clamp(left, viewportWidth - width),
        top: clamp(above >= margin ? above : rect.bottom + 6, viewportHeight - height),
    };
}

/** One portal per document. No inline style attributes; only the viewport
 * coordinates are updated in a dedicated CSSOM rule. All appearance is SCSS. */
function createController(root, doc) {
    const win = doc.defaultView;
    const tip = doc.createElement('div');
    tip.id = 'fs-ui-tooltip-layer';
    tip.className = 'fs-ui-tooltip-layer';
    tip.setAttribute('role', 'tooltip');
    tip.hidden = true;
    doc.body.appendChild(tip);
    const sheetNode = doc.createElement('style');
    doc.head.appendChild(sheetNode);
    const sheet = sheetNode.sheet;
    sheet.insertRule('#fs-ui-tooltip-layer { left: 0px; top: 0px; }', 0);
    const position = sheet.cssRules[0].style;
    let active = null;
    let dismissed = null;
    let mode = '';
    const observer = new win.MutationObserver(() => {
        if (active && !active.isConnected) hide();
    });
    const listeners = [];
    function listen(target, event, handler, options) {
        target.addEventListener(event, handler, options);
        listeners.push(() => target.removeEventListener(event, handler, options));
    }
    function hide() {
        observer.disconnect();
        if (active) {
            active.classList.remove('is-tooltip-open');
            const ids = (active.getAttribute('aria-describedby') || '').split(/\s+/).filter(id => id && id !== tip.id);
            if (ids.length) active.setAttribute('aria-describedby', ids.join(' '));
            else active.removeAttribute('aria-describedby');
        }
        active = null;
        mode = '';
        tip.hidden = true;
    }
    function trigger(event) {
        let node = event.target.closest?.(selector);
        // Legacy table buttons use title or aria-label instead of the shared
        // tooltip attributes. Upgrade only icon-only controls with a real label.
        const action = event.target.closest?.(tableActionSelector);
        if (action && root.contains(action) && !action.textContent.trim() && (!node || node === action)) {
            const label = action.getAttribute('data-tooltip') || action.getAttribute('title') || action.getAttribute('aria-label');
            if (label) {
                if (!action.hasAttribute('data-tooltip')) action.setAttribute('data-tooltip', label);
                if (!action.hasAttribute('data-tooltip-placement')) action.setAttribute('data-tooltip-placement', 'anchor');
                if (!action.getAttribute('aria-label')) action.setAttribute('aria-label', label);
                if (action.hasAttribute('title')) action.removeAttribute('title');
                node = action;
            }
        }
        if (!node || !root.contains(node)) return null;
        if (node.hasAttribute('data-tooltip-skip-interactive') && event.target.closest('button, a, [title], input, select, textarea')) return null;
        return node;
    }
    function move(event) {
        if (!active) return;
        const width = tip.offsetWidth;
        const height = tip.offsetHeight;
        const viewportWidth = doc.documentElement.clientWidth;
        const viewportHeight = doc.documentElement.clientHeight;
        const coords = mode === 'cursor' && event
            ? cursorTooltipPosition(event.clientX, event.clientY, width, height, viewportWidth, viewportHeight)
            : anchorTooltipPosition(active.getBoundingClientRect(), width, height, viewportWidth, viewportHeight);
        position.setProperty('left', `${coords.left}px`);
        position.setProperty('top', `${coords.top}px`);
    }
    function show(node, event, focus = false) {
        if (!node || node === dismissed) return;
        if (active === node && !focus) return;
        const value = node.getAttribute('data-tooltip') ?? node.querySelector('.fs-lms-tooltip-body')?.textContent;
        if (!value) return;
        hide();
        active = node;
        mode = !focus && node.getAttribute('data-tooltip-placement') === 'cursor' ? 'cursor' : 'anchor';
        node.classList.add('is-tooltip-ready', 'is-tooltip-open');
        const ids = (node.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
        node.setAttribute('aria-describedby', [...new Set([...ids, tip.id])].join(' '));
        tip.textContent = value;
        if (node.hasAttribute('data-tooltip-multiline')) tip.classList.add('fs-ui-tooltip-multiline');
        else tip.classList.remove('fs-ui-tooltip-multiline');
        tip.hidden = false;
        move(event);
        observer.observe(doc.body, { childList: true, subtree: true });
    }
    listen(root, 'pointerover', event => {
        if (event.pointerType === 'touch') return;
        const node = trigger(event);
        if (node && node !== dismissed) show(node, event);
    });
    listen(root, 'pointermove', event => {
        if (event.pointerType === 'touch') return;
        const node = trigger(event);
        if (dismissed && node !== dismissed) dismissed = null;
        if (active && !node) hide();
        if (node && node !== active && node !== dismissed) show(node, event);
        if (active === node && mode === 'cursor') move(event);
    });
    listen(root, 'pointerout', event => {
        const node = trigger(event);
        if (node && !node.contains(event.relatedTarget)) {
            if (node === dismissed) dismissed = null;
            if (node === active) hide();
        }
    });
    listen(root, 'focusin', event => {
        dismissed = null;
        show(trigger(event), null, true);
    });
    listen(root, 'focusout', event => {
        if (active && !active.contains(event.relatedTarget)) hide();
        dismissed = null;
    });
    function dismiss() { if (active) dismissed = active; hide(); }
    listen(root, 'keydown', event => { if (event.key === 'Escape') dismiss(); });
    listen(root, 'pointerdown', dismiss);
    listen(doc, 'scroll', dismiss, true);
    listen(win, 'resize', dismiss);
    return {
        root,
        hide: dismiss,
        destroy() {
            hide();
            listeners.forEach(remove => remove());
            tip.remove();
            sheetNode.remove();
        },
    };
}

export const TooltipComponent = {
    init(context = document) {
        const doc = context.ownerDocument || context;
        const previous = controllers.get(doc);
        if (previous?.root === context) return;
        previous?.destroy();
        controllers.set(doc, createController(context, doc));
    },
    hide(context = document) {
        controllers.get(context.ownerDocument || context)?.hide();
    },
    destroy(context = document) {
        const doc = context.ownerDocument || context;
        const current = controllers.get(doc);
        if (current?.root !== context) return;
        current.destroy();
        controllers.delete(doc);
    },
};
