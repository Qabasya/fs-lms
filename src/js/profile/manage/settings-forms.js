import { beginBusy } from '../../common/components/busy.js';
import { guardSettingsForm } from './form-navigation.js';

/** Read successful controls, including the cabinet's button-based selects and explicit checkboxes. */
export function readSettingsForm(form) {
    const values = {};
    for (const field of form.elements) {
        if (!field.name || field.matches(':disabled') || (field.type === 'button' && !field.matches('[data-field-picker]')) || ['submit', 'reset', 'fieldset', 'file'].includes(field.type)) continue;
        values[field.name] = field.type === 'checkbox' ? (field.checked ? '1' : '0') : field.value;
    }
    return values;
}

/** All mounted forms have independent snapshots and write locks, one navigation guard. */
export function settingsForms() {
    const forms = new Map();
    const pending = new Set();
    const changed = (a, b) => JSON.stringify(a) !== JSON.stringify(b);
    const guard = guardSettingsForm({
        busy: () => pending.size > 0,
        dirty: () => [...forms.values()].some(item => item.dirty(item.read(), item.saved)),
        message: 'Уйти без сохранения изменений в настройках?',
    });

    function bind(form, save, { read = () => readSettingsForm(form), prepare = current => current,
        dirty = changed, commit = (_previous, current) => current, confirm, onSaved = () => {} } = {}) {
        if (!save) return;
        const item = { read, dirty, saved: read(), submit: null };
        const status = form.querySelector('[data-settings-status]');
        item.submit = async event => {
            event.preventDefault();
            if (pending.has(form) || !form.reportValidity()) return;
            const current = read();
            const payload = prepare(current, item.saved);
            if (!payload) { status.textContent = 'Нет изменений.'; return; }
            const release = beginBusy(form, { controls: [...form.elements] });
            if (!release) return;
            pending.add(form);
            status.textContent = 'Сохранение…';
            status.classList?.remove('is-error');
            try {
                if (confirm && !await confirm(payload, item.saved)) {
                    status.textContent = 'Сохранение отменено.';
                    return;
                }
                const result = await save(payload);
                item.saved = commit(item.saved, current, payload);
                status.textContent = 'Сохранено.';
                onSaved(payload, result);
            } catch (error) {
                status.textContent = error.message || 'Не удалось сохранить настройки.';
                status.classList?.add('is-error');
            } finally {
                pending.delete(form);
                release();
            }
        };
        forms.set(form, item);
        form.addEventListener('submit', item.submit);
    }

    function reset() {
        forms.forEach((item, form) => form.removeEventListener('submit', item.submit));
        forms.clear();
    }

    return { bind, reset, canLeave: guard.canLeave, dispose() { reset(); guard.dispose(); } };
}
