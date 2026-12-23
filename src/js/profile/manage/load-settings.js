import { mountManageScreen } from './load-screen.js';

export function mountManageSettings(root, config, url = new URL(window.location.href),
    loadModule = () => import(/* webpackChunkName: "profile-manage-settings" */ './settings.js')) {
    return mountManageScreen(root, config, url, async () => (await loadModule()).renderManageSettings,
        { loading: 'Загрузка настроек…', error: 'Не удалось загрузить настройки.' });
}

export function mountManageLogs(root, config, url = new URL(window.location.href),
    loadModule = () => import(/* webpackChunkName: "profile-manage-logs" */ './logs.js')) {
    return mountManageScreen(root, config, url, async () => (await loadModule()).renderManageLogs,
        { loading: 'Загрузка журналов…', error: 'Не удалось загрузить журналы.' });
}

export function mountManageUsers(root, config, url = new URL(window.location.href),
    loadModule = () => import(/* webpackChunkName: "profile-manage-users" */ './users.js')) {
    return mountManageScreen(root, config, url, async () => (await loadModule()).renderManageUsers,
        { loading: 'Загрузка пользователей…', error: 'Не удалось загрузить пользователей.' });
}

export function mountManageOperational(root, config, type, url = new URL(window.location.href),
    loadModule = () => import(/* webpackChunkName: "profile-manage-operational" */ './operational.js')) {
    return mountManageScreen(root, config, url, async () => {
        const { renderManageOperational } = await loadModule();
        return (surface, options, address) => renderManageOperational(surface, options, address, type);
    }, { loading: 'Загрузка…', error: 'Не удалось загрузить раздел.' });
}
