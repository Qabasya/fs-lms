import { esc } from '../utils.js';
import { confirmDialog } from '../../common/components/confirm-dialog.js';

const date = value => String(value || '').slice(0, 10).split('-').reverse().join('.');
const number = value => Number(value).toLocaleString('ru-RU');

export function archiveHtml() {
    return `<details class="prof-card fs-log-archive-card" data-log-archive>
        <summary class="prof-card-head"><h3>Архив журналов</h3></summary>
        <div class="fs-log-body">
            <p>Раз в месяц скачивайте архив и очищайте журналы. Остаются записи с начала прошлого месяца, события обучения архивируются целиком.</p>
            <ul class="fs-log-archive-list" data-archive-list></ul>
            <p data-archive-last hidden></p>
            <div class="fs-directory-actions">
                <button type="button" class="prof-btn prof-btn-primary prof-btn-sm" data-archive-export disabled>Скачать архив</button>
                <button type="button" class="prof-btn prof-btn-danger prof-btn-sm" data-archive-purge disabled>Очистить журналы</button>
                <button type="button" class="prof-btn prof-btn-sm" data-archive-refresh>Обновить</button>
            </div>
            <p>Восстановление из сохранённого ZIP: <code>wp fs-lms logs import архив.zip</code></p>
            <p role="status" data-archive-status></p>
        </div>
    </details>`;
}

export function mountLogArchive(root, api, {
    confirm = confirmDialog,
    download = url => window.location.assign(url),
    onPurge = () => {},
} = {}) {
    const list = root.querySelector('[data-archive-list]');
    const last = root.querySelector('[data-archive-last]');
    const status = root.querySelector('[data-archive-status]');
    const exportBtn = root.querySelector('[data-archive-export]');
    const purgeBtn = root.querySelector('[data-archive-purge]');
    const refreshBtn = root.querySelector('[data-archive-refresh]');
    let busy = false;
    let ready = false;
    let canPurge = false;
    let disposed = false;

    function updateButtons() {
        if (disposed) return;
        exportBtn.disabled = busy || !ready;
        purgeBtn.disabled = busy || !ready || !canPurge;
        refreshBtn.disabled = busy;
    }

    async function refresh() {
        ready = false;
        canPurge = false;
        updateButtons();
        try {
            const data = await api('getStatus');
            if (disposed) return false;
            list.innerHTML = data.channels.map(channel => `<li><strong>${esc(channel.label)}</strong>: ${number(channel.count)} ${channel.whole ? '(все записи)' : `(до ${esc(date(data.cutoff))})`}</li>`).join('');
            last.hidden = !data.last;
            if (data.last) {
                const total = Object.values(data.last.channels).reduce((sum, channel) => sum + Number(channel.count), 0);
                last.textContent = `Последний архив: ${date(data.last.exported_at)}, записей ${number(total)}`
                    + (data.last.purged_at ? `; очищено ${date(data.last.purged_at)}.` : '; журналы ещё не очищены.');
            } else last.textContent = '';
            canPurge = Boolean(data.can_purge);
            ready = true;
            return true;
        } catch (error) {
            if (!disposed) {
                list.innerHTML = '';
                last.hidden = true;
                status.textContent = error.message || String(error);
            }
            return false;
        } finally { updateButtons(); }
    }

    async function reload() {
        if (busy || disposed) return;
        busy = true;
        status.textContent = 'Загрузка состояния архива…';
        try {
            if (await refresh() && !disposed) status.textContent = '';
        } finally {
            busy = false;
            updateButtons();
        }
    }

    async function mutate(purge) {
        if (busy || !ready || disposed || (purge && !canPurge)) return;
        busy = true;
        updateButtons();
        let message = '';
        try {
            if (purge && (!await confirm('Удалить записи, вошедшие в последний архив? Убедитесь, что ZIP-файл скачан и сохранён. Восстановление возможно только из него.', 'Очистить журналы') || disposed)) return;
            status.textContent = purge ? 'Очистка журналов…' : 'Подготовка ZIP…';
            try {
                const data = await api(purge ? 'purgeArchive' : 'exportArchive');
                if (disposed) return;
                if (purge) {
                    const total = Object.values(data.deleted).reduce((sum, count) => sum + Number(count), 0);
                    message = `Удалено записей: ${number(total)}.`;
                    onPurge();
                } else {
                    if (!data.url) throw new Error('Ссылка на архив не получена.');
                    download(data.url);
                    message = 'Архив сформирован. Убедитесь, что ZIP-файл скачан и сохранён, прежде чем очищать журналы.';
                }
            } catch (error) { message = error.message || String(error); }
            if (!disposed) {
                const refreshed = await refresh();
                if (!disposed) status.textContent = refreshed ? message : `${message} ${status.textContent}`;
            }
        } finally {
            busy = false;
            updateButtons();
        }
    }

    const toggle = () => root.open ? reload() : undefined;
    const exportClick = () => mutate(false);
    const purgeClick = () => mutate(true);
    root.addEventListener('toggle', toggle);
    refreshBtn.addEventListener('click', reload);
    exportBtn.addEventListener('click', exportClick);
    purgeBtn.addEventListener('click', purgeClick);
    if (root.open) reload();

    return () => {
        disposed = true;
        root.removeEventListener('toggle', toggle);
        refreshBtn.removeEventListener('click', reload);
        exportBtn.removeEventListener('click', exportClick);
        purgeBtn.removeEventListener('click', purgeClick);
    };
}
