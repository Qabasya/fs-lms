/** A synchronous lock for one mutation surface. Restore original control states on release. */
const locks = new WeakMap();

export function beginBusy(surface, { controls = [], inert = [] } = {}) {
    if (locks.has(surface)) return null;
    const disabled = new Map(controls.map(control => [control, Boolean(control.disabled)]));
    const unavailable = new Map(inert.map(control => [control, Boolean(control.inert)]));
    locks.set(surface, release);
    surface.setAttribute('aria-busy', 'true');
    disabled.forEach((_value, control) => { control.disabled = true; });
    unavailable.forEach((_value, control) => { control.inert = true; });
    function release() {
        if (locks.get(surface) !== release) return;
        locks.delete(surface);
        disabled.forEach((value, control) => { control.disabled = value; });
        unavailable.forEach((value, control) => { control.inert = value; });
        surface.removeAttribute('aria-busy');
    }
    return release;
}
