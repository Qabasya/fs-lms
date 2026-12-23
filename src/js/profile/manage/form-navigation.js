// Pending writes cannot be repeated by leaving and reopening a settings form.
export function guardSettingsForm({ busy, dirty = () => false, message }) {
    const beforeUnload = event => {
        if (busy() || dirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    };
    window.addEventListener('beforeunload', beforeUnload);
    return {
        canLeave: Object.assign(() => !busy() && (!dirty() || window.confirm(message)), { busy, dirty }), // eslint-disable-line no-alert
        dispose: () => window.removeEventListener('beforeunload', beforeUnload),
    };
}

// A category may contain multiple independent forms. Check writes first, then confirm only once.
export function canLeaveSettingsForms(guards) {
    if (guards.some(guard => guard.busy?.())) return false;
    if (guards.some(guard => guard.dirty?.()) && !window.confirm('Уйти без сохранения изменений в настройках?')) return false; // eslint-disable-line no-alert
    return guards.every(guard => guard.busy ? true : guard());
}
