import assert from 'node:assert/strict';
import test from 'node:test';
import { archiveHtml, mountLogArchive } from '../../src/js/profile/manage/log-archive.js';

const initial = {
    channels: [{ label: '<Журнал>', count: 2, whole: false }], cutoff: '2026-11-01', last: null, can_purge: false,
};
const exported = { ...initial, can_purge: true, last: { exported_at: '2026-12-22', channels: { log: { count: 2 } } } };
const surface = () => {
    const handlers = new Map();
    return { handlers, disabled: true, addEventListener: (key, fn) => handlers.set(key, fn), removeEventListener: key => handlers.delete(key), fire: key => handlers.get(key)?.() };
};
function fixture() {
    const nodes = Object.fromEntries(['list', 'last', 'status', 'export', 'purge', 'refresh'].map(name => [name, surface()]));
    const root = { ...surface(), open: false, querySelector: key => nodes[key.slice(14, -1)] };
    return { nodes, root, open: () => { root.open = true; return root.fire('toggle'); } };
}

test('archive loads lazily; requires confirmation and refreshed server status for purge', async () => {
    assert.match(archiveHtml(), /<details[^>]+data-log-archive>/);
    const { nodes, root, open } = fixture();
    const actions = [];
    let state = initial;
    let accepted = false;
    let downloads = 0;
    let purges = 0;
    const destroy = mountLogArchive(root, async action => {
        actions.push(action);
        if (action === 'exportArchive') { state = exported; return { url: '/download' }; }
        if (action === 'purgeArchive') { state = { ...exported, can_purge: false }; return { deleted: { log: 2 } }; }
        return state;
    }, { confirm: async () => accepted, download: url => { assert.equal(url, '/download'); downloads++; }, onPurge: () => purges++ });
    assert.deepEqual(actions, []);
    await open();
    assert.match(nodes.list.innerHTML, /&lt;Журнал&gt;/);
    assert.equal(nodes.purge.disabled, true);
    await nodes.purge.fire('click');
    assert.deepEqual(actions, ['getStatus']);
    await nodes.export.fire('click');
    assert.equal(downloads, 1);
    assert.equal(nodes.purge.disabled, false);
    await nodes.purge.fire('click');
    assert.equal(actions.includes('purgeArchive'), false);
    accepted = true;
    await nodes.purge.fire('click');
    assert.equal(purges, 1);
    assert.equal(nodes.purge.disabled, true);
    assert.match(nodes.status.textContent, /Удалено записей: 2/);
    assert.deepEqual(actions, ['getStatus', 'exportArchive', 'getStatus', 'purgeArchive', 'getStatus']);
    destroy();
    assert.equal(root.handlers.size, 0);
    assert.equal(nodes.purge.handlers.size, 0);
});

test('archive disables competing actions and never purges after disposal during confirmation', async () => {
    const { nodes, root, open } = fixture();
    let approve;
    const actions = [];
    const destroy = mountLogArchive(root, async action => { actions.push(action); return exported; }, {
        confirm: () => new Promise(resolve => { approve = resolve; }),
    });
    await open();
    const pending = nodes.purge.fire('click');
    assert.equal(nodes.export.disabled, true);
    assert.equal(nodes.refresh.disabled, true);
    await nodes.export.fire('click');
    await nodes.purge.fire('click');
    destroy();
    approve(true);
    await pending;
    assert.deepEqual(actions, ['getStatus']);
});

test('failed archive status disables destructive action until successful retry', async () => {
    const { nodes, root, open } = fixture();
    let failed = false;
    const destroy = mountLogArchive(root, async () => {
        if (failed) throw new Error('Сетевая ошибка');
        return exported;
    });
    await open();
    assert.equal(nodes.purge.disabled, false);
    failed = true;
    await nodes.refresh.fire('click');
    assert.equal(nodes.purge.disabled, true);
    assert.equal(nodes.export.disabled, true);
    assert.equal(nodes.status.textContent, 'Сетевая ошибка');
    failed = false;
    await nodes.refresh.fire('click');
    assert.equal(nodes.purge.disabled, false);
    destroy();
});
