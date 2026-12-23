import { esc } from '../utils.js';
import { configuredChip } from './status-chip.js';
import { createApi } from '../api.js';
import { copyToClipboard } from '../../common/utils.js';
import { beginBusy } from '../../common/components/busy.js';
import { confirmDialog } from '../../common/components/confirm-dialog.js';
import { renderToggle } from '../../common/components/toggle.js';
import { settingsAccordion } from './card.js';
import { settingsForms } from './settings-forms.js';
import { guardSettingsForm } from './form-navigation.js';

const save = '<div class="fs-directory-actions"><button type="submit" class="prof-btn prof-btn-primary">Сохранить</button><span data-settings-status role="status"></span></div>';
const locked = field => field.defined_in_config ? ' <small>(wp-config.php)</small>' : '';
const disabled = value => value ? ' disabled' : '';
const keyWarning = 'Смена ключа шифрования сделает ранее зашифрованные данные нечитаемыми. Сгенерировать новый ключ?';

export function coreConfigPatch(current, previous) {
    const patch = {};
    if (Object.hasOwn(current, 'test_env') && current.test_env !== previous.test_env) patch.test_env = current.test_env;
    if (Object.hasOwn(current, 'otp_bypass_code')) {
        if (current.clear_otp_bypass_code === '1') patch.otp_bypass_code = '';
        else if (current.otp_bypass_code.trim()) patch.otp_bypass_code = current.otp_bypass_code.trim();
    }
    return Object.keys(patch).length ? patch : null;
}

export function commitCoreConfig(_previous, current) {
    return Object.hasOwn(current, 'otp_bypass_code')
        ? { ...current, otp_bypass_code: '', clear_otp_bypass_code: '0' } : current;
}

function keyRow(type, name, configured, description, edit) {
    return `<div class="fs-config-key-row" data-config-key="${type}">
        <div class="fs-config-key-head"><strong>${name}</strong>${configuredChip(configured)}
            ${edit ? `<button class="prof-btn" type="button" data-generate-key>${configured ? 'Перегенерировать' : 'Сгенерировать'}</button>` : ''}</div>
        <p>${description}</p>
        ${edit ? `<div data-key-output hidden><label class="fs-directory-field">Строка для wp-config.php<textarea rows="2" readonly spellcheck="false"></textarea></label>
            <button type="button" class="prof-btn" data-copy-key>Скопировать</button></div><span role="status" data-key-status></span>` : ''}
    </div>`;
}

export function coreConfigHtml(data, url) {
    const test = data.test_env;
    const otp = data.otp_bypass_code;
    const editTest = Boolean(data.edit && test.editable);
    const editOtp = Boolean(data.edit && otp.editable);
    const environment = `<form class="fs-config-fields" data-core-config>
        <div class="fs-config-toggle">${renderToggle({ id: 'manage-test-env', label: 'Тестовое окружение', name: 'test_env', checked: test.value, disabled: !editTest })}
            <label for="manage-test-env">Тестовое окружение${locked(test)}</label></div>
        <p>Отключает капчу, ограничения частоты запросов и отправку email. Включайте только на тестовом стенде.</p>
        <label class="fs-directory-field">OTP Bypass Code${locked(otp)}
            <input type="password" name="otp_bypass_code" autocomplete="new-password" placeholder="${otp.configured ? 'Код задан' : 'Код не задан'}"${disabled(!editOtp)}></label>
        ${editOtp ? '<label><input type="checkbox" name="clear_otp_bypass_code"> Удалить сохранённый код</label><p>Пустое поле оставляет сохранённый код без изменений.</p>' : ''}
        ${editTest || editOtp ? save : ''}
    </form>`;
    const keys = `<div class="fs-config-fields"><p>Ключи не хранятся в базе данных. Скопируйте сгенерированную строку в <code>wp-config.php</code>.</p>
        ${keyRow('enc_key', 'FS_LMS_ENC_KEY', data.enc_key_set, 'Ключ шифрования персональных данных. Смена ключа делает ранее зашифрованные данные нечитаемыми.', data.edit)}
        ${keyRow('hash_salt', 'FS_LMS_HASH_SALT', data.hash_salt_set, 'Соль для хеширования IP-адресов и OTP-кодов.', data.edit)}</div>`;
    return settingsAccordion('config', 'Тестовое окружение', environment, '', { url })
        + settingsAccordion('encryption', 'Ключи шифрования', keys, '', { url });
}

export function consultationHtml(data, url) {
    return settingsAccordion('consultation', 'Ссылка на консультацию', `<form class="fs-config-fields" data-consultation-config>
        <label class="fs-directory-field">Ссылка на запись на консультацию
            <input type="url" name="consultation_url" value="${esc(data.consultation_url)}"${disabled(!data.edit)}></label>
        <p>Показывается по кнопке «Показать ответ» у заданий с ручной проверкой в тренажёре. Если поле пустое, приглашение не показывается.</p>
        ${data.edit ? save : ''}</form>`, '', { url });
}

function mountConfig(root, config, url, action, html, bind) {
    const api = createApi(config);
    const forms = settingsForms();
    let disposed = false;
    let loading = false;
    let pending = false;
    const generationGuard = guardSettingsForm({ busy: () => pending });
    async function load() {
        if (loading) return;
        loading = true;
        forms.reset();
        root.setAttribute('aria-busy', 'true');
        root.innerHTML = '<p role="status">Загрузка настроек…</p>';
        try {
            const data = await api(action);
            if (disposed) return;
            root.innerHTML = html(data, url);
            if (data.edit) bind(data, createApi(data.edit), forms, {
                disposed: () => disposed,
                busy: value => { pending = value; },
                isBusy: () => pending,
            });
        } catch (error) {
            if (!disposed) root.innerHTML = `<p role="alert">${esc(error.message)}</p><button class="prof-btn" data-config-retry type="button">Повторить загрузку</button>`;
        } finally {
            loading = false;
            if (!disposed) root.removeAttribute('aria-busy');
        }
    }
    const retry = event => { if (event.target.closest('[data-config-retry]')) load(); };
    root.addEventListener('click', retry);
    load();
    return Object.assign(() => {
        disposed = true;
        forms.dispose();
        generationGuard.dispose();
        root.removeEventListener('click', retry);
        root.replaceChildren();
    }, { canLeave: Object.assign(() => !pending && forms.canLeave(), { busy: () => pending || forms.canLeave.busy(), dirty: forms.canLeave.dirty }) });
}

export function renderManageConfigSettings(root, config, url) {
    return mountConfig(root, config, url, 'getConfigSettings', coreConfigHtml, (data, api, forms, state) => {
        const form = root.querySelector('[data-core-config]');
        if (data.test_env.editable || data.otp_bypass_code.editable) {
            forms.bind(form, payload => api('save', payload), {
                prepare: coreConfigPatch,
                commit: commitCoreConfig,
                onSaved: payload => {
                    if (!data.otp_bypass_code.editable) return;
                    const input = form.elements.namedItem('otp_bypass_code');
                    input.value = '';
                    if (Object.hasOwn(payload, 'otp_bypass_code')) input.placeholder = payload.otp_bypass_code ? 'Код задан' : 'Код не задан';
                    form.elements.namedItem('clear_otp_bypass_code').checked = false;
                },
            });
        }
        for (const row of root.querySelectorAll('[data-config-key]')) {
            const generate = row.querySelector('[data-generate-key]');
            const copy = row.querySelector('[data-copy-key]');
            const output = row.querySelector('[data-key-output]');
            const textarea = output.querySelector('textarea');
            const status = row.querySelector('[data-key-status]');
            const type = row.dataset.configKey;
            generate.addEventListener('click', async () => {
                if (state.isBusy()) return;
                const release = beginBusy(row, { controls: [generate, copy] });
                if (!release) return;
                state.busy(true);
                status.textContent = '';
                try {
                    const confirm = type === 'enc_key' && data.enc_key_set;
                    if (confirm && (!await confirmDialog(keyWarning, 'Сгенерировать') || state.disposed())) return;
                    let result;
                    try {
                        result = await api('generate', { type, confirm: confirm ? 1 : 0 });
                    } catch (error) {
                        if (confirm || type !== 'enc_key' || !error.message.includes('зашифрованные данные')) throw error;
                        if (!await confirmDialog(keyWarning, 'Сгенерировать') || state.disposed()) return;
                        result = await api('generate', { type, confirm: 1 });
                    }
                    if (state.disposed()) return;
                    textarea.value = result.define;
                    output.hidden = false;
                    status.textContent = 'Ключ сгенерирован. Конфигурация не изменена.';
                } catch (error) {
                    if (!state.disposed()) status.textContent = error.message || 'Не удалось сгенерировать ключ.';
                } finally {
                    release();
                    state.busy(false);
                }
            });
            copy.addEventListener('click', async () => {
                if (!textarea.value) return;
                const copied = await copyToClipboard(textarea.value);
                if (state.disposed()) return;
                status.textContent = copied ? 'Скопировано.' : 'Не удалось скопировать. Выделите строку вручную.';
                if (!copied) { textarea.focus(); textarea.select(); }
            });
        }
    });
}

export function renderManageConsultationSettings(root, config, url) {
    return mountConfig(root, config, url, 'getConsultationSettings', consultationHtml, (_data, api, forms) => {
        forms.bind(root.querySelector('[data-consultation-config]'), payload => api('save', payload), {
            prepare: (current, previous) => current.consultation_url === previous.consultation_url ? null : current,
        });
    });
}
