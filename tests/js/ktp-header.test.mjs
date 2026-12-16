import assert from 'node:assert/strict';
import { test } from 'node:test';
import { groupBankHeadHtml, publicationButtonHtml, changeCourseButtonHtml, emptyStateHtml, openProgramHtml, ktpHelpHtml } from '../../src/js/profile/ktp/ktp-templates.js';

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
    assert.match(help, /поставьте его на нужную дату вручную/);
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
