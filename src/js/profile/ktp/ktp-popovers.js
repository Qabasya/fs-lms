/* ══════════════════════════════════════════════════════════════════════
   КТП: поповеры/меню размещённой темы (дедлайны, запись занятия, «⋮»).
   Стейта у модуля нет: `api` (шов расписания), `reload` (перерисовка ядра,
   loadCalendar) и `getThemes` (ленивое чтение тем) передаёт ядро.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, toast, openCtxMenu, openCtxMenuRaw, closeCtxMenu } from '../utils.js';
import { icoCalendar, icoSwap, icoTrash, icoCamera } from '../../common/icons.js';
import { topicChoices, toLocalInputValue, fromLocalInputValue } from './ktp-calendar-model.js';

/* ── Дедлайны работ занятия (T12.3, D13) ─────────────────────────────────
   Клик по размещённой теме → поповер со списком эффективных работ занятия +
   datetime-local на каждую (по умолчанию пусто = дедлайна нет). Доступно
   даже при lock КТП — дедлайны это delivery, не структура/расписание. */
export function attachDeadlinesClick(el, api) {
    let loading = false;
    el.addEventListener('click', async e => {
        e.stopPropagation(); // не запускать переход в плеер по клику на родительскую карточку
        if (loading) return;
        loading = true;
        try { await openDeadlinesPopover(el.dataset.glid, el, api); }
        finally { loading = false; }
    });
}

/** Клик по карточке занятия — переход в плеер курса (Этап 2, ★): та же ссылка,
    что у ученика (LearnerService::playerUrl). Занятие без контента — некликабельно.
    getThemes — колбек ядра, читает актуальные темы на момент клика. */
export function attachPlacedThemeClick(el, getThemes, beforeOpen = () => {}) {
    el.addEventListener('click', () => {
        const t = getThemes().find(x => String(x.group_lesson_id) === el.dataset.glid);
        if (t && t.player_url) { beforeOpen(t); window.location.href = t.player_url; }
    });
}

async function openDeadlinesPopover(glid, anchorEl, api) {
    let works;
    try {
        const res = await api('getDeadlines', { group_lesson_id: glid });
        works = res.works || [];
    } catch (e) { toast(e.message, 'error'); return; }
    if (!anchorEl.isConnected) return;

    const html = `
        <div class="wd-pop">
            <div class="ctx-title">Дедлайны работ</div>
            ${works.length ? works.map(w => `
                <div class="wd-row" data-work-id="${w.id}">
                    <span class="wd-title" data-tooltip-placement="anchor" data-tooltip="${esc(w.title)}">${esc(w.title)}</span>
                    <input type="datetime-local" class="wd-input" aria-label="Дедлайн: ${esc(w.title)}" value="${w.deadline ? toLocalInputValue(w.deadline) : ''}">
                </div>`).join('') : '<div class="wd-empty">На этом занятии нет работ.</div>'}
            ${works.length ? '<button type="button" class="prof-btn prof-btn-sm prof-btn-primary wd-save">Сохранить</button>' : ''}
        </div>`;
    openCtxMenuRaw(html, anchorEl);
    const menu = document.getElementById('profCtxMenu');
    const saveBtn = menu?.querySelector('.wd-save');
    if (!saveBtn) return;
    saveBtn.addEventListener('click', async () => {
        const deadlines = {};
        menu.querySelectorAll('.wd-row').forEach(row => {
            const val = row.querySelector('.wd-input').value;
            deadlines[row.dataset.workId] = val ? fromLocalInputValue(val) : '';
        });
        saveBtn.disabled = true;
        try {
            await api('saveDeadlines', { group_lesson_id: glid, deadlines: JSON.stringify(deadlines) });
            toast('Дедлайны сохранены');
            closeCtxMenu();
        } catch (e) { toast(e.message, 'error'); saveBtn.disabled = false; }
    });
}

/* ── Ссылка на запись занятия (модуль VideoLibrary) ───────────────────────
   Клик по карточке ведёт в плеер (там видно шаги урока), а клик по камере —
   правка/снятие ссылки записи (З3): авто-матч VideoLibrary мог не сработать,
   тогда ссылку вставляют руками. Ядро ничего не знает о VideoLibrary — просто
   хранит и отдаёт строку-указатель. Delivery, не структура — доступно при lock КТП. */
export function attachRecordingClick(el, api, reload) {
    el.addEventListener('click', e => {
        e.stopPropagation(); // не запускать переход в плеер по клику на родительскую карточку
        openRecordingPopover(el.dataset.glid, el, el.dataset.url || '', el.dataset.link || '', api, reload);
    });
}

/* Одно поле: сервер сам различает запись в хранилище (s3://, её ставит авто-привязка)
   и ссылку на облако (https://). */
function openRecordingPopover(glid, anchorEl, currentUrl, currentLink, api, reload) {
    const html = `
        <div class="wd-pop rec-pop">
            <div class="ctx-title">Запись занятия</div>
            <label class="rec-label" for="recValue">Ссылка на запись (https://… или s3://…)</label>
            <input type="text" id="recValue" class="wd-input rec-input" data-rec="recording" value="${esc(currentUrl || currentLink)}" placeholder="https://… или s3://bucket/key">
            <div class="rec-actions">
                <button type="button" class="prof-btn prof-btn-sm prof-btn-primary rec-save">Сохранить</button>
                ${currentUrl || currentLink ? '<button type="button" class="prof-btn prof-btn-sm rec-clear">Снять всё</button>' : ''}
            </div>
        </div>`;
    openCtxMenuRaw(html, anchorEl);
    const menu = document.getElementById('profCtxMenu');
    const saveBtn = menu?.querySelector('.rec-save');
    const clearBtn = menu?.querySelector('.rec-clear');
    if (!saveBtn) return;

    const save = async (clear) => {
        if (saveBtn.disabled) return;
        const params = { group_lesson_id: glid };
        menu.querySelectorAll('[data-rec]').forEach(input => { params[input.dataset.rec] = clear ? '' : input.value.trim(); });
        saveBtn.disabled = true;
        if (clearBtn) clearBtn.disabled = true;
        try {
            await api('setRecordingUrl', params);
            toast(clear ? 'Запись снята' : 'Сохранено');
            closeCtxMenu();
            await reload();
        } catch (e) {
            toast(e.message, 'error');
            saveBtn.disabled = false;
            if (clearBtn) clearBtn.disabled = false;
        }
    };

    saveBtn.addEventListener('click', () => save(false));
    clearBtn?.addEventListener('click', () => save(true));
}

export function openTopicPicker(anchor, themes, onPick, onCreate = null) {
    const { next, main, supplementary } = topicChoices(themes, anchor.dataset.start);
    const label = t => `${t.n} · ${t.topic || 'Без названия'}${t.lesson_draft ? ' (черновик)' : ''}`;
    const show = topics => openCtxMenu(anchor, topics.map(t => ({ v: t.group_lesson_id, label: label(t) })), onPick);
    if (!onCreate && !next && !supplementary.length) {
        if (main.length) show(main);
        else toast('Нет свободных тем');
        return;
    }
    const others = main.filter(t => t !== next);
    const entries = [];
    if (next) entries.push(`<div class="ctx-title">Следующая по программе</div>
        <button type="button" class="ctx-item on" data-next>${esc(label(next))}</button>`);
    if (others.length) entries.push(`<button type="button" class="ctx-item" data-main>${next ? 'Выбрать другую' : 'Основные темы'}</button>`);
    if (supplementary.length) entries.push('<button type="button" class="ctx-item" data-extra-topics>Дополнительные темы</button>');
    if (onCreate) entries.push('<button type="button" class="ctx-item" data-create-lesson>＋ Создать новый урок</button>');
    openCtxMenuRaw(entries.join(''), anchor);
    const menu = document.getElementById('profCtxMenu');
    menu?.querySelector('[data-create-lesson]')?.addEventListener('click', () => { closeCtxMenu(); onCreate(); });
    menu?.querySelector('[data-next]')?.addEventListener('click', () => {
        closeCtxMenu();
        onPick(next.group_lesson_id);
    });
    menu?.querySelector('[data-main]')?.addEventListener('click', () => show(others));
    menu?.querySelector('[data-extra-topics]')?.addEventListener('click', () => show(supplementary));
}

/* Старые продолжения можно убрать. Новые занятия получают отдельную тему. */
export function attachThemeActionsClick(btn, api, reload, onEdit, getPool, onReplace) {
    btn.addEventListener('click', e => {
        e.stopPropagation(); // не открывать поповер дедлайнов родительской темы
        openThemeActionsMenu(btn.dataset.glid, btn, api, reload, btn.dataset.kind, onEdit, '1' === btn.dataset.replace ? getPool : null, onReplace);
    });
}

export const broadcastActionLabel = disabled => disabled ? 'Включить трансляцию' : 'Без трансляции';

export async function changeLessonBroadcast(api, reload, glid, disabled) {
    try {
        await api('setLessonBroadcast', { group_lesson_id: glid, broadcast_disabled: disabled ? 0 : 1 });
        toast(disabled ? 'Трансляция включена' : 'Занятие без трансляции');
        await reload();
    } catch (e) { toast(e.message, 'error'); }
}

function openReplaceMenu(glid, anchorEl, pool, onReplace) {
    const items = pool.length
        ? pool.map(t => `<div class="ctx-item" data-pool="${t.group_lesson_id}">${esc(t.topic || 'Без названия')}</div>`).join('')
        : '<div class="ctx-item ctx-item--empty">В пуле нет тем без даты</div>';
    openCtxMenuRaw(`<div class="ctx-title">Выберите тему занятия</div>${items}`, anchorEl);
    document.getElementById('profCtxMenu')?.querySelectorAll('[data-pool]').forEach(item => item.addEventListener('click', () => {
        closeCtxMenu();
        if (anchorEl.isConnected) onReplace(glid, item.dataset.pool);
    }));
}

/* `onEdit(glid, anchor)` — только в индивидуальной группе: пункт «Изменить дату и время» (перенос занятия). */
function openThemeActionsMenu(glid, anchorEl, api, reload, kind, onEdit, getPool, onReplace) {
    const remove = 'remove' === kind;
    const items = [];
    if (onEdit) items.push(`<div class="ctx-item" data-act="edit">${icoCalendar(16)}Изменить дату и время</div>`);
    if (remove) items.push(`<div class="ctx-item" data-act="remove">${icoTrash(16)}Убрать продолжение</div>`);
    if (getPool) items.push(`<div class="ctx-item" data-act="replace">${icoSwap(16)}Заменить тему занятия…</div>`);
    if (anchorEl.dataset.broadcastDisabled !== undefined) items.push(`<div class="ctx-item" data-act="broadcast">${icoCamera(16)}${broadcastActionLabel(anchorEl.dataset.broadcastDisabled === '1')}</div>`);
    openCtxMenuRaw(items.join(''), anchorEl);
    const menu = document.getElementById('profCtxMenu');
    menu?.querySelectorAll('[data-act]').forEach(item => item.addEventListener('click', async () => {
        closeCtxMenu();
        if (!anchorEl.isConnected) return;
        const act = item.dataset.act;
        if ('edit' === act) { onEdit(glid, anchorEl); return; }
        if ('replace' === act) { openReplaceMenu(glid, anchorEl, getPool(), onReplace); return; }
        if ('broadcast' === act) { await changeLessonBroadcast(api, reload, glid, anchorEl.dataset.broadcastDisabled === '1'); return; }
        try {
            await api('removeContinuation', { group_lesson_id: glid });
            toast('Продолжение убрано');
            await reload();
        } catch (e) { toast(e.message, 'error'); }
    }));
}
