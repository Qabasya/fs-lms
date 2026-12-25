/* ══════════════════════════════════════════════════════════════════════
   Экран «Группы» (Эпик 10 T10.7) — ростер выбранной группы.
   Источник: window.fsProfile.{groups, roster:{nonce,actions}, ajax.url}.
   Показывает активных учеников (PII-safe snapshot-имена) и их индивидуальные
   занятия; здесь же создаются индивидуальные занятия (перенос из журнала).
   Клик по группе в сайдбаре открывает этот экран (см. app.js openGroupsFor).
   Клик по карточке ученика — его «Сводка» по этой группе (Tasks.md п. 3).
   ══════════════════════════════════════════════════════════════════════ */

import { esc, toast, firstWord, emptyState, fmtDate, profileUrl } from './utils.js';
import { icoUsers } from '../common/icons.js';
import { createApi, apiReadEpoch } from './api.js';
import { openIndiModal } from './indi-modal.js';

const STATUS_LABEL = { scheduled: 'запланировано', done: 'проведено', cancelled: 'отменено' };

let root = null;
let state = null;
let api = null;
let requestedGroup = null;
let requestVersion = 0;

export function renderGroups(r, handlers = {}) {
    root = r;
    const p = window.fsProfile || {};
    state = {
        groups:   Array.isArray(p.groups) ? p.groups : [],
        cfg:      p.roster || null,
        groupId:  p.groups?.find(g => String(g.id) === String(requestedGroup))?.id ?? p.groups?.[0]?.id ?? null,
        data:     null,
        handlers,
    };
    requestedGroup = null;
    api = createApi(state.cfg, { share: ['getRoster'] });
    if (!state.groups.length || !state.cfg) { root.innerHTML = empty('Нет групп', 'За вами не закреплены группы.'); return; }
    load();
}

/** Вызывается из сайдбара (app.js) при выборе группы. */
export function setGroupsGroup(gid) {
    if (!state) { requestedGroup = gid; return; }
    if (state.groupId === gid && state.loading && state.readEpoch === apiReadEpoch()) return;
    state.groupId = gid;
    load();
}

export function refreshGroupsIfChanged() {
    if (state?.cfg && state.groupId && state.readEpoch !== apiReadEpoch()) load();
}

async function load() {
    const currentState = state;
    const version = ++requestVersion;
    const gid = state.groupId;
    const current = () => currentState === state && version === requestVersion && gid === state.groupId;
    state.data = null;
    state.readEpoch = apiReadEpoch();
    if (!gid) { root.innerHTML = empty('Нет группы', ''); return; }
    state.loading = true;
    root.innerHTML = '<div class="prof-roster"><div class="rev-loading">Загрузка…</div></div>';
    try {
        const data = await api('getRoster', { group_id: gid });
        if (!current()) return;
        state.data = data;
        render();
    } catch (e) {
        if (current()) root.innerHTML = empty('Не удалось загрузить ростер', e.message);
    } finally {
        if (current()) state.loading = false;
    }
}

function group() { return state.groups.find(g => g.id === state.groupId) || state.groups[0]; }

/* ── Render ───────────────────────────────────────────────────────────── */
function render() {
    const g = group();
    const d = state.data;
    const rows = d.students.length
        ? d.students.map(studentRow).join('')
        : '<div class="j-empty">В группе нет активных учеников.</div>';

    root.innerHTML = `
    <div class="prof-roster">
        <div class="pr-head">
            <div class="pr-head-main">
                <div class="pr-title">${esc(g.name)}</div>
                <div class="pr-sub">${esc(g.subject)} · ${d.students.length} уч.</div>
            </div>
            <div class="pr-head-actions">
                <button class="prof-btn prof-btn-sm" data-act="journal">Журнал</button>
            </div>
        </div>
        <div class="pr-list">${rows}</div>
    </div>`;

    const jbtn = root.querySelector('[data-act="journal"]');
    if (jbtn) jbtn.addEventListener('click', () => state.handlers.openJournal && state.handlers.openJournal(state.groupId));

    root.querySelectorAll('[data-add-indi]').forEach(b =>
        b.addEventListener('click', () => openIndiForm(+b.dataset.pid, b)));

    if ('function' === typeof state.handlers.openSummary) {
        root.querySelectorAll('.pr-row[data-pid]').forEach(row => {
            const open = () => state.handlers.openSummary(state.groupId, +row.dataset.pid);
            row.addEventListener('click', e => { if (!e.target.closest('[data-add-indi]')) open(); });
            row.addEventListener('keydown', e => {
                if (e.target === row && ('Enter' === e.key || ' ' === e.key)) { e.preventDefault(); open(); }
            });
        });
    }
}

function studentRow(s) {
    const linked = 'function' === typeof state.handlers.openSummary;
    const indis = s.individual.length
        ? `<div class="pr-indis">${s.individual.map(x => `
            <span class="pr-indi pr-indi-${esc(x.status)}" data-tooltip="${esc(STATUS_LABEL[x.status] || x.status)}" data-tooltip-placement="anchor">
                <span class="pr-indi-date">${x.date ? esc(fmtDate(x.date)) : '—'}</span>${x.label ? ' · ' + esc(x.label) : ''}
            </span>`).join('')}</div>`
        : '<div class="pr-indis pr-indis-empty">Индивидуальных занятий нет</div>';

    return `
    <div class="pr-row${linked ? ' pr-row--link' : ''}" data-pid="${s.person_id}"${linked ? ` tabindex="0" data-tooltip-placement="anchor" data-tooltip="Открыть сводку по ученику" data-href="${esc(profileUrl({ screen: 'summary', gid: state.groupId, pid: s.person_id }))}"` : ''}>
        <div class="pr-info">
            <div class="pr-name">${esc(s.name)}</div>
            ${indis}
        </div>
        <button class="prof-btn prof-btn-sm prof-btn-ghost" data-add-indi data-pid="${s.person_id}">＋ Индивидуальное</button>
    </div>`;
}

/* ── Создание индивидуального занятия (перенос из журнала, T10.5→T10.7) ── */
// Инд. занятие из «Группы»: общая модалка (B2) с фиксированными группой и учеником;
// дата/время/кабинет/тема выбираются, тема = урок банка (lesson_id).
function openIndiForm(pid, anchor) {
    const s = state.data.students.find(x => x.person_id === pid);
    const groups = window.fsProfile?.groups || [];
    openIndiModal({
        api,
        anchor,
        groups,
        fixed: {
            group: groups.find(g => g.id === state.groupId) || { id: state.groupId, name: '' },
            student: { person_id: pid, name: s ? s.name : '' },
        },
        onSaved: load,
    });
}

/* ── Helpers ──────────────────────────────────────────────────────────── */

function empty(title, text) {
    return emptyState('prof-roster', icoUsers(34), title, text);
}
