import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createGroupLiveBanner } from '../../src/js/profile/live-banner.js';

function mount(t, api) {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const text = {};
    const box = {
        hidden: true, classList: { add() {} }, setAttribute(name, val) { this[name] = val; },
        querySelector() { return text; },
    };
    const openSchedule = t.mock.fn();
    const open = t.mock.fn();
    const original = globalThis.window;
    globalThis.window = { open };
    t.after(() => { globalThis.window = original; });
    const banner = createGroupLiveBanner(box, api, openSchedule);
    return { box, text, open, openSchedule, banner };
}

const empty = { start: 100, end: 110, scheduled_at: '2026-09-10 15:00:00', player_url: '', group_lesson_id: 0 };
const assigned = { ...empty, start: 110, end: 120, player_url: '/lesson?gid=5&gl=6', group_lesson_id: 6 };

test('пустой интервал ведёт в расписание, следующий открывает плеер по времени сервера без опроса', async t => {
    const api = t.mock.fn(async () => ({ now: 99, lessons: [empty, assigned] }));
    const { box, text, banner, openSchedule, open } = mount(t, api);
    await banner.select(5, false);
    assert.ok(box.hidden);
    t.mock.timers.tick(1000);
    assert.equal(box.hidden, false);
    assert.equal(text.textContent, 'К расписанию');
    box.onclick();
    assert.deepEqual(openSchedule.mock.calls[0].arguments, [5, empty]);

    await banner.select(5, false);
    t.mock.timers.tick(10000);
    assert.equal(text.textContent, 'Открыть урок');
    box.onclick();
    assert.deepEqual(open.mock.calls[0].arguments, [assigned.player_url, '_blank', 'noopener']);
    t.mock.timers.tick(10000);
    assert.ok(box.hidden);
    assert.equal(box.onclick, null);
    assert.equal(api.mock.callCount(), 1);
    assert.deepEqual(api.mock.calls[0].arguments, ['getCalendar', { group_id: 5, live_only: 1 }]);
});

test('расписание использует ответ КТП и сразу учитывает назначение или снятие темы', async t => {
    const api = t.mock.fn();
    const { box, text, banner } = mount(t, api);
    await banner.select(5, true);
    banner.onCalendar(5, { now: 110, lessons: [assigned] });
    assert.equal(text.textContent, 'Открыть урок');
    banner.onCalendar(5, { now: 110, lessons: [{ ...assigned, player_url: '' }] });
    assert.equal(text.textContent, 'К расписанию');
    banner.onCalendar(5, null);
    assert.ok(box.hidden);
    assert.equal(api.mock.callCount(), 0);
});

test('после смены группы или выхода поздний ответ не возвращает чужой урок', async t => {
    let finish;
    const { box, banner } = mount(t, () => new Promise(resolve => { finish = resolve; }));
    const old = banner.select(5, false);
    await banner.select(6, true);
    finish({ now: 115, lessons: [assigned] });
    await old;
    banner.onCalendar(5, { now: 115, lessons: [assigned] });
    assert.ok(box.hidden);
    banner.onCalendar(6, { now: 99, lessons: [empty] });
    await banner.select(null, false);
    t.mock.timers.tick(2000);
    assert.ok(box.hidden);
    assert.equal(box.onclick, null);
});

test('отказ в доступе убирает кнопку, при следующем входе данные читаются заново', async t => {
    let denied = true;
    const { box, banner } = mount(t, async () => {
        if (denied) throw new Error('Нет доступа');
        return { now: 115, lessons: [assigned] };
    });
    await banner.select(5, false);
    assert.ok(box.hidden);
    denied = false;
    await banner.select(5, false);
    assert.equal(box.hidden, false);
});

test('назначенный вручную урок имеет приоритет при пересечении с пустым окном', async t => {
    const { box, text, banner } = mount(t);
    await banner.select(5, true);
    banner.onCalendar(5, { now: 105, lessons: [{ ...empty, end: 115 }, assigned] });
    assert.equal(text.textContent, 'К расписанию');
    t.mock.timers.tick(5000);
    assert.equal(text.textContent, 'Открыть урок');
    t.mock.timers.tick(10000);
    assert.ok(box.hidden);
});
