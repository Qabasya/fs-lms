import { createApi } from '../api.js';
import { esc, toast, openCtxMenuRaw, closeCtxMenu } from '../utils.js';
import { openOptionPicker } from '../picker.js';
import { confirmPopover } from '../../common/components/popconfirm.js';
import { wireSortable } from '../home-customization.js';
import { courseStructure } from '../../common/course-structure.js';
import { builderView, button, field, types, stepPicker } from './view.js';
import { workPanel } from './work.js';

export function mountCourseBuilder(root, config, closeMenu) {
    const api = Object.fromEntries(['course','work','lesson','previewApi','copy','task'].map(k => [k, createApi(config[k])]));
    const folded = new Set();
    let courses, course, lesson, index = 0, compact = false, busy = false, dirty = false;
    let routeId, generation = 0;
    const step = () => lesson?.steps[index];
    const query = selector => root.querySelector(selector);
    const list = () => document.getElementById('profBuilderList');
    const subject = () => ({ subject_key: course.subject_key });
    const error = err => toast(err.message || 'Не удалось сохранить изменения', 'error');

    async function run(action) {
        if (busy) return;
        busy = true;
        root.inert = true;
        try { await action(); }
        catch (err) { error(err); }
        finally { busy = false; root.inert = false; }
    }

    function sidebar() {
        const nav = list();
        if (!nav) return;
        nav.innerHTML = courses.map(c => button('open', esc(c.title), c.id,
            'mc-side '+(course?.id === c.id ? 'mc-selected' : ''), c.title)).join('') +
            button('new', '+ Создать курс', '', 'mc-side');
        nav.onclick = e => {
            const b = e.target.closest('[data-cmd]');
            if (!b) return;
            run(async () => {
                await save();
                closeMenu();
                if (b.dataset.cmd === 'new') createForm();
                else await open(Number(b.dataset.value));
            });
        };
    }

    function route(value) {
        routeId = Number(value);
        if (courses) {
            sidebar();
            if (routeId && routeId !== course?.id && !busy) run(async () => { await save(); await open(routeId); });
            return;
        }
        root.innerHTML = '<p>Загрузка курсов…</p>';
        run(async () => {
            try {
                courses = await api.course('getList');
                sidebar();
                if (courses.length) await open(routeId || courses[0].id);
                else createForm();
            } catch (err) {
                root.innerHTML = button('retry', 'Повторить загрузку');
                throw err;
            }
        });
    }

    async function open(id, selected = 0) {
        if (!courses.some(c => c.id === id)) throw new Error('Курс недоступен');
        const tree = await api.course('getTree', { course_id: id });
        course = tree;
        const lessons = course.modules.flatMap(m => m.lessons);
        lesson = lessons.find(l => l.id === selected) || lessons[0];
        index = 0;
        dirty = false;
        folded.clear();
        if (root.classList.contains('active')) {
            const url = new URL(window.location.href);
            url.searchParams.set('course', id);
            window.history.replaceState(window.history.state, '', url);
        }
        sidebar();
        render();
    }

    async function save() {
        if (!dirty) return;
        const steps = lesson.steps.map(({ key, type, payload, work_type }) => ({ key, type, payload, work_type }));
        const saved = await api.lesson('save', { ...subject(), lesson_id: lesson.id, steps });
        if (saved.count !== steps.length) throw new Error('Число сохранённых шагов не совпало. Проверьте урок.');
        dirty = false;
        const b = query('[data-cmd="save"]');
        if (b) b.textContent = 'Сохранить';
    }

    function changed() {
        dirty = true;
        query('[data-cmd="save"]').textContent = 'Сохранить *';
    }

    function render() {
        const version = ++generation;
        root.innerHTML = builderView(course, lesson, index, compact, folded, config, dirty);
        const s = step();
        wireSortable(query('.mc-steps'), '.mc-chip', rows => {
            if (busy || version !== generation) return;
            lesson.steps = rows.map(r => lesson.steps[Number(r.dataset.index)]);
            index = lesson.steps.indexOf(s);
            changed();
            render();
        }, { grid: true });
        const target = query('[data-ref]');
        if (target) workPanel({ target, s, api, subject: subject(), run, drawer, render, bank, attach })
            .catch(err => { target.textContent = err.message; });
    }

    function drawer(title, html, label, submit) {
        query('.mc-overlay')?.remove();
        root.insertAdjacentHTML('beforeend', `<div class="mc-overlay"><form class="mc-drawer" role="dialog" aria-label="${esc(title)}">
            <div class="mc-row"><strong>${esc(title)}</strong>${button('dismiss','×','','','Закрыть')}</div>
            <div class="mc-fields">${html}</div>
            ${label ? `<button type="submit" class="prof-btn prof-btn-primary">${esc(label)}</button>` : ''}</form></div>`);
        const form = query('.mc-drawer');
        form.onsubmit = e => {
            e.preventDefault();
            if (!submit) return;
            run(async () => {
                await submit(new FormData(form));
                form.parentElement?.remove();
            });
        };
        form.querySelector('input,textarea')?.focus();
        return form;
    }

    function createForm() {
        if (!course) root.innerHTML = button('new', '+ Создать курс');
        let selected = config.subjects[0];
        if (!selected) return toast('Нет активных предметов', 'error');
        const form = drawer('Создать курс', button('subject', esc(selected.name))+field('name','Название курса'), 'Создать черновик', async data => {
            const title = required(data);
            const { id } = await api.course('create', { subject_key: selected.key, title });
            courses.unshift({ id, title, subject: selected.key, status: 'draft' });
            sidebar();
            await open(id);
        });
        const b = form.querySelector('[data-cmd="subject"]');
        b.onclick = () => openOptionPicker(b, config.subjects.map(x => ({ value: x.key, label: x.name })), selected.key, key => {
            selected = config.subjects.find(x => x.key === key);
            b.textContent = selected.name;
        });
    }

    function required(data) {
        const title = data.get('name').trim();
        if (!title) throw new Error('Введите название');
        return title;
    }

    function settings(forLesson) {
        const item = forLesson ? lesson : course;
        const published = forLesson ? lesson.published : course.status === 'publish';
        const access = forLesson ? '' : `<label><input type="checkbox" name="paced" ${course.self_paced_enabled ? 'checked' : ''}> Самостоятельное прохождение</label>
            <strong>Направления учеников</strong>${config.subjects.map(x => `<label><input type="checkbox" name="audience" value="${esc(x.key)}" ${course.audience_subject_keys.includes(x.key) ? 'checked' : ''}> ${esc(x.name)}</label>`).join('')}`;
        drawer(forLesson ? 'Настройка урока' : 'Настройка курса', field('name','Название',item.title)+
            `<label><input type="checkbox" name="published" ${published ? 'checked' : ''}> Опубликовать</label>`+access, 'Сохранить', async data => {
            const title = required(data);
            const publish = data.has('published');
            const args = { course_id: course.id, title };
            if (forLesson) {
                await api.course('updateLesson', { ...args, lesson_id: lesson.id, published: Number(publish) });
                lesson.published = publish;
            } else {
                const status = publish ? 'publish' : 'draft';
                const audience = data.getAll('audience');
                const paced = data.has('paced');
                const patch = {};
                if (paced !== course.self_paced_enabled || JSON.stringify(audience) !== JSON.stringify(course.audience_subject_keys)) {
                    patch.self_paced_enabled = Number(paced);
                    patch.audience_subject_keys = JSON.stringify(audience);
                }
                await api.course('save', { ...args, status, ...patch });
                Object.assign(course, { status, self_paced_enabled: paced, audience_subject_keys: audience });
                Object.assign(courses.find(c => c.id === course.id), { title, status });
                sidebar();
            }
            item.title = title;
            render();
        });
    }

    function moduleForm(n) {
        const m = course.modules[n];
        drawer(m ? 'Настройка модуля' : 'Добавить модуль', field('name','Название', m?.title)+
            field('description','Описание',m?.description,true)+
            `<label><input type="checkbox" name="extra" ${m?.supplementary ? 'checked' : ''}> Дополнительные темы</label>`,
        'Сохранить', async data => {
            const next = { id: 'm_'+Date.now(), lessons: [], ...m, title: required(data),
                description: data.get('description'), supplementary: data.has('extra') };
            const modules = course.modules.slice();
            modules[m ? n : modules.length] = next;
            modules.sort((a,b) => Number(a.supplementary) - Number(b.supplementary));
            await api.course('structure', { course_id: course.id, modules: courseStructure(modules) });
            course.modules = modules;
            render();
        });
    }
    async function attach(item) {
        const s = step();
        s.payload = { ref: item.id };
        s.title = item.title;
        s.shared = false;
        changed();
        render();
        await save();
    }

    function bank(forTask = false, picked = null) {
        const s = step();
        const form = drawer(forTask ? 'Банк заданий' : 'Выбор из банка', field('search','Поиск')+'<div data-results></div>');
        const results = form.querySelector('[data-results]');
        let seq = 0;
        async function search() {
            const id = ++seq;
            results.textContent = 'Загрузка…';
            const args = { ...subject(), search: form.elements.search.value, scope: 'subject', work_type: s.work_type, source: 'subject' };
            const rows = await (forTask ? api.work('getItems', args) : s.type === 'work'
                ? api.lesson('getWorks', args) : api.lesson('getCandidates', { ...args, kind: s.type }));
            if (seq !== id) return;
            results.innerHTML = rows.map((r,i) => button('choose',esc(r.title),i)).join('') || 'Ничего не найдено';
            results.onclick = e => {
                const b = e.target.closest('button');
                if (!b) return;
                const item = rows[Number(b.dataset.value)];
                run(async () => {
                    if (picked) await picked(item);
                    else if (s.type === 'work') {
                        const copy = await api.copy('clone', { work_id: item.id });
                        await attach({ ...item, id: copy.id });
                    } else await attach(item);
                    form.parentElement?.remove();
                });
            };
        }
        let timer;
        form.elements.search.oninput = () => {
            clearTimeout(timer);
            timer = setTimeout(() => search().catch(error), 250);
        };
        search().catch(error);
    }

    function picker(anchor) {
        const menu = openCtxMenuRaw(stepPicker(), anchor, null, { scroll: true, alignRight: true });
        menu?.querySelector('.mc-pick').addEventListener('click', function pick(e) {
            const b = e.target.closest('[data-cmd="insert"]');
            if (!b || !menu.contains(b)) return;
            const key = b.dataset.value;
            closeCtxMenu();
            const work = !['text','video','assessment'].includes(key);
            index = lesson.steps.push({ key: 's_'+Date.now(), type: work ? 'work' : key,
                work_type: work ? key : '', title: types[key][0], payload: work || key === 'assessment' ? { ref: 0 } : { title: '' } }) - 1;
            changed();
            render();
        });
    }

    root.addEventListener('input', e => {
        if (!e.target.closest('.mc-editor') || !['content','description','url','title'].includes(e.target.name)) return;
        step().payload[e.target.name] = e.target.value;
        if (e.target.name === 'title') step().title = e.target.value;
        changed();
    });
    root.addEventListener('keydown', e => {
        if (e.key === 'Escape' && !busy) query('.mc-overlay')?.remove();
    });
    root.addEventListener('click', e => {
        const b = e.target.closest('[data-cmd]');
        if (!b || busy) return;
        const cmd = b.dataset.cmd;
        const n = Number(b.dataset.value);
        if (cmd === 'retry') { courses = null; route(routeId); return; }
        if (cmd === 'picker') { picker(b); return; }
        if (cmd === 'dismiss') { query('.mc-overlay')?.remove(); return; }
        if (cmd === 'step') { index = n; render(); return; }
        if (cmd === 'compact') { compact = !compact; render(); return; }
        if (cmd === 'fold') {
            const id = course.modules[n].id;
            if (folded.has(id)) folded.delete(id); else folded.add(id);
            render();
            return;
        }
        if (cmd === 'remove') {
            const old = lesson;
            const removed = old.steps[n];
            confirmPopover(b,'Убрать шаг из урока?', 'Убрать', { danger: true }).then(ok => {
                if (!ok || old !== lesson || old.steps[n] !== removed || busy) return;
                const selected = step();
                lesson.steps.splice(n,1);
                index = selected === removed ? Math.max(0, n-1) : lesson.steps.indexOf(selected);
                changed();
                render();
            });
            return;
        }
        if (!['save','new','settings','lessonSettings','addModule','editModule','addLesson','lesson','bank','createWork'].includes(cmd)) return;
        run(async () => {
            await save();
            if (cmd === 'new') createForm();
            if (cmd === 'save') toast('Сохранено');
            if (cmd === 'settings' || cmd === 'lessonSettings') settings(cmd === 'lessonSettings');
            if (cmd === 'addModule' || cmd === 'editModule') moduleForm(cmd === 'editModule' ? n : -1);
            if (cmd === 'lesson') {
                lesson = course.modules.flatMap(m => m.lessons).find(l => l.id === n);
                index = 0;
                render();
            }
            if (cmd === 'addLesson') {
                const m = course.modules[n];
                drawer('Новый урок', field('name','Название урока'), 'Создать', async data => {
                    lesson = await api.course('addLesson', { course_id: course.id, module_id: m.id, title: required(data) });
                    m.lessons.push(lesson);
                    folded.delete(m.id);
                    index = 0;
                    render();
                });
            }
            if (cmd === 'bank') bank();
            if (cmd === 'createWork') {
                const title = query('[name="workTitle"]').value.trim();
                if (!title) throw new Error('Введите название работы');
                await attach(await api.work('create', { ...subject(), title, work_type: step().work_type }));
            }
        });
    });
    window.addEventListener('beforeunload', e => {
        if (dirty || busy) { e.preventDefault(); e.returnValue = true; }
    });
    return { route };
}

