import assert from 'node:assert/strict';
import test from 'node:test';
import { resolveProfileRoute, zoneUrl } from '../../src/js/profile/zone-navigation.js';
import { courseStructure, findCourseLesson, moveAdjacent, moveCourseLesson, moveCourseModule, orderCourseModules } from '../../src/js/common/course-structure.js';
import { builderView, stepPicker, courseActionOptions } from '../../src/js/profile/methodist/view.js';
import { methodistCourseListHtml } from '../../src/js/profile/sidebar-menu.js';
import { taskDrawer, taskFieldParams, workPanel } from '../../src/js/profile/methodist/work.js';
import { appendParam, createApi } from '../../src/js/profile/api.js';
import { courseSettingsPatch, groupsForCourse } from '../../src/js/profile/methodist/course-settings.js';
import { materialBank, materialPreview } from '../../src/js/profile/methodist/material-bank.js';
import { lessonLibraryRow } from '../../src/js/profile/methodist/lesson-library.js';
import { bankOrigins, bankBreadcrumb, bankOriginRef, bankFilterOptions, resetBankFilters, mountMethodistBank } from '../../src/js/profile/methodist/bank-catalog.js';
import { lessonBank, lessonPreviewHtml } from '../../src/js/profile/methodist/lesson-bank.js';
import { inlineEditor, destroyTiny, readInlineContent } from '../../src/js/admin/services/step-editors/inline-editor.js';
import { mountCourseBuilder } from '../../src/js/profile/methodist/builder.js';
import { loadCourseBuilder } from '../../src/js/profile/methodist/load-builder.js';
import { mountCopyLessons } from '../../src/js/profile/methodist/copy-lessons.js';

test('lazy builder ignores abandoned routes and loads the latest destination only once', async () => {
    let finish, loads = 0, active = true;
    const calls = [];
    const root = { classList: { contains: () => active } };
    const controller = loadCourseBuilder(root, {}, () => {}, () => {}, () => {
        loads++;
        return new Promise(resolve => { finish = resolve; });
    });
    const module = { mountCourseBuilder: () => ({ route: (...args) => calls.push(args), canLeave: () => false }) };
    assert.equal(loads, 0);
    controller.route(1);
    assert.equal(await controller.canLeave(), true);
    active = false;
    finish(module);
    await Promise.resolve();
    assert.deepEqual(calls, []);
    active = true;
    controller.route(2);
    controller.route(3);
    assert.equal(loads, 2);
    finish(module);
    await Promise.resolve();
    assert.deepEqual(calls, [[3]]);
    assert.equal(await controller.canLeave(), false);
});

test('lazy builder offers a retry after the module fails to load', async () => {
    const retry = {};
    const root = { classList: { contains: () => true }, querySelector: () => retry };
    let attempts = 0, selected;
    const controller = loadCourseBuilder(root, {}, () => {}, () => {}, async () => {
        if (++attempts === 1) throw new Error('Offline');
        return { mountCourseBuilder: () => ({ route: id => { selected = id; } }) };
    });
    controller.route(7);
    await Promise.resolve();
    assert.match(root.innerHTML, /Повторить загрузку/);
    retry.onclick();
    await Promise.resolve();
    assert.equal(selected, 7);
    assert.equal(attempts, 2);
});

test('builder serializes saves and retains changes received during an in-flight save', async t => {
    const listeners = {};
    const root = {
        querySelector: () => null, querySelectorAll: () => [], setAttribute() {}, removeAttribute() {},
        addEventListener(name, callback) { listeners[name] = callback; }, removeEventListener() {},
    };
    globalThis.document = { querySelector: () => null, getElementById: () => null };
    globalThis.window = { matchMedia: () => ({ matches: false }), addEventListener() {}, removeEventListener() {} };
    t.after(() => { delete globalThis.document; delete globalThis.window; });
    const calls = [];
    let respond;
    t.mock.method(globalThis, 'fetch', (_url, { body }) => {
        calls.push(body);
        return new Promise(resolve => { respond = (data, success = true) => resolve({ json: async () => ({ success, data }) }); });
    });
    const lesson = { id: 8, title: 'Урок', steps_revision: 'r1', steps: [{ key: 's1', type: 'text', payload: { title: '' } }] };
    const alias = structuredClone(lesson);
    const builder = mountCourseBuilder(root, {
        subjects: [], lesson: { actions: { save: 'save' } }, scheduledDraft: { start: '' }, maxSteps: 15,
    }, () => {});
    builder.openScheduled({ course: { id: 2, subject_key: 'math', title: 'Курс', modules: [{ title: 'Модуль', lessons: [lesson] }, { title: 'Второй модуль', lessons: [alias] }] } });
    const edit = value => listeners.input({ target: { name: 'title', value, closest: () => true } });
    edit('Первый текст');
    const leaving = builder.canLeave();
    assert.equal(await builder.canLeave(), false);
    assert.equal(calls.length, 1);
    edit('Новый текст');
    respond({ count: 1, steps_revision: 'r2' });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls.length, 2);
    assert.equal(calls[0].get('steps[0][payload][title]'), 'Первый текст');
    assert.equal(calls[1].get('steps[0][payload][title]'), 'Новый текст');
    assert.equal(calls[1].get('expected_steps_revision'), 'r2');
    respond({ count: 1, steps_revision: 'r3' });
    assert.equal(await leaving, true);
    assert.equal(alias.steps_revision, 'r3');
    assert.equal(alias.steps[0].payload.title, 'Новый текст');
    assert.equal(await builder.canLeave(), true);
    assert.equal(calls.length, 2);
    edit('Повтор после сбоя');
    const failed = builder.canLeave();
    respond({ message: 'Не удалось сохранить' }, false);
    assert.equal(await failed, false);
    const retry = builder.canLeave();
    assert.equal(calls[3].get('expected_steps_revision'), 'r3');
    assert.equal(calls[3].get('steps[0][payload][title]'), 'Повтор после сбоя');
    respond({ count: 1, steps_revision: 'r4' });
    assert.equal(await retry, true);
    assert.equal(alias.steps_revision, 'r4');
    assert.equal(alias.steps[0].payload.title, 'Повтор после сбоя');
    lesson.steps.push({ key: 'work', type: 'work', payload: { ref: 0 }, draftWorkTitle: 'Незавершённая работа' });
    assert.equal(await builder.canLeave(), false);
    lesson.steps.at(-1).draftWorkTitle = '';
    assert.equal(await builder.canLeave(), true);
    builder.dispose();
});

test('methodist course list uses the same canonical links and collaborator labels on every screen', () => {
    const courses = [{ id: 8, title: '<ЕГЭ>', access_mode: 'view', author_name: 'Иванов' }, { id: 9, title: 'ОГЭ', access_mode: 'owner' }];
    const html = methodistCourseListHtml(courses, 'https://example.test/profile/?zone=methodist&screen=ktp&gid=7', 8);
    assert.match(html, /course=8&amp;screen=course-builder/);
    assert.match(html, /aria-current="page"[^>]*>\s*<span class="prof-menu-title">&lt;ЕГЭ&gt;<small>Иванов · Только чтение<\/small>/);
    assert.match(html, /view=create/);
    assert.doesNotMatch(html, /gid=7|<ЕГЭ>/);
    assert.doesNotMatch(methodistCourseListHtml(courses, 'https://example.test/profile/'), /aria-current=/);
    assert.match(methodistCourseListHtml([], 'https://example.test/profile/', 0, true), /aria-current="page"[^>]*>\+ Создать курс/);
});

test('course sidebar keeps access and online labels in a single secondary line with a full tooltip', () => {
    const html = methodistCourseListHtml([{ id: 8, title: '<ЕГЭ>', online_source_id: 1, access_mode: 'view', author_name: 'Иванов' }], 'https://example.test/profile/');
    assert.match(html, /data-tooltip="&lt;ЕГЭ&gt; · Онлайн-программа · Иванов · Только чтение"/);
    assert.match(html, /<small>Онлайн-программа · Иванов · Только чтение<\/small>/);
    assert.equal((html.match(/<small>/g) || []).length, 1);
});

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

test('shared lesson navigation preserves the selected module and prevents duplicate moves', () => {
    const first = { id: 8, steps: [] };
    const second = { id: 8, steps: [] };
    const modules = [{ id: 'm1', lessons: [first] }, { id: 'm2', lessons: [second] }];
    assert.equal(findCourseLesson(modules, 8, 'm2'), second);
    assert.equal(findCourseLesson(modules, 8, 'm1'), first);
    assert.equal(findCourseLesson(modules, 8, 'removed'), first);
    assert.equal(moveCourseLesson(modules, first, 'm2'), modules);
    assert.ok(!courseActionOptions({ modules }, first).some(option => option.value === 'moveLesson'));
});

test('copying a shared lesson counts its two occurrences once', () => {
    const first = { name: 'lesson', value: '8', checked: false };
    const second = { ...first };
    const other = { name: 'lesson', value: '9', checked: false };
    const inputs = [first, second, other];
    const controls = new Map();
    const form = {
        querySelector(key) { if (!controls.has(key)) controls.set(key, {}); return controls.get(key); },
        querySelectorAll(key) { return key.endsWith(':checked') ? inputs.filter(input => input.checked) : inputs; },
        addEventListener() {},
    };
    mountCopyLessons({
        source: { id: 2, subject_key: 'inf', modules: [{ title: 'Первый', lessons: [{ id: 8, title: 'Урок' }] }, { title: 'Второй', lessons: [{ id: 8, title: 'Урок' }, { id: 9, title: 'Другой' }] }] },
        subjects: [{ key: 'inf', name: 'Информатика' }], courses: [], api: () => {}, drawer: () => form,
    });
    first.checked = true;
    form.onchange({ target: first });
    assert.equal(second.checked, true);
    assert.equal(form.querySelector('button[type="submit"]').textContent, 'Скопировать (1)');
    other.checked = true;
    form.onchange({ target: other });
    assert.equal(form.querySelector('button[type="submit"]').textContent, 'Скопировать (2)');
    second.checked = false;
    form.onchange({ target: second });
    assert.equal(first.checked, false);
    assert.equal(form.querySelector('button[type="submit"]').textContent, 'Скопировать (1)');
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
        assert.match(html, /class="mc-steps"[^>]*>[\s\S]*data-cmd="step"[\s\S]*<\/div><button[^>]*data-cmd="picker"/);
        assert.match(html, /Шаг 15 из 15/);
        assert.match(html, /Модулей: 1 · Уроков: 1/);
        assert.match(html, /mc-lesson-count" aria-hidden="true">15</);
        assert.match(html, /mc-module mc-module-active/);
        assert.match(html, /data-cmd="step"[^>]*data-value="14"[^>]*aria-pressed="true"[^>]*aria-label="15\. Лекция"/);
        assert.doesNotMatch(html, /<span>Лекция<\/span>/);
        const reader = builderView({ ...course, access_mode: 'view' }, lesson, 14, false, new Set(), {
            preview: '/preview/', maxSteps: 30, lectureStyle: '/lecture-content.min.css?ver=1',
        }, false);
        assert.match(reader, /sandbox srcdoc="&lt;link rel=&quot;stylesheet&quot; href=&quot;\/lecture-content\.min\.css\?ver=1&quot;&gt;Текст"/);
        assert.match(html, /data-save-state="clean"/);
        const folded = builderView(course, lesson, 14, false, new Set(['m1']), { preview: '/preview/', maxSteps: 30 }, true);
        assert.match(folded, /class="mc-tree-body"/);
        assert.match(folded, /data-cmd="fold"[^>]*aria-expanded="false"/);
        assert.match(folded, /class="mc-lessons" hidden/);
        assert.match(folded, /mc-lesson-number">1\.1/);
        assert.match(folded, /data-save-state="dirty"/);
        assert.equal((folded.match(/data-cmd="step"/g) || []).length, 15);
        assert.match(html, /data-cmd="courseActions"/);
        assert.ok(courseActionOptions(course, lesson).some(item => item.value === 'removeLesson'));
        assert.ok(!courseActionOptions({ ...course, access_mode: 'view' }, lesson).some(item => item.value === 'removeLesson'));
        assert.match(html, /data-cmd="stepActions"/);
        assert.ok(courseActionOptions(course, lesson, true).some(item => item.value === 'preview'));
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

test('перемещение сохраняет объекты, границы списка и принадлежность модулей разделам', () => {
    const first = { id: 1 }, second = { id: 2 }, lessons = [first, second];
    const modules = [{ id: 'm1', section_id: 'a', lessons }, { id: 'm2', section_id: 'a', lessons: [] }, { id: 'm3', section_id: 'b', lessons: [] }];
    assert.deepEqual(moveAdjacent(lessons, 0, 1), [second, first]);
    assert.equal(moveAdjacent(lessons, 0, -1), lessons);
    assert.equal(moveAdjacent(lessons, 1, 1), lessons);
    assert.equal(moveAdjacent(lessons, -1, 1), lessons);
    assert.equal(moveAdjacent(lessons, 0, 2), lessons);
    assert.equal(moveCourseModule(modules, 1, 1), modules);
    assert.deepEqual(moveCourseModule(modules, 1, -1), [modules[1], modules[0], modules[2]]);
    assert.deepEqual(lessons, [first, second]);
    const course = { modules };
    assert.ok(courseActionOptions(course, first).some(o => o.value === 'lessonDown'));
    assert.ok(!courseActionOptions(course, first).some(o => o.value === 'lessonUp'));
    assert.ok(courseActionOptions(course, second).some(o => o.value === 'lessonUp'));
    assert.ok(!courseActionOptions({ ...course, access_mode: 'view' }, first).some(o => ['lessonDown','lessonUp'].includes(o.value)));
});

test('фильтры банка сбрасываются вместе с предметом и не показывают устаревшие названия', () => {
    const state = { subject: 'inf_oge', status: 'draft', search: '5', course: '11', lesson: '8', work: '2', type: 'practice', page: 5 };
    assert.deepEqual(bankFilterOptions('course', [{ id: 11, title: 'Доступный курс' }], '11').at(-1), { value: '11', label: 'Доступный курс' });
    assert.deepEqual(bankFilterOptions('course', [], '11').at(-1), { value: '11', label: 'Выбранный фильтр (нет совпадений)' });
    resetBankFilters(state);
    assert.deepEqual(state, { subject: '__all__', status: '', search: '', course: '', lesson: '', work: '', type: '', page: 1 });
    assert.equal(bankOriginRef({ id: 21, kind: 'task' }, { work_id: 7 }), 7);
    assert.equal(bankOriginRef({ id: 21, kind: 'task' }, {}), 21);
    assert.equal(bankOriginRef({ id: 21, kind: 'lesson' }, {}), 0);
});

test('пустой курс и пустой урок предлагают одно основное действие, читатель не может добавлять', () => {
    globalThis.window = { location: { href: 'https://example.test/profile/' } };
    try {
        const config = { preview: '/preview/', maxSteps: 30 };
        const course = { id: 2, title: 'Курс', modules: [] };
        const empty = builderView(course, null, 0, false, new Set(), config, false);
        assert.match(empty, /data-cmd="addModule"/);
        assert.doesNotMatch(empty, /data-cmd="save"/);
        const lesson = { id: 10, title: 'Новый урок', steps: [] };
        course.modules.push({ id: 'm', title: 'Модуль', lessons: [lesson] });
        const unselected = builderView(course, null, 0, false, new Set(), config, false);
        assert.match(unselected, /Выберите урок в структуре курса/);
        assert.doesNotMatch(unselected, /Добавить первый урок|data-cmd="save"/);
        const writable = builderView(course, lesson, 0, false, new Set(), config, false);
        assert.equal((writable.match(/data-cmd="picker"/g) || []).length, 1);
        const readonly = builderView({ ...course, access_mode: 'view' }, lesson, 0, false, new Set(), config, false);
        assert.doesNotMatch(readonly, /data-cmd="picker"|data-cmd="addLesson"|data-cmd="addStructure"|data-cmd="save"/);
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

test('bank origins keep multiple course/module/lesson/work paths and escape titles', () => {
    const first = { course_id: 7, course_title: 'ЕГЭ <курс>', module_title: 'Модуль 1', lesson_title: 'Урок', work_title: 'Работа' };
    const second = { ...first, module_title: 'Модуль 2' };
    assert.equal(bankBreadcrumb(first, 'lesson'), 'ЕГЭ <курс> → Модуль 1');
    assert.equal(bankBreadcrumb(first, 'work'), 'ЕГЭ <курс> → Модуль 1 → Урок');
    const html = bankOrigins({ id: 21, kind: 'task', origins: [first, second] });
    assert.ok(html.includes('ЕГЭ &lt;курс&gt; → Модуль 1 → Урок → Работа'));
    assert.ok(html.includes('ЕГЭ &lt;курс&gt; → Модуль 2 → Урок → Работа'));
    assert.ok(html.includes('data-bank-course="7"'));
    assert.ok(!html.includes('<курс>'));
    assert.ok(bankOrigins({ origins: [] }).includes('Не входит в доступные курсы'));
});

test('bank origin chooser cannot navigate from a disposed bank or an outdated result page', async () => {
    const controls = new Map();
    const el = { isConnected: true, querySelector(key) {
        if (!controls.has(key)) controls.set(key, {});
        return controls.get(key);
    } };
    const root = { querySelector: () => el };
    const state = {};
    resetBankFilters(state);
    const origins = [{ course_id: 7, module_id: 'a', course_title: 'Course', module_title: 'First', lesson_id: 21 }, { course_id: 7, module_id: 'b', course_title: 'Course', module_title: 'Second', lesson_id: 21 }];
    const chooser = { dataset: { bankOrigin: '1' } };
    const opened = [];
    const dispose = mountMethodistBank(root, {
        subjects: [{ key: 'inf', name: 'Информатика' }], courses: [{ id: 7 }], view: 'lessons', states: { lesson: state },
        api: { course: async () => ({ rows: [{ id: 21, kind: 'lesson', title: 'Lesson', subject_key: 'inf', origins }], filters: {}, total: 1, has_more: false }) },
        drawer: () => ({ querySelectorAll: () => [chooser] }), onOpen: (...args) => opened.push(args),
    });
    await new Promise(resolve => setImmediate(resolve));
    const link = { dataset: { bankCourse: '7', bankPath: '21' } };
    const event = { target: { closest: selector => selector === '[data-bank-course]' ? link : null } };
    await el.onclick(event);
    chooser.onclick();
    assert.deepEqual(opened, [[7, 21, 0, 'b']]);
    el.querySelector('[data-bank-search]').oninput({ target: { value: 'new search' } });
    await el.onclick(event);
    chooser.onclick();
    assert.equal(opened.length, 1);
    dispose();
    await el.onclick(event);
    chooser.onclick();
    assert.equal(opened.length, 1);
});

test('bank aborts obsolete reads immediately and never renders a late reply', async () => {
    const controls = new Map();
    const el = { isConnected: true, querySelector(key) {
        if (!controls.has(key)) controls.set(key, {});
        return controls.get(key);
    } };
    const root = { querySelector: () => el };
    const state = {};
    resetBankFilters(state);
    const requests = [];
    let secondStarted;
    const next = new Promise(resolve => { secondStarted = resolve; });
    const dispose = mountMethodistBank(root, {
        subjects: [{ key: 'inf', name: 'Информатика' }], courses: [], view: 'lessons', states: { lesson: state },
        api: { course: (action, params, { signal }) => new Promise(resolve => {
            requests.push({ params, signal, resolve });
            if (requests.length === 2) secondStarted();
        }) }, drawer: () => {}, onOpen: () => {},
    });
    try {
        el.querySelector('[data-bank-search]').oninput({ target: { value: 'new search' } });
        assert.equal(requests[0].signal.aborted, true);
        requests[0].resolve({ rows: [], filters: {}, total: 99, has_more: true });
        await Promise.resolve();
        assert.equal(el.querySelector('[data-bank-page]').textContent, '');
        await next;
        assert.equal(requests[1].params.search, 'new search');
        assert.equal(requests[1].signal.aborted, false);
        dispose();
        assert.equal(requests[1].signal.aborted, true);
        requests[1].resolve({ rows: [], filters: {}, total: 10, has_more: true });
        await Promise.resolve();
        assert.equal(el.querySelector('[data-bank-page]').textContent, '');
    } finally { dispose(); }
});

test('bank preview retries a failed read and cancels it when the drawer closes', async () => {
    const controls = new Map();
    const el = { isConnected: true, querySelector(key) {
        if (!controls.has(key)) controls.set(key, {});
        return controls.get(key);
    } };
    const state = {};
    resetBankFilters(state);
    const reads = [];
    let close, box;
    const dispose = mountMethodistBank({ querySelector: () => el }, {
        subjects: [{ key: 'inf', name: 'Информатика' }], courses: [], view: 'lessons', states: { lesson: state },
        api: { course: (action, params, { signal }) => action === 'getLessonList'
            ? Promise.resolve({ rows: [{ id: 21, kind: 'lesson', title: 'Урок', subject_key: 'inf', origins: [] }], filters: {}, total: 1, has_more: false })
            : new Promise((resolve, reject) => reads.push({ signal, resolve, reject })) },
        drawer: () => {
            const retry = {};
            box = { isConnected: true, querySelector: () => retry, insertAdjacentHTML() {} };
            return { querySelector: () => box, addEventListener(name, callback) { close = callback; } };
        }, onOpen: () => {},
    });
    try {
        await new Promise(resolve => setImmediate(resolve));
        const event = { target: { closest: selector => selector === '[data-bank-preview]' ? { dataset: { bankPreview: '21' } } : null } };
        const first = el.onclick(event);
        reads[0].reject(new Error('Ошибка чтения'));
        await first;
        assert.equal(box.textContent, 'Ошибка чтения');
        const retry = box.querySelector('[data-bank-preview-retry]').onclick();
        assert.equal(reads.length, 2);
        box.isConnected = false;
        close();
        assert.equal(reads[1].signal.aborted, true);
        const next = el.onclick(event);
        assert.equal(reads.length, 3);
        reads[2].resolve({ published: false, steps: [] });
        await next;
        assert.match(box.innerHTML, /В уроке пока нет шагов/);
        reads[1].resolve({ published: true, steps: [{ title: 'Устаревший ответ' }] });
        await retry;
        assert.doesNotMatch(box.innerHTML, /Устаревший ответ/);
    } finally { dispose(); }
});

function workOptions(previewApi) {
    const target = {
        isConnected: true, retry: {}, addEventListener() {},
        querySelector(selector) { return selector.includes('retryWork') ? this.retry : null; },
    };
    return { target, api: { previewApi }, s: { type: 'work', title: 'Домашняя работа', payload: { ref: 42 } } };
}

test('редактор задания блокирует сохранение до загрузки полей и предлагает повтор при ошибке', async () => {
    const retry = {}, submit = {}, trigger = {};
    const fields = {
        classList: { contains: () => false }, querySelectorAll: () => [],
        querySelector: selector => selector.includes('retryTaskFields') ? retry : null,
        addEventListener() {}, removeEventListener() {},
    };
    const controls = { '[data-task-fields]': fields, '[data-cmd="template"]': trigger, 'button[type="submit"]': submit };
    const form = { isConnected: true, querySelector: selector => controls[selector], addEventListener() {} };
    let attempts = 0, saveForm;
    globalThis.window = {};
    globalThis.MutationObserver = class { observe() {} disconnect() {} };
    try {
        taskDrawer({
            api: { task: async action => {
                assert.equal(action, 'getForm');
                if (++attempts === 1) throw new Error('Сеть недоступна');
                return { html: '<input name="answer">' };
            } },
            subject: {}, options: [{ value: 'standard_task', label: 'Текст' }],
            drawer: (title, html, label, save) => { saveForm = save; return form; },
        });
        assert.equal(submit.disabled, true);
        await Promise.resolve();
        assert.match(fields.innerHTML, /role="alert"/);
        assert.match(fields.innerHTML, /retryTaskFields/);
        await assert.rejects(() => saveForm(new FormData()), /Дождитесь загрузки/);
        await retry.onclick();
        assert.equal(attempts, 2);
        assert.equal(submit.disabled, false);
        assert.equal(fields.innerHTML, '<input name="answer">');
    } finally { delete globalThis.MutationObserver; delete globalThis.window; }
});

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
    assert.doesNotMatch(options.target.innerHTML, /data-points=|data-cmd="taskNew"|data-cmd="renameWork"|data-cmd="taskEdit"|data-cmd="taskRemove"/);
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
    assert.match(options.target.innerHTML, /mc-task-list-heading/);
    assert.match(options.target.innerHTML, /data-cmd="taskEdit"/);
    assert.match(options.target.innerHTML, /data-cmd="taskRemove"/);
    assert.match(options.target.innerHTML, /aria-expanded="false"/);
    options.readOnly = true;
    await workPanel(options);
    assert.doesNotMatch(options.target.innerHTML, /data-cmd="renameWork"|data-cmd="taskNew"|data-points=|data-cmd="taskEdit"|data-cmd="taskRemove"/);
});

test('перемещение задачи из меню сохраняет баллы по ID и недоступно для общей работы и читателя', async () => {
    const options = workOptions(async () => ({ title: 'Работа', tasks: [{ id: 8, title: 'Первая', points: 4 }, { id: 9, title: 'Вторая', points: 2 }] }));
    let click, pending, calls = 0;
    options.target.addEventListener = (name, callback) => { if (name === 'click') click = callback; };
    options.target.contains = () => true;
    options.run = action => { pending = action(); };
    options.render = () => {};
    options.api.work = async (action, params) => {
        calls++;
        assert.equal(action, 'save');
        assert.deepEqual(params, { work_id: 42, item_ids: [9, 8], task_points: { 8: 4, 9: 2 } });
    };
    const move = () => click({ target: { closest: () => ({ dataset: { cmd: 'taskDown', value: '0' } }) } });
    await workPanel(options);
    assert.match(options.target.innerHTML, /data-cmd="taskDown"/);
    assert.match(options.target.innerHTML, /data-cmd="taskUp"/);
    move();
    await pending;
    assert.equal(calls, 1);
    options.s.shared = true;
    await workPanel(options);
    assert.doesNotMatch(options.target.innerHTML, /data-cmd="task(?:Up|Down)"/);
    move();
    options.s.shared = false;
    options.readOnly = true;
    await workPanel(options);
    assert.doesNotMatch(options.target.innerHTML, /data-cmd="task(?:Up|Down)"/);
    move();
    assert.equal(calls, 1);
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
    assert.match(options.target.innerHTML, /Загрузка заданий/);
    t.mock.timers.tick(30000);
    await loading;
    assert.match(options.target.innerHTML, /Сервер долго не отвечает/);
    assert.match(options.target.innerHTML, /Повторить/);
});

test('leaving a work aborts its read without rendering an error or retry', async () => {
    const navigation = new AbortController();
    let requestSignal;
    const options = workOptions((_action, _params, { signal }) => new Promise((resolve, reject) => {
        requestSignal = signal;
        signal.addEventListener('abort', () => reject(signal.reason));
    }));
    options.signal = navigation.signal;
    const loading = workPanel(options);
    navigation.abort();
    await loading;
    assert.equal(requestSignal.aborted, true);
    assert.doesNotMatch(options.target.innerHTML, /Повторить|Не удалось/);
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
