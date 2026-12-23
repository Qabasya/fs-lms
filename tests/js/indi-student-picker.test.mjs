import assert from 'node:assert/strict';
import test from 'node:test';

import { openOffScheduleModal } from '../../src/js/profile/ktp/ktp-offschedule-modal.js';
import { requestGradePopClose } from '../../src/js/profile/utils.js';
import { openIndiModal } from '../../src/js/profile/indi-modal.js';

const roster = { students: [{ person_id: '21', name: 'А <Б>' }, { person_id: 22, name: 'В' }] };
const tick = () => new Promise(resolve => setImmediate(resolve));

function node() {
    const listeners = new Map();
    const classes = new Set();
    const attrs = new Map();
    const text = {};
    return {
        isConnected: true, disabled: false, dataset: {}, style: {},
        classList: {
            add: (...names) => names.forEach(name => classes.add(name)),
            remove: (...names) => names.forEach(name => classes.delete(name)),
            toggle: (name, on) => on ? classes.add(name) : classes.delete(name),
            contains: name => classes.has(name),
        },
        addEventListener: (type, fn) => listeners.set(type, fn),
        removeEventListener: type => listeners.delete(type),
        setAttribute: (name, value) => attrs.set(name, value),
        removeAttribute: name => attrs.delete(name),
        getAttribute: name => attrs.get(name),
        getBoundingClientRect: () => ({ left: 10, right: 210, width: 200, top: 10, bottom: 40, height: 30 }),
        querySelector: sel => sel === '.kp-txt' ? text : null,
        focus() { document.activeElement = this; },
        fire(type, details = {}) {
            const event = { preventDefault() { this.prevented = true; }, stopPropagation() { this.stopped = true; }, ...details };
            listeners.get(type)?.(event);
            return event;
        },
    };
}

function fixture(getRoster, extra, mutate = async () => ({})) {
    const pop = node();
    const menu = node();
    let fields = {};
    const calls = [];
    let checks;
    let all;
    const field = value => ({ ...node(), value });
    Object.defineProperty(pop, 'innerHTML', {
        set(html) {
            Object.values(fields).forEach(el => { el.isConnected = false; });
            fields = Object.fromEntries([...html.matchAll(/\bid="((?:gi|os)\w+)"[^>]*>/g)].map(([tag, id]) => [
                `#${id}`, field(/\svalue="([^"]*)"/.exec(tag)?.[1] || ''),
            ]));
            fields['#giStudents']?.setAttribute('aria-label', 'Ученики');
            for (const [, kind, action] of html.matchAll(/data-(gi|os)="(\w+)"/g)) fields[`[data-${kind}="${action}"]`] = node();
            fields['.gp-form'] = { querySelectorAll: () => Object.entries(fields).filter(([key]) => key.startsWith('#')).map(([, value]) => value) };
        },
    });
    pop.querySelector = sel => {
        const attr = /^\.kp-field-picker\[(aria-[\w-]+)="true"\]$/.exec(sel)?.[1];
        return attr ? Object.values(fields).find(f => f.getAttribute?.(attr) === 'true') : fields[sel];
    };
    let menuHtml = '';
    Object.defineProperty(menu, 'innerHTML', {
        get: () => menuHtml,
        set(html) {
            menuHtml = html;
            all = { ...node(), checked: false };
            checks = [...html.matchAll(/data-multi-option value="([^"]*)"\s*(checked)?/g)].map(([, value, checked]) => ({
                ...field(value), checked: Boolean(checked),
            }));
        },
    });
    menu.querySelector = sel => sel === '[data-multi-all]' ? all : null;
    menu.querySelectorAll = sel => sel === '[data-multi-option]' ? checks : [];
    menu.contains = el => el === all || checks.includes(el);

    const elements = { profCtxMenu: menu, profGradePop: pop, profCtxBackdrop: node() };
    globalThis.document = { getElementById: id => elements[id] };
    globalThis.window = { innerWidth: 1280, innerHeight: 800, addEventListener() {}, removeEventListener() {} };

    const open = () => openIndiModal({
        api: async (action, data) => {
            calls.push([action, data]);
            if (action === 'getRoster') return getRoster();
            return mutate(action, data);
        },
        anchor: node(), groups: [{ id: 8, broadcast_url: 'https://group.test' }],
        multi: true, fixed: { group: { id: 8 }, date: '2026-12-19' }, extra,
    });
    return {
        open, pop, menu, calls, field: sel => fields[sel], checks: () => checks, all: () => all,
        button: () => fields['#giStudents'], save: () => fields['[data-gi="save"]'].fire('click'),
        cancel: () => fields['[data-gi="cancel"]'].fire('click'),
    };
}

test('форма блокирует запись при загрузке и ошибке ростера; повтор и «Все» восстанавливают выбор', async () => {
    let attempt = 0;
    let rejectLoad;
    const first = new Promise((resolve, reject) => { rejectLoad = reject; });
    const form = fixture(() => ++attempt === 1 ? first : roster);
    form.open();
    assert.equal(form.button().disabled, true);
    form.save();
    rejectLoad(new Error('offline'));
    await tick();
    assert.equal(form.button().getAttribute('aria-invalid'), 'true');
    assert.match(form.button().querySelector('.kp-txt').textContent, /Повторить/);
    form.save();
    assert.equal(document.activeElement, form.button());
    assert.equal(form.calls.some(([action]) => action === 'createIndividual'), false);

    form.button().fire('click');
    await tick();
    assert.equal(attempt, 2);
    form.button().fire('click');
    assert.match(form.menu.innerHTML, /А &lt;Б&gt;/);
    assert.equal(document.activeElement, form.all());
    form.all().checked = true;
    form.menu.fire('change', { target: form.all() });
    assert.deepEqual(form.checks().map(check => check.checked), [true, true]);
    form.checks()[0].checked = false;
    form.menu.fire('change', { target: form.checks()[0] });
    assert.equal(form.all().indeterminate, true);
    const escape = form.menu.fire('keydown', { key: 'Escape' });
    assert.ok(escape.prevented && escape.stopped);
    assert.equal(document.activeElement, form.button());
    assert.equal(form.button().getAttribute('aria-expanded'), 'false');
    assert.equal(form.button().querySelector('.kp-txt').textContent, 'Выбрано: 1 из 2');
    form.save();
    assert.deepEqual(form.calls.at(-1), ['createIndividual', {
        group_id: 8, scheduled_at: '2026-12-19 15:00:00', ends_at: '2026-12-19 16:00:00',
        room_id: '0', lesson_id: '', student_person_ids: [22], broadcast_url: '',
    }]);
});

test('правка предвыбирает сохранённого ученика и учитывает открытый список перед сохранением', async () => {
    const extra = { extra_key: 'extra', group_id: 8, scheduled_at: '2026-12-18 17:00:00', students: [{ person_id: 21 }] };
    const form = fixture(() => roster, extra);
    form.open();
    await tick();
    form.button().fire('click');
    assert.deepEqual(form.checks().map(check => check.checked), [true, false]);
    form.all().checked = true;
    form.menu.fire('change', { target: form.all() });
    form.save();
    assert.equal(form.menu.classList.contains('open'), false);
    assert.equal(form.calls.at(-1)[0], 'updateExtra');
    assert.deepEqual(form.calls.at(-1)[1].student_person_ids, [21, 22]);
});

test('поздний ростер закрытой формы не заменяет пустой ростер следующей', async () => {
    let resolveLoad;
    const first = new Promise(resolve => { resolveLoad = resolve; });
    let attempt = 0;
    const form = fixture(() => ++attempt === 1 ? first : { students: [] });
    form.open();
    form.cancel();
    form.open();
    await tick();
    resolveLoad(roster);
    await tick();
    assert.equal(form.button().disabled, true);
    assert.equal(form.button().querySelector('.kp-txt').textContent, 'В группе нет учеников');
    form.save();
    assert.equal(form.calls.some(([action]) => action === 'createIndividual'), false);
    form.cancel();
});

test('индивидуальное занятие: пустое начало и обратный интервал не отправляются, ошибка сохраняет ввод, повтор не дублирует запись', async () => {
    let rejectSave;
    let attempts = 0;
    const pending = new Promise((resolve, reject) => { rejectSave = reject; });
    const form = fixture(() => roster, undefined, action => action === 'createIndividual' && ++attempts === 1 ? pending : {});
    form.open();
    await tick();
    form.button().fire('click');
    form.all().checked = true;
    form.menu.fire('change', { target: form.all() });
    form.field('#giTime').value = '';
    form.save();
    form.field('#giTime').value = '16:00';
    form.field('#giTimeEnd').value = '15:00';
    form.save();
    assert.equal(attempts, 0);
    form.field('#giTimeEnd').value = '17:00';
    form.save();
    form.save();
    requestGradePopClose();
    assert.equal(attempts, 1);
    assert.equal(form.pop.classList.contains('open'), true);
    assert.equal(form.field('[data-gi="save"]').disabled, true);
    assert.equal(form.field('#giTimeEnd').disabled, true);
    rejectSave(new Error('Ошибка сохранения'));
    await tick();
    assert.equal(form.field('#giTimeEnd').value, '17:00');
    assert.equal(form.pop.classList.contains('open'), true);
    assert.equal(form.field('[data-gi="save"]').disabled, false);
    assert.equal(form.field('#giTimeEnd').disabled, false);
    form.save();
    await tick();
    assert.equal(attempts, 2);
    assert.equal(form.pop.classList.contains('open'), false);
});

test('перенос урока: ошибку и отмену конфликта можно исправить без потери даты и времени', async () => {
    const form = fixture(() => roster);
    let resolveSave, rejectSave;
    const calls = [];
    openOffScheduleModal({
        anchor: node(), day: '2026-12-19', dateEditable: true,
        onConfirm: params => { calls.push(params); return new Promise((resolve, reject) => { resolveSave = resolve; rejectSave = reject; }); },
    });
    const save = form.field('[data-os="save"]');
    form.field('#osDay').value = '';
    save.fire('click');
    assert.equal(calls.length, 0);
    form.field('#osDay').value = '2026-12-20';
    form.field('#osTimeEnd').value = '14:00';
    save.fire('click');
    assert.equal(calls.length, 0);
    form.field('#osTimeEnd').value = '17:00';
    save.fire('click');
    save.fire('click');
    requestGradePopClose();
    assert.equal(calls.length, 1);
    assert.equal(form.pop.classList.contains('open'), true);
    assert.equal(form.field('#osTimeEnd').disabled, true);
    rejectSave(new Error('Ошибка сети'));
    await tick();
    assert.equal(save.disabled, false);
    assert.equal(form.field('#osDay').value, '2026-12-20');
    assert.equal(form.field('#osTimeEnd').value, '17:00');
    save.fire('click');
    assert.deepEqual(calls[1], { day: '2026-12-20', scheduledAt: '2026-12-20 15:00:00', endsAt: '2026-12-20 17:00:00' });
    resolveSave(false);
    await tick();
    assert.equal(form.field('#osDay').disabled, false);
    assert.equal(form.pop.classList.contains('open'), true);
    save.fire('click');
    resolveSave(true);
    await tick();
    assert.equal(form.pop.classList.contains('open'), false);
});
