/** Native dialogs retarget clicks on ::backdrop to the dialog itself. A click
 * must begin and end outside the panel, so a drag from an input cannot close it. */
export function bindDrawerBackdrop(dialog, requestClose = () => dialog.close()) {
    let outside = false;
    const onBackdrop = event => {
        if (!dialog.open || !dialog.classList?.contains('is-drawer') || event.target !== dialog) return false;
        const rect = dialog.getBoundingClientRect();
        return event.clientX < rect.left || event.clientX >= rect.right ||
            event.clientY < rect.top || event.clientY >= rect.bottom;
    };
    const down = event => { outside = event.button === 0 && onBackdrop(event); };
    const click = event => {
        const dismiss = outside && onBackdrop(event);
        outside = false;
        if (dismiss) requestClose();
    };
    dialog?.addEventListener?.('pointerdown', down);
    dialog?.addEventListener?.('click', click);
    return () => {
        dialog?.removeEventListener?.('pointerdown', down);
        dialog?.removeEventListener?.('click', click);
    };
}
