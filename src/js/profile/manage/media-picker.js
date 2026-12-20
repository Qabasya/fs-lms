// The profile loads the native WordPress media scripts only on an explicit picker route.
export function createImagePicker() {
    let frame;

    function dispose() {
        if (!frame) return;
        frame.off('select');
        frame.close();
        frame.remove();
        frame = null;
    }

    function open(title, onSelect) {
        if (typeof window.wp?.media !== 'function') return false;
        dispose();
        frame = window.wp.media({ title, button: { text: 'Выбрать' }, library: { type: 'image' }, multiple: false });
        frame.on('select', () => {
            const selected = frame.state().get('selection').first();
            if (selected) onSelect(selected.id);
        });
        frame.open();
        return true;
    }

    return { open, dispose };
}
