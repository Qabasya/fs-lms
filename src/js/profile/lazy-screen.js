/** Load a screen only on navigation. A late chunk must never mount a hidden screen.
 * Module downloads are shared; a failed download can be retried with the latest route intent.
 */
export function createLazyScreen(importModule, mount, update = () => {}, onLeave = () => {}) {
    let module;
    let pending;
    let mountedRoot;
    let generation = 0;

    function load() {
        if (!pending) {
            pending = Promise.resolve().then(importModule).then(value => {
                module = value;
                return value;
            }).finally(() => { pending = undefined; });
        }
        return pending;
    }

    function activate(root, intent) {
        const mine = ++generation;
        if (mountedRoot === root) {
            update(module, root, intent);
            return;
        }
        function render(value) {
            if (mine !== generation) return;
            root.removeAttribute('aria-busy');
            mount(value, root, intent);
            mountedRoot = root;
            root.dataset.mounted = 'true';
        }
        function failed() {
            if (mine !== generation) return;
            root.removeAttribute('aria-busy');
            root.innerHTML = '<div class="rev-loading"><p role="alert">Не удалось загрузить раздел.</p><button type="button" class="prof-btn prof-btn-sm" data-screen-retry>Повторить загрузку</button></div>';
            root.querySelector('[data-screen-retry]').addEventListener('click', () => activate(root, intent), { once: true });
        }
        if (module) {
            try { render(module); } catch { failed(); }
            return;
        }
        root.setAttribute('aria-busy', 'true');
        root.innerHTML = '<div class="rev-loading" role="status">Загрузка…</div>';
        return load().then(render).catch(failed);
    }

    return {
        activate,
        leave(root) {
            generation++;
            root.removeAttribute('aria-busy');
            if (mountedRoot === root) onLeave(module, root);
        },
    };
}
