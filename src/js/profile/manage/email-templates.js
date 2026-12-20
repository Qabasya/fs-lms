import { createApi } from '../api.js';
import { esc } from '../utils.js';
import { confirmDialog } from '../../common/components/confirm-dialog.js';
import { zoneUrl } from '../zone-navigation.js';
import { guardSettingsForm } from './form-navigation.js';

function templateCard(key, type, custom, writable) {
    const stored = Boolean(custom?.subject || custom?.body);
    return `<form class="prof-card" data-email-template="${esc(key)}">
        <div class="prof-card-head"><h3>${esc(type.label)}</h3><span data-email-mode>${stored ? 'Переопределён' : 'По умолчанию'}</span></div>
        <p>Подстановки: ${Object.entries(type.placeholders).map(([token, label]) => `<code title="${esc(label)}">${esc(token)}</code>`).join(' ')}</p>
        <div class="fs-email-fields">
            <label class="fs-directory-field"><span>Тема письма</span><input name="subject" value="${esc(custom?.subject || '')}" placeholder="${esc(type.default_subject)}"${writable ? '' : ' readonly'}></label>
            <label class="fs-directory-field"><span>Текст письма (HTML)</span><textarea name="body" rows="8"${writable ? '' : ' readonly'}>${esc(custom?.body ?? type.default_body)}</textarea></label>
        </div>
        <div class="fs-directory-actions">
            ${writable ? `<button type="submit" class="prof-btn prof-btn-primary">Сохранить</button>
                <button type="button" class="prof-btn" data-email-reset${stored ? '' : ' disabled'}>Сбросить</button>` : ''}
            <button type="button" class="prof-btn" data-email-preview>Предпросмотр</button><span data-email-status role="status"></span>
        </div>
        <section data-email-result class="fs-email-preview" hidden aria-label="Предпросмотр письма"><h4></h4>
            <iframe sandbox="" tabindex="-1" title="Текст письма"></iframe></section>
    </form>`;
}

export function renderManageEmailTemplates(root, config, url) {
    const api = createApi(config);
    const index = zoneUrl(url, 'manage', 'manage-settings');
    const writes = new Set();
    const previews = new WeakMap();
    const snapshots = new Map();
    let disposed = false;
    let types = {};
    let edit;

    const draw = content => { root.innerHTML = `<div class="fs-manage">
        <nav class="fs-directory-views" aria-label="Настройки"><a data-manage-route="manage-settings" href="${esc(index)}">Все настройки</a><span aria-current="page">Шаблоны писем</span></nav>
        <div class="fs-email-cards">${content}</div>
    </div>`; };
    const values = form => ({ subject: form.elements.subject.value, body: form.elements.body.value });
    const remember = form => { snapshots.set(form, JSON.stringify(values(form))); };
    const dirty = () => [...snapshots].some(([form, saved]) => JSON.stringify(values(form)) !== saved);
    const navigation = guardSettingsForm({ busy: () => writes.size > 0, dirty, message: 'Уйти без сохранения изменений в шаблонах?' });
    const fallbackValues = (form, key) => {
        const { subject, body } = values(form);
        return { subject: subject.trim() || types[key].default_subject, body: body.trim() || types[key].default_body };
    };

    async function load() {
        root.setAttribute('aria-busy', 'true');
        draw('<p role="status">Загрузка шаблонов…</p>');
        try {
            const data = await api('getEmailTemplates');
            if (disposed) return;
            types = data.email_types;
            edit = data.edit && createApi(data.edit);
            draw(Object.entries(types).map(([key, type]) => templateCard(key, type, data.saved_templates[key], Boolean(edit))).join(''));
            root.querySelectorAll('form[data-email-template]').forEach(remember);
        } catch (error) {
            if (disposed) return;
            draw(`<p role="alert">${esc(error.message)}</p><button class="prof-btn" type="button" data-email-retry>Повторить загрузку</button>`);
            root.querySelector('[data-email-retry]').addEventListener('click', load);
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }

    async function write(form, action) {
        if (!edit || writes.has(form)) return;
        const key = form.dataset.emailTemplate;
        const status = form.querySelector('[data-email-status]');
        const reset = form.querySelector('[data-email-reset]');
        const saving = action === 'save';
        writes.add(form);
        const buttons = [...form.querySelectorAll('button:not(:disabled)')];
        try {
            if (!saving && (!await confirmDialog('Сбросить изменения в этом шаблоне?', 'Сбросить') || disposed)) return;
            buttons.forEach(button => { button.disabled = true; });
            form.setAttribute('aria-busy', 'true');
            const draft = values(form);
            const payload = saving ? { subject: draft.subject.trim() || types[key].default_subject, body: draft.body.trim() } : {};
            const original = JSON.stringify(values(form));
            const result = await edit(action, { type: key, ...payload });
            if (disposed) return;
            const mode = form.querySelector('[data-email-mode]');
            const saved = saving ? { subject: result.subject, body: result.body } : { subject: '', body: types[key].default_body };
            snapshots.set(form, JSON.stringify(saved));
            if (original === JSON.stringify(values(form))) {
                form.elements.subject.value = saved.subject;
                form.elements.body.value = saved.body;
            }
            mode.textContent = saving ? 'Переопределён' : 'По умолчанию';
            status.textContent = result.message;
        } catch (error) { if (!disposed) status.textContent = error.message; }
        finally {
            writes.delete(form);
            buttons.forEach(button => { button.disabled = false; });
            reset.disabled = form.querySelector('[data-email-mode]').textContent === 'По умолчанию';
            form.removeAttribute('aria-busy');
        }
    }

    async function preview(form) {
        const key = form.dataset.emailTemplate;
        const version = Symbol();
        previews.set(form, version);
        const status = form.querySelector('[data-email-status]');
        try {
            const result = await api('getEmailPreview', fallbackValues(form, key));
            if (disposed || previews.get(form) !== version) return;
            const panel = form.querySelector('[data-email-result]');
            panel.querySelector('h4').textContent = result.subject;
            panel.querySelector('iframe').srcdoc = `<!doctype html><meta charset="utf-8">
                <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:">
                ${result.html}`;
            panel.hidden = false;
        } catch (error) { if (!disposed && previews.get(form) === version) status.textContent = error.message; }
    }

    const submit = event => {
        if (!event.target.matches('form[data-email-template]')) return;
        event.preventDefault();
        write(event.target, 'save');
    };
    const click = event => {
        const form = event.target.closest('form[data-email-template]');
        if (!form) return;
        if (event.target.closest('[data-email-reset]')) write(form, 'reset');
        if (event.target.closest('[data-email-preview]')) preview(form);
    };
    root.addEventListener('submit', submit);
    root.addEventListener('click', click);
    load();

    return Object.assign(() => {
        disposed = true;
        root.removeEventListener('submit', submit);
        root.removeEventListener('click', click);
        navigation.dispose();
        root.removeAttribute('aria-busy');
        root.replaceChildren();
    }, { canLeave: navigation.canLeave });
}
