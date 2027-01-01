import { esc } from '../utils.js';
import { pickerButtonHtml, openOptionPicker } from '../picker.js';
import { courseStructure } from '../../common/course-structure.js';
import { field } from './view.js';

export function mountCopyLessons({ source, courses, api, drawer, subjects, onCreated, onImported }) {
    const targets = courses.filter(c => c.access_mode === 'owner' && c.id !== source.id);
    let target = null, moduleId = '', createSubject = subjects.find(x => x.key === source.subject_key) || subjects[0];
    let confirmed = '', loading = false, serial = 0;
    const selection = source.modules.map(m => '<fieldset class="mc-copy-module"><legend>' + esc(m.title) + '</legend>'
        + m.lessons.map(l => '<label><input type="checkbox" name="lesson" value="' + Number(l.id) + '"> ' + esc(l.title) + '</label>').join('') + '</fieldset>').join('');
    const form = drawer('Скопировать уроки в мой курс', selection +
        '<strong>Куда копировать</strong>' +
        pickerButtonHtml(targets.length ? 'Выберите курс' : 'Создать черновик курса', { ariaLabel: 'Курс назначения', attrs: 'data-copy-target' }) +
        '<div data-copy-new-course ' + (targets.length ? 'hidden' : '') + '>' + field('courseTitle', 'Название нового курса') +
        pickerButtonHtml(createSubject?.name || 'Предмет', { ariaLabel: 'Предмет нового курса', attrs: 'data-copy-subject' }) + '</div>' +
        '<div data-copy-module hidden></div>' + '<div data-copy-warning role="alert"></div>',
        'Скопировать', async data => {
            const ids = [...new Set(data.getAll('lesson').map(Number))];
            if (!ids.length || loading) return false;
            if (!target && !creating) throw new Error('Выберите курс назначения');
            if (!target) {
                const title = String(data.get('courseTitle') || '').trim();
                if (!title || !createSubject) throw new Error('Укажите название и предмет нового курса');
                const result = await api('create', { title, subject_key: createSubject.key });
                onCreated({ id: result.id, title, subject: createSubject.key, status: 'draft', access_mode: 'owner' });
                // Remember an already created course even if the following request fails.
                target = { id: result.id, title, access_mode: 'owner', modules: [] };
                creating = false;
                await loadTarget(target.id);
            }
            if (!target.structure_revision) await loadTarget(target.id);
            if (target.access_mode !== 'owner') throw new Error('Для копирования выберите собственный курс');
            if (!moduleId) {
                if (target.modules.length) throw new Error('Выберите модуль');
                const title = form.querySelector('[name="moduleTitle"]')?.value.trim();
                if (!title) throw new Error('Укажите название модуля');
                const module = { id: 'm_' + Date.now(), title, description: '', lessons: [], supplementary: false, section_id: '' };
                const result = await api('structure', { course_id: target.id, modules: courseStructure([module]), sections_json: JSON.stringify(target.sections || []), expected_structure_revision: target.structure_revision });
                target.structure_revision = result.structure_revision;
                target.modules = [module];
                moduleId = module.id;
                renderModule();
            }
            const signature = target.id + '/' + moduleId + '/' + ids.join(',');
            const result = await api('importLessons', {
                course_id: target.id, module_id: moduleId, lesson_ids: ids,
                force: Number(confirmed === signature), expected_structure_revision: target.structure_revision,
            });
            if (result.status === 'duplicates') {
                confirmed = signature;
                warning.textContent = 'Уже импортировались: ' + result.duplicates.map(d => d.title).join(', ') + '. Повторное нажатие создаст новые копии.';
                submit.textContent = 'Скопировать повторно (' + ids.length + ')';
                return false;
            }
            if (result.status !== 'imported' || !result.nodes?.length) throw new Error('Не удалось скопировать выбранные уроки');
            await onImported(target.id, result.nodes[0].id);
        });

    const targetButton = form.querySelector('[data-copy-target]');
    const createPanel = form.querySelector('[data-copy-new-course]');
    const subjectButton = form.querySelector('[data-copy-subject]');
    const modulePanel = form.querySelector('[data-copy-module]');
    const warning = form.querySelector('[data-copy-warning]');
    const submit = form.querySelector('button[type="submit"]');
    let creating = !targets.length;

    function sync(clearWarning = true) {
        const count = new Set([...form.querySelectorAll('input[name="lesson"]:checked')].map(input => input.value)).size;
        submit.disabled = loading || !count || (!creating && !target);
        submit.textContent = 'Скопировать (' + count + ')';
        confirmed = '';
        if (clearWarning) warning.textContent = '';
    }

    function renderModule() {
        modulePanel.hidden = !target;
        if (!target) return;
        if (!target.modules.length) {
            modulePanel.innerHTML = field('moduleTitle', 'Название модуля', 'Импортированные уроки');
            return;
        }
        const options = target.modules.map(m => ({ value: m.id, label: m.title }));
        modulePanel.innerHTML = pickerButtonHtml(options.find(o => o.value === moduleId)?.label || 'Выберите модуль', { ariaLabel: 'Модуль назначения', attrs: 'data-copy-module-picker' });
        const trigger = modulePanel.querySelector('[data-copy-module-picker]');
        trigger.onclick = () => openOptionPicker(trigger, options, moduleId, value => {
            moduleId = value; renderModule(); sync();
        }, { keyboard: true });
    }

    async function loadTarget(id) {
        const current = ++serial;
        loading = true;
        sync();
        try {
            const tree = await api('getTree', { course_id: id });
            if (!form.isConnected || current !== serial) return;
            if (tree.access_mode !== 'owner') throw new Error('Выбранный курс недоступен для копирования');
            target = tree;
            moduleId = tree.modules[0]?.id || '';
            targetButton.querySelector('.kp-txt').textContent = tree.title;
            createPanel.hidden = true;
            renderModule();
        } catch (error) {
            if (form.isConnected && current === serial) warning.textContent = error.message;
            throw error;
        } finally {
            if (form.isConnected && current === serial) { loading = false; sync(false); }
        }
    }

    targetButton.onclick = () => openOptionPicker(targetButton, [...targets.map(c => ({ value: String(c.id), label: c.title })), { value: 'new', label: '+ Создать черновик курса' }],
        creating ? 'new' : String(target?.id || ''), async choice => {
            serial++;
            target = null; moduleId = ''; loading = false;
            creating = choice === 'new';
            createPanel.hidden = !creating;
            renderModule(); sync();
            if (creating) targetButton.querySelector('.kp-txt').textContent = 'Создать черновик курса';
            else {
                targetButton.querySelector('.kp-txt').textContent = targets.find(c => String(c.id) === choice)?.title || 'Курс';
                try { await loadTarget(Number(choice)); } catch (error) { warning.textContent = error.message; }
            }
        }, { keyboard: true });
    subjectButton.onclick = () => openOptionPicker(subjectButton, subjects.map(x => ({ value: x.key, label: x.name })), createSubject?.key || '', key => {
        createSubject = subjects.find(s => s.key === key);
        subjectButton.querySelector('.kp-txt').textContent = createSubject.name;
    }, { keyboard: true });
    form.onchange = event => {
        if (event.target.name !== 'lesson') return;
        // A shared lesson in several modules is copied once, regardless of its placements.
        form.querySelectorAll('input[name="lesson"]').forEach(input => {
            if (input.value === event.target.value) input.checked = event.target.checked;
        });
        sync();
    };
    form.addEventListener('mc:close', () => { serial++; });
    sync();
}
