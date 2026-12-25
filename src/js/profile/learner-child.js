import { fieldPickerHtml } from './picker.js';
/* ══════════════════════════════════════════════════════════════════════
   Переключатель ребёнка родителя — общий для экранов `learner-*`
   (главная, курсы, оценки, посещаемость, «Мои экзамены»).
   Хранит выбранного ребёнка в одном месте и сообщает экранам о смене.
   ══════════════════════════════════════════════════════════════════════ */

import { esc } from './utils.js';
import { clearApiCache } from './api.js';

let childId = null;
const listeners = [];

export function isParent() {
    return !!window.fsProfile?.readOnly;
}

/** Выбранный ребёнок (null — не выбирали: берётся первый). */
export function getChildId() {
    return childId;
}

/** Подписка на смену ребёнка; экран вызывает её один раз при создании. */
export function onChildChange(cb) {
    listeners.push(cb);
}

/**
 * Выбор ребёнка: несколько детей — выпадающий список, один — просто имя.
 * Пустая строка у ученика и у родителя без детей.
 */
export function childPickHtml() {
    const children = window.fsProfile?.children || [];
    if (!isParent() || children.length < 1) { return ''; }
    if (children.length === 1) {
        return `<span class="prof-child-pick">Ученик: <strong>${esc(children[0].name)}</strong></span>`;
    }
    const cur = childId || children[0].personId;
    return `<label class="prof-child-pick">Ученик:
        ${fieldPickerHtml(children.map(c => ({ value: c.personId, label: c.name })), cur, 'id="learnerChild" aria-label="Ученик"')}
    </label>`;
}

/** Панель «Только просмотр / Ученик: …» — только у родителя; `withPick = false` — только метка. */
export function childBar(withPick = true) {
    const children = window.fsProfile?.children || [];
    if (!isParent() || children.length < 1) { return ''; }
    return `<div class="prof-child-bar">
        <span class="prof-chip">Только просмотр</span>
        ${withPick ? childPickHtml() : ''}
    </div>`;
}

export function wireChild(root) {
    const sel = root.querySelector('#learnerChild');
    if (!sel) return;
    sel.addEventListener('change', () => {
        if (String(childId ?? window.fsProfile?.children?.[0]?.personId) === String(sel.value)) return;
        childId = sel.value;
        clearApiCache();
        listeners.forEach(cb => cb(childId));
    });
}
