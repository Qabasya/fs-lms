import { settingsAccordion, initSettingsAccordions, setSettingsCardExpanded } from './card.js';
import { initSettingsCardOrder } from './card-order.js';
import { createApi } from '../api.js';
import { esc, closeCtxMenu } from '../utils.js';
import { manageSettingsLocation } from '../zone-navigation.js';
import { initTabs } from '../../common/components/tabs.js';
import { canLeaveSettingsForms } from './form-navigation.js';
import { renderManageGroupsSettings } from './operational.js';
import { renderDirectories } from './directories.js';
import { renderManageRoles } from './roles.js';
import { renderManageEmailTemplates } from './email-templates.js';
import { renderManageConsents } from './consents.js';
import { renderManageImport } from './import.js';
import { renderManageAvatars } from './avatars.js';
import { renderManageExamSettings } from './exam-settings.js';
import { renderManageRankingSettings } from './ranking-settings.js';
import { renderManageConfigSettings, renderManageConsultationSettings } from './config-settings.js';
import { renderManageIntegrationSettings } from './integration-settings.js';
import { renderManageVideoSettings } from './video-settings.js';
import { renderManageAdSync } from './adsync-settings.js';
import { groupSettingsLinks, settingsGroup, settingsLink, settingsNavigationHtml } from './settings-navigation.js';

const renderers = new Map([
    ['directories', renderDirectories], ['groups', renderManageGroupsSettings], ['roles', renderManageRoles],
    ['email-templates', renderManageEmailTemplates], ['consents', renderManageConsents],
    ['import', renderManageImport], ['avatars', renderManageAvatars],
    ['exams', renderManageExamSettings], ['ranking', renderManageRankingSettings],
    ['config', renderManageConfigSettings], ['consultation', renderManageConsultationSettings],
    ['integration-fields', renderManageIntegrationSettings], ['s3', renderManageVideoSettings], ['adsync', renderManageAdSync],
]);

export function renderManageSettings(root, config, initialUrl = new URL(window.location.href), sections = renderers) {
    const api = createApi(config);
    let url = initialUrl;
    let activeTab;
    let children = [];
    let disposed = false;
    let loading = false;
    let groups;
    let error = '';
    let anchorObserver;
    root.removeAttribute('aria-busy');
    root.innerHTML = '<div class="prof-dash fs-manage"><h1 class="fs-settings-heading">Настройки</h1><div data-settings-navigation></div><div id="fs-settings-panel" data-settings-content></div></div>';
    const nav = root.querySelector('[data-settings-navigation]');
    const content = root.querySelector('[data-settings-content]');
    const destroyTabs = initTabs(nav);
    const destroyAccordions = initSettingsAccordions(content, initialUrl);
    const cardOrder = initSettingsCardOrder(content, initialUrl);

    function drawNavigation() {
        const previousFocus = nav.contains(document.activeElement);
        if (groups) {
            nav.innerHTML = settingsNavigationHtml(groups, activeTab, url);
        } else {
            nav.innerHTML = error
                ? `<p role="alert">${esc(error)}</p><button type="button" class="prof-btn" data-settings-retry>Повторить загрузку</button>`
                : '<p role="status">Загрузка разделов настроек…</p>';
        }
        const selected = nav.querySelector?.('[aria-selected="true"]');
        if (previousFocus) (selected || nav.querySelector('button'))?.focus({ preventScroll: true });
        // Only scroll the tab strip horizontally, not the entire document on deep links.
        if (selected) {
            const strip = selected.parentElement;
            if (selected.offsetLeft < strip.scrollLeft) strip.scrollLeft = selected.offsetLeft;
            else if (selected.offsetLeft + selected.offsetWidth > strip.scrollLeft + strip.clientWidth) {
                strip.scrollLeft = selected.offsetLeft + selected.offsetWidth - strip.clientWidth;
            }
        }
    }

    function destroyChildren() {
        anchorObserver?.disconnect();
        children.forEach(child => child.dispose?.());
        children = [];
    }

    function route(nextUrl) {
        url = nextUrl;
        if (!groups || disposed) return;
        const location = manageSettingsLocation(url);
        const tab = settingsGroup(groups, location.tab);
        if (tab && tab === activeTab) {
            children.forEach(child => child.dispose?.route?.(location));
            scrollToCard(location);
            return;
        }
        if (activeTab) closeCtxMenu();
        cardOrder.cancel();
        destroyChildren();
        activeTab = tab;
        drawNavigation();
        if (!tab) {
            content.innerHTML = '<p>Нет доступных разделов настроек.</p>';
            return;
        }
        content.setAttribute('role', 'tabpanel');
        content.setAttribute('aria-labelledby', 'fs-settings-tab-' + tab);
        const entries = groups.get(tab).entries;
        const mounted = new Set();
        content.innerHTML = entries.map((entry, index) => {
            if (entry.screen === 'manage-settings' && sections.has(entry.tab)) {
                if (mounted.has(entry.tab)) return '';
                mounted.add(entry.tab);
                return `<div data-settings-section="${index}"${entry.tab === 'directories' ? '' : ` id="${esc(entry.tab)}"`}></div>`;
            }
            const body = `<p>${settingsLink(entry)}</p>`;
            if (tab === 'learning') {
                const key = 'learning-link-' + (entry.tab || new URL(entry.href, url).searchParams.get('tab') || index);
                return settingsAccordion(key, entry.title, body, '', { url });
            }
            return settingsAccordion('link-' + tab + '-' + (entry.tab || encodeURIComponent(entry.href)), entry.title, body, '', { url });
        }).join('') + '<span class="fs-settings-order-status" data-settings-order-status role="status"></span>';
        for (const [index, entry] of entries.entries()) {
            const container = content.querySelector?.(`[data-settings-section="${index}"]`);
            if (container) children.push({ dispose: sections.get(entry.tab)(container, config, url, location, entry) });
        }
        cardOrder.route(tab);
        scrollToCard(location);
    }

    function scrollToCard(location) {
        // Directories own their anchors (including opening collapsed cards after data loads).
        anchorObserver?.disconnect();
        if (!location.anchor || ['subjects', 'periods', 'rooms'].includes(location.anchor)) return;
        const scroll = () => {
            if (content.querySelector('[data-settings-section][aria-busy="true"]')) return false;
            const target = content.querySelector?.(`[id="${location.anchor}"]`);
            if (!target) return true;
            requestAnimationFrame(() => {
                if (disposed || !target.isConnected || manageSettingsLocation(url).anchor !== location.anchor) return;
                const card = target.matches?.('[data-settings-card]') ? target : target.querySelector('[data-settings-card]');
                setSettingsCardExpanded(card, true);
                (card || target).scrollIntoView({ block: 'start' });
            });
            return true;
        };
        if (!scroll() && typeof MutationObserver !== 'undefined') {
            anchorObserver = new MutationObserver(() => { if (scroll()) anchorObserver.disconnect(); });
            anchorObserver.observe(content, { subtree: true, attributes: true, attributeFilter: ['aria-busy'] });
        }
    }

    async function loadNavigation() {
        if (loading || disposed) return;
        loading = true;
        error = '';
        nav.setAttribute('aria-busy', 'true');
        drawNavigation();
        try {
            const { links } = await api('getNavigation');
            if (!disposed) groups = groupSettingsLinks(links);
        } catch (failure) {
            if (!disposed) error = failure.message || 'Не удалось загрузить разделы настроек.';
        } finally {
            loading = false;
            if (!disposed) {
                nav.removeAttribute('aria-busy');
                if (groups) route(url);
                else drawNavigation();
            }
        }
    }

    const retry = event => {
        if (event.target.closest('[data-settings-retry]')) loadNavigation();
    };
    nav.addEventListener('click', retry);
    loadNavigation();
    return Object.assign(() => {
        disposed = true;
        closeCtxMenu();
        destroyChildren();
        destroyTabs();
        destroyAccordions();
        cardOrder.dispose();
        nav.removeEventListener('click', retry);
        root.replaceChildren();
    }, { route, canLeave: () => canLeaveSettingsForms(children.map(child => child.dispose?.canLeave).filter(Boolean)) });
}
