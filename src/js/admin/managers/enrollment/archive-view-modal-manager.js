/**
 * @module ArchiveViewModalManager
 * @description Менеджер для управления процессом восстановления заявок из архива.
 *              Отвечает за:
 *              - Инициализацию модальных окон просмотра и восстановления
 *              - Обработку клика по кнопке восстановления с учетом наличия родительской заявки
 *              - Выполнение AJAX-запроса на восстановление
 *              - Копирование ссылки на присоединение в буфер обмена (при наличии)
 *              - Отображение уведомлений об успехе/ошибке и перезагрузку страницы
 *
 * @requires jQuery
 * @requires ArchiveViewModal - UI-компонент модального окна просмотра архива
 * @requires RestoreArchiveModal - UI-компонент модального окна выбора способа восстановления
 * @requires toggleButton, showNotice - утилиты для управления состоянием кнопок и показа уведомлений
 */

import { userDirectoryRoot, refreshUserDirectory } from '../../modules/user-directory-scope.js';
import { ArchiveViewModal } from '../../modals/enrollment/archive-view-modal.js';
import { RestoreArchiveModal } from '../../modals/enrollment/restore-archive-modal.js';
import { toggleButton, showNotice } from '../../modules/utils.js';
import { copyToClipboard } from '../../../common/utils.js';

const $ = jQuery;

export const ArchiveViewModalManager = {

    /**
     * Инициализация менеджера.
     * Точка входа, вызывается при загрузке страницы.
     */
    init() {
        // Инициализируем оба модальных окна, так как они могут взаимодействовать друг с другом
        ArchiveViewModal.init();
        RestoreArchiveModal.init();

        this._bindEvents();
    },

    /**
     * Привязка обработчиков событий.
     */
    _bindEvents() {
        // Неймспейсинг событий: 'click.arc-restore'
        // Добавление суффикса '.arc-restore' позволяет в будущем точечно удалить 
        // именно этот обработчик через $( userDirectoryRoot() ).off('click.arc-restore'),
        // не затрагивая другие обработчики клика, которые могут быть навешаны на document.
        $( userDirectoryRoot() ).on( 'click.arc-restore', '.js-restore-from-archive', ( e ) => {
            e.preventDefault();

            const $btn      = $( e.currentTarget );
            const archiveId = $btn.data( 'archive-id' );

            // Оператор ?? (nullish coalescing) подставляет '0', если data-атрибут равен null или undefined.
            // Это предотвращает ошибки парсинга, если атрибут забыли добавить в HTML.
            const hasParent = parseInt( $btn.data( 'has-parent' ) ?? '0', 10 ) === 1;

            // Ранний выход, если ID отсутствует (защита от некорректных данных)
            if ( ! archiveId ) { return; }

            // RestoreArchiveModal.choose возвращает Promise.
            // Если пользователь подтверждает действие, разрешаем Promise объектом { withParent: boolean }.
            // Если отменяет, отклоняем (reject) со строкой 'cancel'.
            const element = e.currentTarget;
            const anchor = element.closest('.fs-user-panel')
                ? element.closest('.fs-row-menu')?.previousElementSibling || element : null;
            RestoreArchiveModal.choose(hasParent, anchor
                ? { anchor, execute: withParent => this._doRestore(archiveId, withParent, null, true) }
                : {})
                .then(({ withParent }) => anchor ? undefined : this._doRestore(archiveId, withParent, $btn))
                .catch( ( err ) => {
                    // Игнорируем штатную отмену действия пользователем.
                    // Любые другие ошибки (например, сбои в самой модалке) показываем как уведомление.
                    if ( err !== 'cancel' ) {
                        showNotice( String( err ), 'error', $( '.fs-lms-archive' ) );
                    }
                } );
        } );
    },

    /**
     * Массовое восстановление нескольких архивных записей одним решением.
     * Модалка выбора режима показывается один раз; выбранный режим (с родителем/без)
     * применяется одинаково ко всем переданным записям.
     *
     * @param {Array<number>} ids - ID архивных записей.
     * @param {boolean} allHaveParent - true, если у ВСЕХ выбранных записей есть родитель
     *                                  (иначе опция "с родителем" в модалке отключается).
     */
    bulkRestore( ids, allHaveParent ) {
        if ( ! ids || ! ids.length ) { return; }

        RestoreArchiveModal.choose( allHaveParent )
            .then( ( { withParent } ) => this._doBulkRestore( ids, withParent ) )
            .catch( ( err ) => {
                if ( err !== 'cancel' ) {
                    showNotice( String( err ), 'error', $( '.fs-lms-archive' ) );
                }
            } );
    },

    /**
     * Выполнение AJAX-запроса на массовое восстановление из архива.
     *
     * @param {Array<number>} ids - ID архивных записей.
     * @param {boolean} withParent - Общий для всех записей флаг восстановления с родителем.
     */
    _doBulkRestore( ids, withParent ) {
        const vars = window.fs_lms_applications_vars ?? {};

        $.ajax( {
            url:    fs_lms_vars.ajaxurl,
            method: 'POST',
            data:   {
                action:      fs_lms_vars.ajax_actions.bulkRestoreFromArchive,
                ids:         ids,
                with_parent: withParent ? 1 : 0,
                security:    vars.nonces?.restoreFromArchive ?? '',
            },
            success: ( res ) => {
                if ( ! res.success ) {
                    showNotice( res.data || 'Ошибка восстановления.', 'error', $( '.fs-lms-archive' ) );
                    return;
                }

                const created = res.data?.created ?? [];
                const errors  = res.data?.errors  ?? [];

                let msg = `Заявок создано: ${ created.length }.`;
                if ( errors.length ) {
                    msg += ` Не удалось восстановить: ${ errors.length }.`;
                }

                showNotice( msg, errors.length ? 'error' : 'success', $( '.fs-lms-archive' ), { autoDismiss: true, autoDismissDelay: 2000 } );

                refreshUserDirectory( 2000 );
            },
            error: () => {
                showNotice( 'Сетевая ошибка.', 'error', $( '.fs-lms-archive' ) );
            },
        } );
    },

    /**
     * Выполнение AJAX-запроса на восстановление заявки из архива.
     *
     * @param {string|number} archiveId - ID записи в архиве.
     * @param {boolean} withParent - Флаг, указывающий, нужно ли восстанавливать вместе с родительской заявкой.
     * @param {jQuery|null} [$triggerBtn=null] - jQuery-объект кнопки, на которую нажали (для блокировки во время запроса).
     */
    async _doRestore(archiveId, withParent, $triggerBtn = null, inline = false) {
        if ($triggerBtn) toggleButton($triggerBtn, true, '...');
        let result;
        try {
            result = await $.post(fs_lms_vars.ajaxurl, {
                action: fs_lms_vars.ajax_actions.restoreFromArchive,
                archive_id: archiveId,
                with_parent: withParent ? 1 : 0,
                security: window.fs_lms_applications_vars?.nonces?.restoreFromArchive ?? '',
            });
            if (!result.success) throw new Error(result.data?.message || result.data || 'Ошибка восстановления.');
        } catch (error) {
            const message = error.message || 'Сетевая ошибка.';
            if (inline) throw new Error(message);
            showNotice(message, 'error', $('.fs-lms-archive'));
            return;
        } finally {
            if ($triggerBtn) toggleButton($triggerBtn, false);
        }
        let message = `Заявка #${result.data?.id ?? ''} создана.`;
        if (result.data?.parent_name) message += ` Родитель: ${result.data.parent_name}.`;
        if (result.data?.join_url) {
            const copied = await copyToClipboard(result.data.join_url).catch(() => false);
            message += copied ? ' Ссылка скопирована.' : ` Ссылка: ${result.data.join_url}`;
        }
        showNotice(message, 'success', $('.fs-lms-archive'), { autoDismiss: true, autoDismissDelay: 2000 });
        refreshUserDirectory(2000);
    },
};
