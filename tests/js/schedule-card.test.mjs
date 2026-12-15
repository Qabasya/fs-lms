import assert from 'node:assert/strict';
import test from 'node:test';

import { scheduleTone, chipBg, chipText, chipSoft, chipBorder } from '../../src/js/profile/utils.js';
import { initSchedule, scheduleCardHtml } from '../../src/js/profile/schedule-view.js';

/* Карточка «Расписание» одна на кабинет преподавателя и ученика: заголовок, переключатель, тело. */
test('schedule card has the title, the three-mode toggle and the body container', () => {
    const html = scheduleCardHtml();

    assert.match(html, /<h3>Расписание<\/h3>/);
    assert.match(html, /id="profSchedToggle"/);
    for (const mode of ['today', 'week', 'month']) {
        assert.ok(html.includes(`data-mode="${mode}"`), mode);
    }
    assert.match(html, /id="profSchedBody"/);
    assert.match(html, /prof-compact-seg ch-act/);
    assert.match(html, /aria-label="Выбрать режим расписания \(Сегодня\)"/);
});

test('schedule card toggle sits in the head so it wraps only when it does not fit', () => {
    const html = scheduleCardHtml();
    const head = html.slice(html.indexOf('prof-card-head'), html.indexOf('</div>', html.indexOf('profSchedToggle')) + 6);

    assert.ok(head.includes('profSchedToggle'));
    assert.ok(html.indexOf('profSchedBody') > html.indexOf('profSchedToggle'));
});

test('filters container is only rendered for employees', () => {
    assert.doesNotMatch(scheduleCardHtml(), /prof-sched-filters/);
    assert.match(scheduleCardHtml('', true), /prof-sched-filters" hidden/);
});

test('restored mode updates the toggle before the first render and selection persists', () => {
    const storage = new Map([['fsProfScheduleMode:42', 'month']]);
    const originalStorage = Object.getOwnPropertyDescriptor(globalThis, 'localStorage');
    const originalWindow = globalThis.window;
    Object.defineProperty(globalThis, 'localStorage', { configurable: true, value: {
        getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value),
    } });
    globalThis.window = { fsProfile: { user: { id: 42 } } };
    try {
        const buttons = ['today', 'week', 'month'].map(mode => ({
            dataset: { mode },
            classList: { toggle: () => {} },
            setAttribute(name, value) { this[name] = value; },
            addEventListener(_name, handler) { this.click = handler; },
        }));
        const toggle = { parentElement: null, closest: () => null, querySelectorAll: () => buttons };
        const day = { dataset: { day: '2027-01-15' }, addEventListener(_name, handler) { this.click = handler; } };
        const body = { innerHTML: '', querySelectorAll: selector => selector === '[data-day]' ? [day] : [] };
        let todayCalls = 0;
        const items = [
            { date: '2027-01-15', start: '18:00', kind: 'group', label: 'late-lesson' },
            { date: '2027-01-15', start: '12:00', kind: 'group', label: 'early-lesson' },
            { date: '2027-01-15', start: '15:00', kind: 'exam', label: 'exam-session' },
        ];
        let onlyLessons = false;
        const refresh = initSchedule({ toggle, body, items, matches: item => !onlyLessons || item.kind === 'group', todayHtml: () => { todayCalls++; return 'Сегодня'; }, cardHtml: item => item.label });
        assert.match(body.innerHTML, /prof-month-grid/);
        assert.equal(buttons[2]['aria-pressed'], 'true');
        assert.equal(todayCalls, 0);
        day.click();
        assert.match(body.innerHTML, /prof-week-grid/);
        assert.match(body.innerHTML, /15\.01/);
        assert.match(body.innerHTML, /early-lessonexam-sessionlate-lesson/);
        assert.equal(storage.get('fsProfScheduleMode:42'), 'week');
        buttons[2].click();
        assert.match(body.innerHTML, /early-lessonexam-sessionlate-lesson/);
        onlyLessons = true;
        refresh();
        assert.match(body.innerHTML, /early-lessonlate-lesson/);
        buttons[1].click();
        assert.match(body.innerHTML, /15\.01/);
        assert.match(body.innerHTML, /early-lessonlate-lesson/);
        assert.equal(items[0].start, '18:00', 'source order stays unchanged');
        buttons[0].click();
        assert.equal(todayCalls, 1);
        buttons[0].click();
        assert.equal(todayCalls, 1);
    } finally {
        if (originalStorage) Object.defineProperty(globalThis, 'localStorage', originalStorage);
        else delete globalThis.localStorage;
        globalThis.window = originalWindow;
    }
});

test('unconfigured subjects have a neutral color, independent of their name', () => {
    for (const subject of ['inf_oge', 'python', 'robo', 'inf_ege']) {
        assert.equal(scheduleTone('group', subject), 'fs-color-gray-7');
        assert.equal(chipBg(subject), 'chip-subject-bg fs-color-gray-7');
    }
    assert.equal(scheduleTone('exam', 'inf_oge'), 'tone-exam fs-color-gray-7');
});

test('all subject surfaces follow the configured palette, including exams and empty lessons', () => {
    const saved = globalThis.window;
    globalThis.window = { fsProfile: { subjectColors: { inf_oge: 'orange-7', python: 'grape-8', robo: 'invalid-7' } } };
    try {
        assert.equal(scheduleTone('group', 'inf_oge'), 'fs-color-orange-7');
        assert.equal(scheduleTone('individual', 'python'), 'fs-color-grape-8');
        assert.equal(scheduleTone('exam', 'python'), 'tone-exam fs-color-grape-8');
        assert.equal(scheduleTone('group', 'robo'), 'fs-color-gray-7');
        assert.equal(chipBg('python'), 'chip-subject-bg fs-color-grape-8');
        assert.equal(chipText('python'), 'chip-subject-text fs-color-grape-8');
        assert.equal(chipSoft('python'), 'chip-subject-soft fs-color-grape-8');
        assert.equal(chipBorder('python'), 'chip-subject-border fs-color-grape-8');
        window.fsProfile.subjectColors.python = 'green-7';
        assert.equal(chipBg('python'), 'chip-subject-bg fs-color-green-7');
        assert.equal(scheduleTone('exam', 'python'), 'tone-exam fs-color-green-7');
    } finally {
        globalThis.window = saved;
    }
});
