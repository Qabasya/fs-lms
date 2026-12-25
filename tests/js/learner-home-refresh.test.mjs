import assert from 'node:assert/strict';
import { test } from 'node:test';

const windowEvents = {};
const documentEvents = {};
const element = {innerHTML: '', addEventListener() {}, querySelectorAll: () => [], querySelector: () => null, closest: () => null};
const root = { dataset: {screen: 'student-home'}, innerHTML: '', querySelector: selector => selector === '#learnerChild' ? null : element };
const lessonsRoot = { dataset: {screen: 'student-lessons'}, innerHTML: '', querySelector: () => null };
const pending = [];
let requests = 0;
globalThis.window = {
    fsProfile: { learner: {nonce: 'n', actions: {getProfile: 'get_profile'}} },
    addEventListener: (name, callback) => { windowEvents[name] = callback; },
};
globalThis.document = {
    visibilityState: 'visible',
    addEventListener: (name, callback) => { documentEvents[name] = callback; },
    querySelector: () => root,
    querySelectorAll: () => [],
};
const { renderLearnerHome, renderLearnerLessons, refreshMountedLearner, enterHomeCustomize } = await import('../../src/js/profile/learner.js');
window.FS_LMS_API.request = () => { requests++; return new Promise((resolve, reject) => pending.push({resolve, reject})); };

const settle = () => new Promise(resolve => setImmediate(resolve));
const profile = topic => ({deadlines: [], groups: [], courses: [], homework: {status: 'active', topic, subject: 'Алгебра', remaining: 1, total: 2, player_url: '/work'}});

test('один запрос для одновременно открытых экранов; возврат из кеша браузера получает свежий профиль и объединяет события', async () => {
    renderLearnerHome(root);
    renderLearnerHome(root);
    renderLearnerLessons(lessonsRoot);
    await settle();
    assert.equal(requests, 1);
    windowEvents.pageshow({persisted: false});
    await settle();
    assert.equal(requests, 1);
    windowEvents.pagehide({persisted: true});
    windowEvents.pageshow({persisted: true});
    documentEvents.visibilitychange();
    await settle();
    assert.equal(requests, 2);
    pending[1].resolve(profile('Свежая домашняя работа'));
    await settle();
    assert.match(root.innerHTML, /Свежая домашняя работа/);
    pending[0].reject(new Error('Устаревшая ошибка'));
    await settle();
    assert.match(root.innerHTML, /Свежая домашняя работа/);
    assert.doesNotMatch(root.innerHTML, /Устаревшая ошибка/);

    refreshMountedLearner(lessonsRoot, 'student-lessons');
    await settle();
    assert.equal(requests, 2);
    assert.match(lessonsRoot.innerHTML, /Активных курсов пока нет/);

    document.visibilityState = 'hidden';
    documentEvents.visibilitychange();
    document.visibilityState = 'visible';
    documentEvents.visibilitychange();
    windowEvents.pageshow({persisted: true});
    await settle();
    assert.equal(requests, 3);
    pending[2].reject(new Error('Сеть недоступна'));
    await settle();
    assert.match(root.innerHTML, /Сеть недоступна/);
    renderLearnerHome(root);
    await settle();
    assert.equal(requests, 4);
    pending[3].resolve(profile('После повтора'));
    await settle();
    assert.match(root.innerHTML, /После повтора/);

    enterHomeCustomize();
    windowEvents.pagehide({persisted: true});
    windowEvents.pageshow({persisted: true});
    documentEvents.visibilitychange();
    await settle();
    assert.equal(requests, 4);
});
