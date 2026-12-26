import assert from 'node:assert/strict';
import { test } from 'node:test';

const windowEvents = {};
const documentEvents = {};
const element = {innerHTML: '', addEventListener() {}, querySelectorAll: () => [], querySelector: () => null, closest: () => null};
const root = { innerHTML: '', querySelector: selector => selector === '#learnerChild' ? null : element };
const pending = [];
let requests = 0;
globalThis.window = {
    fsProfile: { learner: {nonce: 'n', actions: {getProfile: 'get_profile'}} },
    addEventListener: (name, callback) => { windowEvents[name] = callback; },
    FS_LMS_API: { request: () => { requests++; return new Promise(() => {}); } },
};
globalThis.document = {
    visibilityState: 'visible',
    addEventListener: (name, callback) => { documentEvents[name] = callback; },
    querySelector: () => root,
    querySelectorAll: () => [],
};
const { renderLearnerHome, enterHomeCustomize } = await import('../../src/js/profile/learner.js');
window.FS_LMS_API.request = () => { requests++; return new Promise((resolve, reject) => pending.push({resolve, reject})); };

test('возврат на главную, из кеша браузера и из другой вкладки получает свежий профиль; редактор не прерывается', async () => {
    const settle = () => new Promise(resolve => setImmediate(resolve));
    renderLearnerHome(root);
    await settle();
    assert.equal(requests, 1);
    renderLearnerHome(root);
    await settle();
    assert.equal(requests, 2);
    windowEvents.pageshow({persisted: false});
    await settle();
    assert.equal(requests, 2);
    windowEvents.pageshow({persisted: true});
    await settle();
    assert.equal(requests, 3);
    document.visibilityState = 'hidden';
    documentEvents.visibilitychange();
    await settle();
    assert.equal(requests, 3);
    document.visibilityState = 'visible';
    documentEvents.visibilitychange();
    await settle();
    assert.equal(requests, 4);
    const profile = topic => ({deadlines: [], groups: [], homework: {status: 'active', topic, subject: 'Алгебра', remaining: 3, total: 10, completed: 7, player_url: '/work'},
        works: [{title: 'Домашняя работа: Уравнения', kind: 'Домашняя работа', subject: 'Название курса', topic: 'Дублирующая тема', remaining: 3, total: 10, player_url: '/work'}]});
    pending[3].resolve(profile('Свежая домашняя работа'));
    await settle();
    assert.match(root.innerHTML, /Свежая домашняя работа/);
    assert.match(root.innerHTML, /Выполнено: 7\/10<\/div>/);
    assert.match(root.innerHTML, /<div class="prof-work-title">Домашняя работа: Уравнения<\/div>\s*<div class="prof-work-sub">Осталось 3 из 10<\/div>/);
    assert.doesNotMatch(root.innerHTML, /Название курса|Дублирующая тема/);
    assert.match(element.innerHTML, /<h3>Последний урок<\/h3>/);
    pending[2].resolve(profile('Устаревшая домашняя работа'));
    await settle();
    assert.match(root.innerHTML, /Свежая домашняя работа/);
    assert.doesNotMatch(root.innerHTML, /Устаревшая домашняя работа/);
    pending[0].reject(new Error('Устаревшая ошибка'));
    await settle();
    assert.match(root.innerHTML, /Свежая домашняя работа/);
    assert.doesNotMatch(root.innerHTML, /Устаревшая ошибка/);
    enterHomeCustomize();
    windowEvents.pageshow({persisted: true});
    documentEvents.visibilitychange();
    await settle();
    assert.equal(requests, 4);
});
