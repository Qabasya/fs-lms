// Pending writes cannot be repeated by leaving and reopening a settings form.
export function guardSettingsForm({ busy, dirty, message }) {
    const beforeUnload = event => {
        if (busy() || dirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    };
    window.addEventListener('beforeunload', beforeUnload);
    return {
        canLeave: () => !busy() && (!dirty() || window.confirm(message)), // eslint-disable-line no-alert
        dispose: () => window.removeEventListener('beforeunload', beforeUnload),
    };
}
