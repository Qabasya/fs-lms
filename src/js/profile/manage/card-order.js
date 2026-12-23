// The visual grid is shared by the category, but each renderer retains ownership
// of its DOM, forms and delegated events. Never move a card into a different renderer.
export function orderedCardKeys(saved, visible) {
    const keys = new Set(visible);
    return [...new Set([...saved.filter(key => keys.has(key)), ...visible])];
}

export function mergeCardOrder(saved, visible) {
    const keys = new Set(visible);
    let index = 0;
    return [...new Set(saved)].map(key => keys.has(key) ? visible[index++] : key).concat(visible.slice(index));
}

export function dropCardIndex(bounds, y) {
    const index = bounds.findIndex(({ top, bottom }) => y < (top + bottom) / 2);
    return index < 0 ? bounds.length : index;
}

function readOrder(key) {
    try {
        const saved = JSON.parse(localStorage.getItem(key) || '[]');
        return Array.isArray(saved) ? saved.filter(value => typeof value === 'string') : [];
    } catch { return []; }
}

function scrollingParent(node) {
    for (let parent = node.parentElement; parent; parent = parent.parentElement) {
        if (/(auto|scroll)/.test(getComputedStyle(parent).overflowY) && parent.scrollHeight > parent.clientHeight) return parent;
    }
    return document.scrollingElement;
}

function reorderedCards(cards, card, index) {
    const order = cards.filter(item => item !== card);
    order.splice(index, 0, card);
    return order;
}

export function initSettingsCardOrder(root, url) {
    let storageKey;
    let saved = [];
    let cards = [];
    let drag;
    let frame;
    const animations = new Map();

    function stopAnimations() {
        animations.forEach((animation, card) => {
            animation.cancel();
            card.removeAttribute('data-settings-card-settling');
        });
        animations.clear();
    }

    function applyOrder(order) {
        cards = order;
        cards.forEach((card, index) => { card.style.order = String(index + 1); });
    }

    function layoutRect(card) {
        const rect = card.getBoundingClientRect();
        // Ignore the transitional FLIP translation when determining a drop slot.
        const transform = animations.has(card) ? getComputedStyle(card).transform : 'none';
        const offset = transform && transform !== 'none' ? new DOMMatrixReadOnly(transform).m42 : 0;
        return { top: rect.top - offset, bottom: rect.bottom - offset };
    }

    function positionDragged() {
        if (!drag?.moving) return;
        const { card, y, grabOffset, translation } = drag;
        const rect = card.getBoundingClientRect();
        const top = rect.top - translation;
        const height = rect.bottom - rect.top;
        const bounds = cards.filter(item => item !== card).map(layoutRect);
        // Keep the lifted card within the grid so its transform cannot expand
        // the scrollable area indefinitely near the bottom of the list.
        const first = Math.min(top, ...bounds.map(item => item.top));
        const last = Math.max(top + height, ...bounds.map(item => item.bottom));
        drag.translation = Math.max(first, Math.min(last - height, y - grabOffset)) - top;
        card.style.transform = `translateY(${drag.translation}px)`;
    }

    // Same FLIP technique and timing as the home editor. Retarget an in-flight
    // animation from its current visual position, instead of stacking transforms.
    function moveWithShift(order, mutate = () => {}) {
        const reduced = globalThis.window?.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        const before = reduced ? null : new Map(cards.map(card => [card, card.getBoundingClientRect().top]));
        const lifted = drag?.moving ? drag.card : null;
        stopAnimations();
        mutate();
        applyOrder(order);
        positionDragged();
        if (!before) return;
        cards.forEach(card => {
            if (drag?.moving && card === drag.card) return;
            const dy = before.get(card) - card.getBoundingClientRect().top;
            if (!dy || !card.animate) return;
            const animation = card.animate([{ transform: `translateY(${dy}px)` }, { transform: 'none' }], { duration: 200, easing: 'ease-out' });
            animations.set(card, animation);
            if (card === lifted) card.setAttribute('data-settings-card-settling', '');
            animation.onfinish = () => {
                if (animations.get(card) !== animation) return;
                animations.delete(card);
                card.removeAttribute('data-settings-card-settling');
            };
        });
    }

    function releaseDrag() {
        if (frame) cancelAnimationFrame(frame);
        frame = null;
        if (!drag) return;
        const { card, handle, pointerId } = drag;
        drag = null;
        card.style.transform = '';
        card.removeAttribute('data-settings-card-dragging');
        root.removeAttribute('data-settings-reordering');
        if (handle.hasPointerCapture(pointerId)) handle.releasePointerCapture(pointerId);
    }

    function cancel(animate = false) {
        if (!drag) { stopAnimations(); return; }
        const original = drag.original;
        if (animate && drag.moving) moveWithShift(original, releaseDrag);
        else {
            stopAnimations();
            releaseDrag();
            applyOrder(original);
        }
    }

    function refresh() {
        const visible = [...(root.querySelectorAll?.('[data-settings-card]:not([data-settings-card-temporary])') || [])]
            .filter(card => !card.parentElement.closest('.prof-card'));
        const byKey = new Map(visible.map(card => [card.dataset.settingsCard, card]));
        // A renderer may replace its cards during an AJAX response. Abort an
        // active gesture only when membership changes; ordinary field updates
        // must not reset a live preview.
        if (drag && (visible.length !== cards.length || cards.some(card => !visible.includes(card)))) cancel();
        if (!drag) applyOrder(orderedCardKeys(saved, [...byKey.keys()]).map(key => byKey.get(key)));
        cards.forEach(card => {
            for (let parent = card.parentElement; parent && parent !== root; parent = parent.parentElement) {
                parent.setAttribute('data-settings-order-wrapper', '');
            }
            card.querySelector('[data-settings-card-move]').disabled = cards.length < 2;
        });
    }

    function persist(card) {
        saved = mergeCardOrder(saved, cards.map(item => item.dataset.settingsCard));
        try { localStorage.setItem(storageKey, JSON.stringify(saved)); } catch { /* private mode */ }
        const status = root.querySelector('[data-settings-order-status]');
        if (status) status.textContent = `${card.querySelector('[data-settings-card-toggle]').textContent}: позиция ${cards.indexOf(card) + 1} из ${cards.length}`;
    }

    function updateTarget() {
        if (!drag?.moving) return;
        positionDragged();
        const dragged = drag.card.getBoundingClientRect();
        const others = cards.filter(card => card !== drag.card);
        const center = drag.y - drag.grabOffset + (dragged.bottom - dragged.top) / 2;
        const index = dropCardIndex(others.map(layoutRect), center);
        if (index !== cards.indexOf(drag.card)) {
            moveWithShift(reorderedCards(cards, drag.card, index));
        }
    }

    function autoScroll() {
        frame = null;
        if (!drag?.moving) return;
        const scroller = drag.scroller;
        if (!scroller) return;
        const bounds = scroller === document.scrollingElement ? { top: 0, bottom: window.innerHeight } : scroller.getBoundingClientRect();
        const edge = 56;
        const delta = drag.y < bounds.top + edge ? -Math.min(18, (bounds.top + edge - drag.y) / 3)
            : drag.y > bounds.bottom - edge ? Math.min(18, (drag.y - bounds.bottom + edge) / 3) : 0;
        if (!delta) return;
        const previous = scroller.scrollTop;
        scroller.scrollTop += delta;
        updateTarget();
        if (scroller.scrollTop !== previous) frame = requestAnimationFrame(autoScroll);
    }

    function start(event) {
        const handle = event.target.closest('[data-settings-card-move]');
        const card = handle?.closest('[data-settings-card]');
        if (!card || !cards.includes(card) || handle.disabled || event.button !== 0 || drag) return;
        event.preventDefault();
        stopAnimations();
        handle.focus({ preventScroll: true });
        drag = { card, handle, pointerId: event.pointerId, y: event.clientY, startY: event.clientY,
            grabOffset: event.clientY - card.getBoundingClientRect().top, translation: 0,
            original: [...cards], scroller: scrollingParent(root) };
        handle.setPointerCapture(event.pointerId);
    }

    function pointerMove(event) {
        if (!drag || drag.pointerId !== event.pointerId) return;
        drag.y = event.clientY;
        if (!drag.moving && Math.abs(drag.startY - drag.y) < 5) return;
        if (!drag.moving) {
            drag.moving = true;
            drag.card.setAttribute('data-settings-card-dragging', '');
            root.setAttribute('data-settings-reordering', '');
        }
        updateTarget();
        if (!frame) frame = requestAnimationFrame(autoScroll);
    }

    function finish(event) {
        if (!drag || drag.pointerId !== event.pointerId) return;
        const { card, original, moving } = drag;
        const changed = cards.some((item, index) => original[index] !== item);
        if (moving) {
            moveWithShift(cards, releaseDrag);
            if (changed) persist(card);
        } else releaseDrag();
    }

    function pointerCancel(event) {
        if (drag?.pointerId === event.pointerId) cancel(true);
    }

    function keydown(event) {
        if (event.key === 'Escape' && drag) { cancel(true); return; }
        const handle = event.target.closest('[data-settings-card-move]');
        const card = handle?.closest('[data-settings-card]');
        const index = cards.indexOf(card);
        if (drag || index < 0 || !['ArrowUp', 'ArrowDown'].includes(event.key)) return;
        event.preventDefault();
        const next = index + (event.key === 'ArrowUp' ? -1 : 1);
        if (next >= 0 && next < cards.length) {
            moveWithShift(reorderedCards(cards, card, next));
            persist(card);
            card.scrollIntoView({ block: 'nearest' });
        }
    }

    const events = { pointerdown: start, pointermove: pointerMove, pointerup: finish, pointercancel: pointerCancel, lostpointercapture: pointerCancel, keydown };
    Object.entries(events).forEach(([name, handler]) => root.addEventListener(name, handler));
    const observer = typeof MutationObserver !== 'undefined' ? new MutationObserver(refresh) : null;
    observer?.observe(root, { subtree: true, childList: true });
    return {
        route(tab) {
            cancel();
            storageKey = `fsManageCardOrder:v1:${url.pathname}:${globalThis.window?.fsProfile?.user?.id || 0}:${tab}`;
            saved = readOrder(storageKey);
            refresh();
        },
        cancel,
        dispose() {
            cancel();
            observer?.disconnect();
            Object.entries(events).forEach(([name, handler]) => root.removeEventListener(name, handler));
        },
    };
}
