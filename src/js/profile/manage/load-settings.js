export function mountManageSettings(root, config, url = new URL(window.location.href),
    loadModule = () => import(/* webpackChunkName: "profile-manage-settings" */ './settings.js')) {
    let active = true;
    let screen;

    async function load() {
        root.innerHTML = '<p role="status">Загрузка настроек…</p>';
        root.setAttribute('aria-busy', 'true');
        try {
            const { renderManageSettings } = await loadModule();
            if (active) screen = renderManageSettings(root, config, url);
        } catch {
            if (!active) return;
            root.removeAttribute('aria-busy');
            root.innerHTML = '<p role="alert">Не удалось загрузить настройки.</p><button type="button" class="prof-btn" data-load-settings>Повторить загрузку</button>';
            root.querySelector('[data-load-settings]').addEventListener('click', load, { once: true });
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
