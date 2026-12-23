/** The enrollment widgets also run inside a replaceable Manage panel. WP keeps its document lifecycle. */
let scope;
export function bindUserDirectoryScope(next) { scope = next; }
export function unbindUserDirectoryScope(next) { if (scope === next) scope = undefined; }
export function userDirectoryRoot() { return scope?.root || document; }
export function refreshUserDirectory(delay = 0) {
    if (scope) { scope.refresh(); return; }
    if (delay) setTimeout(() => window.location.reload(), delay);
    else window.location.reload();
}
export function beginUserDirectoryAction() { return scope?.beginAction() || (() => {}); }
