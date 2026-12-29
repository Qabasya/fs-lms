import assert from 'node:assert/strict';
import test from 'node:test';
import { resolveProfileRoute, zoneUrl } from '../../src/js/profile/zone-navigation.js';
import { courseStructure, moveCourseLesson, orderCourseModules } from '../../src/js/common/course-structure.js';
import { builderView, stepPicker, courseActionOptions } from '../../src/js/profile/methodist/view.js';
import { taskFieldParams, workPanel } from '../../src/js/profile/methodist/work.js';
import { appendParam, createApi } from '../../src/js/profile/api.js';
import { courseSettingsPatch, groupsForCourse } from '../../src/js/profile/methodist/course-settings.js';
import { materialBank, materialPreview } from '../../src/js/profile/methodist/material-bank.js';
import { lessonLibraryRow } from '../../src/js/profile/methodist/lesson-library.js';
import { lessonBank, lessonPreviewHtml } from '../../src/js/profile/methodist/lesson-bank.js';
import { inlineEditor, destroyTiny, readInlineContent } from '../../src/js/admin/services/step-editors/inline-editor.js';

test('lecture content is read from the active visual or HTML tab', () => {
    const textarea = { value: '<p>HTML</p>' };
    const editor = { isHidden: () => false, getContent: () => '<p>Visual</p>' };
    assert.equal(readInlineContent(textarea, editor), '<p>Visual</p>');
    assert.equal(readInlineContent(textarea, { ...editor, isHidden: () => true }), '<p>HTML</p>');
    assert.equal(readInlineContent(textarea, null), '<p>HTML</p>');
});

test('lecture fallback flushes pending HTML and detaches the old editor before changing steps', () => {
    const events = {};
    const area = { value: '', setAttribute() {}, addEventListener(name, callback) { events[name] = callback; } };
    const container = { querySelector: () => area, classList: { add() {}, remove() {} } };
    const step = { type: 'text', payload: { content: '<p>Original</p>' } };
    const tinyState = { id: null };
    let changes = 0;
    globalThis.window = {};
    try {
        inlineEditor(container, step, { tinyState, scheduleSave: () => changes++ });
        assert.equal(area.value, '<p>Original</p>');
        tinyState.flush();
        assert.equal(changes, 0);
        area.value = '<p>Edited</p>';
        events.input();
        assert.equal(step.payload.content, '<p>Edited</p>');
        area.value = '<p>Last edit</p>';
        destroyTiny(tinyState);
        assert.equal(step.payload.content, '<p>Last edit</p>');
        assert.equal(changes, 2);
        area.value = 'Stale';
        events.input();
        assert.equal(step.payload.content, '<p>Last edit</p>');
        assert.equal(tinyState.id, null);
    } finally { delete globalThis.window; }
});

test('opening the visual editor does not dirty the lesson, and source edits survive saving', () => {
    const listeners = {};
    const area = { value: '', setAttribute() {}, addEventListener() {} };
    const container = { querySelector: () => area, classList: { add() {}, remove() {} } };
    const step = { type: 'text', payload: { content: '<p>Initial</p>' } };
    const tinyState = { id: null };
    let changes = 0, hidden = false, html = '<p>Initial</p>\n', removed = false;
    const editor = {
        isHidden: () => hidden, getContent: () => html, addButton() {}, formatter: { register() {} },
        on(names, callback) { for (const name of names.split(' ')) listeners[name] = callback; },
    };
    globalThis.window = {
        tinymce: { get: () => editor },
        wp: { editor: {
            initialize(id, config) { config.tinymce.setup(editor); listeners.init(); },
            remove() { removed = true; },
        } },
    };
    try {
        inlineEditor(container, step, { tinyState, scheduleSave: () => changes++ });
        tinyState.flush();
        assert.equal(changes, 0);
        assert.equal(step.payload.content, '<p>Initial</p>');
        html = '<p>Visual edit</p>';
        listeners.input();
        assert.equal(step.payload.content, html);
        hidden = true;
        area.value = '<p>Source edit</p>';
        destroyTiny(tinyState);
        assert.equal(step.payload.content, area.value);
        assert.equal(changes, 2);
        assert.equal(removed, true);
    } finally { delete globalThis.window; }
});

test('moving an existing lesson between modules preserves its data and ID', () => {
    const lesson = { id: 8, steps: [{ key: 's1', payload: { content: 'text' } }] };
    const modules = [{ id: 'm1', lessons: [lesson, { id: 9 }] }, { id: 'm2', lessons: [{ id: 3 }] }];
    const moved = moveCourseLesson(modules, lesson, 'm2');
    assert.deepEqual(moved.map(m => m.lessons.map(l => l.id)), [[9], [3, 8]]);
    assert.equal(moved[1].lessons[1], lesson);
    assert.equal(modules[0].lessons[0], lesson);
    assert.equal(moveCourseLesson(modules, lesson, 'm1'), modules);
    assert.equal(moveCourseLesson(modules, lesson, 'missing'), modules);
});

test('lesson import keeps selection and requires a second explicit action for duplicates', async () => {
    const source = {}, selection = {}, duplicates = {}, submit = {};
    const results = { querySelectorAll: () => [] };
    const controls = {
        '[data-cmd="sourceSubject"]': source, '[data-selection]': selection, '[data-duplicates]': duplicates,
        'button[type="submit"]': submit, '[data-results]': results,
    };
    const form = { isConnected: true, querySelector: key => controls[key], elements: { search: { value: '' } }, addEventListener() {} };
    let doImport, imported, searched;
    const loaded = new Promise(resolve => { searched = resolve; });
    const payloads = [];
    lessonBank({
        course: { id: 21, subject_key: 'inf' }, module: { id: 'm1', title: 'M' }, subjects: [{ key: 'inf', name: 'Информатика' }],
        drawer: (title, html, label, callback) => { doImport = callback; return form; },
        api: {
            lesson: async (action, args) => { assert.equal(action, 'getCandidates'); assert.equal(args.kind, 'lesson'); searched(); return [{ id: 5, title: '<Урок>' }, { id: 6, title: 'Другой' }]; },
            course: async (action, args) => {
                assert.equal(action, 'importLessons'); payloads.push(args);
                return args.force ? { status: 'imported', nodes: [{ id: 30 }], works: 1, assessments: 0 }
                    : { status: 'duplicates', duplicates: [{ id: 5, title: '<Урок>' }] };
            },
        },
        onImported: (result, count) => { imported = [result.nodes[0].id, count]; },
    });
    await loaded;
    await Promise.resolve();
    assert.equal(submit.disabled, true);
    assert.match(results.innerHTML, /&lt;Урок&gt;/);
    const pick = (id, checked = true) => results.onchange({ target: { closest: () => ({ dataset: { lessonId: String(id) }, checked }) } });
    pick(5);
    assert.equal(submit.disabled, false);
    assert.equal(await doImport(), false);
    assert.equal(duplicates.hidden, false);
    assert.equal(payloads[0].force, 0);
    assert.deepEqual(payloads[0].lesson_ids, [5]);
    // Changing the selection invalidates the duplicate confirmation.
    pick(6);
    assert.equal(duplicates.hidden, true);
    assert.equal(await doImport(), false);
    assert.deepEqual(payloads[1].lesson_ids, [5, 6]);
    assert.equal(payloads[1].force, 0);
    await doImport();
    assert.equal(payloads[2].force, 1);
    assert.deepEqual(imported, [30, 2]);
});

test('lesson bank preview escapes titles and excerpts and shows actual work type', () => {
    const html = lessonPreviewHtml({ published: false, steps: [
        { type: 'text', title: '<title>', excerpt: '<img src=x>' },
        { type: 'work', work_type: 'homework', title: 'Strings' },
    ] });
    assert.match(html, /Черновик · Шагов: 2/);
    assert.match(html, /&lt;title&gt;/);
    assert.match(html, /&lt;img src=x&gt;/);
    assert.doesNotMatch(html, /<img/);
    assert.match(html, /Домашняя работа: Strings/);
});

test('task fields preserve repeated arrays and last scalar values in PHP request', () => {
    const data = taskFieldParams([
        ['taskTitle', 'Title'], ['fs_lms_meta[files][]', '12'], ['fs_lms_meta[files][]', '23'],
        ['fs_lms_meta[enabled]', '0'], ['fs_lms_meta[enabled]', '1'], ['fs_lms_meta[choices][0][text]', 'A'],
    ]);
    const body = new URLSearchParams();
    Object.entries(data).forEach(([key, value]) => appendParam(body, key, value));
    assert.deepEqual(body.getAll('fs_lms_meta[files][]'), ['12', '23']);
    assert.equal(body.get('fs_lms_meta[enabled]'), '1');
    assert.equal(body.get('fs_lms_meta[choices][0][text]'), 'A');
    assert.equal(body.has('taskTitle'), false);
});

const learn = { start: 'ktp' };
const methodist = { start: 'course-builder', screens: ['course-builder'] };

test('зона методиста открывает только собственный экран', () => {
    assert.deepEqual(resolveProfileRoute({ learn, methodist }, ['ktp'], 'methodist', 'ktp'),
        { zone: 'methodist', screen: 'course-builder' });
    assert.deepEqual(resolveProfileRoute({ learn }, ['ktp'], 'methodist', 'course-builder'),
        { zone: 'learn', screen: 'ktp' });
});

test('КТП доступна в двух зонах, старый адрес методиста сохраняет экран', () => {
    const planning = { ...methodist, screens: ['course-builder', 'ktp'] };
    assert.deepEqual(resolveProfileRoute({ learn, methodist: planning }, ['ktp'], 'methodist', 'ktp'),
        { zone: 'methodist', screen: 'ktp' });
    assert.deepEqual(resolveProfileRoute({ learn, methodist: planning }, ['ktp'], 'learn', 'ktp'),
        { zone: 'learn', screen: 'ktp' });
    assert.deepEqual(resolveProfileRoute({ methodist: planning }, [], 'learn', 'ktp'),
        { zone: 'methodist', screen: 'ktp' });
    assert.deepEqual(resolveProfileRoute({ methodist: planning }, [], null, null),
        { zone: 'methodist', screen: 'course-builder' });
});

test('адрес конструктора сохраняет курс и очищает параметры других зон', () => {
    const url = zoneUrl('https://lms.test/profile/?gid=7&screen=ktp', 'methodist', 'course-builder', { course: 42 });
    assert.equal(url.searchParams.get('zone'), 'methodist');
    assert.equal(url.searchParams.get('course'), '42');
    assert.equal(url.searchParams.get('screen'), 'course-builder');
    assert.equal(url.searchParams.has('gid'), false);
});

test('общая сериализация структуры сохраняет порядок и дополнительные темы', () => {
    assert.deepEqual(courseStructure([
        { id: 'm1', title: 'Основы', lessons: [{ id: 8 }, { id: 3 }] },
        { id: 'm2', title: 'Дополнение', description: 'Повторение', supplementary: true, lessons: [] },
    ]), [
        { id: 'm1', title: 'Основы', description: '', supplementary: 0, lesson_ids: [8, 3] },
        { id: 'm2', title: 'Дополнение', description: 'Повторение', supplementary: 1, lesson_ids: [] },
    ]);
});

test('конструктор показывает 15 шагов, пикер и управление структурой в одном экране', () => {
    globalThis.window = { location: { href: 'https://lms.test/profile/' } };
    try {
        const lesson = { id: 8, title: 'Урок', published: true, steps: Array.from({ length: 15 }, (_, i) =>
            ({ key: String(i), type: 'text', title: 'Лекция', payload: { title: 'Лекция', content: 'Текст' } })) };
        const course = { id: 3, title: 'Курс', modules: [{ id: 'm1', title: 'Модуль', lessons: [lesson] }] };
        const html = builderView(course, lesson, 14, true, new Set(), { preview: '/preview/', maxSteps: 30 }, false);
        assert.equal((html.match(/data-cmd="step"/g) || []).length, 15);
        assert.match(html, /mc-compact/);
        assert.match(html, /step=14/);
        assert.match(html, /data-cmd="picker"/);
        assert.match(html, /data-cmd="courseActions"/);
        assert.ok(courseActionOptions(course, lesson).some(item => item.value === 'removeLesson'));
        assert.ok(!courseActionOptions({ ...course, access_mode: 'view' }, lesson).some(item => item.value === 'removeLesson'));
        assert.ok(courseActionOptions(course, lesson, true, true).some(item => item.value === 'remove'));
        assert.ok(courseActionOptions(course, lesson, true, true).some(item => item.value === 'preview'));
        assert.match(html, /data-cmd="treeToggle"/);
        assert.match(html, /data-cmd="moduleActions"/);
        assert.match(html, /data-cmd="addStructure"/);
        assert.match(html, /mc-type-lecture/);
        assert.match(html, /Настройка курса/);
        assert.doesNotMatch(html, /<select|Префикс нумерации|Максимум попыток/);
        assert.match(stepPicker(), /data-value="survey"/);
        const scheduled = builderView(course, lesson, 14, true, new Set(), { scheduledDraft: { start: '2026-12-28 15:00:00' }, maxSteps: 30 }, false);
        assert.equal((scheduled.match(/data-cmd="step"/g) || []).length, 15);
        assert.match(scheduled, /Сохранить в курс и назначить группе/);
        assert.match(scheduled, /data-cmd="schedulePublish"/);
        assert.match(scheduled, /data-cmd="scheduleBack"/);
        assert.doesNotMatch(scheduled, /Настройка курса|data-cmd="removeModule"/);
    } finally { delete globalThis.window; }
});


test('material preview shows options and work composition without rendering unescaped titles', () => {
    const task = { title: '<title>', points: 2, condition_html: '<p>Condition</p>', options: { options: [{ text: '<answer>', correct: true }] }, solution_html: '<p>Solution</p>' };
    const html = materialPreview({ tasks: [task] }, 'work');
    assert.match(html, /&lt;title&gt;/);
    assert.match(html, /&lt;answer&gt;/);
    assert.match(html, /<p>Condition<\/p>/);
    assert.match(html, /<p>Solution<\/p>/);
    assert.doesNotMatch(html, /<title>/);
});


test('material bank pages candidates and passes explicit source context on selection', async () => {
    const source = {}, subject = {}, status = {}, more = {};
    const results = { innerHTML: '', insertAdjacentHTML(where, html) { this.innerHTML += html; } };
    const controls = { '[data-cmd="bankSubject"]': subject, '[data-cmd="bankSource"]': source,
        '[data-results]': results, '[data-bank-status]': status, '[data-bank-more]': more };
    const form = { isConnected: true, querySelector: key => controls[key], elements: { search: { value: '' } }, addEventListener() {} };
    const queries = []; let selected, complete;
    const loaded = new Promise(resolve => { complete = resolve; });
    let pending;
    materialBank({ course: { subject_key: 'math' }, subjects: [{ key: 'math', name: 'Math' }],
        kind: 'task', step: { work_type: 'practice' }, drawer: () => form,
        run: fn => { pending = fn(); }, choose: item => { selected = item; },
        api: { work: async (action, args) => {
            assert.equal(action, 'getItems'); queries.push(args);
            if (args.page === 1) { complete(); return Array.from({ length: 50 }, (_, i) => ({ id: i + 1, title: 'Task ' + i })); }
            return [{ id: 51, title: '<Next>' }];
        } },
    });
    await loaded; await Promise.resolve();
    assert.equal(more.hidden, false);
    more.onclick({ target: { closest: () => ({ dataset: { cmd: 'bankMore' } }) } });
    await Promise.resolve(); await Promise.resolve();
    assert.equal(queries[1].page, 2);
    assert.equal(more.hidden, true);
    assert.match(results.innerHTML, /&lt;Next&gt;/);
    await results.onclick({ target: { closest: () => ({ dataset: { cmd: 'bankChoose', value: '50' } }) } });
    await pending;
    assert.equal(selected.id, 51);
    assert.equal(selected.source_subject_key, 'math');
    assert.equal(selected.source_scope, 'subject');
});


test('course settings preserve private status and omit access updates for another author', () => {
    const course = { id: 8, title: 'Private', status: 'private', thumbnail_id: 3, meta_revision: 'v1', can_edit_access: false,
        self_paced_enabled: false, audience_subject_keys: ['inf'] };
    assert.deepEqual(courseSettingsPatch(course, { title: 'New', status: 'private', thumbnailId: 3, paced: true, audience: [] }),
        { course_id: 8, expected_meta_revision: 'v1', title: 'New' });
    course.can_edit_access = true;
    assert.deepEqual(courseSettingsPatch(course, { title: 'Private', status: 'publish', thumbnailId: 0, paced: true, audience: ['math', 'inf'] }),
        { course_id: 8, expected_meta_revision: 'v1', status: 'publish', thumbnail_id: 0, self_paced_enabled: 1, audience_subject_keys: '["math","inf"]' });
    course.audience_subject_keys = ['inf', 'math'];
    assert.deepEqual(courseSettingsPatch(course, { title: 'Private', status: 'private', thumbnailId: 3, paced: false, audience: ['math', 'inf'] }),
        { course_id: 8, expected_meta_revision: 'v1' });
});

test('assignment panel lists only same subject, free unlocked groups and assigned groups', () => {
    const groups = [{ id: 1, subject_key: 'inf', course_id: 0 }, { id: 2, subject_key: 'inf', course_id: 8, locked: true },
        { id: 3, subject_key: 'inf', course_id: 9 }, { id: 4, subject_key: 'math', course_id: 0 },
        { id: 5, subject_key: 'inf', course_id: 0, locked: true }, { id: 6, subject_key: 'inf', course_id: 0, self_paced_course_id: 8 }];
    const result = groupsForCourse(groups, { id: 8, subject_key: 'inf' });
    assert.deepEqual(result.available.map(g => g.id), [1]);
    assert.deepEqual(result.assigned.map(g => g.id), [2]);
    assert.deepEqual(result.locked.map(g => g.id), [5]);
});

test('module sections group without changing the order within a group or numbering supplementary lessons', () => {
    const modules = [{ id: 'b', section_id: 'two' }, { id: 'x', supplementary: true }, { id: 'a', section_id: 'one' }, { id: 'n' }, { id: 'c', section_id: 'one' }];
    assert.deepEqual(orderCourseModules(modules, [{ id: 'one' }, { id: 'two' }]).map(m => m.id), ['n', 'a', 'c', 'b', 'x']);
    assert.equal(courseStructure([{ ...modules[0], lessons: [] }])[0].section_id, 'two');
});

test('serial writes use the latest acknowledged revision and recover after errors', async () => {
    const { createWriteQueue } = await import('../../src/js/common/write-queue.js');
    const enqueue = createWriteQueue();
    let release, revision = 'v1';
    const events = [];
    const first = enqueue(async () => {
        events.push(revision);
        await new Promise(resolve => { release = resolve; });
        revision = 'v2';
    });
    const second = enqueue(async () => { events.push(revision); throw new Error('conflict'); });
    const third = enqueue(async () => { events.push(revision); revision = 'v3'; });
    await Promise.resolve();
    assert.deepEqual(events, ['v1']);
    release();
    await first;
    await assert.rejects(second, /conflict/);
    await third;
    assert.deepEqual(events, ['v1', 'v2', 'v2']);
    assert.equal(revision, 'v3');
});

test('lesson library renders readiness and only links accessible courses', () => {
    const row = { id: 21, title: '<script>lesson</script>', status: 'draft', steps_count: 2, ready: false, readiness_error: 'Missing <step>', courses: [{ id: 7, title: 'Accessible' }, { id: 9, title: 'Archived' }] };
    const html = lessonLibraryRow(row, new Set([7]));
    assert.ok(!html.includes('<script>'));
    assert.ok(html.includes('Missing &lt;step&gt;'));
    assert.ok(html.includes('data-library-course="7" data-library-lesson="21"'));
    assert.ok(!html.includes('data-library-course="9"'));
    assert.ok(html.includes('Archived'));
    assert.ok(lessonLibraryRow({ ...row, ready: true, courses: [] }, new Set()).includes('mc-ready'));
});

function workOptions(previewApi) {
    const target = {
        isConnected: true, retry: {}, addEventListener() {},
        querySelector(selector) { return selector.includes('retryWork') ? this.retry : null; },
    };
    return { target, api: { previewApi }, s: { type: 'work', title: 'Домашняя работа', payload: { ref: 42 } } };
}

test('общая работа сначала копируется и открывается по новому ID, старые задания не записываются в копию', async () => {
    const options = workOptions(async () => ({ title: 'Работа', tasks: [{ id: 8, title: 'Задача', points: 2 }] }));
    options.s.shared = true;
    let click, pending, attached;
    options.target.addEventListener = (name, callback) => { if (name === 'click') click = callback; };
    options.target.contains = () => true;
    options.run = action => { pending = action(); };
    options.api.copy = async (action, params) => {
        assert.equal(action, 'clone'); assert.deepEqual(params, { work_id: 42 }); return { id: 99 };
    };
    options.api.work = () => { throw new Error('Старые ID нельзя сохранять в копию'); };
    options.attach = item => { attached = item; };
    await workPanel(options);
    assert.match(options.target.innerHTML, /data-cmd="copySharedWork"/);
    assert.doesNotMatch(options.target.innerHTML, /data-points=|data-cmd="taskNew"|data-cmd="renameWork"/);
    click({ target: { closest: () => ({ dataset: { cmd: 'copySharedWork' } }) } });
    await pending;
    assert.deepEqual(attached, { id: 99, title: 'Работа (копия)' });
    options.readOnly = true;
    await workPanel(options);
    assert.doesNotMatch(options.target.innerHTML, /data-cmd="copySharedWork"|data-cmd="renameWork"/);
});

test('редактор собственной работы показывает Rename и суммарный балл, в чтении не показывает запись', async () => {
    const options = workOptions(async () => ({ title: 'Работа', tasks: [{ id: 8, title: 'Задача', points: 4 }] }));
    await workPanel(options);
    assert.match(options.target.innerHTML, /data-cmd="renameWork"/);
    assert.match(options.target.innerHTML, /Макс\. балл: 4/);
    options.readOnly = true;
    await workPanel(options);
    assert.doesNotMatch(options.target.innerHTML, /data-cmd="renameWork"|data-cmd="taskNew"|data-points=/);
});

test('черновое название работы видно после переключения шага, эталон предлагает копировать уроки', () => {
    globalThis.window = { location: { href: 'https://example.test/profile/' } };
    try {
        const lesson = { id: 8, title: 'Урок', steps: [{ key: 'work', type: 'work', work_type: 'practice', payload: { ref: 0 }, draftWorkTitle: 'Новая <работа>' }] };
        const course = { id: 2, title: 'Курс', modules: [{ id: 'm', title: 'Раздел', lessons: [lesson] }] };
        const config = { preview: '/preview/', maxSteps: 30 };
        const writable = builderView(course, lesson, 0, false, new Set(), config, false);
        assert.match(writable, /value="Новая &lt;работа&gt;"/);
        assert.match(writable, /data-cmd="createWork"/);
        const readonly = builderView({ ...course, access_mode: 'view' }, lesson, 0, false, new Set(), config, false);
        assert.match(readonly, /data-cmd="copyLessons"/);
        assert.doesNotMatch(readonly, /data-cmd="createWork"|data-cmd="save"|name="workTitle"/);
    } finally { delete globalThis.window; }
});

test('повтор после ошибки читает ту же работу один раз и отличает пустую работу от сбоя', async t => {
    const get = t.mock.fn(async () => ({ title: 'Домашняя работа', tasks: [] }));
    get.mock.mockImplementationOnce(async () => { throw new Error('<offline>'); });
    const options = workOptions(get);
    await workPanel(options);
    const { target } = options;
    assert.match(target.innerHTML, /Повторить/);
    assert.match(target.innerHTML, /&lt;offline&gt;/);
    assert.doesNotMatch(target.innerHTML, /Создать задание/);
    await Promise.all([target.retry.onclick(), target.retry.onclick()]);
    assert.equal(get.mock.callCount(), 2);
    assert.deepEqual(get.mock.calls[1].arguments.slice(0, 2), ['getRef', { ref_id: 42, ref_type: 'work' }]);
    assert.match(target.innerHTML, /В работе пока нет заданий/);
    assert.match(target.innerHTML, /Создать задание/);
});

test('долгое чтение прерывается и оставляет повтор вместо вечной загрузки', async t => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const before = globalThis.window;
    globalThis.window = {};
    t.after(() => { globalThis.window = before; });
    t.mock.method(globalThis, 'fetch', (_url, { signal }) => new Promise((resolve, reject) => {
        signal.addEventListener('abort', () => reject(signal.reason));
    }));
    const options = workOptions(createApi({ nonce: 'test', actions: { getRef: 'get_ref_preview' } }));
    const loading = workPanel(options);
    assert.match(options.target.innerHTML, /Загрузка заданий/);
    t.mock.timers.tick(15000);
    await loading;
    assert.match(options.target.innerHTML, /Сервер долго не отвечает/);
    assert.match(options.target.innerHTML, /Повторить/);
});

test('поздний успех или ошибка предыдущего шага не меняют открытую работу', async () => {
    for (const fail of [true, false]) {
        let finish;
        const options = workOptions(() => new Promise((resolve, reject) => {
            finish = () => fail ? reject(new Error('Ошибка')) : resolve({ title: 'Старая', tasks: [] });
        }));
        const pending = workPanel(options);
        options.s.payload.ref = 43;
        options.api.previewApi = async () => ({ title: 'Новая', tasks: [{ id: 8, title: 'Задача' }] });
        await workPanel(options);
        finish();
        await pending;
        assert.match(options.target.innerHTML, /Новая/);
        assert.match(options.target.innerHTML, /Задача/);
        assert.doesNotMatch(options.target.innerHTML, /Старая|Повторить/);
    }
});

test('ответ без списка заданий нельзя сохранить как пустую работу', async () => {
    const options = workOptions(async () => ({ title: 'Нет данных' }));
    await workPanel(options);
    assert.match(options.target.innerHTML, /Повторить/);
    assert.doesNotMatch(options.target.innerHTML, /Создать задание|В работе пока нет/);
});
