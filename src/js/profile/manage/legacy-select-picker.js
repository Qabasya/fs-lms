import { fieldPickerHtml, setFieldPickerOptions } from '../picker.js';
import { esc, closeCtxMenu } from '../utils.js';

const labels = {
    period_filter: 'Учебный период', subject_key: 'Предмет', teacher_id: 'Преподаватель',
    group_type: 'Тип группы', room_id: 'Кабинет',
    record_id: 'Из группы', group_id: 'В группу', reason: 'Причина',
    event_id: 'Экзамен', school: 'Школа', session_id: 'Сеанс',
};

export function selectPickerModel(select) {
    const options = [...select.options].filter(option => !option.disabled && !(option.parentElement?.tagName === 'OPTGROUP' && option.parentElement.disabled))
        .map(option => ({ value: option.value, label: option.textContent.trim() }));
    return { options, value: select.value, label: select.selectedOptions[0]?.textContent.trim() || '—', disabled: select.disabled };
}

/** A legacy select remains the actual form field (including jQuery writes and validation). */
export function mountLegacySelectPickers(root) {
    const pairs = new Map();
    let active = true;
    function sync() {
        if (!active) return;
        for (const select of root.querySelectorAll('select:not([multiple])')) {
            let picker = pairs.get(select);
            const model = selectPickerModel(select);
            if (!picker) {
                const label = select.getAttribute('aria-label') || select.labels?.[0]?.textContent.trim() || labels[select.name]
                    || (select.classList.contains('js-day-start') ? 'Начало занятия' : select.classList.contains('js-day-end') ? 'Конец занятия' : 'Кабинет');
                select.insertAdjacentHTML('afterend', fieldPickerHtml(model.options, model.value, `aria-label="${esc(label)}"`, 'kp-btn-sm fs-legacy-picker'));
                picker = select.nextElementSibling;
                select.setAttribute('data-cabinet-select', '');
                select.tabIndex = -1;
                select.hidden = true;
                if (select.id) {
                    picker.id = `${select.id}-picker`;
                    for (const label of select.labels || []) if (label.htmlFor === select.id) label.htmlFor = picker.id;
                }
                picker.title = select.title;
                pairs.set(select, picker);
                picker.addEventListener('change', () => {
                    if (select.disabled) return;
                    select.value = picker.value;
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                    sync();
                });
                select.addEventListener('invalid', event => {
                    event.preventDefault();
                    picker.setAttribute('aria-invalid', 'true');
                    picker.setAttribute('aria-description', select.validationMessage);
                    if (!root.querySelector('[aria-invalid="true"]:focus')) picker.focus();
                });
            }
            if (picker.dataset.fieldPicker !== JSON.stringify(model.options) || picker.value !== model.value) {
                setFieldPickerOptions(picker, model.options, model.value);
                picker.value = model.value;
            }
            const text = picker.querySelector('.kp-txt');
            if (text.textContent !== model.label) text.textContent = model.label;
            if (picker.disabled !== model.disabled) picker.disabled = model.disabled;
            if (select.validity.valid) {
                picker.removeAttribute('aria-invalid');
                picker.removeAttribute('aria-description');
            }
        }
        for (const [select, picker] of pairs) if (!root.contains(select)) { picker.remove(); pairs.delete(select); }
        if (root.classList.contains('hidden') && [...pairs.values()].some(picker => picker.getAttribute('aria-expanded') === 'true')) closeCtxMenu();
    }
    const afterUpdate = () => queueMicrotask(sync);
    // Legacy modal controllers call .val() directly, then change the modal/row classes.
    const observer = new MutationObserver(sync);
    sync();
    observer.observe(root, { subtree: true, childList: true, attributes: true, attributeFilter: ['class', 'disabled', 'selected'] });
    root.addEventListener('click', sync, true);
    root.addEventListener('click', afterUpdate);
    root.addEventListener('change', afterUpdate);
    root.addEventListener('reset', afterUpdate);
    return () => {
        active = false;
        observer.disconnect();
        if ([...pairs.values()].some(picker => picker.getAttribute('aria-expanded') === 'true')) closeCtxMenu();
        root.removeEventListener('click', sync, true);
        root.removeEventListener('click', afterUpdate);
        root.removeEventListener('change', afterUpdate);
        root.removeEventListener('reset', afterUpdate);
    };
}
