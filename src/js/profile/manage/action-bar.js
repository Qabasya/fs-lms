import { icoX } from '../../common/icons.js';
import { escapeHtml } from '../../common/utils.js';

/** Reuse the legacy selection and action handlers without duplicating mutation logic. */
export function mountActionBar(root, { rows, all, select, apply, canRun = () => true }) {
    const picker = root.querySelector(select);
    const submit = root.querySelector(apply);
    if (!picker || !submit) return () => {};
    const legacy = picker.closest('.fs-students-bulk-bar');
    if (!legacy) return () => {};
    const options = [...picker.options].filter(option => option.value && !option.disabled);
    if (!options.length) return () => {};
    const bar = document.createElement('div');
    bar.className = 'fs-action-bar';
    bar.setAttribute('role', 'group');
    bar.setAttribute('aria-label', 'Массовые действия');
    const status = document.createElement('span');
    status.className = 'fs-action-bar-count';
    status.setAttribute('role', 'status');
    bar.append(status);
    const labels = { export: 'Экспорт', expel: 'Отчислить', restore: 'Вернуть в заявки' };
    for (const option of options) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'prof-btn prof-btn-sm' + (option.value === 'expel' ? ' fs-text-danger' : '');
        button.textContent = labels[option.value] || option.textContent;
        button.dataset.bulkValue = option.value;
        bar.append(button);
    }
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'prof-icon-ghost fs-action-bar-close';
    close.setAttribute('aria-label', 'Снять выделение');
    close.innerHTML = icoX(18);
    bar.append(close);
    root.append(bar);
    legacy.classList.add('fs-action-bar-legacy');
    const controller = new AbortController();
    const { signal } = controller;
    const selected = () => [...root.querySelectorAll(rows)].filter(input => input.checked && !input.disabled);
    function draw() {
        const count = selected().length;
        status.textContent = 'Выбрано: ' + count;
        bar.dataset.visible = count ? '1' : '0';
        bar.inert = !count;
    }
    root.addEventListener('change', event => { if (event.target.matches(rows + ', ' + all)) draw(); }, { signal });
    bar.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button || !selected().length || !canRun() || root.querySelector('.fs-lms-modal:not(.hidden)') || submit.disabled) return;
        if (button === close) {
            for (const input of selected()) {
                input.checked = false;
                input.dispatchEvent(new Event('change', { bubbles: true }));
            }
            const header = root.querySelector(all);
            if (header) { header.checked = false; header.indeterminate = false; header.focus({ preventScroll: true }); }
            draw();
        } else if (button.dataset.bulkValue) {
            picker.value = button.dataset.bulkValue;
            submit.click();
        }
    }, { signal });
    draw();
    return () => {
        controller.abort();
        legacy.classList.remove('fs-action-bar-legacy');
        bar.remove();
    };
}

/** Shared markup for native SPA selection controls; keep domain handlers at the call site. */
export function actionBarHtml(count, commands, closeAttrs, extraAttrs = '') {
    return `<div class="fs-action-bar" ${extraAttrs} data-visible="${count ? '1' : '0'}" role="group" aria-label="Массовые действия"${count ? '' : ' inert'}><span class="fs-action-bar-count" data-action-count role="status">Выбрано: ${count}</span>${commands.map(command => `<button type="button" class="prof-btn prof-btn-sm${command.danger ? ' fs-text-danger' : ''}${command.primary ? ' prof-btn-primary' : ''}" ${command.attrs}>${escapeHtml(command.label)}</button>`).join('')}<button type="button" class="prof-icon-ghost fs-action-bar-close" ${closeAttrs} aria-label="Снять выделение">${icoX(18)}</button></div>`;
}

export function updateActionBar(bar, count) {
    if (!bar) return;
    bar.dataset.visible = count ? '1' : '0';
    bar.inert = !count;
    bar.querySelector('[data-action-count]').textContent = 'Выбрано: ' + count;
}
