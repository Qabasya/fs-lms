import { bindTabIndent } from '../../common/utils.js';
import { openOptionPicker, pickerButtonHtml } from '../picker.js';
import { button, field } from './view.js';

import { LECTURE_CODE_LANGUAGES as languages } from '../../admin/services/step-editors/lecture-blocks.js';
const sizes = { thumbnail: 'Миниатюра', medium: 'Средний', large: 'Большой', full: 'Оригинал' };

export function lectureDialogs(drawer) {
    return {
        openCode(initial = {}) {
            return new Promise(resolve => {
                let lang = languages.includes(initial.lang) ? initial.lang : languages[0];
                const form = drawer('Блок кода', '<strong>Язык</strong>' +
                    pickerButtonHtml(lang, { ariaLabel: 'Язык', attrs: 'data-lang-picker' }) +
                    field('code', 'Код', initial.code, true), initial.editing ? 'Сохранить' : 'Вставить', data => {
                    const code = String(data.get('code')).trimEnd();
                    if (!code) throw new Error('Введите код.');
                    resolve({ code, lang });
                });
                bindTabIndent(form.elements.code);
                const trigger = form.querySelector('[data-lang-picker]');
                trigger.onclick = () => openOptionPicker(trigger, languages.map(value => ({ value, label: value })), lang, value => {
                    lang = value;
                    trigger.querySelector('.kp-txt').textContent = value;
                });
                form.addEventListener('mc:close', () => resolve(null));
            });
        },
        openImage(initial = {}) {
            return new Promise(resolve => {
                let attachment = initial.attachment;
                let size = initial.size || 'large';
                const form = drawer('Изображение', '<img data-image-preview class="mc-lecture-image" alt="" hidden>' +
                    button('lectureMedia', 'Выбрать изображение') + '<strong>Размер</strong>' +
                    pickerButtonHtml('Оригинал', { ariaLabel: 'Размер', attrs: 'data-size-picker' }) +
                    '<label class="mc-field">Ширина, px (0 — автоматически)<input type="number" min="0" name="width" value="' +
                    (Number(initial.width) || 0) + '"></label>' + field('caption', 'Подпись', initial.caption),
                    initial.editing ? 'Сохранить' : 'Вставить', data => {
                        if (!attachment) throw new Error('Выберите изображение.');
                        resolve({ attachment, size, width: Math.max(0, Number(data.get('width')) || 0), caption: String(data.get('caption')).trim() });
                    });
                const trigger = form.querySelector('[data-size-picker]');
                const preview = form.querySelector('[data-image-preview]');
                const pick = form.querySelector('[data-cmd="lectureMedia"]');
                let options = [];
                const refresh = () => {
                    const variants = attachment ? { full: attachment, ...attachment.sizes } : {};
                    options = Object.entries(variants).map(([value, s]) => ({
                        value, label: (sizes[value] || value) + ' (' + s.width + '×' + s.height + ')',
                    }));
                    if (!variants[size]) size = variants.large ? 'large' : 'full';
                    trigger.disabled = !attachment;
                    trigger.querySelector('.kp-txt').textContent = options.find(o => o.value === size)?.label || 'Оригинал';
                    preview.hidden = !attachment;
                    if (attachment) preview.src = variants[size]?.url || attachment.url;
                    pick.textContent = attachment ? 'Заменить изображение' : 'Выбрать изображение';
                    form.querySelector('[type="submit"]').disabled = !attachment;
                };
                trigger.onclick = () => openOptionPicker(trigger, options, size, value => { size = value; refresh(); });
                pick.disabled = !window.wp?.media;
                if (pick.disabled) pick.title = 'Медиатека недоступна';
                pick.onclick = () => {
                    const frame = window.wp.media({ title: 'Выберите изображение', library: { type: 'image' }, multiple: false, button: { text: 'Выбрать' } });
                    frame.on('select', () => {
                        if (!form.isConnected) return;
                        attachment = frame.state().get('selection').first()?.toJSON() || attachment;
                        refresh();
                    });
                    frame.open();
                };
                refresh();
                form.addEventListener('mc:close', () => resolve(null));
            });
        },
    };
}
