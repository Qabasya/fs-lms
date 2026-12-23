import { esc, closeCtxMenu } from '../utils.js';
import { createApi } from '../api.js';
import { openMultiPicker, pickerButtonHtml } from '../picker.js';
import { renderToggle } from '../../common/components/toggle.js';
import { beginBusy } from '../../common/components/busy.js';
import { confirmDialog } from '../../common/components/confirm-dialog.js';
import { settingsAccordion } from './card.js';
import { settingsForms } from './settings-forms.js';
import { guardSettingsForm } from './form-navigation.js';
import { manageTable } from './table.js';
import { configuredChip, statusChip } from './status-chip.js';
import { hmacSecretHtml, wireHmacSecret } from './hmac-secret.js';

const hmacConstant = 'FS_LMS_AD_HMAC_SECRET';
const fullSyncWarning = 'Запустить полную синхронизацию по сохранённым настройкам? Будут созданы отсутствующие учётки, обновлены пароли и параметры AD, обработаны исключения. При включённой сверке лишние учётки будут отключены.';
const subjectLabel = keys => keys.length ? `Выбрано направлений: ${keys.length}` : 'Ничего не выбрано';
const disabled = value => value ? ' disabled' : '';
const count = (counts, key) => Number(counts?.[key] || 0);
const normalizedLogins = value => [...new Set(value.trim().toLowerCase().split(/[\s,;]+/u).filter(Boolean))];

export function adSettingsPayload(server, excluded, subjects, reconcile) {
    return {
        server_url: server.trim().replace(/\/+$/, ''),
        excluded_usernames: normalizedLogins(excluded).join('\n'),
        provision_subjects: [...subjects].map(String).sort(),
        reconcile_apply: reconcile ? '1' : '0',
    };
}

export function adSaveWarning(current, previous) {
    const old = new Set(normalizedLogins(previous.excluded_usernames));
    const added = normalizedLogins(current.excluded_usernames).filter(name => !old.has(name));
    const messages = [];
    if (added.length) messages.push(`Будут поставлены в очередь безвозвратные удаления доменных учёток (${added.length}). Ученики и доступ к сайту сохранятся.`);
    if (current.reconcile_apply === '1' && previous.reconcile_apply !== '1') messages.push('Сверка начнёт отключать лишние доменные учётки в управляемых OU.');
    return messages.length ? messages.join(' ') + ' Сохранить настройки?' : '';
}

export function adStatusHtml(status) {
    const counts = status.counts;
    return `<dl class="fs-ad-status">
        <dt>Последняя успешная доставка</dt><dd>${esc(status.last_delivery || '—')}</dd>
        <dt>В очереди</dt><dd>${count(counts, 'pending') + count(counts, 'failed')}</dd>
        <dt>Мёртвые задания</dt><dd>${count(counts, 'dead')}</dd>
        ${status.paused_until ? `<dt>Доставка</dt><dd>${statusChip('На паузе', 'no')} до ${esc(status.paused_until)}</dd>` : ''}
        ${status.last_error ? `<dt>Последняя ошибка</dt><dd>${esc(status.last_error)}</dd>` : ''}
        ${status.last_reconcile ? `<dt>Последняя сверка</dt><dd>${esc(status.last_reconcile)} — ${esc(status.last_reconcile_result)}</dd>` : ''}
    </dl>`;
}

export function adSyncSettingsHtml(data, url) {
    const edit = Boolean(data.edit);
    const certBadge = data.cert_status === 'missing' ? statusChip('Файл не найден', 'no') : configuredChip(data.cert_status === 'configured');
    const config = `<div class="fs-config-fields">
        <p>Сайт отправляет задания серверу AdSync в офисе. Если сервер недоступен, задания остаются в очереди до следующей попытки.</p>
        <form class="fs-config-fields" data-ad-config>
            <label class="fs-directory-field">Адрес сервера в офисе
                <input type="url" name="server_url" value="${esc(data.server_url)}" placeholder="https://…:8443"${disabled(!edit)}></label>
            <label class="fs-directory-field">Логины без синхронизации с AD
                <textarea name="excluded_usernames" rows="3"${disabled(!edit)}>${esc(data.excluded_usernames.join('\n'))}</textarea></label>
            <p>По одному логину на строку. Добавление логина безвозвратно удаляет доменную учётку через очередь. Ученики и их доступ на сайте сохраняются. Удаление логина из списка не восстанавливает учётку.</p>
            <div class="fs-directory-field"><span>Направления с доменными учётками</span>
                ${pickerButtonHtml(subjectLabel(data.provision_subjects), { ariaLabel: 'Направления с доменными учётками', popup: 'dialog', disabled: !edit || !data.subjects.length, className: 'kp-btn-sm', attrs: 'data-ad-subjects' })}</div>
            <p>Учётки создаются только по выбранным направлениям. Если ничего не выбрано, учётки не создаются.</p>
            <div class="fs-config-toggle">${renderToggle({ id: 'manage-ad-reconcile', name: 'reconcile_apply', label: 'Отключать лишние учётки', checked: data.reconcile_apply, disabled: !edit })}
                <label for="manage-ad-reconcile">Сверка: отключать лишние учётки</label></div>
            <p>В выключенном режиме сервер только записывает результат сверки в журнал.</p>
            ${edit ? '<div class="fs-directory-actions"><button type="submit" class="prof-btn prof-btn-primary">Сохранить</button><span data-settings-status role="status"></span></div>' : ''}
        </form>
        <div class="fs-config-key-row"><div class="fs-config-key-head"><strong>FS_LMS_AD_SERVER_CERT</strong>${certBadge}</div>
            <p>Путь к сертификату сервера (server.crt, без ключа) задаётся в wp-config.php. Файл размещается вне public_html.</p></div>
        ${hmacSecretHtml({ constant: hmacConstant, envLabel: 'Секрет для .env сервиса AdSync', configured: data.hmac_configured, editable: edit, description: 'Секрет подписи запросов сайта к серверу в офисе. В базе данных не хранится.' })}
    </div>`;
    const diagnostics = `<div class="fs-config-fields">
        <div data-ad-status>${adStatusHtml(data.status)}</div>
        <div class="fs-directory-actions"><button type="button" class="prof-btn" data-ad-refresh>Обновить статус</button><span data-ad-refresh-status role="status"></span></div>
        ${edit ? `<div class="fs-directory-actions">
            <button type="button" class="prof-btn" data-ad-action="check">Проверить соединение</button>
            <button type="button" class="prof-btn" data-ad-action="flush">Отправить сейчас</button>
            <button type="button" class="prof-btn" data-ad-action="retry"${disabled(!count(data.status.counts, 'dead'))}>Повторить мёртвые</button>
        </div><span data-ad-result role="status"></span>
        <div class="fs-config-key-row">
            <div class="fs-config-key-head"><strong>Полная синхронизация</strong><button type="button" class="prof-btn" data-ad-action="sync">Синхронизировать все учётки сейчас</button></div>
            <p>Используются сохранённые настройки. При ошибках обновления отключение лишних учёток пропускается.</p>
            <div data-ad-report hidden><p data-ad-progress role="status"></p><div data-ad-report-table></div></div>
        </div>` : ''}
    </div>`;
    return settingsAccordion('adsync', 'Синхронизация с доменом (AD)', config, '', { url })
        + settingsAccordion('adsync-diagnostics', 'Доставка и синхронизация AD', diagnostics, '', { url });
}

export function adReportHtml(rows) {
    const labels = { ok: ['Готово', 'ok'], pending: ['Ожидает', 'none'], error: ['Ошибка', 'no'], warning: ['Расхождение', 'saved'] };
    return manageTable({
        label: 'Результаты синхронизации AD', rows, empty: 'Нет учётных записей для обработки.',
        columns: [
            { label: 'Логин', key: 'username' },
            { label: 'Состояние', render: row => statusChip(...(labels[row.status] || [row.status, 'none'])) },
            { label: 'Результат', key: 'message' },
        ],
    });
}

/** Explicit phases; a failed network request stops the loop. A new start resumes server-side state. */
export async function runAdFullSync(request, onProgress) {
    let phase = 'start';
    let runId = '';
    let processed = -1;
    while (true) {
        const data = await request('sync', { phase, run_id: runId });
        onProgress(data, phase);
        if (data.skipped) throw new Error(data.skipped);
        if (phase === 'finish') return data;
        if (!data.run_id || (runId && data.run_id !== runId) || !Number.isInteger(data.processed) || !Number.isInteger(data.total)
            || data.processed < 0 || data.processed > data.total || (phase === 'step' && data.processed <= processed)) {
            throw new Error('Сервер не подтвердил прогресс синхронизации.');
        }
        runId = data.run_id;
        processed = data.processed;
        phase = processed >= data.total ? 'finish' : 'step';
    }
}

export function renderManageAdSync(root, config, url, _location, entry) {
    const read = createApi({ nonce: config.nonce, actions: { getSettings: entry.readAction } });
    const forms = settingsForms();
    let disposed = false;
    let busy = false;
    let statusVersion = 0;
    let statusData;
    let edit;
    let form;
    let selected = [];
    let subjectOptions = [];
    const guard = guardSettingsForm({ busy: () => busy });

    function drawStatus(status) {
        statusData = status;
        root.querySelector('[data-ad-status]').innerHTML = adStatusHtml(status);
        const retry = root.querySelector('[data-ad-action="retry"]');
        if (retry && !busy) retry.disabled = !count(status.counts, 'dead');
    }

    async function refreshStatus() {
        const version = ++statusVersion;
        const button = root.querySelector('[data-ad-refresh]');
        const info = root.querySelector('[data-ad-refresh-status]');
        button.disabled = true;
        info.textContent = 'Обновление…';
        try {
            const data = await read('getSettings', { status_only: 1 });
            if (disposed || version !== statusVersion) return;
            drawStatus(data.status);
            info.textContent = '';
        } catch (error) {
            if (!disposed && version === statusVersion) info.textContent = error.message || 'Не удалось обновить статус.';
        } finally { if (!disposed && version === statusVersion) button.disabled = busy; }
    }

    function mergeCounts(counts) {
        if (counts) drawStatus({ ...statusData, counts });
    }

    async function load() {
        root.setAttribute('aria-busy', 'true');
        root.innerHTML = '<p role="status">Загрузка AdSync…</p>';
        try {
            const data = await read('getSettings');
            if (disposed) return;
            statusData = data.status;
            root.innerHTML = adSyncSettingsHtml(data, url);
            if (!data.edit) return;
            edit = createApi(data.edit);
            form = root.querySelector('[data-ad-config]');
            subjectOptions = data.subjects.map(subject => ({ value: subject.key, label: subject.name + (subject.archived ? ' (архив)' : '') }));
            selected = data.provision_subjects.filter(key => subjectOptions.some(option => option.value === key));
            form.querySelector('[data-ad-subjects] .kp-txt').textContent = subjectLabel(selected);
            wireHmacSecret(root, { constant: hmacConstant, configured: data.hmac_configured, disposed: () => disposed });
            const fields = form.elements;
            forms.bind(form, payload => edit('save', payload), {
                read: () => adSettingsPayload(fields.namedItem('server_url').value, fields.namedItem('excluded_usernames').value, selected, fields.namedItem('reconcile_apply').checked),
                prepare: (current, previous) => JSON.stringify(current) === JSON.stringify(previous) ? null : current,
                confirm: async (current, previous) => {
                    const warning = adSaveWarning(current, previous);
                    return !warning || await confirmDialog(warning, 'Сохранить');
                },
                onSaved: (payload, result) => {
                    fields.namedItem('server_url').value = payload.server_url;
                    fields.namedItem('excluded_usernames').value = payload.excluded_usernames;
                    form.querySelector('[data-settings-status]').textContent = result.message || 'Сохранено.';
                    mergeCounts(result.counts);
                    refreshStatus();
                },
            });
        } catch (error) {
            if (!disposed) root.innerHTML = `<p role="alert">${esc(error.message || 'Не удалось загрузить настройки.')}</p><button class="prof-btn" type="button" data-ad-reload>Повторить загрузку</button>`;
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }

    async function click(event) {
        const button = event.target.closest('button');
        if (!button || button.disabled) return;
        if (button.matches('[data-ad-reload]')) { load(); return; }
        if (button.matches('[data-ad-refresh]')) { refreshStatus(); return; }
        if (!edit || busy || forms.canLeave.busy()) return;
        if (button.matches('[data-ad-subjects]')) {
            openMultiPicker(button, subjectOptions, selected, values => {
                if (disposed) return;
                selected = values;
                button.querySelector('.kp-txt').textContent = subjectLabel(selected);
            });
            return;
        }
        const action = button.dataset.adAction;
        if (!['check', 'flush', 'retry', 'sync'].includes(action)) return;
        closeCtxMenu();
        const release = beginBusy(root.querySelector('[data-ad-status]').parentElement, { controls: [...root.querySelectorAll('button, input, textarea')] });
        if (!release) return;
        busy = true;
        const result = root.querySelector('[data-ad-result]');
        const report = root.querySelector('[data-ad-report]');
        const progress = root.querySelector('[data-ad-progress]');
        const table = root.querySelector('[data-ad-report-table]');
        try {
            if (action === 'sync' && !await confirmDialog(fullSyncWarning, 'Синхронизировать')) return;
            if (disposed) return;
            if (action === 'sync') {
                report.hidden = false;
                table.innerHTML = '';
                progress.textContent = 'Проверяю соединение и собираю список учёток…';
                report.setAttribute('aria-busy', 'true');
                const finish = await runAdFullSync(edit, (data, phase) => {
                    if (disposed) return;
                    table.innerHTML = adReportHtml(data.rows || []);
                    progress.textContent = phase === 'finish' ? (data.ok ? 'Синхронизация завершена.' : 'Синхронизация завершена с замечаниями.') + ' ' + (data.message || '')
                        : `Обработано: ${data.processed} из ${data.total}.`;
                    mergeCounts(data.counts);
                });
                mergeCounts(finish.counts);
            } else {
                result.textContent = 'Выполняется…';
                const data = await edit(action);
                result.textContent = data.message || 'Готово.';
                mergeCounts(data.counts);
            }
        } catch (error) {
            if (!disposed) (action === 'sync' ? progress : result).textContent = (error.message || 'Нет ответа от сервера.')
                + (action === 'sync' ? ' Повторный запуск продолжит незавершённый прогон.' : '');
        } finally {
            if (!disposed) {
                report.removeAttribute('aria-busy');
                release();
                busy = false;
                root.querySelector('[data-ad-action="retry"]').disabled = !count(statusData.counts, 'dead');
                await refreshStatus();
            } else { release(); busy = false; }
        }
    }

    root.addEventListener('click', click);
    load();
    return Object.assign(() => {
        disposed = true;
        forms.dispose();
        guard.dispose();
        root.removeEventListener('click', click);
        root.replaceChildren();
    }, { canLeave: Object.assign(() => !busy && forms.canLeave(), { busy: () => busy || forms.canLeave.busy(), dirty: forms.canLeave.dirty }) });
}
