/* Поиск ученика по ФИО с подсказками (Tasks.md, п. 2) — «Сводка по ученику».
   Список совпадений раскрывается с первой буквы и обновляется на каждый ввод:
   совпадение — начало любого слова ФИО (или всего ФИО), без учёта регистра и
   разницы «е»/«ё». Сначала — по фамилии, затем по имени, внутри — по алфавиту.
   Фильтр клиентский: ученики уже загружены пикером. */

import { esc, plural } from './utils.js';
import { icoSearch } from '../common/icons.js';

const norm = (s) => String(s || '').toLowerCase().replace(/ё/g, 'е').trim();

/** Разметка поля поиска; список подсказок наполняет wireStudentSearch. */
export function studentSearchHtml(id) {
    id = esc(id);
    return `<div class="stu-search">
        <span class="stu-search-ico">${icoSearch(15)}</span>
        <input type="search" class="stu-search-input" id="${id}" placeholder="Поиск по ФИО" autocomplete="off"
            role="combobox" aria-label="Поиск ученика по ФИО" aria-autocomplete="list" aria-expanded="false" aria-controls="${id}List">
        <div class="stu-search-list" id="${id}List" role="listbox" hidden></div>
        <div class="stu-search-list stu-empty" role="status" hidden></div>
    </div>`;
}

/**
 * Ученики, подходящие под запрос, в порядке показа.
 *
 * @param {Array<{person_id:number, name:string}>} students
 * @param {string} query
 */
export function matchStudents(students, query) {
    const q = norm(query);
    if (!q) { return []; }

    const found = [];
    students.forEach(s => {
        const name = norm(s.name);
        const words = name.split(/\s+/);
        let rank = -1;
        if (name.startsWith(q) || words[0].startsWith(q)) {
            rank = 0;
        } else if (words.slice(1).some(w => w.startsWith(q))) {
            rank = 1;
        }
        if (rank >= 0) { found.push({ s, rank }); }
    });

    found.sort((a, b) => (a.rank - b.rank) || a.s.name.localeCompare(b.s.name, 'ru'));
    return found.map(f => f.s);
}

/**
 * Навешивает поведение на поле из studentSearchHtml().
 *
 * @param {HTMLInputElement} input
 * @param {Array<{person_id:number, name:string, groups:number[]}>} students
 * @param {(groupId:number) => string} groupName Подпись группы в строке подсказки
 * @param {(personId:number) => void} onPick
 * @param {Object} options Optional filtering, matching, metadata and result limit.
 */
export function wireStudentSearch(input, students, groupName, onPick, options = {}) {
    const root = input?.closest('.stu-search');
    const list = root?.querySelector('[role="listbox"]');
    const status = root?.querySelector('[role="status"]');
    if (!list || !status) { return; }

    let shown = [];
    let active = -1;

    const close = () => {
        list.hidden = true;
        status.hidden = true;
        status.textContent = '';
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        shown = [];
        active = -1;
    };

    const highlight = (i) => {
        active = i;
        list.querySelectorAll('.stu-opt').forEach((el, idx) => {
            const on = idx === active;
            el.classList.toggle('is-active', on);
            el.setAttribute('aria-selected', String(on));
            if (on) {
                input.setAttribute('aria-activedescendant', el.id);
                el.scrollIntoView({ block: 'nearest' });
            }
        });
    };

    const pick = (i) => {
        const s = shown[i];
        if (list.hidden || !s) { return; }
        input.value = '';
        close();
        onPick(s.person_id);
    };

    const meta = options.meta || ((s) => (1 === s.groups.length
        ? groupName(s.groups[0])
        : `${s.groups.length} ${plural(s.groups.length, 'группа', 'группы', 'групп')}`));

    const update = (first = 0) => {
        close();
        if (norm(input.value).length < (options.minQueryLength || 1)) { return; }
        const candidates = options.filter ? students.filter(options.filter) : students;
        shown = (options.match || matchStudents)(candidates, input.value);
        if (options.limit) shown = shown.slice(0, options.limit);
        if (!shown.length) {
            status.hidden = false;
            status.textContent = 'Никого не нашлось';
            return;
        }
        list.innerHTML = shown.map((s, i) => `
            <div class="stu-opt" id="${esc(list.id)}-${i}" role="option" aria-selected="false" data-i="${i}">
                <span class="stu-opt-name">${esc(s.name)}</span>
                <span class="stu-opt-meta">${esc(meta(s))}</span>
            </div>`).join('');
        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        highlight(first < 0 ? shown.length - 1 : first);
    };

    const keydown = (e) => {
        if (e.isComposing) { return; }
        if ('Escape' === e.key && (!list.hidden || !status.hidden)) {
            e.preventDefault();
            e.stopPropagation();
            close();
        } else if (['ArrowDown', 'ArrowUp'].includes(e.key) && norm(input.value)) {
            e.preventDefault();
            const step = 'ArrowDown' === e.key ? 1 : -1;
            if (list.hidden) { update(step < 0 ? -1 : 0); }
            else { highlight((active + step + shown.length) % shown.length); }
        } else if ('Enter' === e.key && !list.hidden) {
            e.preventDefault();
            pick(active);
        }
    };

    const refresh = () => update();
    const keepFocus = e => {
        if (0 === e.button && e.target.closest('.stu-opt')) { e.preventDefault(); }
    };
    const click = e => {
        const option = e.target.closest('.stu-opt');
        if (option) { pick(Number(option.dataset.i)); }
    };
    input.addEventListener('input', refresh);
    input.addEventListener('focus', refresh);
    input.addEventListener('blur', close);
    input.addEventListener('keydown', keydown);
    list.addEventListener('mousedown', keepFocus);
    list.addEventListener('click', click);
    return () => {
        input.removeEventListener('input', refresh);
        input.removeEventListener('focus', refresh);
        input.removeEventListener('blur', close);
        input.removeEventListener('keydown', keydown);
        list.removeEventListener('mousedown', keepFocus);
        list.removeEventListener('click', click);
        close();
    };
}
