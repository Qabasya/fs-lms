import { confirmDialog } from '../../common/components/confirm-dialog.js';
import { csvCell, downloadCsv } from '../../common/csv-download.js';
import { createApi } from '../api.js';
import { fieldPickerHtml } from '../picker.js';
import { esc } from '../utils.js';
import { zoneUrl } from '../zone-navigation.js';
import { guardSettingsForm } from './form-navigation.js';

const credentialColumns = {
    student_name: 'Ученик',
    student_login: 'Логин',
    student_password: 'Пароль',
    parent_login: 'Родитель: логин',
    parent_password: 'Родитель: пароль',
};

const toCsv = rows => rows.map(row => row.map(csvCell).join(';')).join('\r\n') + '\r\n';

function importForm(data, directoryUrl) {
    if (!data.edit) return '<p>Загружать CSV может администратор.</p>';
    if (!data.subjects.length || !data.periods.length) return `<p>Для импорта нужны предмет и учебный период. Добавьте их в
        <a data-manage-route="manage-settings" href="${esc(directoryUrl)}">справочниках</a>.</p>`;
    const options = items => [{ value: '', label: 'Выберите' }, ...items.map(item => ({ value: item.key, label: item.name }))];
    return `<form data-csv-import>
        <fieldset class="fs-directory-field" data-csv-fields>
            <legend>Параметры импорта</legend>
            ${Object.entries(data.modes).map(([key, label]) => `<label><input type="radio" name="mode" value="${esc(key)}"${key === 'archive' ? ' checked' : ''}> ${esc(label)}</label>`).join('')}
            <p>Тип документа: паспорт или свидетельство о рождении.</p>
            <p data-csv-archive>В архивном режиме учётные записи не создаются. Колонки отчисления необязательны.</p>
            <p data-csv-enrolled hidden>Для зачисления заполните логин и пароль ученика и email родителя. Колонки отчисления пропускаются.</p>
            <label data-csv-email hidden><input name="send_emails" type="checkbox" disabled> Отправить родителям письма с данными для входа</label>
            <label class="fs-directory-field">Предмет${fieldPickerHtml(options(data.subjects), '', 'name="subject_key" aria-label="Предмет"')}</label>
            <label class="fs-directory-field">Учебный период${fieldPickerHtml(options(data.periods), '', 'name="period_id" aria-label="Учебный период"')}</label>
            <label class="fs-directory-field">CSV-файл<input name="file" type="file" accept=".csv" required></label>
            <div class="fs-directory-actions">
                <button class="prof-btn" type="submit" value="check">Проверить файл</button>
                <button class="prof-btn prof-btn-primary" type="submit" value="import">Импортировать</button>
            </div>
        </fieldset>
        <p data-csv-status role="status"></p>
    </form>
    <section data-csv-report class="prof-card" aria-label="Отчёт об импорте" tabindex="-1" hidden></section>`;
}

function importReport(report, subject, period) {
    const errors = Object.entries(report.errors || {});
    const preview = report.preview || [];
    const credentials = report.credentials || [];
    return `<h3>${report.dry_run ? 'Результаты проверки файла' : 'Результаты импорта'}</h3>
        <p>${esc(subject)} · ${esc(period)}</p>
        <ul><li>${report.dry_run ? 'Будет создано' : 'Создано'}: ${esc(report.created)}</li>
        <li>${report.dry_run ? 'Будет пропущено' : 'Пропущено'}: ${esc(report.skipped)}</li>
        <li>Ошибок: ${errors.length}</li></ul>
        ${errors.length ? `<ul>${errors.map(([row, error]) => `<li>Строка ${esc(row)}: ${esc(error)}</li>`).join('')}</ul>` : ''}
        ${report.dry_run && preview.length ? `<ol>${preview.map(item => `<li>${esc(item.label)} ·
            ${item.status === 'created' ? 'будет добавлена' : 'будет пропущена'}${item.note ? ` · ${esc(item.note)}` : ''}</li>`).join('')}</ol>` : ''}
        ${credentials.length ? `<h4>Учётные данные</h4>
            <button type="button" class="prof-btn" data-csv-credentials>Скачать логины и пароли (CSV)</button>
            <div class="fs-directory-scroll" role="region" aria-label="Учётные данные" tabindex="0"><table>
                <thead><tr>${Object.values(credentialColumns).map(label => `<th scope="col">${esc(label)}</th>`).join('')}</tr></thead>
                <tbody>${credentials.map(row => `<tr>${Object.keys(credentialColumns).map(key => `<td>${esc(row[key] ?? '')}</td>`).join('')}</tr>`).join('')}</tbody>
            </table></div>` : ''}`;
}

export function renderManageImport(root, config, url) {
    const api = createApi(config);
    const index = zoneUrl(url, 'manage', 'manage-settings');
    const directories = zoneUrl(url, 'manage', 'manage-settings', { tab: 'directories' });
    let data;
    let edit;
    let credentials = [];
    let busy = false;
    let disposed = false;
    let confirmed = '';

    const snapshot = form => {
        const { subject_key: subject, period_id: period, mode, send_emails: email, file } = form.elements;
        return JSON.stringify([subject.value, period.value, mode.value, email.checked, file.value]);
    };

    const draw = content => { root.innerHTML = `<div class="fs-manage">
        <nav class="fs-directory-views" aria-label="Настройки"><a data-manage-route="manage-settings" href="${esc(index)}">Все настройки</a><span aria-current="page">Импорт</span></nav>
        <section class="prof-card">${content}</section>
    </div>`; };

    async function load() {
        root.setAttribute('aria-busy', 'true');
        draw('<p role="status">Загрузка настроек импорта…</p>');
        try {
            data = await api('getImport');
            if (disposed) return;
            edit = data.edit && createApi(data.edit);
            draw(`<div class="prof-card-head"><h3>Импорт учеников из CSV</h3>
                <button class="prof-btn" type="button" data-csv-template>Скачать шаблон CSV</button></div>
                <p>Одна строка содержит данные ученика, родителя, группы и договора. Выбранные предмет и период применяются ко всем строкам.</p>
                ${importForm(data, directories)}`);
            const form = root.querySelector('[data-csv-import]');
            if (form) confirmed = snapshot(form);
        } catch (error) {
            if (disposed) return;
            draw(`<p role="alert">${esc(error.message)}</p><button class="prof-btn" type="button" data-csv-retry>Повторить загрузку</button>`);
            root.querySelector('[data-csv-retry]').addEventListener('click', load);
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }

    const change = event => {
        if (event.target.matches('[data-csv-import] [data-field-picker]')) event.target.removeAttribute('aria-invalid');
        if (event.target.name !== 'mode' || !event.target.matches('[data-csv-import] input')) return;
        const enrolled = event.target.value === 'enrolled';
        root.querySelector('[data-csv-archive]').hidden = enrolled;
        root.querySelector('[data-csv-enrolled]').hidden = !enrolled;
        root.querySelector('[data-csv-email]').hidden = !enrolled;
        event.target.form.elements.send_emails.disabled = !enrolled;
    };

    async function submit(event) {
        const form = event.target;
        if (!form.matches('[data-csv-import]')) return;
        event.preventDefault();
        if (!edit || busy) return;
        const { subject_key: subject, period_id: period, mode, send_emails: email, file } = form.elements;
        const status = root.querySelector('[data-csv-status]');
        const subjectName = data.subjects.find(item => item.key === subject.value)?.name;
        const periodName = data.periods.find(item => String(item.key) === period.value)?.name;
        if (!subjectName || !periodName) {
            const missing = subjectName ? period : subject;
            status.textContent = subjectName ? 'Выберите учебный период.' : 'Выберите предмет.';
            missing.setAttribute('aria-invalid', 'true');
            missing.focus();
            return;
        }
        const dryRun = event.submitter?.value !== 'import';
        const sendEmails = !dryRun && mode.value === 'enrolled' && email.checked;
        const params = {
            subject_key: subject.value, period_id: period.value, mode: mode.value,
            send_emails: sendEmails ? '1' : '0', dry_run: dryRun ? '1' : '0', file: file.files[0],
        };
        if (!params.file) return;
        const fields = root.querySelector('[data-csv-fields]');
        const panel = root.querySelector('[data-csv-report]');
        busy = true;
        try {
            if (!dryRun && (!await confirmDialog(sendEmails ? 'Импортировать записи и отправить письма родителям?' : 'Импортировать записи из файла?', 'Импортировать') || disposed)) return;
            fields.disabled = true;
            form.setAttribute('aria-busy', 'true');
            status.textContent = dryRun ? 'Проверка…' : 'Импорт…';
            const report = await edit('run', params);
            if (disposed) return;
            credentials = report.credentials || [];
            panel.innerHTML = importReport(report, subjectName, periodName);
            panel.hidden = false;
            panel.focus();
            status.textContent = dryRun ? 'Проверка завершена.' : 'Импорт завершён.';
            if (!dryRun) {
                file.value = '';
                confirmed = snapshot(form);
            }
        } catch (error) { if (!disposed) status.textContent = error.message; }
        finally {
            busy = false;
            fields.disabled = false;
            form.removeAttribute('aria-busy');
        }
    }

    const click = event => {
        if (event.target.closest('[data-csv-template]')) {
            downloadCsv('fs-lms-import-template.csv', toCsv([data.headers, ...data.examples]));
        }
        if (event.target.closest('[data-csv-credentials]')) {
            const keys = Object.keys(credentialColumns);
            downloadCsv('fs-lms-import-credentials.csv', toCsv([Object.values(credentialColumns), ...credentials.map(row => keys.map(key => row[key]))]));
        }
    };
    const navigation = guardSettingsForm({
        busy: () => busy,
        dirty: () => {
            const form = root.querySelector('[data-csv-import]');
            return Boolean(form && snapshot(form) !== confirmed);
        },
        message: 'Уйти без импорта выбранного файла?',
    });

    root.addEventListener('click', click);
    root.addEventListener('change', change);
    root.addEventListener('submit', submit);
    load();
    return Object.assign(() => {
        disposed = true;
        root.removeEventListener('click', click);
        root.removeEventListener('change', change);
        root.removeEventListener('submit', submit);
        navigation.dispose();
        root.removeAttribute('aria-busy');
        root.replaceChildren();
    }, { canLeave: navigation.canLeave });
}
