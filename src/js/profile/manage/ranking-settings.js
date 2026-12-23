import { esc } from '../utils.js';
import { createApi } from '../api.js';
import { renderToggle } from '../../common/components/toggle.js';
import { settingsAccordion } from './card.js';
import { settingsForms } from './settings-forms.js';
import { studentSearchHtml, wireStudentSearch } from '../student-search.js';

const subjectLabel = subject => subject.name + (subject.archived ? ' (архив)' : '');
const save = '<div class="fs-directory-actions"><button type="submit" class="prof-btn prof-btn-primary">Сохранить</button><span data-settings-status role="status"></span></div>';

function weightsHtml(fields, weights, subjectMode) {
    return Object.entries(fields).map(([key, label]) => {
        const value = weights[key];
        const streak = key === 'attendance_streak_length';
        return `<label class="fs-directory-field">${esc(label)}<input type="number" name="${esc(key)}" data-ranking-weight data-original="${esc(value)}" value="${esc(value)}" min="${streak ? 2 : 0}" max="${streak ? 100 : 1000}" step="${subjectMode && !Number.isInteger(Number(value)) ? 'any' : '1'}" required></label>`;
    }).join('');
}

function exclusionsHtml() {
    return `<div class="fs-ranking-exclusions"><label for="manage-ranking-search">Не отображать в рейтинге</label>
        ${studentSearchHtml('manage-ranking-search')}
        <div data-ranking-excluded aria-label="Исключённые ученики" aria-live="polite" class="fs-ranking-selected"></div>
        <p>Выбранные ученики исключаются из всех рейтингов.</p></div>`;
}

export function rankingSettingsHtml(data, url) {
    const body = data.subject_settings
        ? `<p>Выберите предметы, в которых ученикам доступен рейтинг. Сотрудники видят рейтинг согласно своим правам.</p>${data.cards.map(({ subject, policy }) => {
            const id = 'manage-ranking-' + subject.key;
            return `<section class="prof-card" data-ranking-card="${esc(subject.key)}">
                <div class="prof-card-head"><h3>${esc(subjectLabel(subject))}</h3>
                    <div class="fs-ranking-subject-switch">${renderToggle({ id, label: 'Отображать рейтинг: ' + subject.name, checked: Boolean(policy.enabled) })}
                    <label for="${esc(id)}">Отображать рейтинг</label></div>
                </div>
                <fieldset class="fs-ranking-weights fs-ranking-fields" id="${esc(id)}-fields" data-ranking-fields${policy.enabled ? '' : ' hidden disabled'}>${weightsHtml(data.fields, policy, true)}</fieldset>
            </section>`;
        }).join('') || '<p>Предметов пока нет.</p>'}`
        : `<p>Баллы за одну решённую задачу, включая повторные решения. Ноль отключает начисление за этот источник. Изменения пересчитывают рейтинг текущего триместра.</p>
            ${Object.values(data.weights).some(value => !Number.isInteger(Number(value))) ? '<p>Ранее сохранены дробные значения. Перед сохранением замените их целыми числами.</p>' : ''}
            <div class="fs-ranking-weights">${weightsHtml(data.fields, data.weights, false)}</div>
            <p>Бонус начисляется за каждые N занятий подряд без пропуска; пропуск начинает новую серию.</p>
            <h3>Отображать рейтинг</h3><p>Для учеников выбранных предметов. Сотрудники видят рейтинг согласно своим правам.</p>
            ${data.subjects.map(subject => `<div class="fs-ranking-subject" data-ranking-subject="${esc(subject.key)}">
                ${renderToggle({ id: 'manage-ranking-' + subject.key, label: 'Отображать рейтинг: ' + subject.name, checked: !data.hidden_subjects.includes(subject.key) })}
                <label for="manage-ranking-${esc(subject.key)}">${esc(subjectLabel(subject))}</label></div>`).join('')}`;
    return settingsAccordion('ranking', 'Рейтинг', `<form data-ranking-settings class="fs-ranking-settings">${body}${exclusionsHtml()}${save}</form>`, '', { url });
}

export function rankingSubjectPatch(previous, current) {
    const subjects = {};
    for (const [key, values] of Object.entries(current.subjects)) {
        const initial = previous.subjects[key];
        const patch = {};
        if (values.enabled !== initial.enabled) patch.enabled = values.enabled;
        if (values.enabled === '1') {
            for (const [name, value] of Object.entries(values)) {
                if (name !== 'enabled' && value !== initial[name]) patch[name] = value;
            }
        }
        if (Object.keys(patch).length) subjects[key] = patch;
    }
    const settings = current.excluded_students !== previous.excluded_students ? { excluded_students: current.excluded_students } : {};
    return Object.keys(subjects).length || Object.keys(settings).length ? { subject_settings: 1, subjects, settings } : null;
}

export function commitRankingPatch(previous, _current, payload) {
    const subjects = { ...previous.subjects };
    for (const [key, patch] of Object.entries(payload.subjects)) subjects[key] = { ...subjects[key], ...patch };
    return { subjects, excluded_students: payload.settings.excluded_students ?? previous.excluded_students };
}

export function renderManageRankingSettings(root, config, url) {
    const api = createApi(config);
    const forms = settingsForms();
    let disposed = false;
    let destroySearch;
    async function load() {
        forms.reset();
        destroySearch?.();
        root.setAttribute('aria-busy', 'true');
        root.innerHTML = '<p role="status">Загрузка рейтинга…</p>';
        try {
            const data = await api('getRankingSettings');
            if (disposed) return;
            root.innerHTML = rankingSettingsHtml(data, url);
            const form = root.querySelector('[data-ranking-settings]');
            const chosen = new Set(data.excluded_students.map(Number));
            const students = data.students.map(student => ({ person_id: Number(student.id), name: student.name }));
            const chips = form.querySelector('[data-ranking-excluded]');
            const input = form.querySelector('#manage-ranking-search');
            const drawChips = () => {
                chips.innerHTML = students.filter(student => chosen.has(student.person_id)).map(student => `<span class="fs-ranking-chip">${esc(student.name)} (ID ${student.person_id}) <button class="prof-btn prof-btn-sm" type="button" aria-label="Удалить ${esc(student.name)}" data-ranking-remove="${student.person_id}">×</button></span>`).join('');
            };
            drawChips();
            destroySearch = wireStudentSearch(input, students, () => '', id => { chosen.add(id); drawChips(); }, {
                filter: student => !chosen.has(student.person_id), limit: 20, minQueryLength: 2,
                meta: student => 'ID ' + student.person_id,
                match: (items, query) => items.filter(student => student.name.toLocaleLowerCase().includes(query.trim().toLocaleLowerCase())),
            });
            input.addEventListener('keydown', event => { if (event.key === 'Enter') event.preventDefault(); });
            chips.addEventListener('click', event => {
                const button = event.target.closest('[data-ranking-remove]');
                if (button) { chosen.delete(Number(button.dataset.rankingRemove)); drawChips(); input.focus(); }
            });
            const excluded = () => students.filter(student => chosen.has(student.person_id)).map(student => student.person_id).join(',');
            const weights = scope => Object.fromEntries([...scope.querySelectorAll('[data-ranking-weight]')].map(field => [field.name, field.value]));
            const saveRanking = createApi(data.edit);
            if (data.subject_settings) {
                for (const card of form.querySelectorAll('[data-ranking-card]')) {
                    const toggle = card.querySelector('input[type="checkbox"]');
                    const fields = card.querySelector('[data-ranking-fields]');
                    toggle.setAttribute('aria-controls', fields.id);
                    toggle.addEventListener('change', () => { fields.hidden = fields.disabled = !toggle.checked; });
                    fields.addEventListener('input', event => {
                        const field = event.target;
                        if (field.matches('[data-ranking-weight]')) field.step = field.value === field.dataset.original && !Number.isInteger(Number(field.value)) ? 'any' : '1';
                    });
                }
                const read = () => ({
                    subjects: Object.fromEntries([...form.querySelectorAll('[data-ranking-card]')].map(card => [
                        card.dataset.rankingCard, { enabled: card.querySelector('input[type="checkbox"]').checked ? '1' : '0', ...weights(card) },
                    ])), excluded_students: excluded(),
                });
                forms.bind(form, payload => saveRanking('save', payload), {
                    read,
                    dirty: (current, previous) => Boolean(rankingSubjectPatch(previous, current)),
                    prepare: (current, previous) => rankingSubjectPatch(previous, current),
                    commit: commitRankingPatch,
                    onSaved: payload => {
                        for (const card of form.querySelectorAll('[data-ranking-card]')) {
                            const sent = payload.subjects[card.dataset.rankingCard];
                            if (!sent) continue;
                            for (const field of card.querySelectorAll('[data-ranking-weight]')) {
                                if (Object.hasOwn(sent, field.name)) field.dataset.original = sent[field.name];
                            }
                        }
                    },
                });
            } else {
                const read = () => ({
                    settings: {
                        ...weights(form),
                        hidden_subjects: [...form.querySelectorAll('[data-ranking-subject]')].filter(row => !row.querySelector('input[type="checkbox"]').checked).map(row => row.dataset.rankingSubject).join(','),
                        excluded_students: excluded(),
                    },
                });
                forms.bind(form, payload => saveRanking('save', payload), { read });
            }
        } catch (error) {
            if (!disposed) root.innerHTML = `<p role="alert">${esc(error.message)}</p><button class="prof-btn" type="button" data-ranking-retry>Повторить загрузку</button>`;
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }
    const retry = event => { if (event.target.closest('[data-ranking-retry]')) load(); };
    root.addEventListener('click', retry);
    load();
    return Object.assign(() => {
        disposed = true;
        destroySearch?.();
        forms.dispose();
        root.removeEventListener('click', retry);
        root.replaceChildren();
    }, { canLeave: forms.canLeave });
}
