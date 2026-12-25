import assert from 'node:assert/strict';
import { test } from 'node:test';

const elem = { innerHTML: '', addEventListener() {}, querySelectorAll: () => [], querySelector: () => null, closest: () => null };
class Root {
    constructor(screen, active = false) {
        this.dataset = { screen, mounted: 'true' };
        this.classList = { contains: cls => cls === 'active' && active };
        this.innerHTML = '';
    }
    querySelector(selector) {
        if (selector !== '#learnerChild') return elem;
        if (!this.child) this.child = { value: '', addEventListener(type, cb) { this.cb = cb; } };
        return this.child;
    }
    choose(id) { this.child.value = String(id); this.child.cb(); }
}
const home = new Root('parent-home', true);
const courses = new Root('parent-lessons');
const pending = [];
globalThis.window = {
    fsProfile: { readOnly: true, children: [{ personId: 1, name: 'Ребёнок 1' }, { personId: 2, name: 'Ребёнок 2' }],
        learner: { nonce: 'n', actions: { getProfile: 'get_profile' } } },
    addEventListener() {},
};
globalThis.document = {
    visibilityState: 'visible', addEventListener() {},
    querySelector: () => home, querySelectorAll: () => [home, courses],
};
const { renderLearnerHome, renderLearnerLessons } = await import('../../src/js/profile/learner.js');
window.FS_LMS_API.request = (action, nonce, params) => new Promise((resolve, reject) => pending.push({params, resolve, reject}));
const profile = name => ({deadlines: [], groups: [{name, subject: 'Алгебра'}], courses: []});
const settle = () => new Promise(resolve => setImmediate(resolve));

test('переключение детей A → B → A не показывает чужой профиль, запрос разделяется всеми вкладками', async () => {
    renderLearnerHome(home);
    renderLearnerLessons(courses);
    assert.equal(pending.length, 1);
    home.choose(2);
    assert.equal(pending.length, 2);
    assert.equal(pending[1].params.student_person_id, '2');
    home.choose(1);
    assert.equal(pending.length, 3);
    assert.equal(pending[2].params.student_person_id, '1');
    pending[2].resolve(profile('Актуальная группа'));
    await settle();
    assert.match(home.innerHTML, /Актуальная группа/);
    pending[1].resolve(profile('Чужая группа'));
    pending[0].reject(new Error('Ошибка первого запроса'));
    await settle();
    assert.match(home.innerHTML, /Актуальная группа/);
    assert.doesNotMatch(home.innerHTML, /Чужая группа|Ошибка первого запроса/);
    assert.match(courses.innerHTML, /Активных курсов пока нет/);
    home.choose(1);
    assert.equal(pending.length, 3);
});
