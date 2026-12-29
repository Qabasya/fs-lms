import assert from 'node:assert/strict';
import { test } from 'node:test';

import { endTime, toDateTimeLocal, sessionsByDate, inPeriod, validateEventForm, seatOptions, resultStatusPillHtml, sessionPickerLabel } from '../../src/js/profile/exams/exam-common.js';
import { progressPillHtml, conductActionsHtml, sessionLabel, matchesConductResult } from '../../src/js/profile/exams/exam-conduct.js';

test('очередь проверки различает ожидающие, готовые и утверждённые работы сеанса', () => {
    for (const result_status of ['none', 'pending_review', 'ready', 'approved']) {
        const row = { result_status };
        assert.equal(matchesConductResult(row, 'all'), true);
        for (const filter of ['pending_review', 'ready', 'approved']) {
            assert.equal(matchesConductResult(row, filter), result_status === filter);
        }
    }
});

test('выбор сеанса содержит кабинет, местную дату, время и число записей', () => {
    const session = {date: '2026-03-12', time_start: '10:00', room_name: 'Кабинет 3', registered: 2};
    assert.equal(sessionLabel(session), 'Чт · Кабинет 3 · 12.03.2026, 10:00 · 2 записи');
    assert.equal(sessionLabel({...session, room_name: '', registered: 0}), 'Чт · Кабинет не указан · 12.03.2026, 10:00 · 0 записей');
});

test('единая подпись фильтра и переноса сохраняет кабинет и при необходимости число мест', () => {
    const session = { date: '2026-12-25', time_start: '15:30', room_name: 'Кабинет 12', free: 3 };
    assert.equal(sessionPickerLabel(session), 'Пт · Кабинет 12 · 25.12.2026, 15:30');
    assert.equal(sessionPickerLabel(session, 'free'), 'Пт · Кабинет 12 · 25.12.2026, 15:30 · 3 места');
    assert.equal(sessionPickerLabel({ ...session, room_name: ' ' }), 'Пт · Кабинет не указан · 25.12.2026, 15:30');
    assert.equal(sessionPickerLabel(session, 'registered'), 'Пт · Кабинет 12 · 25.12.2026, 15:30');
});

test('промежуточные этапы прохождения жёлтые, неявка красная', () => {
	for (const status of ['not_started', 'in_progress', 'submitted']) {
		assert.match(progressPillHtml(status, 'Этап'), /prof-state-wait/);
	}
	assert.match(progressPillHtml('missed', 'Неявка'), /prof-state-err/);
});

test('цвет результата учитывает отправку гостю и утверждение ученика', () => {
	assert.match(resultStatusPillHtml('approved', 'Результат сформирован', 'guest', false), /prof-state-wait/);
	assert.match(resultStatusPillHtml('approved', 'Результат отправлен', 'guest', true), /prof-state-now/);
	assert.match(resultStatusPillHtml('approved', 'Утверждена', 'student', false), /prof-state-now/);
	assert.match(resultStatusPillHtml('ready', 'Готова к утверждению', 'student', false), /prof-state-wait/);
});

test('окончание сеанса — начало плюс длительность формата: 10:00 + 235 мин = 13:55', () => {
	assert.equal(endTime('10:00', 235), '13:55');
	assert.equal(endTime('9:05', 150), '11:35');
});

test('окончание не выходит за сутки и не выдаёт 25:10', () => {
	assert.equal(endTime('23:00', 130), '01:10');
});

test('некорректное время даёт пустую строку, а не «NaN:NaN»', () => {
	assert.equal(endTime('', 235), '');
	assert.equal(endTime('abc', 235), '');
	assert.equal(endTime('10:00', Number.NaN), '');
});

test('значение datetime-local: пробел → T, секунды отрезаются', () => {
	assert.equal(toDateTimeLocal('2026-03-02 09:00:00'), '2026-03-02T09:00');
	assert.equal(toDateTimeLocal(''), '');
	assert.equal(toDateTimeLocal(null), '');
});

test('сеансы группируются по дате и упорядочиваются по времени начала', () => {
	const byDate = sessionsByDate([
		{ id: 3, date: '2026-10-31', time_start: '15:00' },
		{ id: 1, date: '2026-10-30', time_start: '10:00' },
		{ id: 2, date: '2026-10-31', time_start: '10:00' },
	]);

	assert.deepEqual(Object.keys(byDate), ['2026-10-31', '2026-10-30']);
	assert.deepEqual(byDate['2026-10-31'].map((s) => s.id), [2, 3]);
	assert.deepEqual(sessionsByDate(null), {});
});

test('период проведения включает обе границы, выходные не исключаются', () => {
	const event = { period_from: '2026-10-30', period_to: '2026-11-08' };

	assert.equal(inPeriod('2026-10-30', event), true);
	assert.equal(inPeriod('2026-11-08', event), true);
	assert.equal(inPeriod('2026-11-01', event), true, '1 ноября 2026 — воскресенье, но в периоде');
	assert.equal(inPeriod('2026-10-29', event), false);
	assert.equal(inPeriod('2026-11-09', event), false);
	assert.equal(inPeriod('2026-11-01', null), false);
});

const valid = { title: 'Пробный', period_from: '2026-10-30', period_to: '2026-11-08', registration_opens_at: '2026-10-01T09:00', registration_closes_at: '2026-11-06T18:00' };

test('верная форма проведения — без ошибок', () => {
	assert.deepEqual(validateEventForm(valid), {});
});

test('форма проведения: пустое название, перевёрнутый период, открытие записи позже закрытия', () => {
	assert.equal(validateEventForm({ ...valid, title: '   ' }).title, 'Укажите название проведения.');
	assert.equal(validateEventForm({ ...valid, period_from: '2026-11-09' }).period_from, 'Дата начала позже даты окончания.');
	assert.equal(validateEventForm({ ...valid, registration_opens_at: '2026-11-07T00:00' }).registration_opens_at, 'Открытие записи позже её закрытия.');
});

test('форма проведения: период через границу месяцев и выходные допустим; даты записи необязательны', () => {
	assert.deepEqual(validateEventForm({ ...valid, registration_opens_at: '', registration_closes_at: '' }), {});
	assert.equal(validateEventForm({ ...valid, period_to: '' }).period_from, 'Укажите даты проведения.');
});

test('места за компьютером: от 1 до вместимости, занятые другими не предлагаются', () => {
	assert.deepEqual(seatOptions(4, [2], null).map(o => o.v), ['1', '3', '4']);
	assert.deepEqual(seatOptions(3, [], null).map(o => o.label), ['Место 1', 'Место 2', 'Место 3']);
});

test('места: своё место отмечено и остаётся в списке, сверху — «Снять место»', () => {
	const items = seatOptions(4, [1, 3], 2);

	assert.deepEqual(items.map(o => o.v), ['0', '2', '4']);
	assert.equal(items[0].label, 'Снять место');
	assert.equal(items.find(o => '2' === o.v).active, true);
	assert.equal(items.find(o => '4' === o.v).active, false);
});

test('места: без вместимости и с мусором в занятых список пуст или не ломается', () => {
	assert.deepEqual(seatOptions(0, [], null), []);
	assert.deepEqual(seatOptions(2, [null, undefined, 1], null).map(o => o.v), ['2']);
});

test('действия на проведении используют просмотр, дополнительные действия и удаление с учётом прав', () => {
    const row = { actions: ['open_work', 'transfer', 'entry_link', 'anonymize', 'delete_guest'], entry_link_url: 'https://example.test/entry' };
    const limited = conductActionsHtml(row, false);
    assert.match(limited, /fs-row-actions--icons/);
    assert.match(limited, /aria-label="Открыть работу"/);
    assert.match(limited, /data-row-action="transfer"/);
    assert.match(limited, /data-row-action="copy_entry_link"/);
    assert.doesNotMatch(limited, /data-row-action="(?:anonymize|delete_guest)"/);
    const allowed = conductActionsHtml(row, true);
    assert.match(allowed, /data-row-action="anonymize"/);
    assert.match(allowed, /data-row-action="delete_guest"/);
    assert.match(allowed, /class="[^"]*fs-text-danger[^"]*fs-row-actions__icon/);
    assert.equal((allowed.match(/fs-row-actions__icon/g) || []).length, 2);
    assert.equal((allowed.match(/fs-row-actions__more/g) || []).length, 1);
    assert.equal(conductActionsHtml({ actions: [] }), '');
});
