import { confirmPopover } from '../../common/components/popconfirm.js';
import { closeGradePop, openGradePopPositioned } from '../utils.js';

/** Hidden picker inputs and checkboxes participate in the dirty check as well. */
export function formSnapshot(form) {
    return JSON.stringify([...form.querySelectorAll('input, textarea, select, [data-field-picker]')].map(field => [field.value, field.checked]));
}

/** A form can be replaced only after an explicit discard of its draft. */
export function openProfileForm(pop, anchor, { busy = () => false, closeAnchor, dirty }) {
    const form = pop.querySelector('.gp-form');
    const initial = dirty ? null : formSnapshot(form);
    const isDirty = dirty || (() => formSnapshot(form) !== initial);
    let confirming = false;
    const discard = async (trigger = closeAnchor, next = closeGradePop) => {
        if (confirming || busy() || !closeAnchor.isConnected) return;
        if (isDirty()) {
            confirming = true;
            try {
                trigger.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                if (!await confirmPopover(trigger, 'Закрыть без сохранения изменений?', 'Не сохранять', { danger: true })) return;
            } finally { confirming = false; }
        }
        if (closeAnchor.isConnected && pop.classList.contains('open') && !busy()) next();
    };
    openGradePopPositioned(pop, anchor, { onDismiss: discard, restoreFocus: true });
    closeAnchor.focus({ preventScroll: true });
    return discard;
}
