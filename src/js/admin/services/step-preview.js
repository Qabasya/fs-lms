import { escapeHtml as esc } from '../../common/utils.js';
import { ajax, acts } from './step-ajax.js';
import { buildRefTaskBody } from '../../common/task-preview.js';

/**
 * step-preview.js — превью ссылочного контента шага (задача / работа / экзамен):
 * условие, варианты ответа, решение, подсказка. Вынесено из step-editor.js
 * без изменения поведения; потребитель — редактор ссылочного шага.
 */

/**
 * Ссылка «Предпросмотр» контрольной рядом с «Редактировать»/«Заменить» (T-preview-6):
 * тот же гейт, что открывает станцию вхолостую автору/методисту/куратору занятия
 * (AssessmentAccessPolicy::canPreview()) — просто прямой путь к ней из конструктора
 * работы и из КТП (шаг «assessment» степ-редактора использует ту же карточку).
 * У «работы» своего предпросмотра нет — data.preview_url тогда пуст, кнопка не рисуется.
 */
function renderPreviewLink( linkSlot, previewUrl ) {
	if ( ! linkSlot || ! previewUrl ) { return; }
	linkSlot.innerHTML = '<a class="button" href="' + esc( previewUrl ) + '" target="_blank" rel="noopener">Предпросмотр ↗</a>';
}

export function loadRefPreview( container, refId, type, linkSlot ) {
	container.innerHTML = '<div class="fs-cb-tp-loading">Загрузка задач…</div>';
	ajax( acts().getRefPreview, { ref_id: refId, ref_type: type } )
		.then( ( data ) => {
			renderPreviewLink( linkSlot, data.preview_url );

			if ( ! data.tasks || ! data.tasks.length ) {
				container.innerHTML = '<div class="fs-cb-tp-loading">Задачи не добавлены</div>';
				return;
			}
			let html = '<div class="fs-modal-accordion">';
			data.tasks.forEach( ( task, i ) => {
				html +=
					'<div class="fs-modal-accordion__item">' +
					'<button type="button" class="fs-modal-accordion__header" aria-expanded="false">' +
					'<h3>' + ( i + 1 ) + '. ' + esc( task.title ) + '</h3>' +
					'<span class="dashicons dashicons-arrow-down-alt2"></span>' +
					'</button>' +
					'<div class="fs-modal-accordion__body" hidden>' + buildRefTaskBody( task ) + '</div>' +
					'</div>';
			} );
			html += '</div>';
			container.innerHTML = html;
			container.querySelectorAll( '.fs-modal-accordion__header' ).forEach( ( btn ) => {
				btn.addEventListener( 'click', () => {
					const expanded = btn.getAttribute( 'aria-expanded' ) === 'true';
					btn.setAttribute( 'aria-expanded', String( ! expanded ) );
					btn.nextElementSibling.hidden = expanded;
				} );
			} );
		} )
		.catch( () => {
			container.innerHTML = '<div class="fs-cb-tp-loading">Ошибка загрузки</div>';
		} );
}
