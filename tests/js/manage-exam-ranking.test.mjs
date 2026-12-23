import test from 'node:test';
import assert from 'node:assert/strict';
import { examSettingsHtml, examProfileState } from '../../src/js/profile/manage/exam-settings.js';
import { rankingSettingsHtml, rankingSubjectPatch, commitRankingPatch } from '../../src/js/profile/manage/ranking-settings.js';
import { readSettingsForm, settingsForms } from '../../src/js/profile/manage/settings-forms.js';

const exam = {
    profiles: [{
        key: 'math', name: '<Математика>', options: { '': 'Без экзамена', ege: 'ЕГЭ', oge: 'ОГЭ' },
        fields: { type: 'ege', year: 2027, duration: 235, scale: '0 100', enabled: true },
        rows: { 1: { label: 'Текст', paper: false, mode: 'numeric', max: 1 }, 2: { label: 'Ответ', paper: true, max: 2 } },
    }],
    subjects: [{ key: 'math', name: '<Математика>' }, { key: 'archive', name: 'Архив' }],
    exams: { product_9: 5, product_11: 99, hold_minutes: 20, ip_active_holds: 40, ip_hourly: 60, source_active_holds: 60,
        guest_retention_days: 365, unpaid_retention_days: 30, dates: { archive: '2027-06-01 10:00' }, contacts: { phone: '123' } },
    products: [{ id: 5, name: 'Экзамен', price: '100', purchasable: true }], woo: true,
    checklist: [{ ok: false, label: '<Готовность>', hint: 'Настройте товар' }],
    editProfiles: {}, editConfig: {},
};

test('exam cards retain dates, hybrid structure, PDF, products and escape titles', () => {
    const html = examSettingsHtml(exam);
    assert.match(html, /form="manage-exam-form-math"/);
    assert.match(html, /name="exam_weights\[2\]"/);
    assert.match(html, /Вручную · PDF/);
    assert.match(html, /name="exam_date__archive" type="datetime-local" value="2027-06-01T10:00"/);
    assert.match(html, /name="exam_product_9"/);
    assert.match(html, /Товар #99 \(недоступен\)/);
    assert.match(html, /&lt;Математика&gt;/);
    assert.match(html, /&lt;Готовность&gt; — Настройте товар/);
    assert.doesNotMatch(html, /<Математика>/);
    assert.equal((html.match(/data-exam-config=/g) || []).length, 2);
    assert.equal((html.match(/data-settings-card-toggle/g) || []).length, 4);
    assert.doesNotMatch(html, /<details/);
});

test('без WooCommerce товары не отправляются, а офис может редактировать профиль без конфигурации', () => {
    const html = examSettingsHtml({ ...exam, woo: false, editConfig: null });
    assert.doesNotMatch(html, /name="exam_product_/);
    assert.match(html, /WooCommerce не активен/);
    assert.match(html, /name="exam_hold_minutes"[^>]+ disabled/);
    assert.match(html, /Сохранить формат/);
    assert.equal((html.match(/type="submit"/g) || []).length, 1);
    const readonly = examSettingsHtml({ ...exam, editProfiles: null, editConfig: null });
    assert.doesNotMatch(readonly, /type="submit"/);
    assert.match(readonly, /name="exam_type"[^>]+ disabled/);
});

test('scale summary follows selected format, weights and number of scale entries', () => {
    const state = examProfileState('oge', '2027', ['1', '2'], '2, 3; 4 5', 'ОГЭ');
    assert.equal(state.hybrid, true);
    assert.match(state.summary, /3 балл/);
    assert.match(state.hint, /Введено 4 из 4/);
    assert.equal(examProfileState('computer', '2027', [], '', 'Компьютерный').hybrid, false);
});

const rank = {
    fields: { homework: 'ДЗ', attendance_streak_length: 'Серия' },
    weights: { homework: 1.5, attendance_streak_length: 3 },
    subjects: [{ key: 'math', name: '<Математика>', archived: true }],
    cards: [{ subject: { key: 'math', name: '<Математика>', archived: true }, policy: { enabled: false, homework: 1.5, attendance_streak_length: 3 } }],
    hidden_subjects: ['math'], excluded_students: [], students: [],
};

test('global and subject ranking retain fields, hidden subjects and legacy fractional weights', () => {
    const global = rankingSettingsHtml({ ...rank, subject_settings: false });
    assert.match(global, /Ранее сохранены дробные значения/);
    assert.match(global, /data-ranking-subject="math"/);
    assert.match(global, /&lt;Математика&gt; \(архив\)/);
    assert.match(global, /data-ranking-excluded/);
    const subject = rankingSettingsHtml({ ...rank, subject_settings: true });
    assert.match(subject, /data-ranking-card="math"/);
    assert.match(subject, /data-settings-card="ranking"/);
    assert.match(subject, /class="fs-ranking-weights fs-ranking-fields"/);
    assert.match(subject, /class="fs-ranking-subject-switch"/);
    assert.match(subject, /class="fs-ranking-exclusions"/);
    assert.match(subject, /data-ranking-fields hidden disabled/);
    assert.match(subject, /data-original="1.5"[^>]+step="any"/);
    assert.doesNotMatch(subject, /data-ranking-subject=/);
});

test('partial ranking patch does not send unchanged legacy fractions or disabled unsaved weights', () => {
    const previous = { subjects: { math: { enabled: '1', homework: '1.5', attendance_streak_length: '3' }, inf: { enabled: '1', homework: '2' } }, excluded_students: '5' };
    const current = { subjects: { math: { enabled: '0', homework: '5', attendance_streak_length: '4' }, inf: { enabled: '1', homework: '3' } }, excluded_students: '5,7' };
    const payload = rankingSubjectPatch(previous, current);
    assert.deepEqual(payload, { subject_settings: 1, subjects: { math: { enabled: '0' }, inf: { homework: '3' } }, settings: { excluded_students: '5,7' } });
    const saved = commitRankingPatch(previous, current, payload);
    assert.equal(saved.subjects.math.homework, '1.5');
    assert.equal(rankingSubjectPatch(saved, current), null);
    current.subjects.math.enabled = '1';
    assert.deepEqual(rankingSubjectPatch(saved, current).subjects.math, { enabled: '1', homework: '5', attendance_streak_length: '4' });
});

function control(name, type, value, attrs = {}) {
    return { name, type, value, disabled: false, ...attrs,
        matches(selector) { return selector === ':disabled' ? this.disabled || this.inDisabledFieldset : Boolean(this.picker); },
    };
}

test('form payload includes button picker and unchecked checkbox, but omits disabled structure and submitter', () => {
    const result = readSettingsForm({ elements: [
        control('exam_type', 'button', 'computer', { picker: true }),
        control('exam_enabled', 'checkbox', '1', { checked: false }),
        control('exam_scale', 'textarea', '0 100', { inDisabledFieldset: true }),
        control('submit', 'submit', 'save'),
        control('exam_product_9', 'button', '5', { picker: true, disabled: true }),
        control('key', 'hidden', 'math'),
    ] });
    assert.deepEqual(result, { exam_type: 'computer', exam_enabled: '0', key: 'math' });
});

test('independent forms block duplicate writes, preserve dirty drafts on failure and release original disabled state', async t => {
    const previous = globalThis.window;
    globalThis.window = { addEventListener() {}, removeEventListener() {}, confirm: () => false };
    t.after(() => { globalThis.window = previous; });
    const form = name => {
        const status = {};
        return {
            elements: [control(name, 'text', 'old'), control('disabled', 'text', '', { disabled: true })],
            status, reportValidity: () => true, querySelector: () => status,
            addEventListener(_, fn) { this.submit = fn; }, removeEventListener() { this.submit = null; },
            setAttribute() {}, removeAttribute() {},
        };
    };
    const forms = settingsForms();
    const dates = form('date'), guests = form('guest');
    let complete, fail, calls = 0;
    forms.bind(dates, payload => {
        calls++;
        assert.deepEqual(payload, { date: 'new' });
        return new Promise(resolve => { complete = resolve; });
    });
    forms.bind(guests, () => new Promise((_resolve, reject) => { fail = reject; }));
    dates.elements[0].value = 'new';
    guests.elements[0].value = 'draft';
    const event = { preventDefault() {} };
    const saving = dates.submit(event);
    await dates.submit(event);
    assert.equal(calls, 1);
    assert.equal(forms.canLeave(), false);
    const failing = guests.submit(event);
    fail(new Error('Ошибка'));
    await failing;
    assert.equal(guests.status.textContent, 'Ошибка');
    complete();
    await saving;
    assert.equal(dates.status.textContent, 'Сохранено.');
    assert.equal(dates.elements[0].disabled, false);
    assert.equal(dates.elements[1].disabled, true);
    assert.equal(forms.canLeave(), false);
    guests.elements[0].value = 'old';
    assert.equal(forms.canLeave(), true);
    forms.dispose();
    assert.equal(dates.submit, null);
});
