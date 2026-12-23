import { escapeHtml as esc } from '../utils.js';

/** Same input/label contract as UI/toggle.php; no jQuery needed for rendering. */
export function renderToggle({ id, label, name = '', checked = false, disabled = false, action = '' }) {
    return `<span class="fs-toggle${disabled ? ' is-readonly' : ''}">
        <input type="checkbox" role="switch" id="${esc(id)}" name="${esc(name)}" aria-label="${esc(label)}"${action ? ` data-toggle-action="${esc(action)}"` : ''}${checked ? ' checked' : ''}${disabled ? ' disabled' : ''}>
        <label class="fs-toggle-switch" for="${esc(id)}">${esc(label)}</label>
    </span>`;
}

export const ToggleComponent = {
    init() {
        const $ = jQuery;
        // Делегируем событие, чтобы работало и в динамических таблицах
        $(document).on('change', '.fs-toggle input[type="checkbox"]', function(e) {
            const $checkbox = $(this);
            const isChecked = $checkbox.is(':checked');
            const toggleName = $checkbox.attr('name');

            // Генерируем событие для внешних модулей
            $(document).trigger('fs-toggle-changed', {
                name: toggleName,
                value: isChecked,
                element: $checkbox
            });


            const $switch = $checkbox.next('.fs-toggle-switch');

        });
    }
};