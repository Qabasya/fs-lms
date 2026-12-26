import assert from 'node:assert/strict';
import { test } from 'node:test';
import { tilesHtml, createLayoutSaver, homeTile } from '../../src/js/profile/home-customization.js';

const catalog = [
    { id: 'to_review', label: 'На проверке', value: '3', color: '#7048e8', ico: 'check' },
    { id: 'ranking:python', label: 'Рейтинг · Python', value: '1 место', color: '#f08c00', ico: 'star' },
];

test( 'обычная главная сохраняет staff grid и скрывает управление; кастомизация показывает замену и добавление', () => {
    const view = tilesHtml(catalog, ['to_review'], { tiles: null }, false, false);
    assert.doesNotMatch(view, /prof-stat-tiles--learner|data-home-replace|data-home-remove|data-home-add/);
    const edit = tilesHtml(catalog, ['to_review'], { tiles: null }, true, false);
    assert.match(edit, /data-home-replace="to_review"/);
    assert.match(edit, /data-home-remove="to_review"/);
    assert.match(edit, /data-home-add/);
} );

test( 'временно недоступная плитка скрывается, сохранённый выбор не заменяется defaults', () => {
    const layout = { tiles: ['ranking:python'] };
    const summer = tilesHtml(catalog.slice(0, 1), ['to_review'], layout, false);
    assert.doesNotMatch(summer, /На проверке|Рейтинг/);
    assert.deepEqual(layout.tiles, ['ranking:python']);
    assert.match(tilesHtml(catalog, ['to_review'], layout, false), /1 место/);
} );


test( 'быстрые действия сохраняются последовательно даже если первый запрос задержан; снимки не меняются задним числом', async () => {
    const started = [];
    let releaseFirst;
    const firstGate = new Promise(resolve => { releaseFirst = resolve; });
    let persisted;
    const save = createLayoutSaver(async snapshot => {
        started.push(snapshot);
        if (started.length === 1) await firstGate;
        persisted = snapshot;
    }, assert.fail);
    const layout = { sections: ['tiles', 'schedule', 'attention'], tiles: ['lessons_today'] };
    const first = save(layout);
    layout.tiles.push('to_review');
    const second = save(layout);
    layout.sections.reverse();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(started.length, 1, 'второй запрос ждёт завершения первого');
    assert.deepEqual(started[0].tiles, ['lessons_today']);
    releaseFirst();
    await Promise.all([first, second]);
    assert.deepEqual(persisted, { sections: ['tiles', 'schedule', 'attention'], tiles: ['lessons_today', 'to_review'] });
} );

test( 'ошибка сохранения показывает уведомление и не блокирует следующую запись', async () => {
    let calls = 0;
    const errors = [];
    const sent = [];
    const save = createLayoutSaver(async snapshot => {
        calls++;
        if (calls === 1) throw new Error('offline');
        sent.push(snapshot);
    }, error => errors.push(error.message));
    const first = save({ sections: ['tiles'], tiles: null });
    const second = save({ sections: ['schedule'], tiles: [] });
    await Promise.all([first, second]);
    assert.deepEqual(errors, ['offline']);
    assert.deepEqual(sent, [{ sections: ['schedule'], tiles: [] }]);
} );

const { tileCatalog } = await import('../../src/js/profile/learner-home-tiles.js');

test('ДЗ различает все состояния: зелёная галочка только после полного успеха, переход только для активной работы', () => {
    const messages = {
        empty: 'Домашнее задание пока не задано',
        completed: 'Выполнено!',
        pending: 'Домашнее задание на проверке',
        exhausted: 'Попытки закончились',
        active: 'Тема <script> & детали',
    };
    for (const [status, value] of Object.entries(messages)) {
        const data = { deadlines: [], homework: {status, topic: messages.active, subject: 'Алгебра', remaining: 2, total: 5, completed: 2, player_url: '/lesson/?work=2&task=3'} };
        const tiles = tileCatalog(data, {parent: false});
        const tile = tiles.find(t => t.id === 'homework');
        assert.equal(tile.value, value);
        assert.equal(tile.ico, status === 'completed' ? 'check' : 'book');
        assert.equal(tile.tone, status === 'completed' ? 'success' : 'info');
        const html = tilesHtml(tiles, ['homework'], {tiles: null}, false);
        assert.match(html, /prof-stat-tile--homework/);
        assert.equal(html.startsWith('<div'), true);
        if (status === 'active') {
            assert.match(html, /href="\/lesson\/\?work=2&amp;task=3"/);
            assert.match(html, /Тема &lt;script&gt; &amp; детали/);
            assert.doesNotMatch(html, /Алгебра/);
            assert.match(html, /<progress class="prof-homework-progress" max="100" value="40" aria-label="Выполнено: 2\/5"/);
            assert.match(html, /<div class="st-delta">Выполнено: 2\/5<\/div><progress/);
            assert.doesNotMatch(html, /Осталось 2 из 5/);
            assert.doesNotMatch(tilesHtml(tiles, ['homework'], {tiles: null}, true), /href=/);
        } else {
            assert.doesNotMatch(html, /href=/);
            if (status === 'completed') assert.match(html, /prof-homework-progress is-complete" max="100" value="100"/);
            else assert.doesNotMatch(html, /<progress/);
            assert.doesNotMatch(html, /Выполнено: \d+\/\d+/);
        }
        assert.equal(tileCatalog(data, {parent: true}).some(t => t.id === 'homework'), false);
    }
});

test('прогресс ДЗ не округляется до 100% до решения последнего задания и не рисуется для пустой работы', () => {
    const model = (total, completed) => tileCatalog({ deadlines: [], homework: { status: 'active', total, completed } }, { parent: false }).find(t => t.id === 'homework');
    assert.equal(model(9, 0).progress.value, 0);
    assert.equal(model(9, 0).progress.label, 'Выполнено: 0/9');
    assert.equal(model(10, 7).progress.label, 'Выполнено: 7/10');
    assert.equal(model(200, 199).progress.value, 99.5);
    assert.notEqual(model(200, 199).progress.complete, true);
    assert.equal(model(0, 0).progress, null);
});

test('clickable tiles no longer need preview classes or URL parameters', () => {
    assert.match(homeTile('Плитка', '1', 'primary', 'book', '/profile/'), /<a class="prof-stat-tile is-link"/);
    assert.doesNotMatch(homeTile('Плитка', '1', 'primary', 'book'), /is-link|tile-gradient-/);
});
