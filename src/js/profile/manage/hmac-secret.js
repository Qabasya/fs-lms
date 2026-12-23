import { esc } from '../utils.js';
import { configuredChip } from './status-chip.js';
import { copyToClipboard } from '../../common/utils.js';
import { confirmDialog } from '../../common/components/confirm-dialog.js';
import { beginBusy } from '../../common/components/busy.js';

export function hmacSecretHtml({ constant, envLabel, configured, editable, description }) {
    return `<div class="fs-config-key-row" data-hmac-secret>
        <div class="fs-config-key-head"><strong>${esc(constant)}</strong>${configuredChip(configured)}
            ${editable ? `<button class="prof-btn" type="button" data-hmac-generate>${configured ? 'Перегенерировать' : 'Сгенерировать'}</button>` : ''}</div>
        <p>${esc(description)}</p>
        ${editable ? `<div data-key-output hidden>
            <label class="fs-directory-field">Строка для wp-config.php<textarea rows="2" data-hmac-define readonly spellcheck="false"></textarea></label>
            <button type="button" class="prof-btn" data-hmac-copy="define">Скопировать</button>
            <label class="fs-directory-field">${esc(envLabel)}<input type="text" data-hmac-raw readonly spellcheck="false"></label>
            <button type="button" class="prof-btn" data-hmac-copy="raw">Скопировать</button>
        </div><span data-hmac-status role="status"></span>` : ''}
    </div>`;
}

export function hmacSecretValue(crypto = globalThis.crypto) {
    return Array.from(crypto.getRandomValues(new Uint8Array(32)), byte => byte.toString(16).padStart(2, '0')).join('');
}

export function wireHmacSecret(root, { constant, configured, disposed = () => false }) {
    const row = root.querySelector('[data-hmac-secret]');
    const generate = row?.querySelector('[data-hmac-generate]');
    if (!generate) return;
    const output = row.querySelector('[data-key-output]');
    const define = row.querySelector('[data-hmac-define]');
    const raw = row.querySelector('[data-hmac-raw]');
    const status = row.querySelector('[data-hmac-status]');
    generate.addEventListener('click', async () => {
        const release = beginBusy(row, { controls: [...row.querySelectorAll('button')] });
        if (!release) return;
        try {
            if (configured && (!await confirmDialog('При замене действующего секрета его нужно обновить одновременно на сайте и в сервисе. Сгенерировать новый?', 'Сгенерировать') || disposed())) return;
            if (disposed()) return;
            const value = hmacSecretValue();
            define.value = `define( '${constant}', '${value}' );`;
            raw.value = value;
            output.hidden = false;
            status.textContent = 'Секрет сгенерирован. Конфигурация не изменена.';
        } catch {
            if (!disposed()) status.textContent = 'Не удалось сгенерировать секрет.';
        } finally { release(); }
    });
    row.addEventListener('click', async event => {
        const button = event.target.closest('[data-hmac-copy]');
        if (!button) return;
        const field = button.dataset.hmacCopy === 'define' ? define : raw;
        if (!field.value) return;
        const copied = await copyToClipboard(field.value);
        if (disposed()) return;
        status.textContent = copied ? 'Скопировано.' : 'Не удалось скопировать. Выделите строку вручную.';
        if (!copied) { field.focus(); field.select(); }
    });
}
