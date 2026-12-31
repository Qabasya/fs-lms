import { fieldPickerHtml } from './picker.js';
/* ══════════════════════════════════════════════════════════════════════
   Деталь работы/экзамена — полноэкранная страница проверки (Tasks.md, D2).
   Раньше жила модалкой `sum-modal` внутри «Сводки по ученику» (summary.js);
   вынесена в отдельный SCREENS-экран, чтобы открываться и из «Работ» (D3),
   не только из Сводки. Источник: window.fsProfile.{review, attemptGrade}.
   Экран НЕ входит в cfg.screens — открывается только программно через
   openWorkReview(), app.js держит его секцию в DOM всегда.
   ══════════════════════════════════════════════════════════════════════ */

import { esc, toast, fmtNum, fmtDateTime, fmtDuration } from './utils.js';
import { icoChevronLeft } from '../common/icons.js';
import { createApi } from './api.js';
import { confirmPopover } from '../common/components/popconfirm.js';
import { renderTask, hybridGradeBlock, VERDICT_LABEL, verdictKey, taskFilesBlock } from './task-render.js';
import { scanCard, wireScanUpload } from './exams/exam-scan.js';
import { resultCaption } from './exams/exam-result.js';
import { ajaxErrorText, copyToClipboard } from '../common/utils.js';
import { initCodeBlocks } from '../frontend/components/code-block.js';
import { bindHybridGradeAutosave } from './hybrid-grade-autosave.js';

const STATUS_LABEL  = { submitted: 'Сдано', pending: 'На проверке', graded: 'Оценено', returned: 'Возвращено', in_progress: 'В процессе', expired: 'Просрочено' };
/* D18: ответы/баллы скрыты от ученика до подтверждения — у ЕГЭ (без ручной
   проверки заданий) Graded наступает сразу при сдаче и не значит «учитель
   посмотрел», нужна отдельная кнопка. */
const APPROVABLE_KIND = 'ege_computer';
/* Статусы сдачи, при которых работа ещё ждёт проверки (фильтр «Ждут проверки» в «Работах») —
   зеркало PassedWorksService::pendingStatuses(). */
const OPEN_STATUSES = [ 'submitted', 'pending_review' ];
const STALE_CODE = 'X-STALE';

let wrRoot   = null;
let onBackCb = () => {};
let onLoadedCb = () => {};
let reviewApi = null;
let attemptGradeApi = null;
let batchGradeApi = null;
let examApi = null;
let correcting = false;
let returnTo = 'summary';
let current  = null; // { sourceType, sourceId }

/** Вызывается один раз при монтаже SPA (см. app.js) — только сохраняет root/колбэк. */
export function renderWorkReview(root, { onBack, onLoaded } = {}) {
    wrRoot   = root;
    onBackCb = typeof onBack === 'function' ? onBack : () => {};
    onLoadedCb = typeof onLoaded === 'function' ? onLoaded : () => {};
}

/** API принадлежит текущей зоне, а не зоне первой загрузки SPA. */
function bindReviewApis() {
    const p = window.fsProfile || {};
    reviewApi       = p.review ? createApi(p.review) : null;
    attemptGradeApi = p.attemptGrade ? createApi(p.attemptGrade) : null;
    // D4: поштучное оценивание задания «Развёрнутый ответ» внутри submission-работы —
    // переиспользует Этап-7 эндпоинт GradeBatchTask (пишет per-task строку submissions).
    batchGradeApi   = p.batchGrade ? createApi(p.batchGrade) : null;
    // 8.6: исправление утверждённого результата идёт через блок конфига экзаменов сотрудника.
    examApi         = p.exams ? createApi(p.exams) : null;
}

/** Экран, на который вернёт кнопка «‹ Назад» (summary | works) — читает app.js при клике. */
export function getReturnTo() {
    return returnTo;
}

/** Открывает деталь работы/экзамена — вызывается из Сводки (D2) и «Работ» (D3). */
export async function openWorkReview(sourceType, sourceId, from, { keepScroll = false } = {}) {
    returnTo = from || 'summary';
    correcting = false;
    current  = { sourceType, sourceId };
    if (!wrRoot) { return; }
    bindReviewApis();
    const opening = current;
    if (!reviewApi) { toast('Оценивание недоступно', 'error'); return; }

    // Перечитывание после действия на экране (оценка, утверждение): без заглушки «Загрузка…» и с прежней прокруткой —
    // иначе страница схлопывается и уезжает вверх, а учитель теряет место проверки.
    const scroll = keepScroll ? snapshotScroll(wrRoot) : null;
    if (!keepScroll) { wrRoot.innerHTML = '<div class="wr-loading">Загрузка…</div>'; }
    let d;
    try {
        d = await reviewApi('getDetail', { source_type: sourceType, source_id: sourceId });
    } catch (e) {
        if (current === opening) wrRoot.innerHTML = `<div class="wr-loading">${esc(e.message)}</div>`;
        return;
    }

    // «Пройти заново» (.docs/Tasks.md): история прошлых раундов сдачи — только
    // для работ (submission), у экзаменов каждая попытка и так отдельная запись.
    // Не критично для основного экрана — молчаливо пропускаем при сбое.
    if (current !== opening) return;
    let history = [];
    if ('work' === d.kind && d.submission_id && !d.taskwise_practice) {
        try {
            const r = await reviewApi('getAttemptHistory', { submission_id: d.submission_id });
            history = r?.attempts || [];
        } catch { /* пилюли просто не покажутся */ }
    }

    if (current !== opening) return;
    render(d, history);
    if (scroll) { restoreScroll(scroll); }
    onLoadedCb(d);
}

/** Закрывает общую секцию и инвалидирует незавершённое чтение. */
export function closeWorkReview() {
    current = null;
    if (wrRoot) wrRoot.replaceChildren();
}

/** Перечитывает деталь на месте: прокрутка экрана сохраняется. */
function reload() {
    if (current) { openWorkReview(current.sourceType, current.sourceId, returnTo, { keepScroll: true }); }
}

/** Прокрутка окна и всех прокручиваемых предков экрана — их позиции возвращает {@see restoreScroll}. */
function snapshotScroll(el) {
    const saved = [{ node: window, x: window.scrollX, y: window.scrollY }];
    for (let n = el.parentElement; n; n = n.parentElement) {
        if (n.scrollTop > 0 || n.scrollLeft > 0) { saved.push({ node: n, x: n.scrollLeft, y: n.scrollTop }); }
    }
    return saved;
}

function restoreScroll(saved) {
    saved.forEach(({ node, x, y }) => {
        if (node === window) { window.scrollTo(x, y); } else { node.scrollLeft = x; node.scrollTop = y; }
    });
}

/* ── Render ───────────────────────────────────────────────────────────── */
function render(d, history = []) {
    const liveTasksHtml = d.tasks.length
        ? d.tasks.map(t => renderTask(t, taskContext(d))).join('')
        : '<div class="sum-detail-empty">В работе нет задач.</div>';
    const isExam = !!d.exam;
    const canWrite = d.can_write !== false;
    const scoreLine = isExam
        ? examScoreLine(d)
        : ((d.score !== null && d.score !== undefined)
            ? `${fmtNum(d.score)}${d.max_score != null ? ' / ' + fmtNum(d.max_score) : ''} б.`
            : 'без оценки');

    const isApproved = !!d.approved_at;
    // Экзаменная попытка ученика (ЕГЭ и ОГЭ) утверждается, когда проверка закончена; гостю кнопки нет (`approvable` приходит с сервера).
    const canApprove = canWrite && (isExam
        ? (!!d.approvable && !!attemptGradeApi)
        : (d.kind === 'exam' && d.attempt_id && attemptGradeApi && d.assessment_kind === APPROVABLE_KIND && !isApproved));
    // Tasks.md п. 6: работа с разбором по заданиям не имеет единой формы оценки
    // (оценивание поштучное, D4) — без этой кнопки её нечем было вывести из
    // состояния «ждёт проверки» в «проверена».
    const canComplete = canWrite && d.kind === 'work' && !d.taskwise_practice && d.submission_id && OPEN_STATUSES.includes(d.status);

    // «Засчитать работу»: все ещё не зачтённые задания получают полный балл. Только работа и только те задания,
    // которые можно засчитать поштучно (у них есть строка сдачи задания).
    const creditableTasks = canWrite && d.kind === 'work' && !d.taskwise_practice && batchGradeApi && d.submission_id && !d.gradable
        ? (d.tasks || []).filter((t) => t.task_submission_id && 'correct' !== t.verdict)
        : [];

    // Гость: лист результатов открывается его собственной ссылкой (у гостя нет входа в WordPress), её выдаёт сотрудник.
    const guestResultLink = isExam && 'guest' === d.audience && d.participation_id && examApi && window.fsProfile?.exams?.canShareResults;
    // Итог проверки в шапке: активная кнопка, неактивная с пояснением или статус утверждения.
    const showApproval = (isExam && (d.hybrid || 'guest' !== d.audience) && !!attemptGradeApi) || canApprove;
    const approvalReason = showApproval && !isApproved && !canApprove
        ? (d.readiness_reason || 'Утвердить можно, когда проверены все задания') : '';

    const grading = canWrite && d.gradable ? `
        <div class="wr-foot">
            <div class="smf-fields">
                <label>Балл<input type="number" id="grScore" step="1" min="0" value="${d.score ?? ''}"></label>
                <label>Из<input type="number" id="grMax" step="1" min="0" value="${d.max_score ?? ''}"></label>
                <input type="text" id="grFb" class="smf-fb" placeholder="Комментарий (обязателен для возврата)" value="${d.feedback ? esc(d.feedback) : ''}">
            </div>
            <div class="smf-actions">
                <button class="prof-btn prof-btn-sm" data-grade="return">Вернуть на доработку</button>
                <button class="prof-btn prof-btn-sm prof-btn-primary" data-grade="save">Сохранить оценку</button>
            </div>
        </div>` : '';

    // «Пройти заново» (.docs/Tasks.md): выбор попытки — только когда их больше одной.
    const currentRound = history.length ? Math.max(...history.map(h => h.round)) : null;
    const picker = attemptPickerBlock(history, currentRound, Number(d.max_attempts) || 0);

    wrRoot.innerHTML = `
        <div class="wr-screen">
            <div class="wr-head">
                <button class="wr-back">${icoChevronLeft(16)} Назад</button>
                <div class="wr-head-main">
                    <div class="smh-title">${esc(d.title)}${isExam && d.participant_name ? ' · ' + esc(d.participant_name) : ''}${isExam && d.participation_id ? ' · ID работы ' + esc(d.participation_id) : ''}</div>
                    <div class="smh-meta" id="smhMeta">${d.kind === 'exam' ? 'Экзамен' : 'Работа'} · ${esc(isExam ? (d.result_status_label || d.status) : (d.taskwise_practice && d.status === 'assigned' ? 'В процессе' : (STATUS_LABEL[d.status] || d.status)))} · ${esc(scoreLine)}${durationMeta(d.duration_sec)}${d.is_late ? ' · <span class="smh-late">Просрочено</span>' : ''}</div>
                    ${showApproval ? `<div class="smh-meta" id="wrApprovalReason"${approvalReason ? '' : ' hidden'}>${esc(approvalReason)}</div>` : ''}
                </div>
                <div class="smh-actions">
                    ${d.review_url ? `<a class="prof-btn prof-btn-sm" href="${esc(d.review_url)}" target="_blank" rel="noopener">Лист результатов</a>` : ''}
                    ${guestResultLink ? '<button class="prof-btn prof-btn-sm sum-result-link" data-tooltip-placement="anchor" data-tooltip="Выдать ссылку на лист результатов и скопировать её">Лист результатов</button>' : ''}
                    ${isApproved ? '<span class="stc stc-ok" data-tooltip-placement="anchor" data-tooltip="Ответы открыты ученику">Утверждена</span>' : ''}
                    ${showApproval && !isApproved ? `<button type="button" class="prof-btn prof-btn-sm prof-btn-primary sum-approve"${canApprove ? '' : ' disabled aria-describedby="wrApprovalReason"'}>Утвердить работу</button>` : ''}
                    ${isExam && d.correctable && examApi && !correcting ? '<button class="prof-btn prof-btn-sm sum-correct">Исправить результат</button>' : ''}
                    ${creditableTasks.length ? '<button class="prof-btn prof-btn-sm sum-credit-work">Засчитать работу</button>' : ''}
                    ${canComplete ? '<button class="prof-btn prof-btn-sm prof-btn-primary sum-complete">Проверка завершена</button>' : ''}
                    ${isExam || !canWrite ? '' : '<button class="prof-btn prof-btn-sm sum-reset">Сбросить попытки</button>'}
                </div>
                ${taskChipsHtml(d)}
            </div>
            ${picker}
            ${isExam && correcting ? correctionPanel(d) : ''}
            <div class="wr-body">
                <div class="wr-tasks prof-swap" data-wr-tasks>${liveTasksHtml}</div>
                ${d.attachment_url ? attachmentBlock(d) : ''}
                ${d.scan_required ? scanCard(d.scan, { editable: !!attemptGradeApi && (!isApproved || d.correctable) && ['submitted', 'graded'].includes(d.status), approved: isApproved, maxBytes: d.scan_max_bytes }) : ''}
                ${d.feedback ? `<div class="sum-fb"><b>Комментарий:</b> ${esc(d.feedback)}</div>` : ''}
            </div>
            ${grading}
        </div>`;

    wrRoot.querySelector('.wr-back').addEventListener('click', () => onBackCb());
    wireTaskChips(wrRoot);
    if (d.scan_required && attemptGradeApi) wireScanUpload(wrRoot, d, attemptGradeApi, reload, reportFailure);
    if (guestResultLink) { wireGuestResultLink(wrRoot, d); }

    const wireLiveTaskControls = () => {
        if (!canWrite) return;
        if (d.kind === 'exam' && d.attempt_id && attemptGradeApi) {
            if (d.hybrid && !isApproved) wireHybridGrading(wrRoot, d);
            else wireAttemptGrading(wrRoot, d);
        }
        if (d.kind === 'work' && batchGradeApi) { wireSubmissionTaskGrading(wrRoot); }
        wireTaskCredit(wrRoot, d);
    };
    wireLiveTaskControls();
    if (d.taskwise_practice) wirePracticeHistory(wrRoot, d.submission_id);
    initCodeBlocks();

    if (canWrite && d.gradable) { wireGrading(wrRoot, d.submission_id); }
    if (showApproval && !isApproved) { wireApprove(wrRoot, d); }
    if (canComplete) { wireComplete(wrRoot, d); }
    if (creditableTasks.length) { wireWorkCredit(wrRoot, d, creditableTasks, canComplete); }
    if (!isExam) { wireReset(wrRoot); }
    if (isExam && d.correctable && examApi) { wireCorrection(wrRoot, d); }
    if (picker) { wireAttemptPicker(wrRoot, history, currentRound, liveTasksHtml, wireLiveTaskControls); }
}

/** Квадратики заданий в шапке проверки: номер и цвет вердикта, клик прокручивает к заданию (как навигация листа результатов). */
function taskChipsHtml(d) {
    const tasks = (d.tasks || []).filter(t => t.anchor);
    if (tasks.length < 2) { return ''; }

    const chips = tasks.map(t => {
        const label = t.number ? t.number : t.n;
        return `<button type="button" class="wr-chip is-${esc(verdictKey(t))}" data-anchor="${esc(t.anchor)}" data-tooltip-placement="anchor" data-tooltip="Задание ${esc(String(label))}: ${esc(VERDICT_LABEL[verdictKey(t)] || t.verdict)}">${esc(String(label))}</button>`;
    }).join('');

    return `<nav class="wr-chips" aria-label="Задания">${chips}</nav>`;
}

function wireTaskChips(root) {
    root.querySelectorAll('.wr-chip').forEach(chip => chip.addEventListener('click', () => {
        root.querySelector(`#${CSS.escape(chip.dataset.anchor)}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }));
}

/** Лист результатов гостя: выдаёт новую ссылку (прежняя перестаёт работать) и копирует её. */
function wireGuestResultLink(root, d) {
    const btn = root.querySelector('.sum-result-link');
    btn?.addEventListener('click', async () => {
        if (!await confirmPopover(btn, 'Будет выдана новая ссылка на лист результатов, прежняя перестанет работать.', 'Выдать ссылку')) { return; }
        btn.disabled = true;
        try {
            const { url } = await examApi('issueResultLink', { participation_id: d.participation_id });
            toast(await copyToClipboard(url) ? 'Ссылка скопирована. Передайте её участнику.' : `Не удалось скопировать. Ссылка: ${url}`);
        } catch (e) { toast(ajaxErrorText(e, 'Не удалось выдать ссылку'), 'error'); }
        btn.disabled = false;
    });
}

/** История одной задачи: ответ на момент отправки, текущая оценка остаётся выше. */
export function practiceHistoryHtml(data) {
    const attempts = data.attempts || [];
    if (!attempts.length) return '<div class="sum-task-ans">Попыток пока нет.</div>';
    const rows = attempts.map(a => `<div class="wr-practice-attempt">
        <div class="sum-task-head">
            <strong>Попытка ${esc(String(a.number))}</strong>
            ${a.preliminary ? '<span class="st-time">Предварительная проверка</span>' : ''}
            <span class="sum-verdict sv-${esc(a.verdict)}">${esc(a.verdict === 'pending' ? 'Отправлено на проверку' : (VERDICT_LABEL[a.verdict] || a.verdict))}</span>
            <span class="st-time">${esc(fmtDateTime(a.submitted_at))}</span>
            ${a.score != null ? `<span>${esc(fmtNum(a.score))} / ${esc(fmtNum(a.max_score))} б.</span>` : ''}
        </div>
        ${a.answer != null ? `<div class="sum-task-ans"><span class="sta-label">Ответ:</span> <span class="sta-val">${esc(a.answer)}</span></div>` : ''}
        ${a.code ? `<pre class="wr-practice-code">${esc(a.code)}</pre>` : ''}
        ${a.files?.length ? taskFilesBlock(a.files) : ''}
        ${a.file_unavailable ? '<div class="sum-task-ans">Файл старой попытки недоступен.</div>' : ''}
    </div>`).join('');
    return rows + (data.pages > 1 ? `<div class="wr-practice-pagination">
        <button type="button" class="prof-btn prof-btn-sm" data-history-page="${data.page - 1}" ${data.page <= 1 ? 'disabled' : ''}>Назад</button>
        <span>Страница ${Number(data.page)} из ${Number(data.pages)}</span>
        <button type="button" class="prof-btn prof-btn-sm" data-history-page="${data.page + 1}" ${data.page >= data.pages ? 'disabled' : ''}>Далее</button>
    </div>` : '');
}

function wirePracticeHistory(root, submissionId) {
    root.querySelectorAll('.wr-practice-history').forEach(panel => {
        const body = panel.querySelector('[data-practice-history-body]');
        let loaded = false;
        let busy = false;
        async function load(page) {
            if (busy) return;
            busy = true;
            body.innerHTML = '<div class="sum-task-ans">Загрузка…</div>';
            try {
                const data = await reviewApi('getAttemptHistory', { submission_id: submissionId, task_id: Number(panel.dataset.taskId), page });
                body.innerHTML = practiceHistoryHtml(data);
                loaded = true;
            } catch (e) {
                body.innerHTML = `<div class="sum-task-ans">${esc(ajaxErrorText(e, 'Не удалось загрузить историю'))} <button type="button" class="prof-btn prof-btn-sm" data-history-page="${page}">Повторить</button></div>`;
            } finally { busy = false; }
        }
        panel.addEventListener('toggle', () => { if (panel.open && !loaded) load(1); });
        body.addEventListener('click', e => {
            const button = e.target.closest('[data-history-page]');
            if (button && !button.disabled) load(Number(button.dataset.historyPage));
        });
    });
}

/* «Пройти заново»: выбор раунда сдачи (Tasks.md п. 8 — вместо строки пилюль,
   которая расползалась на десяток попыток). Последний раунд всегда «текущий» —
   то, что и так показывает экран. */
function attemptPickerBlock(history, currentRound, maxAttempts) {
    if (history.length < 2) { return ''; }

    const options = history.slice().reverse().map(h => {
        const ok = h.tasks.filter(t => 'correct' === t.verdict).length;
        const cur = h.round === currentRound ? ' · текущая' : '';
        const dur = fmtDuration(h.duration_sec);
        return { value: h.round, label: `Попытка ${h.round} · ${fmtDateTime(h.submitted_at)}${dur ? ' · ' + dur : ''} · ${ok}/${h.tasks.length}${cur}` };
    });

    return `<div class="wr-attempts">
        <label class="wr-attempts-label" for="wrAttemptPick">Попытка</label>
        ${fieldPickerHtml(options, currentRound, 'id="wrAttemptPick" aria-label="Попытка"', 'wr-attempt-select')}
        <span class="wr-attempts-count">${esc(attemptsCountText(history.length, maxAttempts))}</span>
    </div>`;
}

/* Счётчик попыток в шапке выбора: лимит сдач — настройка работы (max_attempts
   в детали работы, 0 — без ограничений). Учителю важно видеть, сколько у ученика
   осталось, прежде чем сбрасывать попытки. */
function attemptsCountText(used, max) {
    return max > 0 ? `${used} из ${max}` : `${used}`;
}

/* Выбор раунда подменяет список задач: текущий — обычный live-рендер
   (с контролами оценки), прошлые — read-only снимок без них (ручная оценка
   применима только к актуальной сдаче — она одна попадает в журнал). */
function wireAttemptPicker(root, history, currentRound, liveTasksHtml, wireLiveTaskControls) {
    const tasksRoot = root.querySelector('[data-wr-tasks]');
    const foot      = root.querySelector('.wr-foot');
    const select    = root.querySelector('#wrAttemptPick');
    if (!select) { return; }

    select.addEventListener('change', () => {
        const round = Number(select.value);
        if (round === currentRound) {
            tasksRoot.innerHTML = liveTasksHtml;
            if (foot) { foot.hidden = false; }
            wireLiveTaskControls();
            initCodeBlocks();
            return;
        }

        const roundData = history.find((h) => h.round === round);
        tasksRoot.innerHTML = roundData && roundData.tasks.length
            ? roundData.tasks.map(t => renderTask(t, { mode: 'read_only', kind: 'exam' })).join('')
            : '<div class="sum-detail-empty">В этой попытке нет задач.</div>';
        if (foot) { foot.hidden = true; }
        initCodeBlocks();
    });
}

/* Итог экзаменной попытки в шапке: пока ручная часть не проверена — только «Проверка не завершена», без вторичного балла и отметки. */
function examScoreLine(d) {
    if (!d.result || d.result.pending) { return 'Проверка не завершена'; }
    return resultCaption(d.result);
}

/* 8.6: панель исправления утверждённого результата — поле балла у каждого задания и обязательная причина. */
function correctionPanel(d) {
    // Исправлять можно только задания с записанным баллом: у задания без ответа в работе нет строки, которую можно поправить.
    const rows = (d.tasks || []).filter(t => t.task_id && t.score !== null && t.score !== undefined).map(t => t.hybrid && t.manual ? `
        <div class="wr-correct-hybrid" data-task-id="${t.task_id}">
            <strong>№ ${esc(String(t.number ?? t.n))}</strong>
            ${hybridGradeBlock({...t, manually_graded: false}, true)}
        </div>` : `
        <label class="wr-correct-row" data-task-id="${t.task_id}" data-max="${t.max_score ?? 0}">
            <span>№ ${esc(String(t.number ?? t.n ?? t.task_id))}</span>
            <input type="number" class="wr-correct-score" step="1" min="0" max="${t.max_score ?? ''}" value="${t.score}" data-old="${t.score}">
            <span class="stg-of">/ ${t.max_score != null ? fmtNum(t.max_score) : '—'}</span>
        </label>`).join('');
    return `<div class="wr-correct">
        <div class="wr-correct-title">Исправление результата</div>
        <div class="wr-correct-rows">${rows}</div>
        <label class="wr-correct-reason"><span>Причина</span><textarea id="wrCorrectReason" rows="1" maxlength="500" placeholder="Что сообщить ученику"></textarea></label>
        <div class="smf-actions">
            <button class="prof-btn prof-btn-sm prof-btn-primary" data-correct="save">Сохранить исправление</button>
            <button class="prof-btn prof-btn-sm" data-correct="cancel">Отмена</button>
        </div>
    </div>`;
}

/* 8.6: «Исправить результат» открывает панель; сохранение — с подтверждением, ученик получит уведомление с причиной. */
function wireCorrection(root, d) {
    root.querySelector('.sum-correct')?.addEventListener('click', () => { correcting = true; render(d); });
    root.querySelector('[data-correct="cancel"]')?.addEventListener('click', () => { correcting = false; render(d); });

    const save = root.querySelector('[data-correct="save"]');
    if (!save) { return; }
    save.addEventListener('click', async () => {
        const reason = root.querySelector('#wrCorrectReason').value.trim();
        if (!reason) { toast('Укажите причину исправления', 'error'); return; }

        const changes = [];
        root.querySelectorAll('.wr-correct-row').forEach(row => {
            const input = row.querySelector('.wr-correct-score');
            if (input.value !== input.dataset.old) {
                changes.push({ task_id: +row.dataset.taskId, score: input.value || '0' });
            }
        });
        for (const row of root.querySelectorAll('.wr-correct-hybrid')) {
            const t = d.tasks.find(task => +task.task_id === +row.dataset.taskId);
            const omitted = row.querySelector('.stg-not-started').checked;
            const level = row.querySelector('.stg-level:checked');
            const hasLevels = !!row.querySelector('.stg-level');
            const scores = {};
            if (!omitted) {
                if (hasLevels && !level) { toast('Выберите балл', 'error'); return; }
                for (const criterion of row.querySelectorAll('.stg-criterion')) {
                    const input = criterion.querySelector('.stgc-points');
                    if (!input.value || !input.reportValidity()) { toast('Заполните все критерии', 'error'); return; }
                    scores[criterion.dataset.idx] = input.value;
                }
            }
            const feedback = row.querySelector('.stg-fb').value.trim();
            const changed = omitted !== !!t.not_started || feedback !== (t.feedback || '') || (!omitted && (level ? +level.value !== +t.score : t.criteria.some((c, i) => c.awarded == null || +scores[i] !== +c.awarded)));
            if (changed) changes.push({ task_id: +row.dataset.taskId, score: 0, not_started: omitted ? 1 : 0, level: level?.value ?? '', criteria_scores: scores, feedback });
        }
        if (!changes.length) { toast('Нет изменений баллов', 'error'); return; }

        if (!await confirmPopover(save, 'Исправить результат? Ученик получит уведомление с причиной.', 'Исправить')) { return; }

        save.disabled = true;
        try {
            await examApi('correctResult', { attempt_id: d.attempt_id, changes, reason, result_version: d.result_version });
            toast('Результат исправлен');
            correcting = false;
            reload();
        } catch (e) { reportFailure(e); save.disabled = false; }
    });
}

/* Версия результата экзаменной попытки: уходит с каждым действием проверки, чтобы два проверяющих не перезаписали друг друга. */
function versionParams(d) {
    return d.exam ? { result_version: d.result_version } : {};
}

/* Ошибка действия проверки: устаревшая версия — понятное сообщение и перезагрузка экрана, прочее — текст ошибки. */
function reportFailure(e) {
    toast(ajaxErrorText(e, 'Не удалось выполнить действие'), 'error');
    if (e && STALE_CODE === e.code) { reload(); }
}

/* Затраченное на работу время в шапке; у сдач до появления замера его нет. */
function durationMeta(sec) {
    const text = fmtDuration(sec);
    return text ? ` · ${esc(text)}` : '';
}

/* Контекст общего renderer'а задач: режим manage; оценивать можно, только если для источника подключён транспорт. */
function taskContext(d) {
    if (d.can_write === false) return { mode: 'read_only', kind: d.kind, taskwisePractice: !!d.taskwise_practice };
    return { mode: 'manage', kind: d.kind, taskwisePractice: !!d.taskwise_practice, canGradeAttempt: !!attemptGradeApi && (!d.hybrid || !d.approved_at), canGradeBatch: !!batchGradeApi };
}

/* D18: «Утвердить работу» — единственное явное действие учителя для ЕГЭ (без
   ручной проверки заданий), открывает ответы/баллы ученику. */
function wireApprove(root, d) {
    const btn = root.querySelector('.sum-approve');
    if (!btn) return;
    btn.addEventListener('click', async () => {
        btn.disabled = true;
        try {
            await attemptGradeApi('approveAttempt', { attempt_id: d.attempt_id, ...versionParams(d) });
            toast('Работа утверждена — ответы открыты ученику');
            reload();
        } catch (e) { reportFailure(e); btn.disabled = false; }
    });
}

/* Tasks.md п. 6: «Проверка завершена» — снимает сдачу с проверки (статус «оценена»).
   Неоценённые развёрнутые ответы фиксируются с текущим баллом, поэтому
   спрашиваем подтверждение, когда такие задания в работе ещё есть. */
function wireComplete(root, d) {
    const btn = root.querySelector('.sum-complete');
    if (!btn) { return; }
    const ungraded = (d.tasks || []).filter((t) => t.gradable && 'pending' === t.verdict).length;

    btn.addEventListener('click', async () => {
        if (ungraded) {
            const ok = await confirmPopover(btn,
                `Не оценено развёрнутых ответов: ${ ungraded }. Они будут зачтены с текущим баллом (по умолчанию 0). Завершить проверку?`,
                'Завершить проверку'
            );
            if (!ok) { return; }
        }

        if (!btn.isConnected || btn.disabled) return;
        btn.disabled = true;
        try {
            await reviewApi('completeReview', { submission_id: d.submission_id });
            toast('Проверка завершена');
            reload();
        } catch (e) { toast(e.message, 'error'); btn.disabled = false; }
    });
}

/* Задача 11: сброс попыток/сдач ученика (необратимо) — модалка подтверждения
   вместо двойного клика (2026-08-21: вид кнопки больше не меняется). */
function wireReset(root) {
    const btn = root.querySelector('.sum-reset');
    if (!btn || !current) { return; }
    btn.addEventListener('click', async () => {
        const ok = await confirmPopover(btn,
            'Все попытки и сдачи ученика по этой работе будут удалены без возможности восстановления. Ученик сможет пройти её заново.',
            'Сбросить попытки',
            { danger: true }
        );
        if (!ok) { return; }

        if (!btn.isConnected || btn.disabled) return;
        btn.disabled = true;
        try {
            await reviewApi('resetAttempts', { source_type: current.sourceType, source_id: current.sourceId });
            toast('Попытки сброшены');
            onBackCb();
        } catch (e) { toast(e.message, 'error'); btn.disabled = false; }
    });
}

/* T13.1: вложение ученика (фото/файл решения) — форма одиночной сдачи уже
   принимает файл, деталь работы теперь его отдаёт. Картинка — превью, иначе
   ссылка «Открыть файл». */
function attachmentBlock(d) {
    const isImage = d.attachment_mime && d.attachment_mime.indexOf('image/') === 0;
    return `<div class="sum-attachment">
        <div class="sum-attachment-label">Вложение ученика</div>
        ${isImage
            ? `<a href="${esc(d.attachment_url)}" target="_blank" rel="noopener noreferrer"><img src="${esc(d.attachment_url)}" class="sum-attachment-img" alt="Вложение ученика"></a>`
            : `<a href="${esc(d.attachment_url)}" target="_blank" rel="noopener noreferrer" class="sum-attachment-link">Открыть файл</a>`}
    </div>`;
}

/**
 * Блокирует форму оценки после сохранения (поля недоступны, кнопка — красная «Изменить оценку») или снимает блокировку
 * (поля доступны, кнопка — «Оценить»). Разметка кнопки та же, что у первичной отрисовки (`gradeSaveButton()`).
 *
 * @param {HTMLElement} box    Блок `.sum-task-grade`.
 * @param {boolean}     locked Заблокировать.
 * @returns {HTMLElement}      Кнопка формы (тот же элемент: обработчик клика на ней сохраняется).
 */
function setGradeLocked(box, locked) {
    box.classList.toggle('is-graded', locked);
    box.querySelectorAll('input, [data-field-picker], textarea').forEach(el => { el.disabled = locked; });
    const old = box.querySelector('.stg-save');
    old.classList.toggle('prof-btn-danger', locked);
    old.classList.toggle('prof-btn-primary', !locked);
    old.textContent = locked ? 'Изменить оценку' : 'Оценить';
    old.disabled = false;
    return old;
}

/** Автосохранение гибридной работы — без замены DOM и потери частично заполненных критериев. */
function wireHybridGrading(root, d) {
    const boxes = root.querySelectorAll('[data-wr-tasks] .sum-task-grade--hybrid');
    if (!boxes.length) return;
    const approve = root.querySelector('.sum-approve');
    const reason = root.querySelector('#wrApprovalReason');
    const scan = root.querySelector('[data-scan-upload]');
    const meta = root.querySelector('#smhMeta');
    const source = current;
    const updateBusy = busy => {
        if (approve) approve.disabled = busy || !d.approvable;
        if (scan) scan.disabled = busy;
        if (reason) {
            reason.textContent = busy ? 'Есть несохранённые оценки' : (d.readiness_reason || '');
            reason.hidden = !reason.textContent;
        }
    };
    bindHybridGradeAutosave(boxes, {
        onBusy: updateBusy,
        onError: error => toast(ajaxErrorText(error, 'Не удалось сохранить оценку'), 'error'),
        save: async (box, payload) => {
            if (current !== source || !box.isConnected) throw { code: 'X-STALE', message: 'Экран проверки закрыт' };
            const taskId = +box.dataset.taskId;
            const res = await attemptGradeApi('gradeAttempt', { attempt_id: d.attempt_id, task_id: taskId, ...payload, ...versionParams(d) });
            d.result_version = res.result_version;
            const fresh = await reviewApi('getDetail', { source_type: source.sourceType, source_id: source.sourceId });
            if (Number(fresh.result_version) !== Number(d.result_version)) throw { code: 'X-STALE', message: 'Работа уже изменена. Обновите страницу.' };
            if (current !== source || !box.isConnected) return;
            Object.assign(d, { approvable: fresh.approvable, readiness_reason: fresh.readiness_reason, result: fresh.result, result_status_label: fresh.result_status_label, status: fresh.status });
            const task = fresh.tasks.find(t => +t.task_id === taskId);
            const card = box.closest('.sum-task');
            if (task) {
                const verdict = verdictKey(task);
                const badge = card.querySelector('.sum-verdict');
                badge.className = `sum-verdict sv-${verdict}`;
                badge.textContent = VERDICT_LABEL[verdict];
                const head = card.querySelector('.sum-task-head');
                let score = head.querySelector('.st-score');
                if (!score) { score = document.createElement('span'); score.className = 'st-score'; head.append(score); }
                score.textContent = `${fmtNum(task.score)}/${fmtNum(task.max_score)}`;
                if (task.manually_graded && !head.querySelector('.sum-manual-mark')) {
                    const mark = document.createElement('span');
                    mark.className = 'sum-manual-mark';
                    mark.textContent = 'Оценено преподавателем';
                    head.append(mark);
                }
                const chip = Array.from(root.querySelectorAll('.wr-chip')).find(c => c.dataset.anchor === task.anchor);
                if (chip) { chip.className = `wr-chip is-${verdict}`; chip.title = `Задание ${task.number || task.n}: ${VERDICT_LABEL[verdict]}`; }
                d.tasks = d.tasks.map(t => +t.task_id === taskId ? task : t);
            }
            if (meta) meta.textContent = `Экзамен · ${d.result_status_label || d.status} · ${examScoreLine(d)}${d.duration_sec != null ? ' · ' + fmtDuration(d.duration_sec) : ''}`;
        },
    });
}

/* Пооответное оценивание попытки экзамена (T11.9). Эпик 13 (D17): критериальные
   задачи шлют criteria_scores (JSON {индекс: баллы}) вместо score/is_correct. */
function wireAttemptGrading(root, d) {
    const meta = root.querySelector('#smhMeta');
    root.querySelectorAll('.sum-task-grade').forEach(box => {
        const btn = box.querySelector('.stg-save');
        if (!btn) return;
        const isCriteria  = box.classList.contains('sum-task-grade--criteria');
        const isOgeRubric = box.classList.contains('sum-task-grade--oge-rubric');
        btn.addEventListener('click', async () => {
            // «Изменить оценку»: поля разблокируются, кнопка снова «Оценить»; сохранение — следующим кликом.
            if (box.classList.contains('is-graded')) {
                setGradeLocked(box, false);
                return;
            }
            const taskId = +box.dataset.taskId;
            const feedback = box.querySelector('.stg-fb').value.trim();
            const payload = { attempt_id: d.attempt_id, task_id: taskId, feedback, ...versionParams(d) };

            let verdict;
            if (isCriteria) {
                const scores = {};
                let sum = 0, max = 0;
                box.querySelectorAll('.stg-criterion').forEach(row => {
                    const v = +(row.querySelector('.stgc-points').value || 0);
                    scores[row.dataset.idx] = v;
                    sum += v;
                    max += +row.dataset.max;
                });
                payload.criteria_scores = JSON.stringify(scores);
                verdict = sum <= 0 ? 'incorrect' : sum >= max ? 'correct' : 'partial';
            } else if (isOgeRubric) {
                // Holistic-рубрика (§3.4): один выбранный уровень — обычный простой
                // балл (GradeAttemptCallbacks без критериев), не сумма по критериям.
                const score = +box.querySelector('.stg-oge-score').value;
                const max   = +box.dataset.max;
                payload.score      = String(score);
                payload.is_correct = score >= max ? '1' : '0';
                verdict = score <= 0 ? 'incorrect' : score >= max ? 'correct' : 'partial';
            } else {
                const score = Number(box.querySelector('.stg-score').value || 0);
                const max = Number(box.dataset.max || 1);
                payload.score = String(score);
                payload.is_correct = score > 0 && score >= max ? '1' : '0';
                verdict = score <= 0 ? 'incorrect' : score >= max ? 'correct' : 'partial';
            }

            btn.disabled = true;
            try {
                const res = await attemptGradeApi('gradeAttempt', payload);
                // Обновляем вердикт задачи + шапку (пересчитанный total/status с сервера).
                const badge = box.closest('.sum-task').querySelector('.sum-verdict');
                if (badge) { badge.className = `sum-verdict sv-${verdict}`; badge.textContent = VERDICT_LABEL[verdict]; }
                if (meta && res) {
                    meta.textContent = `Экзамен · ${STATUS_LABEL[res.attempt_status] || res.attempt_status} · ${fmtNum(res.total_score)}${d.max_score != null ? ' / ' + fmtNum(d.max_score) : ''} б.`;
                }
                toast('Оценка сохранена');
                // Экзамен: статус результата («готова к утверждению») и версия меняются — экран перечитывается целиком.
                if (d.exam) { reload(); return; }
                setGradeLocked(box, true);
            } catch (e) { reportFailure(e); }
            btn.disabled = false;
        });
    });
}

/* D4 (.docs/Tasks.md): поштучное оценивание задания «Развёрнутый ответ» внутри
   submission-работы — GradeBatchTask пишет score/feedback в per-task строку и
   пересчитывает агрегат (итог работы = сумма по заданиям), полная деталь
   перезапрашивается через reload() — проще инкрементального обновления шапки
   и достаточно (список заданий работы короткий). */
export function wireSubmissionTaskGrading(root, { gradeApi = batchGradeApi, detailApi = reviewApi, onSaved = reload } = {}) {
    root.querySelectorAll('.sum-task-grade--batch').forEach((box) => {
        const btn = box.querySelector('.stg-save');
        btn.addEventListener('click', async () => {
            if (box.classList.contains('is-graded')) {
                setGradeLocked(box, false);
                return;
            }
            const submissionId = +box.dataset.submissionId;
            const score = box.querySelector('.stg-score').value || '0';
            const feedback = box.querySelector('.stg-fb').value.trim();

            btn.disabled = true;
            try {
                await gradeApi('gradeTask', { submission_id: submissionId, score, feedback, review_revision: box.dataset.reviewRevision || '' });
                toast('Оценка сохранена');
                onSaved();
            } catch (e) { toast(e.message, 'error'); btn.disabled = false; }
        });
        const returnBtn = box.querySelector('.stg-return');
        returnBtn?.addEventListener('click', async () => {
            const fb = box.querySelector('.stg-fb');
            const feedback = fb.value.trim();
            if (!feedback) { toast('Укажите комментарий для возврата', 'error'); fb.focus(); return; }
            returnBtn.disabled = true;
            btn.disabled = true;
            try {
                await detailApi('returnSubmission', { submission_id: +box.dataset.submissionId, feedback, review_revision: box.dataset.reviewRevision || '' });
                toast('Задание возвращено на доработку');
                onSaved();
            } catch (e) { toast(e.message, 'error'); returnBtn.disabled = false; btn.disabled = false; }
        });
    });
}

/* Tasks.md, п. 6: «Засчитать задание» — полный балл за одно задание без возврата
   всей работы ученику (опечатка в условии, спорная формулировка и т.п.).

   Работа — тот же эндпоинт GradeBatchTask, что и у формы выше: он пишет per-task
   строку, синхронизирует снимок вердиктов (ученик увидит «Верно») и пересчитывает
   итог. Экзамен — GradeAttempt с флагом credit=1: без него сервер отклоняет ручной
   балл автопроверяемому заданию, а с ним отметка `graded_by_user_id` делает балл
   авторитетным и для листа ответов станции.

   Комментарий не трогаем — если учитель его уже оставил, зачёт его не стирает. */
export function wireTaskCredit(root, d, { gradeApi = batchGradeApi, onSaved = reload, onFailure = reportFailure } = {}) {
    root.querySelectorAll('.sum-task-credit').forEach((box) => {
        const undo = box.querySelector('.stg-uncredit');
        if (undo) {
            wireCreditRevoke(box, undo, d, { gradeApi, onSaved, onFailure });
            return;
        }
        const btn = box.querySelector('.stg-credit');
        btn.addEventListener('click', async () => {
            const ok = await confirmPopover(btn,
                'За задание будет выставлен полный балл. Работа останется у ученика, на доработку не вернётся.',
                'Засчитать'
            );
            if (!ok) { return; }

            const feedback = box.closest('.sum-task').querySelector('.stg-fb')?.value.trim() || '';
            btn.disabled = true;
            try {
                if (d.kind === 'exam') {
                    await attemptGradeApi('gradeAttempt', {
                        attempt_id: d.attempt_id,
                        task_id: +box.dataset.taskId,
                        credit: '1',
                        feedback,
                        ...versionParams(d),
                    });
                } else {
                    await gradeApi('gradeTask', {
                        submission_id: +box.dataset.submissionId,
                        review_revision: box.dataset.reviewRevision || '',
                        score: box.dataset.max || '1',
                        feedback,
                    });
                }
                toast('Задание засчитано');
                onSaved();
            } catch (e) { toast(e.message, 'error'); btn.disabled = false; }
        });
    });
}

/* «Засчитать работу» — полный балл за все ещё не зачтённые задания (все считаются выполненными верно).
   Тот же GradeBatchTask, что и у зачёта одного задания, по одному запросу на задание: он пишет строку задания,
   синхронизирует снимок вердиктов и пересчитывает итог. Если работа ещё ждёт проверки, она сразу
   считается проверенной — зачёт целиком и есть завершённая проверка. Комментарии учителя не трогаем. */
function wireWorkCredit(root, d, tasks, canComplete) {
    const btn = root.querySelector('.sum-credit-work');
    if (!btn) { return; }
    btn.addEventListener('click', async () => {
        const ok = await confirmPopover(btn,
            `Все задания работы (не зачтённых: ${ tasks.length }) будут засчитаны с полным баллом. Работа останется у ученика, на доработку не вернётся.`,
            'Засчитать работу'
        );
        if (!ok) { return; }

        btn.disabled = true;
        try {
            for (const t of tasks) {
                await batchGradeApi('gradeTask', { submission_id: t.task_submission_id, score: t.max_score != null ? String(t.max_score) : '1' });
            }
            if (canComplete) { await reviewApi('completeReview', { submission_id: d.submission_id }); }
            toast('Работа засчитана');
            reload();
        } catch (e) { reportFailure(e); btn.disabled = false; reload(); }
    });
}

/* «Отменить зачёт»: зачёт выставили по ошибке — задание возвращается к автоматической проверке.
   Работа — тот же GradeBatchTask с `revoke_credit=1`, экзамен — GradeAttempt с тем же флагом. */
function wireCreditRevoke(box, btn, d, { gradeApi = batchGradeApi, onSaved = reload, onFailure = reportFailure } = {}) {
    btn.addEventListener('click', async () => {
        const ok = await confirmPopover(btn,
            'Зачёт будет отменён: задание снова оценится автоматически, по ответу ученика.',
            'Отменить зачёт', { danger: true }
        );
        if (!ok) { return; }

        btn.disabled = true;
        try {
            if (d.kind === 'exam') {
                await attemptGradeApi('gradeAttempt', {
                    attempt_id: d.attempt_id,
                    task_id: +box.dataset.taskId,
                    revoke_credit: '1',
                    ...versionParams(d),
                });
            } else {
                await gradeApi('gradeTask', { submission_id: +box.dataset.submissionId, revoke_credit: '1', review_revision: box.dataset.reviewRevision || '' });
            }
            toast('Зачёт отменён');
            onSaved();
        } catch (e) { onFailure(e); btn.disabled = false; }
    });
}

function wireGrading(root, submissionId) {
    const scoreEl = root.querySelector('#grScore');
    const maxEl   = root.querySelector('#grMax');
    const fbEl    = root.querySelector('#grFb');

    root.querySelector('[data-grade="save"]').addEventListener('click', async () => {
        try {
            await reviewApi('saveGrade', {
                submission_id: submissionId,
                score: scoreEl.value || '0',
                max_score: maxEl.value || '0',
                feedback: fbEl.value.trim(),
            });
            toast('Оценка сохранена');
            reload();
        } catch (e) { toast(e.message, 'error'); }
    });

    root.querySelector('[data-grade="return"]').addEventListener('click', async () => {
        const fb = fbEl.value.trim();
        if (!fb) { toast('Укажите комментарий для возврата', 'error'); fbEl.focus(); return; }
        try {
            await reviewApi('returnSubmission', { submission_id: submissionId, feedback: fb });
            toast('Работа возвращена на доработку');
            onBackCb();
        } catch (e) { toast(e.message, 'error'); }
    });
}
