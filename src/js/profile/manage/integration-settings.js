import { esc } from '../utils.js';
import { createApi } from '../api.js';
import { settingsAccordion } from './card.js';
import { readSettingsForm, settingsForms } from './settings-forms.js';

const secret = field => field.type === 'password';
const clearName = name => 'clear_' + name;

export function integrationPatch(fields, current, previous) {
    const patch = {};
    for (const field of fields) {
        const name = field.name;
        if (field.locked || !Object.hasOwn(current, name)) continue;
        if (secret(field)) {
            if (current[clearName(name)] === '1') patch[name] = '';
            else if (current[name].trim()) patch[name] = current[name].trim();
        } else if (current[name] !== previous[name]) {
            patch[name] = current[name].trim();
        }
    }
    return Object.keys(patch).length ? patch : null;
}

export function commitIntegrationFields(fields, current) {
    const saved = { ...current };
    for (const field of fields) {
        if (secret(field) && Object.hasOwn(saved, field.name)) {
            saved[field.name] = '';
            saved[clearName(field.name)] = '0';
        }
    }
    return saved;
}

function fieldHtml(field, editable) {
    const name = esc(field.name);
    const writable = editable && !field.locked;
    const mask = field.configured ? 'Ключ задан' : 'Ключ не задан';
    const value = secret(field) ? `autocomplete="new-password" placeholder="${mask}"` : `value="${esc(field.value ?? '')}"`;
    const lock = field.locked ? ` <small>(${esc(field.constant || 'wp-config.php')})</small>` : '';
    return `<div class="fs-config-fields">
        <label class="fs-directory-field">${esc(field.label)}${lock}
            <input type="${secret(field) ? 'password' : 'text'}" name="${name}" ${value}${writable ? '' : ' disabled'}></label>
        ${secret(field) && writable ? `<label><input type="checkbox" name="${esc(clearName(field.name))}"> Удалить сохранённый ключ</label>
        <p>Пустое поле оставляет ключ без изменений.</p>` : ''}
    </div>`;
}

export function integrationSettingsHtml(section, url) {
    const editable = Boolean(section.edit);
    const writable = editable && section.fields.some(field => !field.locked);
    const body = `<form class="fs-config-fields" data-integration-form="${esc(section.id)}">
        <p>${esc(section.description)}</p>
        ${section.help?.url && /^https:\/\//.test(section.help.url) ? `<details><summary>Как подключить?</summary>
            <p>${esc(section.help.text)} <a href="${esc(section.help.url)}" target="_blank" rel="noopener noreferrer">Открыть инструкцию ↗</a></p></details>` : ''}
        ${section.fields.map(field => fieldHtml(field, editable)).join('')}
        ${writable ? '<div class="fs-directory-actions"><button type="submit" class="prof-btn prof-btn-primary">Сохранить</button><span data-settings-status role="status"></span></div>' : ''}
    </form>`;
    return settingsAccordion('integration-' + section.id, section.title, body, '', { url });
}

export function renderManageIntegrationSettings(root, config, url) {
    const api = createApi(config);
    const forms = settingsForms();
    let disposed = false;
    let loading = false;
    async function load() {
        if (loading) return;
        loading = true;
        root.setAttribute('aria-busy', 'true');
        forms.reset();
        root.innerHTML = '<p role="status">Загрузка интеграций…</p>';
        try {
            const { sections } = await api('getIntegrationSettings');
            if (disposed) return;
            root.innerHTML = sections.map(section => integrationSettingsHtml(section, url)).join('') || '<p>Нет включённых интеграций.</p>';
            for (const section of sections) {
                if (!section.edit || !section.fields.some(field => !field.locked)) continue;
                const form = root.querySelector(`[data-integration-form="${section.id}"]`);
                const edit = createApi(section.edit);
                forms.bind(form, payload => edit('save', payload), {
                    read: () => {
                        const values = readSettingsForm(form);
                        for (const field of section.fields) {
                            if (Object.hasOwn(values, field.name)) values[field.name] = values[field.name].trim();
                        }
                        return values;
                    },
                    prepare: (current, previous) => integrationPatch(section.fields, current, previous),
                    commit: (_previous, current) => commitIntegrationFields(section.fields, current),
                    onSaved: payload => {
                        for (const field of section.fields) {
                            if (field.locked) continue;
                            const input = form.elements.namedItem(field.name);
                            if (!secret(field)) {
                                if (Object.hasOwn(payload, field.name)) input.value = payload[field.name];
                                continue;
                            }
                            input.value = '';
                            form.elements.namedItem(clearName(field.name)).checked = false;
                            if (Object.hasOwn(payload, field.name)) input.placeholder = payload[field.name] ? 'Ключ задан' : 'Ключ не задан';
                        }
                    },
                });
            }
        } catch (error) {
            if (!disposed) root.innerHTML = `<p role="alert">${esc(error.message || 'Не удалось загрузить интеграции.')}</p><button class="prof-btn" data-integrations-retry type="button">Повторить загрузку</button>`;
        } finally {
            loading = false;
            if (!disposed) root.removeAttribute('aria-busy');
        }
    }
    const retry = event => { if (event.target.closest('[data-integrations-retry]')) load(); };
    root.addEventListener('click', retry);
    load();
    return Object.assign(() => {
        disposed = true;
        forms.dispose();
        root.removeEventListener('click', retry);
        root.replaceChildren();
    }, { canLeave: forms.canLeave });
}
