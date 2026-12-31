import assert from 'node:assert/strict';
import test from 'node:test';

globalThis.window = { location: { href: 'https://site.test/profile/?screen=exam-results&exam_x=1' } };

const { hrefOf } = await import('../../src/js/profile/new-tab.js');

/** Строка кабинета: только то, что читает hrefOf. */
const row = (screen, dataset) => ({
    dataset,
    matches: () => false,
    closest: () => ({ dataset: { screen } }),
});

test('exam attempt row in results opens its work through a deep link', () => {
    const href = hrefOf(row('exam-results', { srcType: 'attempt', srcId: '77' }));

    assert.equal(href, 'https://site.test/profile/?screen=exam-results&attempt=77');
});

test('exam attempt row has no address on screens without the deep link', () => {
    assert.equal(hrefOf(row('works', { srcType: 'attempt', srcId: '77' })), null);
});

test('submission rows keep their own deep link', () => {
    assert.equal(
        hrefOf(row('works', { srcType: 'submission', srcId: '5' })),
        'https://site.test/profile/?screen=works&submission=5',
    );
});

test('строки внимания в новой вкладке сохраняют группу, месяц и ученика', () => {
    assert.equal(hrefOf(row('dashboard', { attentionScreen: 'works', attentionGroup: '12' })), 'https://site.test/profile/?screen=works&gid=12');
    assert.equal(hrefOf(row('dashboard', { attentionScreen: 'journal', attentionGroup: '12', attentionDate: '2026-11-28' })), 'https://site.test/profile/?screen=journal&gid=12&date=2026-11-28');
    assert.equal(hrefOf(row('dashboard', { attentionScreen: 'summary', attentionGroup: '12', attentionPerson: '5' })), 'https://site.test/profile/?screen=summary&gid=12&pid=5');
});

test('native group links keep their exact tab and zone when opened separately', () => {
    const href = 'https://site.test/profile/?screen=works&zone=learn&gid=2&group_tab=works';
    assert.equal(hrefOf({ href, dataset: { grp: '2' }, matches: selector => selector === 'a[href]' }), href);
});

test('group submission deep link keeps the selected group, filters and teaching scope', () => {
    const original = window.location.href;
    try {
        window.location.href = 'https://site.test/profile/?zone=learn&screen=works&gid=2&group_tab=works&works_p=4';
        assert.equal(hrefOf(row('works', { srcType: 'submission', srcId: '5' })), window.location.href + '&submission=5');
        window.location.href = 'https://site.test/profile/?zone=manage&screen=dashboard';
        assert.equal(hrefOf(row('dashboard', { attentionScreen: 'works', attentionGroup: '12' })), 'https://site.test/profile/?zone=manage&screen=works&gid=12');
    } finally { window.location.href = original; }
});
