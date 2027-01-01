import { createApi } from '../api.js';
import { methodistCourseListHtml } from '../sidebar-menu.js';
import { esc, toast, openCtxMenuRaw, closeCtxMenu } from '../utils.js';
import { openOptionPicker, pickerButtonHtml } from '../picker.js';
import { confirmPopover } from '../../common/components/popconfirm.js';
import { wireSortable } from '../home-customization.js';
import { courseStructure, findCourseLesson, syncCourseLesson, moveAdjacent, moveCourseLesson, moveCourseModule, orderCourseModules } from '../../common/course-structure.js';
import { builderView, button, field, types, stepPicker, courseActionOptions } from './view.js';
import { workPanel } from './work.js';
import { mountCollaborators } from './collaborators.js';
import { mountCopyLessons } from './copy-lessons.js';
import { lessonBank } from './lesson-bank.js';
import { mountMethodistBank } from './bank-catalog.js';
import { materialBank } from './material-bank.js';
import { courseStatuses, courseSettingsPatch, mountAssignmentPanel } from './course-settings.js';
import { lectureDialogs } from './lecture-dialogs.js';
import { registerLectureBlocks } from '../../admin/services/step-editors/lecture-blocks.js';
import { inlineEditor, destroyTiny } from '../../admin/services/step-editors/inline-editor.js';
import { icoChevronLeft, icoChevronRight, icoX } from '../../common/icons.js';

export function mountCourseBuilder(root, config, closeMenu, onLocation = () => {}) {
    const api = Object.fromEntries(['work','lesson','previewApi','copy','task'].map(k => [k, createApi(config[k])]));
    api.course = createApi(config.course, { passive: ['lessonPreview'] });
    const assignmentApi = config.assignment ? createApi(config.assignment) : null;
    const folded = new Set();
    const tinyState = { id: null };
    let courses, course, lesson, index = 0, compact = false, treeOpen = false, busy = false, dirty = false;
    let routeId, generation = 0, libraryActive = false, disposeLibrary, externalHeader, runOrigin, drawerReturnFocus;
    let renderedLesson, renderedStep, editRevision = 0, workRead;
    const libraryStates = Object.fromEntries(['lesson', 'work', 'task'].map(kind => [kind, { subject: config.subjects[0]?.key, status: '', search: '', page: 1, course: '', lesson: '', work: '', type: '' }]));
    const step = () => lesson?.steps[index];
    const courseReadOnly = () => course?.access_mode === 'view';
    const lessonReadOnly = () => courseReadOnly() || lesson?.can_edit === false;
    const query = selector => root.querySelector(selector);
    const list = () => document.getElementById('profBuilderList');
    const subject = () => ({ subject_key: course.subject_key });
    const error = err => toast(err.message || 'Не удалось сохранить изменения', 'error');
    const mobileMedia = window.matchMedia('(max-width: 760px)');
    const mobileTree = () => mobileMedia.matches;
    const stepStripObserver = typeof ResizeObserver === 'function' ? new ResizeObserver(revealActiveStep) : null;
    const unfinishedWork = () => course?.modules.flatMap(m => m.lessons).find(l =>
        l.steps.some(s => s.type === 'work' && !s.payload.ref && s.draftWorkTitle?.trim()));
    function checkUnfinishedWork() {
        const draft = unfinishedWork();
        if (!draft) return true;
        toast(`Урок «${draft.title}»: создайте работу или очистите её черновое название перед выходом.`, 'error');
        return false;
    }
    function keepWorkTitles(tree) {
        if (tree.access_mode === 'view') return;
        for (const module of tree.modules) {
            const previousModule = course.modules.find(m => m.id === module.id);
            for (const node of module.lessons) {
                if (node.can_edit === false) continue;
                const old = previousModule?.lessons.find(l => l.id === node.id);
                for (const s of node.steps) {
                    const draft = old?.steps.find(previous => previous.key === s.key)?.draftWorkTitle;
                    if (s.type === 'work' && !s.payload.ref && draft) s.draftWorkTitle = draft;
                }
            }
        }
    }
    const saveButton = () => externalHeader?.querySelector('[data-cmd=save]') || query('[data-cmd=save]');
    function saveLabel(label) {
        const b = saveButton();
        if (b) {
            (b.querySelector('.mc-action-label') || b).textContent = label;
            b.setAttribute('aria-label', label);
            b.title = label;
            if (!config.scheduledDraft) {
                const state = label.startsWith('Ошибка') ? 'error' : label === 'Сохраняю…' ? 'saving' : dirty ? 'dirty' : 'clean';
                b.dataset.saveState = state;
                b.classList.toggle('prof-btn-primary', state === 'dirty' || state === 'error');
                b.setAttribute('data-tooltip', label);
            }
        }
    }
    function clearHeader() {
        stepStripObserver?.disconnect();
        externalHeader?.remove();
        externalHeader = undefined;
        document.querySelector('.prof-topbar')?.classList.remove('mc-topbar');
    }

    function revealActiveStep() {
        const steps = query('.mc-steps');
        const active = steps?.querySelector('.mc-selected');
        if (!active || steps.scrollWidth <= steps.clientWidth) return;
        const chip = active.getBoundingClientRect();
        const strip = steps.getBoundingClientRect();
        if (chip.left < strip.left || chip.right > strip.right) {
            steps.scrollLeft += chip.left - strip.left - (steps.clientWidth - chip.width) / 2;
        }
    }
    function syncTree() {
        query('.mc-layout')?.classList.toggle('mc-tree-open', treeOpen);
        [externalHeader, root].forEach(container => container?.querySelectorAll('.mc-mobile-tree-toggle').forEach(trigger => trigger.setAttribute('aria-expanded', String(treeOpen))));
        if (mobileTree()) query('.mc-tree')?.toggleAttribute('inert', !treeOpen);
        else query('.mc-tree')?.removeAttribute('inert');
    }

    // Folding/compacting navigation must not destroy the live editor or reset a work preview.
    function syncCompact() {
        query('.mc-layout')?.classList.toggle('mc-compact', compact);
        const trigger = query('[data-cmd="compact"]');
        if (!trigger) return;
        const label = compact ? 'Развернуть структуру' : 'Свернуть структуру';
        trigger.innerHTML = compact ? icoChevronRight() : icoChevronLeft();
        trigger.setAttribute('aria-expanded', String(!compact));
        trigger.setAttribute('aria-label', label);
        trigger.setAttribute('data-tooltip', label);
    }

    mobileMedia.addEventListener?.('change', syncTree);

    async function run(action) {
        if (busy) return;
        busy = true;
        runOrigin = document.activeElement;
        root.inert = true;
        root.setAttribute('aria-busy', 'true');
        if (externalHeader) externalHeader.inert = true;
        try { await action(); }
        catch (err) {
            error(err);
            if (libraryActive && root.classList.contains('active')) {
                try {
                    courses = await api.course('getList');
                    const view = new URL(window.location.href).searchParams.get('view');
                    if (view === 'lessons' || view === 'works') showLibrary(false, view);
                } catch { /* original error remains visible; do not retry the failed action */ }
            } else if (course && !config.scheduledDraft) {
                try {
                    const fresh = await api.course('getList');
                    const entry = fresh.find(c => c.id === course.id);
                    courses = fresh;
                    if (!entry || entry.access_mode !== course.access_mode) {
                        const id = course.id;
                        const selected = lesson?.id;
                        const moduleId = course.modules.find(m => m.lessons.includes(lesson))?.id;
                        const stepKey = step()?.key;
                        workRead?.abort();
                        destroyTiny(tinyState);
                        closeDrawer();
                        clearHeader();
                        const title = document.getElementById('profTbTitle');
                        if (title) title.textContent = 'Конструктор курсов';
                        course = null;
                        lesson = null;
                        dirty = false;
                        root.innerHTML = '<p role="alert">Доступ к курсу изменился. Откройте доступный курс из меню.</p>';
                        sidebar();
                        if (entry) await open(id, selected, false, 0, moduleId, stepKey);
                    } else {
                        sidebar();
                        // A shared lesson can lose edit access while this course retains its mode.
                        if (lesson && err.status !== undefined) {
                            const moduleId = course.modules.find(m => m.lessons.includes(lesson))?.id;
                            const tree = await api.course('getTree', { course_id: course.id });
                            const current = findCourseLesson(tree.modules, lesson.id, moduleId);
                            if (!current || current.can_edit !== lesson.can_edit || tree.access_mode !== course.access_mode) {
                                await reloadCourseSettings(tree);
                            }
                        }
                    }
                } catch { /* сохранение не повторяем при ошибке проверки */ }
            }
        }
        finally {
            busy = false;
            root.inert = false;
            root.removeAttribute('aria-busy');
            const form = query('.mc-drawer');
            if (externalHeader) externalHeader.inert = Boolean(form);
            if (form && document.activeElement === document.body) form.mcFocus?.();
            if (!form && drawerReturnFocus?.isConnected) drawerReturnFocus.focus();
            drawerReturnFocus = runOrigin = undefined;
        }
    }

    function sidebar() {
        const nav = list();
        if (!nav) return;
        const view = new URLSearchParams(location.search).get('view');
        document.querySelectorAll('[data-methodist-bank]').forEach(link => {
            const active = libraryActive && link.dataset.methodistBank === view;
            link.classList.toggle('active', active);
            if (active) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });
        nav.innerHTML = methodistCourseListHtml(courses || [], window.location.href, libraryActive ? 0 : course?.id, view === 'create');
    }

    function route(value, view, selected = 0, moduleId = '', stepKey = '') {
        if (busy) return;
        routeId = Number(value);
        const wantsLibrary = view === 'lessons' || view === 'works';
        selected = Number(selected);
        run(async () => {
            await save();
            if (dirty) return;
            closeMenu();
            workRead?.abort();
            destroyTiny(tinyState);
            closeDrawer();
            leaveLibrary();
            clearHeader();
            const title = document.getElementById('profTbTitle');
            if (title) title.textContent = 'Конструктор курсов';
            course = null;
            lesson = null;
            dirty = false;
            root.innerHTML = '<p>Загрузка курсов…</p>';
            try {
                courses = await api.course('getList');
                sidebar();
                if (wantsLibrary) { showLibrary(false, view); return; }
                if (view === 'create') { createForm(); return; }
                if (routeId && !courses.some(c => c.id === routeId)) {
                    renderEmptyCourseList(true);
                } else if (courses.length) {
                    await open(routeId || courses[0].id, selected, false, 0, moduleId, stepKey);
                } else renderEmptyCourseList();
            } catch (err) {
                root.innerHTML = button('retry', 'Повторить загрузку');
                throw err;
            }
        });
    }

    function leaveLibrary() {
        disposeLibrary?.();
        disposeLibrary = undefined;
        libraryActive = false;
    }

    function showLibrary(push = false, view = 'lessons') {
        destroyTiny(tinyState);
        closeDrawer();
        disposeLibrary?.();
        libraryActive = true;
        clearHeader();
        const title = document.getElementById('profTbTitle');
        if (title) title.textContent = view === 'lessons' ? 'Банк уроков' : 'Банк работ и заданий';
        const url = new URL(window.location.href);
        url.searchParams.set('view', view);
        url.searchParams.delete('course');
        url.searchParams.delete('lesson');
        url.searchParams.delete('module');
        url.searchParams.delete('step');
        if (url.href !== window.location.href) window.history[push ? 'pushState' : 'replaceState'](window.history.state, '', url);
        onLocation();
        sidebar();
        disposeLibrary = mountMethodistBank(root, { api, subjects: config.subjects, courses, view, states: libraryStates, drawer,
            onOpen: (id, selected, ref, moduleId) => run(() => open(id, selected, true, ref, moduleId)) });
    }

    async function open(id, selected = 0, push = libraryActive, ref = 0, moduleId = '', stepKey = '') {
        if (!courses.some(c => c.id === id)) throw new Error('Курс недоступен');
        const tree = await api.course('getTree', { course_id: id });
        leaveLibrary();
        course = tree;
        const lessons = course.modules.flatMap(m => m.lessons);
        lesson = selected ? findCourseLesson(course.modules, selected, moduleId) : lessons[0];
        if (selected && !lesson) toast('Урок недоступен. Выберите урок в структуре курса.', 'error');
        index = Math.max(0, lesson?.steps.findIndex(s => ref ? Number(s.payload?.ref) === ref : stepKey && s.key === stepKey) ?? 0);
        dirty = false;
        folded.clear();
        treeOpen = false;
        setCourseUrl(id, push);
        sidebar();
        render();
    }

    function setCourseUrl(id, push = false) {
        if (!root.classList.contains('active')) return;
        const url = new URL(window.location.href);
        url.searchParams.set('course', id);
        url.searchParams.delete('view');
        if (lesson) url.searchParams.set('lesson', lesson.id);
        else url.searchParams.delete('lesson');
        const module = course?.modules.find(m => m.lessons.includes(lesson));
        if (module) url.searchParams.set('module', module.id);
        else url.searchParams.delete('module');
        if (step()?.key) url.searchParams.set('step', step().key);
        else url.searchParams.delete('step');
        if (url.href !== window.location.href) window.history[push ? 'pushState' : 'replaceState'](window.history.state, '', url);
        onLocation();
    }

    async function save() {
        if (lessonReadOnly()) return;
        tinyState.flush?.();
        if (!dirty) return;
        while (dirty) {
            const revision = editRevision;
            const steps = lesson.steps.map(({ key, type, payload, work_type }) => ({ key, type, payload, work_type }));
            saveLabel('Сохраняю…');
            let saved;
            try {
                saved = await api.lesson('save', { ...subject(), lesson_id: lesson.id, steps, expected_steps_revision: lesson.steps_revision });
                if (saved.count !== steps.length) throw new Error('Число сохранённых шагов не совпало. Проверьте урок.');
            } catch (err) {
                saveLabel('Ошибка · Повторить');
                throw err;
            }
            lesson.steps_revision = saved.steps_revision;
            // Media/editor callbacks can change the lesson while a save is in flight.
            tinyState.flush?.();
            dirty = editRevision !== revision;
            syncCourseLesson(course.modules, lesson);
        }
        saveLabel(config.scheduledDraft ? 'Сохранить черновик' : 'Сохранено');
    }

    function changed() {
        if (lessonReadOnly()) return;
        dirty = true;
        editRevision++;
        saveLabel(config.scheduledDraft ? 'Сохранить черновик *' : 'Сохранить *');
    }

    async function updateStructure(modules, sections = course.sections || []) {
        if (courseReadOnly()) throw new Error('Курс доступен только для чтения');
        await save();
        modules = orderCourseModules(modules, sections);
        const saved = await api.course('structure', { course_id: course.id, modules: courseStructure(modules),
            sections_json: JSON.stringify(sections), expected_structure_revision: course.structure_revision });
        course.structure_revision = saved.structure_revision;
        course.sections = sections;
        course.modules = modules;
        const lessons = modules.flatMap(m => m.lessons);
        if (!lessons.includes(lesson)) {
            lesson = lessons[0];
            index = 0;
        }
    }

    function render() {
        leaveLibrary();
        workRead?.abort();
        syncCourseLesson(course.modules, lesson);
        if (!config.scheduledDraft) {
            setCourseUrl(course.id);
            const title = document.getElementById('profTbTitle');
            if (title) title.textContent = 'Конструктор курсов';
        }
        destroyTiny(tinyState);
        const version = ++generation;
        const treeScroll = query('.mc-tree-body')?.scrollTop || 0;
        const sameMaterial = renderedLesson === lesson && renderedStep === step()?.key;
        const editorScroll = sameMaterial ? query('.mc-editor')?.scrollTop || 0 : 0;
        renderedLesson = lesson;
        renderedStep = step()?.key;
        closeDrawer();
        clearHeader();
        root.innerHTML = builderView(course, lesson, index, compact, folded, config, dirty);
        if (!config.scheduledDraft && root.classList.contains('active')) {
            const header = query('.mc-course-header');
            const title = document.getElementById('profTbTitle');
            if (header && title) {
                externalHeader = document.createElement('div');
                externalHeader.className = header.className;
                externalHeader.append(...header.childNodes);
                header.remove();
                title.replaceChildren(externalHeader);
                externalHeader.addEventListener('click', handleClick);
                document.querySelector('.prof-topbar')?.classList.add('mc-topbar');
                query('.mc-layout')?.classList.add('mc-header-external');
            }
        }
        syncTree();
        const tree = query('.mc-tree-body');
        if (tree) {
            tree.scrollTop = treeScroll;
            const active = tree.querySelector('.mc-selected');
            if (active && tree.clientHeight) {
                const row = active.getBoundingClientRect();
                const bounds = tree.getBoundingClientRect();
                if (row.top < bounds.top) tree.scrollTop += row.top - bounds.top;
                else if (row.bottom > bounds.bottom) tree.scrollTop += row.bottom - bounds.bottom;
            }
        }
        const stepStrip = query('.mc-steps');
        if (stepStrip) {
            revealActiveStep();
            stepStripObserver?.observe(stepStrip);
        }
        const s = step();
        const inline = query('[data-inline-step]');
        if (inline && !lessonReadOnly()) inlineEditor(inline, s, { tinyState, scheduleSave: changed, registerLectureBlocks: editor => registerLectureBlocks(editor, lectureDialogs(drawer)), compact: !config.scheduledDraft, titleField: query('[data-lecture-title]'), contentCss: config.lectureStyle });
        const saveOrder = modules => run(async () => {
            try { await updateStructure(modules); }
            finally { render(); }
        });
        if (!courseReadOnly()) wireSortable(query('.mc-tree-body'), '.mc-module', rows => {
            if (busy || version !== generation) return;
            const modules = rows.map(r => course.modules[Number(r.dataset.index)]);
            if (modules.every((m,i) => m === course.modules[i])) return;
            saveOrder(modules);
        });
        if (!courseReadOnly()) query('.mc-tree')?.querySelectorAll('.mc-module').forEach(el => {
            const m = course.modules[Number(el.dataset.index)];
            wireSortable(el.querySelector('.mc-lessons'), '[data-cmd="lesson"]', rows => {
                if (busy || version !== generation) return;
                const lessons = rows.map(r => m.lessons.find(l => l.id === Number(r.dataset.value)));
                if (lessons.every((l,i) => l === m.lessons[i])) return;
                saveOrder(course.modules.map(mod => mod === m ? { ...m, lessons } : mod));
            });
        });
        if (!lessonReadOnly() && query('.mc-steps')) wireSortable(query('.mc-steps'), '.mc-chip', rows => {
            if (busy || version !== generation) return;
            lesson.steps = rows.map(r => lesson.steps[Number(r.dataset.index)]);
            index = lesson.steps.indexOf(s);
            changed();
            render();
        }, { grid: true });
        const target = query('[data-ref]');
        const restoreEditorScroll = () => { if (version === generation && query('.mc-editor')) query('.mc-editor').scrollTop = editorScroll; };
        if (target) {
            workRead = new AbortController();
            workPanel({ target, s, api, readOnly: lessonReadOnly(), subject: subject(), templates: config.taskTemplates[s.work_type || 'practice'], run, drawer, render, bank, attach, signal: workRead.signal, isBusy: () => busy })
                .then(restoreEditorScroll).catch(err => { if (target.isConnected) target.textContent = err.message; });
        }
        else restoreEditorScroll();
    }

    function closeDrawer() {
        const form = query('.mc-drawer');
        if (!form) return;
        const origin = form.mcOrigin;
        form?.dispatchEvent(new Event('mc:close'));
        form?.parentElement?.remove();
        query('.mc-layout, .mc-library')?.removeAttribute('inert');
        if (externalHeader) externalHeader.inert = busy;
        if (busy) drawerReturnFocus = origin;
        else if (origin?.isConnected) origin.focus();
    }

    function drawer(title, html, label, submit) {
        const previousOrigin = query('.mc-drawer')?.mcOrigin;
        closeDrawer();
        const origin = previousOrigin?.isConnected ? previousOrigin : (runOrigin || document.activeElement);
        drawerReturnFocus = undefined;
        root.insertAdjacentHTML('beforeend', `<div class="mc-overlay"><form class="mc-drawer" role="dialog" aria-modal="true" aria-label="${esc(title)}">
            <div class="mc-row mc-drawer-head"><strong>${esc(title)}</strong><div class="mc-row">${button('expandDrawer',icoChevronLeft(18),'','','Развернуть редактор', 'aria-expanded="false"')}${button('dismiss',icoX(18),'','','Закрыть')}</div></div>
            <div class="mc-fields">${html}</div>
            ${label ? `<div class="mc-drawer-footer"><button type="submit" class="prof-btn prof-btn-primary">${esc(label)}</button></div>` : ''}</form></div>`);
        const form = query('.mc-drawer');
        form.mcOrigin = origin;
        form.mcClose = () => { if (form.isConnected) closeDrawer(); };
        form.mcFocus = () => (form.querySelector('input:not([type="hidden"]):not([disabled]),textarea:not([disabled])') || form.querySelector('[data-cmd="dismiss"]'))?.focus();
        form.addEventListener('keydown', event => {
            if (event.key !== 'Tab') return;
            const focusable = [...form.querySelectorAll('button:not([disabled]),a[href],input:not([disabled]):not([type="hidden"]),textarea:not([disabled]),select:not([disabled]),iframe,[tabindex="0"]')].filter(el => el.getClientRects().length && !el.closest('[inert]'));
            const first = focusable[0], last = focusable.at(-1);
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
        });
        query('.mc-layout, .mc-library')?.setAttribute('inert', '');
        if (externalHeader) externalHeader.inert = true;
        let changed = false;
        form.markUnsavedContent = () => { changed = true; };
        form.hasUnsavedContent = () => Boolean(submit) && changed;
        form.addEventListener('input', form.markUnsavedContent);
        form.addEventListener('change', form.markUnsavedContent);
        form.onsubmit = e => {
            e.preventDefault();
            if (!submit || busy) return;
            const submitButton = form.querySelector('button[type="submit"]');
            if (submitButton.disabled) return;
            const originalLabel = submitButton.textContent;
            submitButton.textContent = 'Сохранение…';
            run(async () => {
                const done = await submit(new FormData(form));
                if (done !== false && form.isConnected) closeDrawer();
            }).finally(() => {
                if (!form.isConnected) return;
                // Creation may replace the button label after the server returns an ID.
                if (submitButton.textContent === 'Сохранение…') submitButton.textContent = originalLabel;
            });
        };
        form.mcFocus();
        return form;
    }

    function renderEmptyCourseList(unavailable = false) {
        clearHeader();
        const title = unavailable ? (courses?.length ? 'Курс недоступен. Выберите доступный курс из меню.' : 'Курс недоступен.') : (courses?.length ? 'Выберите курс или создайте новый' : 'Пока нет курсов');
        root.innerHTML = `<div class="mc-library"><div class="mc-empty-state"><h3>${title}</h3>${button('new', '+ Создать курс', '', 'prof-btn-primary')}</div></div>`;
    }

    function createForm() {
        if (!course && !libraryActive) renderEmptyCourseList();
        let selected = config.subjects[0];
        if (!selected) return toast('Нет активных предметов', 'error');
        let createdId;
        const form = drawer('Создать курс', button('subject', esc(selected.name))+field('name','Название курса'), 'Создать черновик', async data => {
            const title = required(data);
            if (!createdId) {
                const { id } = await api.course('create', { subject_key: selected.key, title });
                createdId = id;
                courses.unshift({ id, title, subject: selected.key, status: 'draft', access_mode: 'owner' });
                sidebar();
                form.elements.name.readOnly = true;
                form.querySelector('[data-cmd="subject"]').disabled = true;
                form.querySelector('[type="submit"]').textContent = 'Открыть созданный курс';
            }
            await open(createdId);
        });
        const b = form.querySelector('[data-cmd="subject"]');
        b.onclick = () => openOptionPicker(b, config.subjects.map(x => ({ value: x.key, label: x.name })), selected.key, key => {
            selected = config.subjects.find(x => x.key === key);
            b.textContent = selected.name;
        });
    }

    function required(data) {
        const title = String(data.get('name') || '').trim();
        if (!title) throw new Error('Введите название');
        return title;
    }

    async function reloadCourseSettings(tree = null) {
        const selected = lesson?.id;
        const moduleId = course.modules.find(m => m.lessons.includes(lesson))?.id;
        const currentStepKey = step()?.key;
        tree ??= await api.course('getTree', { course_id: course.id });
        destroyTiny(tinyState);
        keepWorkTitles(tree);
        course = tree;
        dirty = false;
        lesson = selected ? findCourseLesson(tree.modules, selected, moduleId) : tree.modules.flatMap(m => m.lessons)[0];
        index = Math.max(0, lesson?.steps.findIndex(s => s.key === currentStepKey) ?? 0);
        Object.assign(courses.find(c => c.id === course.id), { title: course.title, status: course.status });
        sidebar();
        render();
    }

    function settings(forLesson, initialTab = 'basic') {
        if (courseReadOnly()) {
            drawer('О курсе', '<h3>' + esc(course.title) + '</h3><p>Автор: ' + esc(course.author_name || '') + '</p><p>Только чтение</p>' +
                '<p>' + esc(courseStatuses.find(o => o.value === course.status)?.label || course.status) + '</p>' +
                (course.thumbnail ? '<div class="mc-cover"><img alt="" src="' + esc(course.thumbnail) + '"></div>' : ''));
            return;
        }
        const item = forLesson ? lesson : course;
        let status = course.status;
        let thumbnailId = Number(course.thumbnail_id || 0);
        let thumbnail = course.thumbnail || '';
        const cover = forLesson ? '' : `<div class="mc-cover"><strong>Обложка курса</strong>
            <img data-cover-preview alt="" ${thumbnail ? `src="${esc(thumbnail)}"` : 'hidden'}>
            <div class="mc-row">${button('pickCover', thumbnailId ? 'Заменить обложку' : 'Выбрать обложку')}
            ${button('clearCover', 'Убрать обложку')}</div></div>`;
        const canAccess = course.can_edit_access;
        const audienceSubjects = (config.audienceSubjects || config.subjects).filter(x => !x.archived || course.audience_subject_keys.includes(x.key));
        const access = forLesson ? '' : `<fieldset class="mc-access" ${canAccess ? '' : 'disabled'}><legend>Доступ к курсу</legend>
            <label><input type="checkbox" name="paced" ${course.self_paced_enabled ? 'checked' : ''}> Самостоятельное прохождение</label>
            <p>После публикации курс доступен ученикам выбранных направлений. Только задания с автоматической проверкой, без контрольных.</p>
            <strong>Направления учеников</strong>${audienceSubjects.map(x => `<label><input type="checkbox" name="audience" value="${esc(x.key)}" ${course.audience_subject_keys.includes(x.key) ? 'checked' : ''}> ${esc(x.name)}${x.archived ? ' (архив)' : ''}</label>`).join('')}
            <p>Без выбранных направлений самостоятельная запись недоступна. Существующие зачисления сохраняются.</p></fieldset>
            ${canAccess ? '' : '<p>Для изменения самостоятельного доступа нужны права назначения курса.</p>'}`;
        const statusField = forLesson ? `<label><input type="checkbox" name="published" ${lesson.published ? 'checked' : ''}> Опубликовать</label>`
            : course.online_source_id ? '<p>Черновик онлайн-программы</p>' : '<strong>Статус курса</strong>' + pickerButtonHtml(courseStatuses.find(o => o.value === status)?.label || status, { ariaLabel: 'Статус курса', attrs: 'data-cmd="courseStatus"' })
                + '<p data-status-hint></p>';
        let tab = initialTab;
        const tabs = [
            ['basic', 'Основное'], ['collaborators', 'Соавторы'],
            ...(!course.online_source_id ? [['access', 'Доступ ученикам'], ['groups', 'Группы']] : []),
        ];
        const basic = field('name','Название',item.title)
            + (forLesson ? '' : `<div class="mc-course-info">Предмет: ${esc(config.subjects.find(x => x.key === course.subject_key)?.name || course.subject_key)}${course.author_name ? ' · Автор: ' + esc(course.author_name) : ''}</div>`)
            + cover + statusField;
        const panels = forLesson ? basic : `<div class="prof-seg mc-settings-tabs" role="tablist">${tabs.map(([key, label]) => `<button type="button" role="tab" data-settings-tab="${key}" aria-selected="${tab === key}" class="${tab === key ? 'on' : ''}">${label}</button>`).join('')}</div>
            <section data-settings-panel="basic">${basic}${button('reloadSettings', 'Обновить настройки с сервера')}</section>
            <section data-settings-panel="collaborators" hidden><div class="mc-access" data-collaborators></div></section>
            <section data-settings-panel="access" hidden>${access}</section>
            <section data-settings-panel="groups" hidden>${assignmentApi ? '<div class="mc-assignment" data-assignment></div>' : '<p>У вас нет права назначения курса группам.</p>'}</section>`;
        function patchFor(data, section) {
            return courseSettingsPatch(course, {
                title: section === 'basic' ? String(data.get('name') || '').trim() : course.title,
                status: section === 'basic' ? status : course.status,
                thumbnailId: section === 'basic' ? thumbnailId : Number(course.thumbnail_id || 0),
                paced: section === 'access' ? data.has('paced') : course.self_paced_enabled,
                audience: section === 'access' ? data.getAll('audience') : course.audience_subject_keys,
            });
        }
        const form = drawer(forLesson ? 'Настройка урока' : 'Настройка курса', panels, 'Сохранить', async data => {
            const title = forLesson || tab === 'basic' ? required(data) : course.title;
            if (forLesson) {
                const publish = data.has('published');
                await api.course('updateLesson', { course_id: course.id, title, lesson_id: lesson.id, published: Number(publish) });
                lesson.published = publish;
                lesson.title = title;
                render();
                return;
            }
            const patch = patchFor(data, tab);
            if (Object.keys(patch).length === 2) return;
            await api.course('save', patch);
            try {
                await reloadCourseSettings();
                settings(false, tab);
                toast('Настройки сохранены');
            }
            catch (err) {
                // Сервер подтвердил запись: не оставляем форму, которую можно отправить повторно.
                course.title = title; course.status = patch.status ?? course.status;
                if (patch.status === 'publish') course.modules.flatMap(m => m.lessons).forEach(l => { l.published = true; });
                course.meta_revision = '';
                Object.assign(courses.find(c => c.id === course.id), { title, status });
                sidebar(); render();
                toast('Настройки сохранены, но не удалось обновить курс. Обновите страницу. ' + err.message, 'error');
            }
        });
        if (forLesson) return;
        form.hasUnsavedSettings = () => Object.keys(patchFor(new FormData(form), 'basic')).length > 2 || Object.keys(patchFor(new FormData(form), 'access')).length > 2;
        const initializedTabs = new Set();
        const syncTabs = () => {
            form.querySelectorAll('[data-settings-tab]').forEach(button => {
                const active = button.dataset.settingsTab === tab;
                button.classList.toggle('on', active);
                button.setAttribute('aria-selected', String(active));
            });
            form.querySelectorAll('[data-settings-panel]').forEach(panel => { panel.hidden = panel.dataset.settingsPanel !== tab; });
            form.querySelector('button[type=submit]').hidden = tab !== 'basic' && (tab !== 'access' || !canAccess);
            if (initializedTabs.has(tab)) return;
            initializedTabs.add(tab);
            if (tab === 'collaborators' && config.course.actions.getCollaborators) {
                mountCollaborators(form.querySelector('[data-collaborators]'), course, api.course);
            }
            if (tab === 'groups') {
                const assignment = form.querySelector('[data-assignment]');
                if (assignment) mountAssignmentPanel(assignment, { course, groups: config.assignmentGroups || [], api: assignmentApi, run });
            }
        };
        form.querySelectorAll('[data-settings-tab]').forEach(button => button.onclick = async () => {
            if (button.dataset.settingsTab === tab) return;
            if (Object.keys(patchFor(new FormData(form), tab)).length > 2) {
                toast('Сохраните изменения этой вкладки перед переходом', 'error');
                return;
            }
            tab = button.dataset.settingsTab;
            syncTabs();
        });
        syncTabs();
        const trigger = form.querySelector('[data-cmd="courseStatus"]');
        const hint = form.querySelector('[data-status-hint]');
        const refreshStatus = () => {
            trigger.querySelector('.kp-txt').textContent = courseStatuses.find(o => o.value === status)?.label || status;
            hint.textContent = status === 'publish' && course.status !== 'publish' ? 'Публикация курса опубликует все его уроки. Пустые шаги нужно заполнить.' : '';
            hint.hidden = !hint.textContent;
        };
        if (trigger) {
            trigger.onclick = () => openOptionPicker(trigger, courseStatuses, status, value => { status = value; refreshStatus(); });
            refreshStatus();
        }
        const refresh = form.querySelector('[data-cmd="reloadSettings"]');
        refresh.onclick = async () => {
            if (await confirmPopover(refresh, 'Обновить настройки? Несохранённые изменения формы будут потеряны.', 'Обновить') && form.isConnected) run(reloadCourseSettings);
        };
        const image = form.querySelector('[data-cover-preview]');
        const pick = form.querySelector('[data-cmd="pickCover"]');
        const clear = form.querySelector('[data-cmd="clearCover"]');
        const refreshCover = () => {
            image.hidden = !thumbnail;
            if (thumbnail) image.src = thumbnail;
            else image.removeAttribute('src');
            pick.textContent = thumbnailId ? 'Заменить обложку' : 'Выбрать обложку';
            clear.hidden = !thumbnailId;
        };
        pick.disabled = !window.wp?.media;
        if (pick.disabled) pick.title = 'Нет доступа к медиатеке';
        pick.onclick = () => {
            if (!window.wp?.media) return;
            const frame = window.wp.media({ title: 'Обложка курса', library: { type: 'image' }, multiple: false });
            frame.on('select', () => {
                if (!form.isConnected) return;
                const attachment = frame.state().get('selection').first()?.toJSON();
                if (!attachment) return;
                thumbnailId = Number(attachment.id);
                thumbnail = attachment.sizes?.medium?.url || attachment.url || '';
                refreshCover();
            });
            frame.open();
        };
        clear.onclick = () => { thumbnailId = 0; thumbnail = ''; refreshCover(); };
        refreshCover();
    }

    function moduleForm(n) {
        const m = course.modules[n];
        const options = [{ value: '', label: 'Без раздела' }, ...(course.sections || []).map(s => ({ value: s.id, label: s.title }))];
        let section = m?.section_id || '';
        const form = drawer(m ? 'Настройка модуля' : 'Добавить модуль', field('name','Название', m?.title)+
            field('description','Описание',m?.description,true)+ '<strong>Раздел</strong>' + pickerButtonHtml(options.find(o => o.value === section)?.label || 'Без раздела', { ariaLabel: 'Раздел курса', attrs: 'data-cmd="moduleSection"' })+
            `<label><input type="checkbox" name="extra" ${m?.supplementary ? 'checked' : ''}> Дополнительные темы</label>`,
        'Сохранить', async data => {
            const next = { id: 'm_'+Date.now(), lessons: [], ...m, title: required(data),
                description: data.get('description'), supplementary: data.has('extra'), section_id: data.has('extra') ? '' : section };
            const modules = course.modules.slice();
            modules[m ? n : modules.length] = next;
            await updateStructure(modules);
            render();
        });
        const trigger = form.querySelector('[data-cmd="moduleSection"]');
        const extra = form.elements.extra;
        trigger.disabled = extra.checked;
        extra.onchange = () => { trigger.disabled = extra.checked; };
        trigger.onclick = () => openOptionPicker(trigger, options, section, key => {
            section = key;
            trigger.querySelector('.kp-txt').textContent = options.find(o => o.value === key).label;
        });
    }

    function sectionForm(n) {
        const sections = course.sections || [];
        const item = sections[n];
        const max = sections.length + Number(!item);
        drawer(item ? 'Настройка раздела' : 'Добавить раздел', field('name', 'Название', item?.title)
            + `<label class="mc-field">Позиция<input name="position" type="number" min="1" max="${max}" value="${item ? n + 1 : max}" required></label>`, 'Сохранить', async data => {
            const next = sections.filter(s => s !== item);
            const position = Math.max(0, Math.min(next.length, Number(data.get('position')) - 1));
            next.splice(position, 0, { id: item?.id || 'section_' + Date.now(), title: required(data) });
            await updateStructure(course.modules, next);
            render();
        });
    }

    function addLesson(module) {
        drawer('Новый урок', field('name','Название урока'), 'Создать', async data => {
            lesson = await api.course('addLesson', { course_id: course.id, module_id: module.id, title: required(data), expected_structure_revision: course.structure_revision });
            course.structure_revision = lesson.structure_revision;
            module.lessons.push(lesson);
            folded.delete(module.id);
            index = 0;
            render();
        });
    }

    function importLessons(module) {
        lessonBank({ api, course, module, subjects: config.subjects, drawer, onImported: async (result, requested) => {
            // Сначала отражаем подтверждённые сервером изменения, чтобы при сбое повторной
            // загрузки не потерять только что импортированные уроки при сохранении дерева.
            module.lessons.push(...result.nodes);
            course.structure_revision = result.structure_revision;
            lesson = result.nodes[0];
            index = 0;
            folded.delete(module.id);
            let refreshError = '';
            try {
                const tree = await api.course('getTree', { course_id: course.id });
                const selected = tree.modules.flatMap(m => m.lessons).find(l => l.id === lesson.id);
                if (!selected) throw new Error('Импортированный урок не найден в дереве');
                keepWorkTitles(tree);
                course = tree;
                lesson = selected;
            } catch (err) {
                refreshError = ' Не удалось обновить дерево: ' + err.message;
            }
            render();
            toast(`Импортировано уроков: ${result.nodes.length} из ${requested}. Работы: ${result.works}, контрольные: ${result.assessments}.${refreshError}`,
                result.nodes.length === requested && !refreshError ? 'success' : 'error');
        } });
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
        materialBank({ api, course, subjects: config.subjects, step: s, kind: forTask ? 'task' : s.type,
            drawer, run, choose: async item => {
                if (picked) await picked(item);
                else if (s.type === 'work') {
                    const copy = await api.copy('clone', { work_id: item.id, target_subject: course.subject_key });
                    await attach({ ...item, id: copy.id, title: item.title + ' (копия)' });
                } else if (s.type === 'assessment') {
                    const copy = await api.copy('cloneAssessment', { assessment_id: item.id });
                    await attach({ ...item, id: copy.id, title: item.title + ' (копия)' });
                } else await attach(item);
            } });
    }

    function picker(anchor) {
        const selectedLesson = lesson;
        const menu = openCtxMenuRaw(stepPicker(), anchor, null, { scroll: true, alignRight: true });
        menu?.querySelector('.mc-pick').addEventListener('click', function pick(e) {
            const b = e.target.closest('[data-cmd="insert"]');
            if (!b || !menu.contains(b)) return;
            const key = b.dataset.value;
            closeCtxMenu();
            if (busy || lesson !== selectedLesson || lessonReadOnly() || lesson.steps.length >= config.maxSteps || !Object.hasOwn(types, key)) return;
            tinyState.flush?.();
            const work = !['text','video','assessment'].includes(key);
            index = lesson.steps.push({ key: 's_'+Date.now(), type: work ? 'work' : key,
                work_type: work ? key : '', title: types[key][0], payload: work || key === 'assessment' ? { ref: 0 } : { title: '' } }) - 1;
            changed();
            render();
        });
    }

    root.addEventListener('input', e => {
        if (!lessonReadOnly() && e.target.name === 'workTitle' && e.target.closest('.mc-editor') && step()) {
            step().draftWorkTitle = e.target.value;
            return;
        }
        if (lessonReadOnly() || !e.target.closest('.mc-editor') || !['content','description','url','title'].includes(e.target.name)) return;
        step().payload[e.target.name] = e.target.value;
        if (e.target.name === 'title') step().title = e.target.value;
        changed();
    });
    root.addEventListener('keydown', e => {
        if (e.key === 'Enter' && e.target.name === 'workTitle' && e.target.closest('.mc-editor')) {
            e.preventDefault();
            query('[data-cmd="createWork"]')?.click();
            return;
        }
        if (e.key === 'Escape' && !busy && !e.defaultPrevented && !document.getElementById('profCtxMenu')?.classList.contains('open')) {
            if (query('.mc-drawer')) {
                const close = query('.mc-drawer [data-cmd=dismiss]');
                if (close) close.click(); else closeDrawer();
            }
            else if (treeOpen) { treeOpen = false; syncTree(); externalHeader?.querySelector('.mc-mobile-tree-toggle')?.focus(); }
        }
    });
    function handleClick(e, action = null) {
        const b = e.target.closest('[data-cmd]');
        if (!b) return;
        if (busy) { e.preventDefault(); return; }
        const cmd = action || b.dataset.cmd;
        const n = action === 'remove' ? index : Number(b.dataset.value);
        if (cmd === 'treeToggle') {
            treeOpen = !treeOpen; syncTree();
            if (treeOpen) query('.mc-mobile-tree-close')?.focus();
            else externalHeader?.querySelector('.mc-mobile-tree-toggle')?.focus();
            return;
        }
        if (cmd === 'courseActions') {
            const selectedCourse = course, selectedLesson = lesson;
            const options = courseActionOptions(course, lesson, mobileTree());
            openOptionPicker(b, options, '', next => {
                if (course === selectedCourse && lesson === selectedLesson && !busy) handleClick(e, next);
            }, { keyboard: true });
            return;
        }
        if (cmd === 'createOnline') {
            if (!checkUnfinishedWork()) return;
            run(async () => {
                await save();
                const source = course;
                const requestKey = globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}`;
                const selection = source.modules.filter(m => m.lessons.length).map(m => `<fieldset class="mc-copy-module"><legend>${esc(m.title)}</legend>${m.lessons.map(l => `<label><input type="checkbox" name="lesson" value="${Number(l.id)}" ${m.supplementary ? '' : 'checked'}> ${esc(l.title)}</label>`).join('')}</fieldset>`).join('');
                drawer('Создать онлайн-версию', field('name', 'Название программы', source.title + ' — онлайн') + selection, 'Создать черновик', async data => {
                    const title = required(data);
                    const ids = data.getAll('lesson').map(Number);
                    if (!ids.length) throw new Error('Выберите уроки');
                    const {id} = await api.course('createOnline', { course_id: source.id, title, lesson_ids: ids, request_key: requestKey });
                    if (!courses.some(c => c.id === id)) courses.unshift({ id, title, subject: source.subject_key, status: 'draft', access_mode: 'owner', online_source_id: source.id });
                    sidebar();
                    await open(id);
                });
            });
            return;
        }
        if (cmd === 'copyLessons') {
            if (!checkUnfinishedWork()) return;
            run(async () => {
                await save();
                mountCopyLessons({ source: course, courses, api: api.course, drawer, subjects: config.subjects, onCreated: item => {
                    courses.unshift(item); sidebar();
                }, onImported: async (target, id) => open(target, id) });
            });
            return;
        }
        if (courseReadOnly() && !['step','lesson','compact','fold','settings','reloadCourse','preview','dismiss','expandDrawer','new','retry'].includes(cmd)) return;
        if (lessonReadOnly() && ['save','picker','remove','stepActions','bank','createWork','lessonSettings'].includes(cmd)) return;
        if (cmd === 'scheduleBack' || cmd === 'scheduleFinish' || cmd === 'schedulePublish') {
            if (!config.scheduledDraft || !checkUnfinishedWork()) return;
            run(async () => {
                await save();
                if (cmd === 'scheduleBack') config.scheduledDraft.close();
                else await config.scheduledDraft.finish(lesson, cmd === 'schedulePublish');
            });
            return;
        }
        if (cmd === 'preview') {
            if (action) { externalHeader?.querySelector('[data-cmd=preview]')?.click(); return; }
            tinyState.flush?.();
            if (!dirty) return;
            e.preventDefault();
            const preview = window.open('about:blank', '_blank');
            if (!preview) { toast('Разрешите открытие новой вкладки для просмотра', 'error'); return; }
            preview.opener = null;
            const url = b.href;
            run(async () => {
                try { await save(); preview.location.href = url; }
                catch (err) { preview.close(); throw err; }
            });
            return;
        }
        if (cmd === 'lessonUp' || cmd === 'lessonDown') {
            const module = course.modules.find(m => m.lessons.includes(lesson));
            if (!module) return;
            const lessons = moveAdjacent(module.lessons, module.lessons.indexOf(lesson), cmd === 'lessonUp' ? -1 : 1);
            if (lessons === module.lessons) return;
            run(async () => { await updateStructure(course.modules.map(m => m === module ? { ...m, lessons } : m)); render(); });
            return;
        }
        if (cmd === 'moveLesson') {
            const source = course.modules.find(m => m.lessons.includes(lesson));
            const current = lesson;
            const options = course.modules.filter(m => m === source || !m.lessons.some(l => l.id === lesson.id));
            openOptionPicker(b, options.map(m => ({ value: m.id, label: m.title })), source.id, moduleId => {
                if (current !== lesson || busy) return;
                const modules = moveCourseLesson(course.modules, lesson, moduleId);
                if (modules === course.modules) return;
                run(async () => {
                    await updateStructure(modules);
                    folded.delete(moduleId);
                    render();
                });
            });
            return;
        }
        if (cmd === 'addStructure' || cmd === 'addLesson') {
            const selectedCourse = course;
            const module = cmd === 'addLesson' ? course.modules[n] : course.modules.find(m => m.lessons.includes(lesson)) || course.modules[0];
            const options = [
                ...(module ? [{ value: 'new', label: 'Создать урок · ' + module.title }, { value: 'import', label: 'Импорт уроков · ' + module.title }] : []),
                ...(cmd === 'addStructure' ? [{ value: 'module', label: 'Добавить модуль' }, { value: 'section', label: 'Добавить раздел' }] : []),
            ];
            openOptionPicker(b, options, '', action => {
                if (busy || course !== selectedCourse) return;
                run(async () => {
                    await save();
                    if (action === 'module') moduleForm(-1);
                    else if (action === 'section') sectionForm(-1);
                    else if (course.modules.includes(module)) {
                        if (action === 'new') addLesson(module);
                        else importLessons(module);
                    }
                });
            }, { keyboard: true });
            return;
        }
        if (cmd === 'moduleActions') {
            const selectedCourse = course;
            const module = course.modules[n];
            if (!module) return;
            openOptionPicker(b, [
                { value: 'edit', label: 'Настроить модуль' },
                ...(moveCourseModule(course.modules, n, -1) !== course.modules ? [{ value: 'up', label: 'Поднять модуль выше' }] : []),
                ...(moveCourseModule(course.modules, n, 1) !== course.modules ? [{ value: 'down', label: 'Опустить модуль ниже' }] : []),
                { value: 'remove', label: 'Убрать модуль из курса' },
            ], '', async action => {
                if (busy || course !== selectedCourse || !course.modules.includes(module)) return;
                if (action === 'edit') run(async () => { await save(); moduleForm(course.modules.indexOf(module)); });
                else if (action === 'up' || action === 'down') {
                    const modules = moveCourseModule(course.modules, course.modules.indexOf(module), action === 'up' ? -1 : 1);
                    if (modules !== course.modules) run(async () => { await updateStructure(modules); render(); });
                }
                else if (await confirmPopover(b, `Убрать модуль «${module.title}»? Уроки останутся в библиотеке.`, 'Убрать', { danger: true })
                    && !busy && course === selectedCourse && course.modules.includes(module)) {
                    run(async () => { await updateStructure(course.modules.filter(m => m !== module)); render(); });
                }
            }, { keyboard: true });
            return;
        }
        if (cmd === 'reloadCourse') {
            confirmPopover(b, 'Обновить курс? Несохранённые изменения будут потеряны.', 'Обновить').then(ok => {
                if (ok && !busy) run(reloadCourseSettings);
            });
            return;
        }
        if (cmd === 'removeSection') {
            const sections = course.sections || [];
            const section = sections[n];
            confirmPopover(b, `Удалить раздел «${section.title}»? Модули и уроки сохранятся.`, 'Убрать', { danger: true }).then(ok => {
                if (!ok || busy || course.sections !== sections) return;
                run(async () => {
                    await updateStructure(course.modules.map(m => m.section_id === section.id ? { ...m, section_id: '' } : m), sections.filter(s => s !== section));
                    render();
                });
            });
            return;
        }
        if (cmd === 'retry') { courses = null; const p = new URLSearchParams(location.search); route(routeId, p.get('view'), p.get('lesson'), p.get('module'), p.get('step')); return; }
        if (cmd === 'picker') { picker(b); return; }
        if (cmd === 'stepActions') {
            const selectedLesson = lesson, selected = step();
            if (!selected) return;
            openOptionPicker(b, [
                ...(index > 0 ? [{ value: 'up', label: 'Переместить шаг влево' }] : []),
                ...(index < lesson.steps.length - 1 ? [{ value: 'down', label: 'Переместить шаг вправо' }] : []),
                { value: 'remove', label: 'Удалить шаг' },
            ], '', action => {
                if (busy || lessonReadOnly() || lesson !== selectedLesson || step() !== selected) return;
                if (action === 'remove') { handleClick(e, 'remove'); return; }
                const next = moveAdjacent(lesson.steps, index, action === 'up' ? -1 : 1);
                if (next === lesson.steps) return;
                tinyState.flush?.();
                lesson.steps = next;
                index = next.indexOf(selected);
                changed();
                render();
                query('[data-cmd="stepActions"]')?.focus({ preventScroll: true });
            }, { keyboard: true });
            return;
        }
        if (cmd === 'dismiss') {
            const form = query('.mc-drawer');
            if (form && (form.hasUnsavedSettings?.() ?? form.hasUnsavedContent?.())) {
                confirmPopover(b, 'Закрыть редактор без сохранения?', 'Закрыть').then(ok => { if (ok && !busy && form.isConnected) closeDrawer(); });
            } else closeDrawer();
            return;
        }
        if (cmd === 'expandDrawer') {
            const wide = query('.mc-drawer')?.classList.toggle('mc-wide');
            const label = wide ? 'Свернуть редактор' : 'Развернуть редактор';
            b.innerHTML = wide ? icoChevronRight(18) : icoChevronLeft(18);
            b.setAttribute('aria-expanded', String(Boolean(wide)));
            b.setAttribute('aria-label', label);
            b.setAttribute('data-tooltip', label);
            return;
        }
        if (cmd === 'step') { if (index !== n) { index = n; render(); query('.mc-chip .mc-selected')?.focus({ preventScroll: true }); } return; }
        if (cmd === 'compact') { compact = !compact; syncCompact(); return; }
        if (cmd === 'fold') {
            const id = course.modules[n].id;
            if (folded.has(id)) folded.delete(id); else folded.add(id);
            b.setAttribute('aria-expanded', String(!folded.has(id)));
            const lessons = b.closest('.mc-module')?.querySelector('.mc-lessons');
            if (lessons) lessons.hidden = folded.has(id);
            return;
        }
        if (cmd === 'removeLesson' || cmd === 'removeModule') {
            const oldCourse = course;
            const oldLesson = lesson;
            const module = cmd === 'removeModule' ? course.modules[n] : course.modules.find(m => m.lessons.includes(lesson));
            const message = cmd === 'removeModule'
                ? `Убрать модуль «${module.title}»? Уроки останутся в библиотеке.`
                : `Убрать урок «${lesson.title}» из курса? Он останется в библиотеке.`;
            confirmPopover(b, message, 'Убрать', { danger: true }).then(ok => {
                if (!ok || busy || course !== oldCourse || lesson !== oldLesson) return;
                run(async () => {
                    const modules = cmd === 'removeModule'
                        ? course.modules.filter(m => m !== module)
                        : course.modules.map(m => m === module ? { ...m, lessons: m.lessons.filter(l => l !== oldLesson) } : m);
                    await updateStructure(modules);
                    render();
                });
            });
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
        if (!['save','new','settings','lessonSettings','addModule','editModule','addSection','editSection','lesson','bank','createWork'].includes(cmd)) return;
        if (cmd === 'new' && !checkUnfinishedWork()) return;
        run(async () => {
            await save();
            if (cmd === 'new') createForm();
            if (cmd === 'save') toast('Сохранено');
            if (cmd === 'settings' || cmd === 'lessonSettings') settings(cmd === 'lessonSettings');
            if (cmd === 'addModule' || cmd === 'editModule') moduleForm(cmd === 'editModule' ? n : -1);
            if (cmd === 'addSection' || cmd === 'editSection') sectionForm(cmd === 'editSection' ? n : -1);
            if (cmd === 'lesson') {
                const module = course.modules[Number(b.closest('.mc-module')?.dataset.index)];
                lesson = module?.lessons.find(l => l.id === n) || course.modules.flatMap(m => m.lessons).find(l => l.id === n);
                setCourseUrl(course.id);
                index = 0;
                if (mobileTree()) treeOpen = false;
                render();
            }
            if (cmd === 'bank') bank();
            if (cmd === 'createWork') {
                const title = query('[name="workTitle"]').value.trim();
                if (!title) throw new Error('Введите название работы');
                await attach(await api.work('create', { ...subject(), title, work_type: step().work_type }));
            }
        });
    }
    root.addEventListener('click', handleClick);
    const beforeUnload = e => {
        tinyState.flush?.();
        if (dirty || busy || unfinishedWork() || query('.mc-drawer button[type="submit"]')) {
            e.preventDefault();
            e.returnValue = '';
        }
    };
    window.addEventListener('beforeunload', beforeUnload);
    async function canLeave() {
        if (busy) {
            toast('Дождитесь завершения операции', 'error');
            return false;
        }
        if (query('.mc-drawer button[type="submit"]')) {
            toast('Сохраните или закройте открытый редактор', 'error');
            return false;
        }
        if (!checkUnfinishedWork()) return false;
        await run(save);
        if (dirty) return false;
        closeDrawer();
        workRead?.abort();
        leaveLibrary();
        return true;
    }

    function openScheduled(data) {
        course = data.course;
        lesson = course.modules[0].lessons[0];
        index = 0;
        render();
    }
    function dispose() {
        workRead?.abort();
        root.removeEventListener('click', handleClick);
        window.removeEventListener('beforeunload', beforeUnload);
        mobileMedia.removeEventListener?.('change', syncTree);
        clearHeader();
        destroyTiny(tinyState);
        closeDrawer();
        leaveLibrary();
    }
    return { route, canLeave, openScheduled, dispose };
}

