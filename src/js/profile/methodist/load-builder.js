/** Load the editor only when a permitted course-builder route is opened. */
export function loadCourseBuilder(root, config, closeMenu, onLocation,
    loadModule = () => import(/* webpackChunkName: "profile-course-builder" */ './builder.js')) {
    let builder, loading, route;

    async function load() {
        root.innerHTML = '<p role="status">Загрузка конструктора…</p>';
        try {
            const { mountCourseBuilder } = await loadModule();
            if (!route || !root.classList.contains('active')) return;
            builder = mountCourseBuilder(root, config, closeMenu, onLocation);
            builder.route(...route);
        } catch {
            if (!route || !root.classList.contains('active')) return;
            root.innerHTML = '<p role="alert">Не удалось загрузить конструктор.</p><button type="button" class="prof-btn">Повторить загрузку</button>';
            root.querySelector('button').onclick = () => { if (!loading) loading = load(); };
        } finally {
            loading = undefined;
        }
    }

    return {
        route(...args) {
            route = args;
            if (builder) builder.route(...args);
            else if (!loading) loading = load();
        },
        async canLeave() {
            if (builder) return builder.canLeave();
            route = undefined;
            return true;
        },
    };
}
