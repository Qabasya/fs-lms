/** Deferred Manage screen; navigation may change before its module has loaded. */
export function mountManageScreen(root, config, url, loadRenderer, messages) {
    let active = true;
    let screen;

    async function load() {
        root.innerHTML = `<p role="status">${messages.loading}</p>`;
        root.setAttribute('aria-busy', 'true');
        try {
            const render = await loadRenderer();
            if (active) {
                root.removeAttribute('aria-busy');
                screen = render(root, config, url);
            }
        } catch {
            if (!active) return;
            root.removeAttribute('aria-busy');
            root.innerHTML = `<p role="alert">${messages.error}</p><button type="button" class="prof-btn" data-load-screen>Повторить загрузку</button>`;
            root.querySelector('[data-load-screen]').addEventListener('click', load, { once: true });
        }
    }

    load();
    return Object.assign(() => {
        active = false;
        if (screen) screen();
        else {
            root.removeAttribute('aria-busy');
            root.replaceChildren();
        }
    }, {
        route(nextUrl) { url = nextUrl; screen?.route?.(nextUrl); },
        canLeave() { return screen?.canLeave?.() ?? true; },
    });
}
