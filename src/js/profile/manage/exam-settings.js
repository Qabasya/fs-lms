import { createApi } from '../api.js';
import { esc } from '../utils.js';
import { fieldPickerHtml } from '../picker.js';
import { settingsAccordion, setSettingsCardExpanded } from './card.js';
import { manageTable } from './table.js';
import { readSettingsForm, settingsForms } from './settings-forms.js';

const disabled = writable => writable ? '' : ' disabled';
const saveButton = (writable, label = 'Сохранить') => writable ? `<div class="fs-directory-actions"><button type="submit" class="prof-btn prof-btn-primary">${label}</button><span data-settings-status role="status"></span></div>` : '';
const options = choices => Object.entries(choices).map(([value, label]) => ({ value, label }));
const field = (name, label, value, writable, type = 'text', attrs = '', help = '') =>
    `<label class="fs-directory-field">${esc(label)}<input name="${esc(name)}" type="${type}" value="${esc(value ?? '')}"${disabled(writable)} ${attrs}>${help ? `<small>${esc(help)}</small>` : ''}</label>`;
const picker = (name, label, choices, value, writable, attrs = '') =>
    fieldPickerHtml(choices, String(value), `name="${esc(name)}" aria-label="${esc(label)}"${disabled(writable)} ${attrs}`, 'kp-btn-sm');

function profileRows(profiles, writable) {
    return manageTable({
        label: 'Экзамены по предметам', rows: profiles, empty: 'Нет активных предметов.',
        columns: [
            { label: 'Предмет', key: 'name', rowHeader: true },
            { label: 'Формат', render: profile => picker('exam_type', 'Формат: ' + profile.name, options(profile.options), profile.fields.type, writable, `form="manage-exam-form-${esc(profile.key)}" data-exam-type="${esc(profile.key)}"`) },
            { label: 'Действия', actions: true, render: profile => `<button type="button" class="prof-btn" data-exam-open="${esc(profile.key)}"${profile.fields.type ? '' : ' hidden'}>Настроить</button>` },
        ],
    });
}

function examProfile(profile, writable) {
    const { key, name, fields, rows } = profile;
    const hybrid = ['ege', 'oge'].includes(fields.type);
    const table = manageTable({
        label: 'Структура варианта: ' + name,
        rows: Object.entries(rows).map(([number, row]) => ({ ...row, number })),
        empty: 'Сначала добавьте номера заданий в каталог предмета.',
        columns: [
            { label: '№', key: 'number', rowHeader: true }, { label: 'Шаблон', key: 'label' },
            { label: 'Проверка', render: row => row.paper ? 'Вручную · PDF' : picker(`exam_modes[${row.number}]`, `Ответ №${row.number}`, options({ text: 'Текст', numeric: 'Число или текст' }), row.mode, writable) },
            { label: 'Баллы', render: row => `<input type="number" class="fs-exam-weight" aria-label="Баллы №${esc(row.number)}" name="exam_weights[${esc(row.number)}]" value="${esc(row.max)}" min="1" max="300" required data-weight${disabled(writable)}>` },
        ],
    });
    return settingsAccordion(`exam-profile-${key}`, name, `<form id="manage-exam-form-${esc(key)}" data-exam-profile="${esc(key)}">
            <input type="hidden" name="key" value="${esc(key)}">
            <p data-fixed-format></p>
            <fieldset class="fs-exam-structure" data-exam-structure${hybrid ? '' : ' hidden disabled'}>
                <div class="fs-exam-fields">
                    ${field('exam_year', 'Год', fields.year, writable, 'number', 'min="2000" max="2100" required')}
                    ${field('exam_duration', 'Время, мин', fields.duration, writable, 'number', 'min="1" max="600" required')}
                </div>
                <h3>Структура варианта</h3><p>Номера и шаблоны взяты из каталога. Для развёрнутых ответов нужен один общий PDF работы.</p>
                ${table}
                <h3>Шкала перевода</h3>
                <p>Первое число задаёт результат за 0 первичных баллов, второе — за 1 и так далее.</p>
                <p data-scale-hint aria-live="polite"></p>
                <label class="fs-directory-field">Шкала перевода<textarea name="exam_scale" rows="3"${disabled(writable)}>${esc(fields.scale)}</textarea></label>
                <label><input type="checkbox" name="exam_enabled" value="1"${fields.enabled ? ' checked' : ''}${disabled(writable)}> Шкала утверждена, разрешить проведение вне тестового окружения</label>
            </fieldset>
            ${saveButton(writable, 'Сохранить формат')}
        </form>`, '<span data-exam-summary></span>', { expanded: false, remember: false, attrs: { 'data-exam-panel': key, ...(fields.type ? {} : { hidden: '' }) } });
}

const guestFields = [
    ['exam_hold_minutes', 'Срок временной брони, мин', 'hold_minutes', 5, 120, 'Место удерживается за гостем, пока он оплачивает.'],
    ['exam_ip_active_holds', 'Активных броней с одного IP', 'ip_active_holds', 1, 10000, 'За общим адресом школы бывает до 20 человек — нужен запас.'],
    ['exam_ip_hourly', 'Броней в час с одного IP', 'ip_hourly', 1, 10000],
    ['exam_source_active_holds', 'Активных броней на ссылку школы', 'source_active_holds', 1, 10000],
    ['exam_guest_retention_days', 'Хранение данных гостей, дней', 'guest_retention_days', 1, 3650, 'Считается от завершения проведения.'],
    ['exam_unpaid_retention_days', 'Хранение неоплаченных заявок, дней', 'unpaid_retention_days', 1, 3650],
];

export function examSettingsHtml(data, url) {
    const writable = Boolean(data.editConfig);
    const exams = data.exams;
    const products = [{ value: '0', label: '— не выбран —' }, ...data.products.map(product => ({
        value: String(product.id), label: `${product.name} · ${product.price} ₽ · ${product.purchasable ? 'доступен' : 'недоступен к покупке'}`,
    }))];
    const productField = grade => {
        const value = String(exams['product_' + grade] || 0);
        const choices = products.some(product => product.value === value) ? products : [...products, { value, label: `Товар #${value} (недоступен)` }];
        const label = grade === 9 ? 'Товар экзамена для 9 класса (ОГЭ)' : 'Товар экзамена для 11 класса (ЕГЭ)';
        return `<label class="fs-directory-field">${label}${picker('exam_product_' + grade, label, choices, value, writable)}</label>`;
    };
    return settingsAccordion('exams', 'Экзамены по предметам', '<p>Контрольные доступны всегда. Выберите формат экзамена для каждого каталога.</p>' + profileRows(data.profiles, Boolean(data.editProfiles))
        + data.profiles.map(profile => examProfile(profile, Boolean(data.editProfiles))).join(''), '', { url })
        + settingsAccordion('exam-dates', 'Даты экзаменов', `<form data-exam-config="dates" class="fs-exam-fields">
            <p>Время по часам сайта. Пустое поле скрывает плитку «До экзамена» ученика.</p>
            ${data.subjects.map(subject => `<div data-exam-date="${esc(subject.key)}">${field('exam_date__' + subject.key, subject.name, String(exams.dates[subject.key] || '').replace(' ', 'T'), writable, 'datetime-local')}</div>`).join('')}
            ${saveButton(writable)}</form>`, '', { url })
        + settingsAccordion('exam-guests', 'Экзамены для гостей', `<form data-exam-config="guests" class="fs-exam-fields">
            ${data.woo ? productField(9) + productField(11) + '<p>Цена берётся из магазина. Один товар можно выбрать для обоих классов.</p>' : '<p>WooCommerce не активен: гостевая оплата недоступна.</p>'}
            ${guestFields.map(([name, label, key, min, max, help]) => field(name, label, exams[key], writable, 'number', `min="${min}" max="${max}" required`, help)).join('')}
            ${Object.entries({ phone: 'Телефон центра', email: 'Почта центра', hours: 'Часы работы', address: 'Адрес' }).map(([key, label]) => field('center_' + key, label, exams.contacts[key], writable, 'text', '', key === 'phone' ? 'Запасное значение: тема может подставить свои контакты.' : key === 'address' ? 'Номер кабинета не попадает в публичный адрес.' : '')).join('')}
            <h3>Готовность к запуску</h3><ul class="fs-exam-checklist" data-exam-checklist>${checklistHtml(data.checklist)}</ul>
            <p>Пока есть непройденный пункт, проведение с включённой записью гостей опубликовать нельзя.</p>
            ${saveButton(writable)}</form>`, '', { url });
}

function checklistHtml(checklist) {
    return checklist.map(item => `<li class="${item.ok ? 'is-ok' : 'is-fail'}">${item.ok ? '✓' : '✗'} ${esc(item.label)}${!item.ok ? ' — ' + esc(item.hint) : ''}</li>`).join('');
}

export function examProfileState(type, year, weights, scale, label) {
    const hybrid = ['ege', 'oge'].includes(type);
    const max = weights.reduce((sum, weight) => sum + Number(weight), 0);
    const length = scale.trim().split(/[\s,;]+/).filter(Boolean).length;
    return {
        hybrid, summary: hybrid ? `${label} · ${year} · ${weights.length} заданий · ${max} балл.` : label,
        hint: `${type === 'oge' ? 'Отметки от 2 до 5' : 'Тестовые баллы от 0 до 100'} через пробел для 0–${max} первичных баллов. Введено ${length} из ${max + 1}.`,
    };
}

export function renderManageExamSettings(root, config, url) {
    const api = createApi(config);
    const forms = settingsForms();
    let disposed = false;
    let checklistRequest = 0;
    async function load() {
        forms.reset();
        root.setAttribute('aria-busy', 'true');
        root.innerHTML = '<p role="status">Загрузка настроек экзаменов…</p>';
        try {
            const data = await api('getExamSettings');
            if (disposed) return;
            root.innerHTML = examSettingsHtml(data, url);
            const saveProfile = data.editProfiles && createApi(data.editProfiles);
            const saveConfig = data.editConfig && createApi(data.editConfig);
            for (const profile of data.profiles) {
                const key = profile.key;
                const form = root.querySelector(`[data-exam-profile="${key}"]`);
                const type = root.querySelector(`[data-exam-type="${key}"]`);
                const panel = root.querySelector(`[data-exam-panel="${key}"]`);
                const trigger = root.querySelector(`[data-exam-open="${key}"]`);
                const date = root.querySelector(`[data-exam-date="${key}"]`);
                const structure = form.querySelector('[data-exam-structure]');
                let initial = type.value;
                const open = () => { setSettingsCardExpanded(panel, true); panel.scrollIntoView({ block: 'start' }); };
                const update = () => {
                    const state = examProfileState(type.value, form.elements.exam_year.value, [...form.querySelectorAll('[data-weight]')].map(input => input.value), form.elements.exam_scale.value, type.querySelector('.kp-txt').textContent);
                    panel.hidden = !type.value && !initial;
                    trigger.hidden = panel.hidden;
                    structure.hidden = structure.disabled = !state.hybrid;
                    if (date) date.hidden = !type.value && !date.querySelector('input').value;
                    form.querySelector('[data-fixed-format]').textContent = state.hybrid ? '' : type.value ? 'Структуру, время и шкалу задаёт компьютерная станция информатики.' : 'После сохранения останутся только контрольные.';
                    panel.querySelector('[data-exam-summary]').textContent = state.summary;
                    form.querySelector('[data-scale-hint]').textContent = state.hint;
                };
                type.addEventListener('change', () => { update(); if (!panel.hidden) open(); });
                trigger.addEventListener('click', open);
                form.addEventListener('input', update);
                form.addEventListener('change', update);
                update();
                forms.bind(form, saveProfile && (payload => saveProfile('save', payload)), { onSaved: payload => { initial = payload.exam_type; } });
            }
            for (const form of root.querySelectorAll('[data-exam-config]')) {
                forms.bind(form, saveConfig && (payload => saveConfig('save', payload)), {
                    read: () => readSettingsForm(form),
                    onSaved: () => {
                        if (form.dataset.examConfig !== 'guests') return;
                        const token = ++checklistRequest;
                        api('getExamSettings').then(result => {
                            if (!disposed && token === checklistRequest) root.querySelector('[data-exam-checklist]').innerHTML = checklistHtml(result.checklist);
                        }).catch(() => {
                            if (!disposed && token === checklistRequest) form.querySelector('[data-settings-status]').textContent = 'Сохранено. Не удалось обновить чек-лист.';
                        });
                    },
                });
            }
        } catch (error) {
            if (!disposed) root.innerHTML = `<p role="alert">${esc(error.message)}</p><button class="prof-btn" type="button" data-exam-retry>Повторить загрузку</button>`;
        } finally { if (!disposed) root.removeAttribute('aria-busy'); }
    }
    const retry = event => { if (event.target.closest('[data-exam-retry]')) load(); };
    root.addEventListener('click', retry);
    load();
    return Object.assign(() => {
        disposed = true;
        forms.dispose();
        root.removeEventListener('click', retry);
        root.replaceChildren();
    }, { canLeave: forms.canLeave });
}
