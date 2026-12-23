import { esc, closeCtxMenu } from '../utils.js';
import { configuredChip } from './status-chip.js';
import { createApi } from '../api.js';
import { fieldPickerHtml } from '../picker.js';
import { beginBusy } from '../../common/components/busy.js';
import { settingsAccordion } from './card.js';
import { manageTable } from './table.js';
import { guardSettingsForm } from './form-navigation.js';
import { hmacSecretHtml, wireHmacSecret } from './hmac-secret.js';

const hmacConstant = 'FS_LMS_VIDEO_HMAC_SECRET';

export function videoSettingsHtml(data, url) {
    const body = `<div class="fs-config-fields">
        <p>Сервис fs-video-uploader присылает регистрацию записей после загрузки в S3. Ученики получают временные ссылки из приватного бакета.</p>
        ${hmacSecretHtml({ constant: hmacConstant, envLabel: 'LMS_HMAC_SECRET в .env сервиса fs-video-uploader', configured: data.hmac_configured,
        editable: Boolean(data.edit), description: 'Секрет для HMAC-подписи запросов сервиса к WordPress. В базе данных не хранится.' })}
        ${data.constants.map(item => `<div class="fs-config-key-row">
            <div class="fs-config-key-head"><strong>${esc(item.name)}</strong>${configuredChip(item.configured)}</div>
            ${item.value ? `<code>${esc(item.value)}</code>` : ''}<p>${esc(item.description)}</p>
        </div>`).join('')}
        ${data.edit ? `<div class="fs-config-key-row">
            <div class="fs-config-key-head"><strong>groups.yaml для fs-video-uploader</strong>
            <button type="button" class="prof-btn" data-video-export>Экспорт YAML</button></div>
            <p>Группы с назначенным курсом и преподавателем, а также личные папки преподавателей для индивидуальных занятий.</p>
            <span data-video-export-status role="status"></span>
        </div>` : ''}
    </div>`;
    const missing = data.edit ? settingsAccordion('s3-pending', 'Занятия без записи', `<div class="fs-config-fields">
        <p>Проведённые занятия без записи. Выберите непривязанную запись или укажите ссылку вручную.</p>
        <div class="fs-directory-actions"><button type="button" class="prof-btn" data-video-refresh>Обновить список</button><span data-video-list-status role="status"></span></div>
        <div data-video-pending></div></div>`, '', { url }) : '';
    return settingsAccordion('s3', 'Видеозаписи занятий (S3)', body, '', { url }) + missing;
}

function recordingOptions(lesson) {
    return [{ value: '', label: 'Выберите запись…' }, ...lesson.candidates.map(item => ({
        value: String(item.id),
        label: [item.group_name, item.s3_key, item.recorded_at].filter(Boolean).join(' · '),
    }))];
}

export function pendingVideoHtml(data, drafts = new Map()) {
    return manageTable({
        label: 'Занятия без записи', rows: data.lessons,
        empty: 'Занятий без записи нет.',
        rowAttrs: lesson => ({ 'data-video-lesson': lesson.id }),
        columns: [
            { label: 'Группа', key: 'group_name' },
            { label: 'Дата и время', key: 'scheduled_at' },
            { label: 'Тема', key: 'topic' },
            { label: 'Запись', render: lesson => {
                const draft = drafts.get(String(lesson.id)) || {};
                return `<div class="fs-video-row-fields">
                    ${lesson.candidates.length ? `<div class="fs-video-row-control">${fieldPickerHtml(recordingOptions(lesson), draft.recording || '', 'data-video-recording aria-label="Выберите запись"', 'kp-btn-sm')}
                        <button class="prof-btn" type="button" data-video-attach>Привязать</button></div>` : '<p>Непривязанных записей нет.</p>'}
                    <div class="fs-video-row-control"><label class="fs-directory-field"><input type="text" data-video-url aria-label="Ссылка на запись" placeholder="https://… или s3://bucket/key" value="${esc(draft.url || '')}"></label>
                        <button class="prof-btn" type="button" data-video-save-url>Сохранить ссылку</button></div>
                    <span data-video-row-status role="status"></span>
                </div>`;
            } },
        ],
    });
}

export function recordingPayload(row, action) {
    const id = row.dataset.videoLesson;
    if (action === 'attach') {
        const recording = row.querySelector('[data-video-recording]')?.value;
        return recording ? { group_lesson_id: id, recording_id: recording } : null;
    }
    const url = row.querySelector('[data-video-url]').value.trim();
    return url ? { group_lesson_id: id, recording_url: url } : null;
}

function pendingDrafts(list) {
    return new Map([...list.querySelectorAll('[data-video-lesson]')].map(row => [row.dataset.videoLesson, {
        recording: row.querySelector('[data-video-recording]')?.value || '',
        url: row.querySelector('[data-video-url]').value,
    }]));
}

function downloadYaml(yaml) {
    const href = URL.createObjectURL(new Blob([yaml], { type: 'text/yaml' }));
    const link = document.createElement('a');
    link.href = href;
    link.download = 'groups.yaml';
    document.body.append(link);
    try { link.click(); }
    finally { link.remove(); setTimeout(() => URL.revokeObjectURL(href), 1000); }
}

export function renderManageVideoSettings(root, config, url, _location, entry) {
    const read = createApi({ nonce: config.nonce, actions: { getSettings: entry.readAction } });
    let disposed = false;
    let loading = false;
    let busy = false;
    let stale = false;
    let edit;
    let list;
    let listStatus;
    let refresh;
    const guard = guardSettingsForm({
        busy: () => busy,
        dirty: () => Boolean(list && [...pendingDrafts(list).values()].some(draft => draft.recording || draft.url.trim())),
        message: 'Уйти без сохранения ссылки или выбранной записи?',
    });

    async function loadPending(savedId = null) {
        if (loading) return;
        loading = true;
        const drafts = pendingDrafts(list);
        if (savedId !== null) drafts.delete(savedId);
        refresh.disabled = true;
        listStatus.textContent = 'Загрузка занятий…';
        const release = beginBusy(list, { controls: [...list.querySelectorAll('button, input')] });
        try {
            const data = await edit('getPending');
            if (disposed) return;
            closeCtxMenu();
            list.innerHTML = pendingVideoHtml(data, drafts);
            const lostSelection = data.lessons.some(lesson => {
                const selected = drafts.get(String(lesson.id))?.recording;
                return selected && !lesson.candidates.some(item => String(item.id) === selected);
            });
            listStatus.textContent = (data.count ? `Без записи: ${data.count} (в списке: ${data.lessons.length})` : 'Нет занятий без записи.')
                + (lostSelection ? ' Некоторые выбранные записи уже недоступны. Выберите их заново.' : '');
            stale = false;
        } catch (error) {
            if (disposed) return;
            stale = true;
            if (savedId !== null) {
                list.querySelector(`[data-video-lesson="${savedId}"]`)?.remove();
                listStatus.textContent = 'Изменения сохранены. Не удалось обновить список — нажмите «Обновить список».';
            } else listStatus.textContent = error.message || 'Не удалось загрузить список.';
        } finally {
            loading = false;
            release?.();
            if (!disposed) {
                refresh.disabled = false;
                if (stale) list.querySelectorAll('[data-video-attach], [data-video-save-url]').forEach(button => { button.disabled = true; });
            }
        }
    }

    async function load() {
        root.setAttribute('aria-busy', 'true');
        root.innerHTML = '<p role="status">Загрузка S3…</p>';
        try {
            const data = await read('getSettings');
            if (disposed) return;
            root.innerHTML = videoSettingsHtml(data, url);
            if (!data.edit) return;
            edit = createApi(data.edit);
            wireHmacSecret(root, { constant: hmacConstant, configured: data.hmac_configured, disposed: () => disposed });
            list = root.querySelector('[data-video-pending]');
            listStatus = root.querySelector('[data-video-list-status]');
            refresh = root.querySelector('[data-video-refresh]');
            loadPending();
        } catch (error) {
            if (!disposed) root.innerHTML = `<p role="alert">${esc(error.message || 'Не удалось загрузить настройки.')}</p><button class="prof-btn" data-video-retry type="button">Повторить загрузку</button>`;
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }

    async function click(event) {
        const button = event.target.closest('button');
        if (!button || button.disabled) return;
        if (button.matches('[data-video-retry]')) { load(); return; }
        if (button.matches('[data-video-refresh]')) { if (!busy) loadPending(); return; }
        if (!edit || busy) return;
        if (button.matches('[data-video-export]')) {
            const release = beginBusy(button, { controls: [button] });
            if (!release) return;
            const status = root.querySelector('[data-video-export-status]');
            busy = true;
            try {
                status.textContent = 'Подготовка файла…';
                const data = await edit('exportGroups');
                if (disposed) return;
                downloadYaml(data.yaml);
                status.textContent = `Файл готов. Пропущено групп: ${data.skipped}; преподавателей: ${data.teachers}.`;
            } catch (error) { if (!disposed) status.textContent = error.message; }
            finally { busy = false; release(); }
            return;
        }
        const action = button.matches('[data-video-attach]') ? 'attach' : button.matches('[data-video-save-url]') ? 'setUrl' : null;
        if (!action || loading || stale) return;
        const row = button.closest('[data-video-lesson]');
        const status = row.querySelector('[data-video-row-status]');
        const payload = recordingPayload(row, action);
        if (!payload) { status.textContent = action === 'attach' ? 'Выберите запись.' : 'Укажите ссылку.'; return; }
        const release = beginBusy(row, { controls: [...row.querySelectorAll('button, input')] });
        if (!release) return;
        busy = true;
        status.textContent = 'Сохранение…';
        try {
            await edit(action, payload);
            if (!disposed) {
                release();
                await loadPending(row.dataset.videoLesson);
            }
        } catch (error) {
            if (!disposed) {
                stale = error instanceof TypeError || error.message === 'Ошибка запроса';
                status.textContent = stale ? 'Не удалось подтвердить сохранение. Обновите список перед повтором.' : (error.message || 'Не удалось сохранить запись.');
            }
        } finally {
            busy = false;
            release();
            if (!disposed && stale) list.querySelectorAll('[data-video-attach], [data-video-save-url]').forEach(control => { control.disabled = true; });
        }
    }

    root.addEventListener('click', click);
    load();
    return Object.assign(() => {
        disposed = true;
        guard.dispose();
        root.removeEventListener('click', click);
        root.replaceChildren();
    }, { canLeave: guard.canLeave });
}
