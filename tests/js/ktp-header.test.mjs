import assert from 'node:assert/strict';
import { test } from 'node:test';
import { groupBankHeadHtml, publicationButtonHtml, changeCourseButtonHtml, emptyStateHtml, openProgramHtml, ktpHelpHtml, themeCardHtml, placedThemeHtml, extraCardHtml, lessonTimesHtml } from '../../src/js/profile/ktp/ktp-templates.js';
import { attachDeadlinesClick } from '../../src/js/profile/ktp/ktp-popovers.js';

test('двойное открытие дедлайнов делает один запрос и игнорирует удалённую карточку', async () => {
    let click, respond, calls = 0;
    const anchor = { dataset: { glid: '42' }, isConnected: true, addEventListener(_name, listener) { click = listener; } };
    attachDeadlinesClick(anchor, () => { calls++; return new Promise(resolve => { respond = resolve; }); });
    const event = { stopPropagation() {} };
    const first = click(event);
    await click(event);
    assert.equal(calls, 1);
    anchor.isConnected = false;
    respond({ works: [] });
    await first;
});

test('выбор темы доступен только на свободное время в редактируемой КТП', () => {
    const times = ['09:00–10:00', '16:00–17:30'];
    const themes = [{ scheduled_at: '2026-07-02 09:00:00', status: 'held' }];
    const html = lessonTimesHtml('2026-07-02', times, themes, true);
    assert.match(html, /data-start="2026-07-02 16:00:00"/);
    assert.doesNotMatch(html, /data-start="2026-07-02 09:00:00"/);
    assert.doesNotMatch(lessonTimesHtml('2026-07-02', times, themes, false), /<button/);
});

test('публикация КТП переключается одной кнопкой с общей шириной', () => {
    const draft = publicationButtonHtml({ assigned: true, locked: false });
    const published = publicationButtonHtml({ assigned: true, locked: true });
    assert.match(draft, /ktp-publish-btn prof-btn-primary" id="ktpPublication">Опубликовать/);
    assert.match(published, /ktp-publish-btn" id="ktpPublication">Снять публикацию/);
    assert.equal(publicationButtonHtml({ assigned: false }), '');
    assert.equal(publicationButtonHtml({ assigned: true, individual: true }), '');
    assert.equal(publicationButtonHtml({ assigned: true, open: true }), '');
});

test('выбор группы остаётся в банке тем открытого курса', () => {
    const picker = '<button id="ktpGroupBtn">Группа 1</button>';
    const html = openProgramHtml([], groupBankHeadHtml(picker), '');
    assert.match(html, /class="prof-theme-bank[^"]*">\s*<div class="tb-group-head"><span class="tb-group-label">Группа:<\/span><button id="ktpGroupBtn">/);
    assert.match(html, /<div class="tb-head">\s*<h3>Темы курса<\/h3>/);
});

test('справка описывает только ручное размещение тем', () => {
    const help = ktpHelpHtml();
    assert.doesNotMatch(help, /Отменить распределение|Распределить|хвост сдвинется/);
    assert.match(help, /даты остальных тем не изменятся/);
    assert.doesNotMatch(help, /продолжить тему|поставить вместе/i);
    assert.match(help, /одно занятие можно поставить одну тему/);
});

test('назначение и смена курса доступны только при соответствующем праве', () => {
    const g = { name: 'Группа 1' };
    assert.match(emptyStateHtml(g, false), /Курс данной группе еще не назначен/);
    assert.doesNotMatch(emptyStateHtml(g, false), /ktpCourseSel|ktpAssignBtn/);
    assert.match(emptyStateHtml(g, true), /ktpCourseSel/);
    assert.equal(changeCourseButtonHtml(false, false), '');
    assert.match(changeCourseButtonHtml(true, false), /Сменить курс/);
    assert.match(changeCourseButtonHtml(true, true), /disabled/);
    assert.doesNotMatch(ktpHelpHtml({ canAssignCourse: false }), /Сменить курс/);
});

test('публикация КТП блокирует перетаскивание и тем банка, и занятий календаря', () => {
    const theme = { group_lesson_id: 42, n: 1, topic: 'Тема', part: 1, total_parts: 1, player_url: '/lesson/?gl=42' };
    const lockedBank = themeCardHtml(theme, true, true);
    const lockedCalendar = placedThemeHtml(theme, false, false, true, true);
    assert.match(lockedBank, /ktp-drag-locked" draggable="false"/);
    assert.doesNotMatch(lockedBank, /tc-grip/);
    assert.match(lockedBank, /data-tooltip="Сначала снимите публикацию КТП" data-tooltip-placement="cursor" tabindex="0"/);
    assert.doesNotMatch(themeCardHtml(theme), /data-tooltip/);
    assert.doesNotMatch(lockedCalendar, /Сначала снимите публикацию/);
    assert.match(lockedCalendar, /data-tooltip-placement="anchor" data-tooltip="Дедлайны работ"/);
    assert.doesNotMatch(lockedCalendar, /\stitle=/);
    assert.match(lockedCalendar, /draggable="false"/);
    assert.doesNotMatch(lockedCalendar, /ktp-drag-locked/);
    assert.doesNotMatch(lockedCalendar, /title="Тема"/);
    assert.match(lockedCalendar, /data-url="\/lesson\/\?gl=42"/);
    assert.match(lockedCalendar, /pt-deadlines/);
    assert.doesNotMatch(lockedCalendar, /pt-more/);
    assert.doesNotMatch(ktpHelpHtml({ locked: true }), /Продолжить тему|Заменить тему/);
    assert.doesNotMatch(placedThemeHtml(theme, false), /pt-more|data-kind="continue"/);
    assert.match(placedThemeHtml({ ...theme, lesson_id: 3 }, false), /data-replace="1"/);
    assert.doesNotMatch(placedThemeHtml({ ...theme, lesson_id: 3, can_replace: false }, false), /data-replace/);
    assert.match(placedThemeHtml({ ...theme, part: 2, total_parts: 2 }, false), /data-kind="remove"/);
    assert.doesNotMatch(placedThemeHtml({ ...theme, status: 'held', is_over: false }, false), /pt-recording--err/);
    assert.match(placedThemeHtml({ ...theme, status: 'held', is_over: true }, false), /pt-recording--err/);
    assert.match(themeCardHtml(theme, true, false), /draggable="true"/);
    assert.match(placedThemeHtml(theme, false, false, true, false), /draggable="true"/);
    assert.doesNotMatch(placedThemeHtml(theme, false, false, true, false), /ktp-drag-locked/);
    assert.doesNotMatch(extraCardHtml({ extra_key: 'x', topic: 'Дополнительное' }), /ktp-drag-locked/);
});

test('указатель перехода в календаре доступен только на занятиях со ссылкой и правом открытия', () => {
    const lesson = { group_lesson_id: 1, n: 1, topic: 'Тема', player_url: '/lesson/' };
    for (const locked of [false, true]) {
        assert.match(placedThemeHtml(lesson, false, false, true, locked), /^<div [^>]*data-url="\/lesson\/"/);
        assert.doesNotMatch(placedThemeHtml(lesson, false, false, false, locked), /^<div [^>]*data-url/);
        assert.doesNotMatch(placedThemeHtml({ ...lesson, player_url: '' }, false, false, true, locked), /^<div [^>]*data-url/);
    }
    assert.match(extraCardHtml(lesson, true), /^<div [^>]*data-url="\/lesson\/"/);
    assert.doesNotMatch(extraCardHtml(lesson, false), /^<div [^>]*data-url/);
});

test('проведённая тема и защищённое продолжение доступны для просмотра, но не для перетаскивания и удаления', () => {
    const theme = { group_lesson_id: 42, lesson_id: 3, part: 2, total_parts: 2, topic: 'Продолжение', can_move: false, can_replace: false, player_url: '/lesson/' };
    const html = placedThemeHtml(theme, false);
    assert.match(html, /draggable="false"/);
    assert.match(html, /data-url="\/lesson\/"/);
    assert.doesNotMatch(html, /pt-more|data-kind="remove"/);
});

test('старое закрепление не меняет разметку и не показывает булавку в карточке КТП', () => {
    const lesson = { group_lesson_id: 7, topic: 'Тема', part: 1, total_parts: 1 };
    const manual = placedThemeHtml({ ...lesson, is_pinned: true }, false);
    assert.equal(manual, placedThemeHtml({ ...lesson, is_pinned: false }, false));
    assert.doesNotMatch(manual, /pt-pin|placed-theme pinned/);
    assert.match(placedThemeHtml({ ...lesson, off_schedule: true }, false), /pt-off-schedule/);
});

test('КТП без преподавательского доступа не показывает инструменты проведения даже для незапертого календаря', () => {
    const lesson = { group_lesson_id: 1, n: 1, topic: 'Тема', part: 1, total_parts: 1, player_url: '/lesson/', recording_url: '/recording/' };
    for (const locked of [false, true]) {
        const card = placedThemeHtml(lesson, true, true, false, locked);
        assert.match(card, /draggable="false"/);
        assert.doesNotMatch(card, /pt-more|pt-deadlines|pt-recording|data-url=/);
    }
    const extra = extraCardHtml({ ...lesson, extra_key: 'extra' }, false);
    assert.doesNotMatch(extra, /pt-extra-more|data-url=/);
    assert.match(changeCourseButtonHtml(true, false), /Сменить курс/);
});
