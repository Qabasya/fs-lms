/**
 * @fileoverview Дублирование записи банка контента — из строки таблицы и из редактора задания.
 *
 * @module admin/services/content-clone
 * @description Кнопку «Дублировать» ставит BankRowActionsController (строка таблицы —
 * addCloneRowAction(), блок «Опубликовать» в редакторе задания — renderCloneTaskButton());
 * здесь — вызов соответствующего AJAX-хука (`clone_lesson`/`clone_work`/
 * `clone_assessment`/`clone_course`/`clone_task`) и переход к редактированию копии.
 *
 * Для курса спрашиваем режим: `shallow` — копия структуры со ссылками на те же
 * уроки, `deep` — с копиями уроков (так же, как понимает CloneCallbacks).
 *
 * @requires jQuery
 */

import '../_types.js';
import { showNotice, toggleButton } from '../modules/utils.js';
import { ConfirmModal } from '../modals/confirm-modal.js';

const $ = window.jQuery || jQuery;

/** Хук клонирования и имя параметра ID по типу записи. */
const CLONE_MAP = {
    lesson:     { action: 'cloneLesson',     param: 'lesson_id' },
    work:       { action: 'cloneWork',       param: 'work_id' },
    assessment: { action: 'cloneAssessment', param: 'assessment_id' },
    course:     { action: 'cloneCourse',     param: 'course_id' },
    task:       { action: 'cloneTask',       param: 'task_id' },
};

export const ContentClone = {

    _initialized: false,

    init() {
        if ( this._initialized ) { return; }
        this._initialized = true;

        $( document ).on( 'click', '.js-fs-clone', ( e ) => {
            e.preventDefault();
            this.handle( $( e.currentTarget ) );
        } );
    },

    /**
     * Обрабатывает клик по «Дублировать».
     *
     * @param {jQuery} $link Ссылка-действие строки.
     * @return {void}
     */
    handle( $link ) {
        const type = $link.data( 'clone-type' );
        const id   = parseInt( $link.data( 'clone-id' ), 10 );
        const cfg  = CLONE_MAP[ type ];

        if ( ! cfg || ! id ) { return; }

        // Для курса режим влияет на объём копирования — спрашиваем явно.
        // confirm() резолвится на «С уроками»; реджект с причиной 'cancel' — кнопка
        // «Только структуру». Крестик, фон и Esc ('close' / 'esc') — отказ от дублирования.
        if ( 'course' === type ) {
            ConfirmModal.confirm( {
                title:       'Дублировать курс',
                message:     '«С уроками» создаст независимые копии уроков, работ и заданий. «Только структуру» оставит ссылки на те же уроки (только для автора собственных материалов).',
                confirmText: 'С уроками',
                cancelText:  'Только структуру',
                isDanger:    false,
            } ).then(
                () => this.request( $link, cfg, id, 'deep' ),
                ( reason ) => {
                    if ( 'cancel' === reason ) { this.request( $link, cfg, id, 'shallow' ); }
                }
            );

            return;
        }

        this.request( $link, cfg, id );
    },

    /**
     * Отправляет запрос клонирования и открывает копию.
     *
     * @param {jQuery} $link Ссылка-действие (блокируется на время запроса).
     * @param {Object} cfg   Конфигурация хука: { action, param }.
     * @param {number} id    ID исходной записи.
     * @param {string} [mode] Режим клонирования курса.
     * @return {void}
     */
    request( $link, cfg, id, mode ) {
        const data = {
            action:     fs_lms_vars.ajax_actions[ cfg.action ],
            security:   fs_lms_vars.nonces.subject,
            [ cfg.param ]: id,
        };

        if ( mode ) { data.mode = mode; }

        toggleButton( $link, true, 'Дублирование…' );

        $.post( fs_lms_vars.ajaxurl, data )
            .done( ( res ) => {
                if ( ! res || ! res.success ) {
                    // data — строка от error() либо объект { message, … } (отказ по nonce, fail()).
                    showNotice( res?.data?.message || ( 'string' === typeof res?.data && res.data ) || 'Не удалось дублировать запись.', 'error' );
                    return;
                }

                // Копия создаётся черновиком — сразу открываем её на редактирование.
                window.location.href = `post.php?post=${ res.data.id }&action=edit`;
            } )
            .fail( ( xhr ) => showNotice( this.failMessage( xhr ), 'error' ) )
            .always( () => toggleButton( $link, false, 'Дублировать' ) );
    },

    /**
     * Текст для отказа запроса. «Ошибка сети» — только когда сеть и правда недоступна:
     * отказ по правам (403) и сбой сервера (5xx) называем своими именами.
     *
     * @param {jqXHR} xhr Ответ.
     * @return {string}
     */
    failMessage( xhr ) {
        const data = xhr?.responseJSON?.data;
        const text = data?.message || ( 'string' === typeof data && data );

        if ( text ) { return text; }
        if ( ! xhr?.status ) { return 'Нет связи с сервером — проверьте соединение и повторите.'; }

        return `Сервер не смог выполнить дублирование (код ${ xhr.status }). Запись об ошибке — в журнале «Ошибки».`;
    },
};
