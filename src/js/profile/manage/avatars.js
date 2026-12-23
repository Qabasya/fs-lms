import { settingsAccordion, setSettingsCardExpanded } from './card.js';
import { guardSettingsForm } from './form-navigation.js';
import { manageTable } from './table.js';
import { beginBusy } from '../../common/components/busy.js';
import { createApi } from '../api.js';
import { avatarUrl, esc, shortName, toast } from '../utils.js';
import { pickerButtonHtml } from '../picker.js';
import { icoChevronLeft, icoChevronRight } from '../../common/icons.js';
import { zoneUrl } from '../zone-navigation.js';
import { createImagePicker } from './media-picker.js';

function colorSwatch(color) {
    return color ? `<span aria-hidden="true" class="fs-directory-swatch fs-color-${esc(color)}"></span>` : '';
}

/** The family and shade levels share the same anchored menu, as in wp-admin. */
export function subjectColorOptions(row, families, family = '') {
    const option = (label, color, attrs, active = false, icon = '') =>
        `<button type="button" role="menuitem" data-keep-open ${attrs}${active ? ' aria-current="true"' : ''}>
            ${colorSwatch(color)}<span>${esc(label)}</span>${icon}</button>`;
    if (family) {
        return option(families[family], '', 'data-color-back', false, icoChevronLeft(15))
            + Array.from({ length: 10 }, (_, shade) => {
                const color = `${family}-${shade}`;
                return option(String(shade), color, `data-subject-color="${esc(color)}"`, row.color === color);
            }).join('');
    }
    return Object.entries(families).map(([key, label]) => option(label, `${key}-6`,
        `data-color-family="${esc(key)}"`, Boolean(row.color?.startsWith(`${key}-`)), icoChevronRight(15))).join('')
        + option('По умолчанию', '', 'data-subject-color="default"', !row.color);
}

function rowIdentity(row) {
    return row.entity === 'subject' ? `subject-${row.key}` : row.key;
}

function avatarPreview(row) {
    const preview = row.url || (row.entity === 'group' ? avatarUrl(row.subjectKey) : '');
    const color = row.entity === 'subject' ? row.color : window.fsProfile?.subjectColors?.[row.subjectKey];
    return preview ? `<img src="${esc(preview)}" alt="" width="32" height="32">` :
            `<span class="fs-directory-initials${color ? ` fs-color-${esc(color)}` : ''}" aria-hidden="true">${esc(row.key === 'brand' ? 'ШБ' : shortName(row.name))}</span>`;
}

function controls(row, canPick) {
    return `<div class="fs-avatar-controls" data-avatar-row="${esc(rowIdentity(row))}">
        ${avatarPreview(row)}
        ${canPick ? `<button class="prof-btn prof-btn-sm" type="button" data-avatar-pick aria-label="Выбрать изображение: ${esc(row.name)}">Выбрать</button>` : ''}
        <button class="prof-btn prof-btn-sm" type="button" data-avatar-clear aria-label="Убрать изображение: ${esc(row.name)}"${row.id ? '' : ' hidden'}>Убрать</button>
        <span data-avatar-status role="status"></span>
    </div>`;
}

function colorControl(row, families) {
    const [family, shade] = (row.color || '').split('-');
    const identity = rowIdentity(row);
    return pickerButtonHtml(row.color ? `${families[family] || family} ${shade}` : 'По умолчанию', {
        className: 'kp-btn-sm', chip: colorSwatch(row.color), ariaLabel: `Изменить цвет: ${row.name}`, popup: 'menu',
        attrs: `data-color-pick="${esc(identity)}" popovertarget="fs-color-${esc(identity)}"`,
    });
}

function colorCell(row, families) {
    const identity = rowIdentity(row);
    return colorControl(row, families)
        + `<div id="fs-color-${esc(identity)}" class="fs-row-menu fs-subject-color-menu" role="menu" aria-label="Цвет предмета: ${esc(row.name)}" data-color-menu="${esc(identity)}" popover></div>`;
}

export function subjectAppearanceTable(subjects, canPick, families = {}) {
    return manageTable({ label: 'Аватары и цвета предметов', rows: subjects, empty: 'Предметов пока нет.', columns: [
        { label: 'Предмет', rowHeader: true, render: row => esc(row.name) + (row.archived ? ' (архив)' : '') },
        { label: 'Аватар', render: row => controls(row, canPick) },
        { label: 'Цвет', attrs: { 'data-subject-color-cell': '' }, render: row => colorCell(row, families) },
    ] });
}

function updateBrand(url) {
    const mark = document.querySelector('.prof-brand-mark');
    const fallback = document.querySelector('[data-profile-brand-default]');
    if (!mark || !fallback) return;
    if (!url) {
        mark.replaceChildren(fallback.content.cloneNode(true));
        return;
    }
    const image = document.createElement('img');
    image.className = 'prof-brand-logo';
    image.alt = '';
    image.src = url;
    mark.replaceChildren(image);
}

export function renderManageAvatars(root, config, url, location) {
    const api = createApi(config);
    const media = createImagePicker();
    const rows = new Map();
    const pending = new Set();
    let data;
    let save;
    let disposed = false;

    const draw = content => { root.innerHTML = `<div class="fs-manage">

        ${content}
    </div>`; };

    async function load() {
        root.setAttribute('aria-busy', 'true');
        draw('<p role="status">Загрузка аватаров…</p>');
        try {
            data = await api('getAvatars');
            if (disposed) return;
            save = createApi(data.edit);
            const brand = { ...data.brand, key: 'brand', name: 'Логотип кабинета', entity: 'brand' };
            const subjects = data.subjects.map(row => ({ ...row, entity: 'subject' }));
            const groups = data.groups.map(row => ({ ...row, entity: 'group' }));
            for (const row of [brand, ...subjects, ...groups]) rows.set(rowIdentity(row), row);
            draw(settingsAccordion('avatars', 'Логотип кабинета', controls(brand, data.canPick), '', { url })
                + settingsAccordion('subject-appearance', 'Аватары и цвета предметов', `${data.canPick ? '' : '<p>Для выбора изображения требуется доступ к медиатеке WordPress.</p>'}
                    ${subjectAppearanceTable(subjects, data.canPick, data.families)}`, '', { url })
                + settingsAccordion('group-avatars', 'Аватары групп', `<p>Если у группы нет своего изображения, используется аватар предмета или буквы.</p>
                ${manageTable({ label: 'Аватары групп', rows: groups, empty: 'Групп пока нет.', columns: [
                    { label: 'Группа', key: 'name', rowHeader: true },
                    { label: 'Предмет', key: 'subject' },
                    { label: 'Аватар', render: row => controls(row, data.canPick) },
                ] })}`, '', { url }));
            if (location.avatar) {
                const current = new URL(window.location.href);
                current.searchParams.delete('avatar');
                window.history.replaceState(window.history.state, '', current);
                const row = rows.get(location.avatar);
                const control = row ? root.querySelector(`[data-avatar-row="${rowIdentity(row)}"]`) : null;
                if (control) {
                    setSettingsCardExpanded(control.closest('[data-settings-card]'), true);
                    select(control, row, false);
                }
            }
        } catch (error) {
            if (disposed) return;
            draw(`<p role="alert">${esc(error.message)}</p><button class="prof-btn" type="button" data-avatar-retry>Повторить загрузку</button>`);
            root.querySelector('[data-avatar-retry]').addEventListener('click', load);
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }

    function updateInheritedAvatars(subjectKey) {
        for (const row of rows.values()) {
            if (row.entity !== 'group' || row.subjectKey !== subjectKey || row.url || pending.has(rowIdentity(row))) continue;
            const control = root.querySelector(`[data-avatar-row="${rowIdentity(row)}"]`);
            // Only replace the preview; preserve buttons, focus and status.
            if (control?.firstElementChild) control.firstElementChild.outerHTML = avatarPreview(row);
        }
    }

    async function update(control, row, attachmentId) {
        const identity = rowIdentity(row);
        if (pending.has(identity)) return;
        const status = control.querySelector('[data-avatar-status]');
        pending.add(identity);
        const buttons = [...control.querySelectorAll('button')];
        const release = beginBusy(control, { controls: buttons });
        status.textContent = 'Сохранение…';
        try {
            const result = await save('save', { entity: row.entity, key: row.entity === 'brand' ? '' : row.key, attachment_id: attachmentId });
            if (disposed) return;
            Object.assign(row, result);
            if (row.entity === 'brand') updateBrand(row.url);
            else {
                const map = window.fsProfile?.avatars?.[row.entity];
                if (map && row.url) map[row.key] = row.url;
                else if (map) delete map[row.key];
            }
            control.outerHTML = controls(row, data.canPick);
            const replacement = root.querySelector(`[data-avatar-row="${identity}"]`);
            replacement.querySelector('[data-avatar-status]').textContent = 'Сохранено.';
            if (row.entity === 'subject') updateInheritedAvatars(row.key);
            if (document.activeElement === document.body) replacement.querySelector('[data-avatar-pick], [data-avatar-clear]:not([hidden])')?.focus({ preventScroll: true });
        } catch (error) { if (!disposed) status.textContent = error.message; }
        finally {
            pending.delete(identity);
            release();
            if (!disposed && row.entity === 'group') updateInheritedAvatars(row.subjectKey);
        }
    }

    function select(control, row, allowNavigation) {
        if (!data.canPick || pending.has(rowIdentity(row))) return;
        if (media.open(row.name, id => update(control, row, id))) return;
        if (allowNavigation) {
            const target = zoneUrl(url, 'manage', 'manage-settings', { tab: 'appearance', anchor: 'avatars', avatar: rowIdentity(row) });
            window.location.assign(target.href);
        } else control.querySelector('[data-avatar-status]').textContent = 'Медиатека WordPress не загрузилась.';
    }

    function renderColorMenu(menu, row, family = '', focusFamily = '') {
        menu.innerHTML = subjectColorOptions(row, data.families, family);
        menu.dataset.family = family;
        const focus = [...menu.querySelectorAll('button')].find(button => focusFamily
            ? button.dataset.colorFamily === focusFamily : button.hasAttribute('aria-current'))
            || (family ? menu.querySelector(`[data-subject-color="${family}-6"]`) : null)
            || menu.firstElementChild;
        const focusOption = () => {
            if (!menu.matches(':popover-open') || !focus?.isConnected) return;
            menu.dispatchEvent(new Event('fs-menu-resize', { bubbles: true }));
            focus.focus({ preventScroll: true });
            focus.scrollIntoView({ block: 'nearest' });
        };
        requestAnimationFrame(focusOption);
    }

    const colorToggle = event => {
        const menu = event.target;
        if (!menu.matches('[data-color-menu]')) return;
        if (event.newState === 'open' && pending.has(menu.dataset.colorMenu)) { event.preventDefault(); return; }
        const trigger = menu.previousElementSibling;
        trigger.setAttribute('aria-expanded', String(event.newState === 'open'));
        if (event.newState === 'open') renderColorMenu(menu, rows.get(menu.dataset.colorMenu));
        else if (menu.contains(document.activeElement)) trigger.focus({ preventScroll: true });
    };

    const colorKeydown = event => {
        const menu = event.target.closest('[data-color-menu]');
        if (!menu) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            menu.hidePopover();
        } else if (event.key === 'ArrowLeft' && menu.dataset.family) {
            event.preventDefault();
            renderColorMenu(menu, rows.get(menu.dataset.colorMenu), '', menu.dataset.family);
        } else if (event.key === 'ArrowRight' && event.target.hasAttribute('data-color-family')) {
            event.preventDefault();
            event.target.click();
        } else if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
            event.preventDefault();
            const buttons = [...menu.querySelectorAll('button')];
            const index = buttons.indexOf(event.target);
            const next = { ArrowDown: index + 1, ArrowUp: index - 1, Home: 0, End: buttons.length - 1 }[event.key];
            buttons[Math.max(0, Math.min(next, buttons.length - 1))]?.focus();
        } else if (event.key === 'Tab') {
            menu.hidePopover();
        }
    };

    async function saveColor(row, trigger, color) {
        const identity = rowIdentity(row);
        if (pending.has(identity) || (row.color || 'default') === color) return;
        pending.add(identity);
        const release = beginBusy(trigger, { controls: [trigger] });
        try {
            const result = await save('saveColor', { key: row.key, color });
            if (disposed) return;
            row.color = result.color;
            const map = window.fsProfile?.subjectColors;
            if (map && row.color) map[row.key] = row.color;
            else if (map) delete map[row.key];
            trigger.outerHTML = colorControl(row, data.families);
            const control = root.querySelector(`[data-avatar-row="${identity}"]`);
            control.firstElementChild.outerHTML = avatarPreview(row);
            updateInheritedAvatars(row.key);
        } catch (error) {
            if (!disposed) toast(error.message, 'error');
        } finally {
            pending.delete(identity);
            release();
            if (!disposed && document.activeElement === document.body) {
                root.querySelector(`[data-color-pick="${identity}"]`)?.focus({ preventScroll: true });
            }
        }
    }

    const click = event => {
        const menu = event.target.closest('[data-color-menu]');
        if (menu) {
            const row = rows.get(menu.dataset.colorMenu);
            const family = event.target.closest('[data-color-family]');
            const shade = event.target.closest('[data-subject-color]');
            if (family) renderColorMenu(menu, row, family.dataset.colorFamily);
            else if (event.target.closest('[data-color-back]')) renderColorMenu(menu, row, '', menu.dataset.family);
            else if (shade) {
                const trigger = menu.previousElementSibling;
                menu.hidePopover();
                saveColor(row, trigger, shade.dataset.subjectColor);
            }
            return;
        }
        const control = event.target.closest('[data-avatar-row]');
        if (!control) return;
        const row = rows.get(control.dataset.avatarRow);
        if (event.target.closest('[data-avatar-pick]')) select(control, row, true);
        if (event.target.closest('[data-avatar-clear]')) update(control, row, 0);
    };
    const navigation = guardSettingsForm({ busy: () => pending.size > 0 });

    root.addEventListener('click', click);
    root.addEventListener('beforetoggle', colorToggle, true);
    root.addEventListener('keydown', colorKeydown);
    load();
    return Object.assign(() => {
        disposed = true;
        media.dispose();
        root.querySelector('[data-color-menu]:popover-open')?.hidePopover();
        root.removeEventListener('beforetoggle', colorToggle, true);
        root.removeEventListener('keydown', colorKeydown);
        root.removeEventListener('click', click);
        navigation.dispose();
        root.removeAttribute('aria-busy');
        root.replaceChildren();
    }, { canLeave: navigation.canLeave });
}
