import test from 'node:test';
import assert from 'node:assert/strict';
import { settingsCard, settingsAccordion, initSettingsAccordions } from '../../src/js/profile/manage/card.js';
import { segmentedLinksHtml } from '../../src/js/profile/segmented.js';

test('settings cards use one padded body, with escaped title and trusted slots', () => {
    const html = settingsCard('<Заголовок>', '<p>Содержимое</p>', '<button>Действие</button>');
    assert.match(html, /prof-card-head"><h2>&lt;Заголовок&gt;<\/h2><button>Действие<\/button>/);
    assert.match(html, /prof-card-body"><p>Содержимое<\/p>/);
    assert.doesNotMatch(settingsCard('', 'Загрузка…'), /prof-card-head/);
});
test('archive navigation uses real links and only the active view has aria-current', () => {
    const html = segmentedLinksHtml('Списки предметов', [
        { href: '/profile/?tab=directories#subjects', label: 'Активные (5)', active: true, data: { 'data-directory-view': 'active', 'data-manage-route': 'manage-settings' } },
        { href: '/profile/?tab=directories&subject_view=archived#subjects', label: 'Архив (0)', data: { 'data-directory-view': 'archived' } },
    ]);
    assert.match(html, /<nav class="prof-seg"/);
    assert.match(html, /aria-current="page">Активные \(5\)/);
    assert.match(html, /subject_view=archived#subjects/);
    assert.equal(html.match(/aria-current/g).length, 1);
    assert.doesNotMatch(html, /<button/);
});

test('all accordions share one toggle, controlled body and initial state', () => {
    const html = settingsAccordion('exams', '<Экзамены>', '<p>Форма</p>', '<button>Действие</button>');
    assert.match(html, /data-settings-card="exams"/);
    assert.match(html, /aria-expanded="true" aria-controls="fs-settings-card-exams">&lt;Экзамены&gt;/);
    assert.match(html, /id="fs-settings-card-exams" data-settings-card-body><p>Форма<\/p>/);
    const closed = settingsAccordion('exam-profile-math', 'Математика', 'Поля', '', { expanded: false, remember: false });
    assert.match(closed, /data-settings-card-temporary/);
    assert.match(closed, /aria-expanded="false"/);
    assert.match(closed, /data-settings-card-body hidden>/);
});

test('accordion clicks remember state per user and preserve form content; invalid fields reopen panels', t => {
    const old = { window: globalThis.window, document: globalThis.document, localStorage: globalThis.localStorage };
    const storage = new Map();
    globalThis.window = { fsProfile: { user: { id: 8 } } };
    globalThis.document = { activeElement: null };
    globalThis.localStorage = { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value) };
    t.after(() => Object.assign(globalThis, old));
    const url = new URL('https://lms.test/profile/');
    const handlers = new Map();
    const body = { hidden: false, contains: () => false, value: 'draft' };
    const trigger = {
        expanded: 'true', getAttribute() { return this.expanded; },
        setAttribute(_, value) { this.expanded = value; }, closest: () => card,
    };
    const card = { dataset: { settingsCard: 'ranking' }, hasAttribute: () => false,
        querySelector: selector => selector.includes('toggle') ? trigger : body,
    };
    const root = { contains: () => true, addEventListener: (key, fn) => handlers.set(key, fn), removeEventListener: key => handlers.delete(key) };
    const destroy = initSettingsAccordions(root, url);
    handlers.get('click')({ target: { closest: () => trigger } });
    assert.equal(body.hidden, true);
    assert.equal(trigger.expanded, 'false');
    assert.equal(body.value, 'draft');
    assert.match(settingsAccordion('ranking', 'Рейтинг', '', '', { url }), /aria-expanded="false"/);
    handlers.get('invalid')({ target: { closest: () => card } });
    assert.equal(body.hidden, false);
    assert.equal(trigger.expanded, 'true');
    assert.equal(body.value, 'draft');
    destroy();
    assert.equal(handlers.size, 0);
});

test('the entire accordion header toggles except interactive controls, including the drag handle', t => {
    const old = { window: globalThis.window, document: globalThis.document, localStorage: globalThis.localStorage };
    globalThis.window = {};
    globalThis.document = { activeElement: null };
    globalThis.localStorage = { getItem: () => '[]', setItem() {} };
    t.after(() => Object.assign(globalThis, old));
    let click;
    const body = { hidden: false, contains: () => false };
    const trigger = {
        getAttribute: () => String(!body.hidden), setAttribute() {}, closest: () => card,
    };
    const card = { hasAttribute: () => false, dataset: { settingsCard: 'exams' }, querySelector: s => s.includes('toggle') ? trigger : body };
    const head = { querySelector: () => trigger, contains: () => true };
    const root = { contains: () => true, addEventListener: (type, fn) => { if (type === 'click') click = fn; }, removeEventListener() {} };
    initSettingsAccordions(root, new URL('https://lms.test/profile/'));
    const target = interactive => ({ closest: s => s === '.prof-card-head' ? head : s === '[data-settings-card-toggle]' ? null : interactive });
    click({ target: target(null) });
    assert.equal(body.hidden, true);
    click({ target: target({}) });
    assert.equal(body.hidden, true);
    click({ target: target(null) });
    assert.equal(body.hidden, false);
    assert.match(settingsAccordion('exams', 'Экзамены', ''), /data-settings-card-move/);
    assert.doesNotMatch(settingsAccordion('exam-profile-1', 'Профиль', '', '', { remember: false }), /data-settings-card-move/);
    assert.match(settingsAccordion('email-1', 'Письмо', '', '', { form: true, attrs: { 'data-email-template': '1' } }), /^<form class="prof-card"[^>]+data-email-template="1"/);
});
