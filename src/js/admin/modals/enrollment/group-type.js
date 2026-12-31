/** UI type mirrors GroupType; storage flags remain independent for legacy rows. */
export function groupTypeFromStorage(mode = 'scheduled', shared = false, fixed = false) {
    if (mode === 'individual' && !shared && fixed) return 'individual_fixed';
    return shared ? (mode === 'scheduled' ? 'shared' : `legacy_${mode}_shared`) : mode;
}

export function groupTypeHasSchedule(type) {
    return type === 'scheduled' || type === 'shared' || type === 'individual_fixed';
}
