import { esc, toast } from '../utils.js';

/** Единственный PDF выводится после списка задач. URL уже проверяемые, выдаются сервером. */
export function scanCard(scan, { editable = false, approved = false, maxBytes = 8 * 1024 * 1024 } = {}) {
    if (!scan && !editable) return '';
    const size = scan ? `${(scan.size / 1024 / 1024).toLocaleString('ru-RU', { maximumFractionDigits: 2, minimumFractionDigits: 0 })} МБ` : '';
    return `<section class="sum-task wr-exam-scan">
        <h3 class="wr-exam-scan__title">Скан экзаменационной работы</h3>
        ${scan ? `<p><a href="${esc(scan.open_url)}" target="_blank" rel="noopener noreferrer">${esc(scan.name)}</a> <span>${size}</span></p>
            <div class="wr-exam-scan__actions"><a class="prof-btn prof-btn-sm" href="${esc(scan.open_url)}" target="_blank" rel="noopener noreferrer">Открыть</a>
            <a class="prof-btn prof-btn-sm" href="${esc(scan.download_url)}">Скачать</a></div>` : '<p>Скан ещё не загружен.</p>'}
        ${editable ? `<p>Один PDF-файл, до ${Math.round(maxBytes / 1024 / 1024)} МБ.</p>
            ${approved ? '<label class="wr-exam-scan__reason">Причина замены<textarea rows="1" maxlength="500" data-scan-reason></textarea></label>' : ''}
            <input type="file" accept="application/pdf,.pdf" data-scan-input hidden>
            <button type="button" class="prof-btn prof-btn-primary prof-btn-sm" data-scan-upload>${scan ? 'Заменить файл' : 'Добавить файл'}</button>` : ''}
        </section>`;
}

export function wireScanUpload(root, detail, upload, onSaved, onError) {
    const button = root.querySelector('[data-scan-upload]');
    const input = root.querySelector('[data-scan-input]');
    if (!button || !input) return;
    const reason = () => root.querySelector('[data-scan-reason]')?.value.trim() || '';
    button.addEventListener('click', () => {
        if (detail.approved_at && !reason()) {
            toast('Укажите причину замены скана', 'error');
            return;
        }
        input.click();
    });
    input.addEventListener('change', async () => {
        const file = input.files?.[0];
        input.value = '';
        if (!file) return;
        if (!/\.pdf$/i.test(file.name) || file.size > detail.scan_max_bytes || file.size === 0) {
            toast('Выберите PDF допустимого размера', 'error');
            return;
        }
        button.disabled = true;
        button.textContent = 'Загрузка…';
        try {
            await upload('uploadScan', { attempt_id: detail.attempt_id, result_version: detail.result_version, scan: file, reason: reason() });
            toast('Скан сохранён');
            onSaved();
        } catch (error) {
            onError(error);
            button.disabled = false;
            button.textContent = detail.scan ? 'Заменить файл' : 'Добавить файл';
        }
    });
}
