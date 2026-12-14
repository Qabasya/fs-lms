import assert from 'node:assert/strict';
import test from 'node:test';
import { readHybridGrade, bindHybridGradeAutosave } from '../../src/js/profile/hybrid-grade-autosave.js';

function boxFixture(id, { levels = false, values = [''] } = {}) {
    const inputs = values.map(value => ({ value, validity: { valid: true } }));
    const omitted = { checked: false };
    const feedback = { value: '' };
    const status = { textContent: '' };
    let selected = null;
    const listeners = {};
    const box = {
        id,
        querySelector: selector => ({ '.stg-not-started': omitted, '.stg-level:checked': selected, '.stg-level': levels ? {} : null, '.stg-fb': feedback, '.stg-autosave-status': status })[selector],
        querySelectorAll: () => levels ? [] : inputs.map((input, i) => ({ dataset: { idx: String(i) }, querySelector: () => input })),
        addEventListener: (name, fn) => { listeners[name] = fn; },
    };
    return { box, inputs, omitted, feedback, status, choose(value) { selected = { value }; }, change(selector) { listeners.change({ target: { matches: s => s === selector } }); } };
}
const tick = () => new Promise(resolve => setImmediate(resolve));

test('неполные критерии не отправляются, ноль сохраняется', () => {
    const f = boxFixture(1, { values: ['', '2'] });
    assert.equal(readHybridGrade(f.box), null);
    f.inputs[0].value = '0';
    assert.deepEqual(JSON.parse(readHybridGrade(f.box).criteria_scores), { 0: '0', 1: '2' });
    f.omitted.checked = true;
    assert.equal(readHybridGrade(f.box).not_started, 1);
    assert.equal(readHybridGrade(f.box).criteria_scores, '{}');
});

test('автосохранение двух заданий последовательно, повторное изменение не теряется', async () => {
    const a = boxFixture(1, { levels: true });
    const b = boxFixture(2);
    const calls = [];
    const resolvers = [];
    let busy = false;
    const isBusy = bindHybridGradeAutosave([a.box, b.box], { save: (box, payload) => { calls.push([box.id, payload]); return new Promise(resolve => resolvers.push(resolve)); }, onBusy: value => { busy = value; }, onError: assert.fail });
    a.choose('0'); a.change('.stg-level');
    b.inputs[0].value = '2'; b.change('.stgc-points');
    assert.equal(calls.length, 1);
    assert.equal(busy, true);
    a.choose('1'); a.change('.stg-level');
    resolvers.shift()(); await tick();
    assert.equal(calls.length, 2);
    assert.equal(calls[1][0], 1);
    assert.equal(calls[1][1].score, '1');
    resolvers.shift()(); await tick();
    assert.equal(calls[2][0], 2);
    resolvers.shift()(); await tick();
    assert.equal(isBusy(), false);
    assert.equal(busy, false);
});
