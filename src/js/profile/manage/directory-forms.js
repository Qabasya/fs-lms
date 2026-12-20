import { esc } from '../utils.js';

const checked = value => value ? ' checked' : '';

function input(label, name, value = '', attributes = '') {
    return `<label class="fs-directory-field"><span>${label}</span><input name="${name}" value="${esc(value)}" ${attributes}></label>`;
}

export function holidayRanges(holidays) {
    const ranges = [];
    for (const date of [...new Set(holidays)].filter(value => /^\d{4}-\d{2}-\d{2}$/.test(value)).sort()) {
        const last = ranges.at(-1);
        const timestamp = Date.parse(`${date}T00:00:00Z`);
        if (!Number.isFinite(timestamp)) continue;
        if (last && timestamp - Date.parse(`${last.until}T00:00:00Z`) === 86400000) last.until = date;
        else ranges.push({ from: date, until: date });
    }
    return ranges;
}

export function holidayRow({ from = '', until = '' } = {}) {
    return `<div class="fs-directory-holiday" data-holiday>
        ${input('С', 'holiday_from', from, 'type="date" required')}
        ${input('По', 'holiday_until', until, 'type="date" required')}
        <button type="button" class="prof-btn prof-btn-sm" data-remove-holiday>Удалить диапазон</button>
    </div>`;
}

export function directoryFields(card, row, options) {
    const name = input('Название', 'name', row?.name, 'required');
    if (card === 'subjects') {
        return row ? name : `${name}${input('Технический ключ', 'key', '', 'required pattern="[A-Za-z0-9_]+" autocomplete="off"')}
            ${input('Количество типов заданий (0 — без банка)', 'tasks_count', '1', 'type="number" min="0" max="100" step="1" required')}`;
    }
    if (card === 'periods') {
        return `${name}${input('Начало', 'start_date', row?.start_date, 'type="date" required')}
            ${input('Окончание', 'end_date', row?.end_date, 'type="date" required')}
            <label><input type="checkbox" name="is_current"${checked(row?.is_current)}> Текущий период</label>
            <fieldset><legend>Выходные и каникулы</legend>
                <div data-holidays>${holidayRanges(row?.holidays || []).map(holidayRow).join('')}</div>
                <button type="button" class="prof-btn prof-btn-sm" data-add-holiday>Добавить диапазон</button>
            </fieldset>`;
    }

    const selected = row?.allowed_subjects || [];
    const subjects = options.filter(subject => !subject.archived || selected.includes(subject.key));
    for (const key of selected) {
        if (!subjects.some(subject => subject.key === key)) subjects.push({ key, name: key });
    }
    return `${name}${input('Количество мест', 'seats', row?.seats ?? 0, 'type="number" min="0" step="1" required')}
        <fieldset><legend>Доступные предметы</legend><p>Если ничего не выбрано, кабинет доступен любому предмету.</p>
            <div class="fs-directory-subject-options">${subjects.map(subject => `<label><input type="checkbox" name="allowed_subjects" value="${esc(subject.key)}"${checked(selected.includes(subject.key))}> ${esc(subject.name)}${subject.archived ? ' (архив)' : ''}</label>`).join('')}</div>
        </fieldset>`;
}

export function directoryColorFields(row, families) {
    return `<button type="button" class="prof-btn prof-btn-sm" data-directory-color="default">По умолчанию</button>
        <div class="fs-directory-palette">${Object.entries(families).map(([family, label]) => `<details${row.color?.startsWith(`${family}-`) ? ' open' : ''}>
            <summary><span aria-hidden="true" class="fs-directory-swatch fs-color-${esc(family)}-6"></span> ${esc(label)}</summary>
            <div class="fs-directory-shades">${Array.from({ length: 10 }, (_, shade) => {
                const color = `${family}-${shade}`;
                return `<button type="button" data-directory-color="${esc(color)}" aria-label="${esc(`${label} ${shade}`)}" aria-pressed="${row.color === color}">
                    <span aria-hidden="true" class="fs-directory-swatch fs-color-${esc(color)}"></span>${shade}</button>`;
            }).join('')}</div></details>`).join('')}</div>`;
}

export function directoryExportFields(allowStudents) {
    return `<fieldset><legend>Формат файла</legend>
        <label><input type="radio" name="format" value="json" checked> JSON, структура и банк</label>
        <label><input type="radio" name="format" value="zip"> ZIP, пакет предмета</label>
    </fieldset><fieldset data-zip-options hidden disabled><legend>Состав ZIP</legend>
        <label><input type="checkbox" name="curriculum" checked> Курсы, уроки и работы</label>
        <label><input type="checkbox" name="media" checked> Медиафайлы</label>
        ${allowStudents ? '<label><input type="checkbox" name="students"> Ученики и группы</label>' : ''}
    </fieldset>`;
}

export function directorySubmission(card, row, data) {
    const name = data.get('name');
    if (card === 'subjects') {
        return row
            ? { action: 'save', params: { key: row.key, name } }
            : { action: 'create', params: { key: data.get('key'), name, tasks_count: data.get('tasks_count') } };
    }
    if (card === 'periods') {
        const ends = data.getAll('holiday_until');
        const ranges = data.getAll('holiday_from').map((from, index) => ({ from, until: ends[index] }));
        return { action: 'save', params: {
            id: row?.id || '', action_type: row ? 'edit' : 'add', name,
            start_date: data.get('start_date'), end_date: data.get('end_date'), is_current: data.has('is_current') ? '1' : '0',
            holiday_ranges: JSON.stringify(ranges),
        } };
    }
    return { action: 'save', params: {
        room_id: row?.id || 0, name, seats: data.get('seats'), is_active: row?.is_active === false ? '0' : '1',
        allowed_subjects: data.getAll('allowed_subjects'),
    } };
}
