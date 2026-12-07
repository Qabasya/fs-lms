import { TrialAccessModal } from '../../../modals/enrollment/applications/trial-access-modal.js';
import { ConfirmModal } from '../../../modals/confirm-modal.js';
import { showNotice } from '../../../modules/utils.js';

const $ = jQuery;

const appVars = window.fs_lms_applications_vars;

export const TrialAccessModalManager = {

    init() {
        TrialAccessModal.init();
        if ( ! TrialAccessModal._initialized || ! appVars ) return;

        ConfirmModal.init();
        this._bindEvents();
    },

    _bindEvents() {
        $( document ).on( 'click', '.js-manage-trial', ( e ) => {
            const { id, student, subject, active, guest, promo } = e.currentTarget.dataset;
            TrialAccessModal.open( id, student, subject, active === '1', guest, Boolean( guest || promo ) );
        } );

        TrialAccessModal.$modal.on( 'click', '.js-revoke-trial', ( e ) => {
            const id = $( e.currentTarget ).data( 'id' );
            const promo = e.currentTarget.dataset.promo === '1';
            TrialAccessModal.close( () => this._confirmRevoke( id, promo ) );
        } );

        TrialAccessModal.$modal.on( 'click', '.js-extend-trial', ( e ) => {
            this._extend( e.currentTarget );
        } );

        TrialAccessModal.onFilterChange( ( filters ) => this._loadGroups( filters ) );
        TrialAccessModal.onSubmit( ( data ) => this._grant( data ) );
    },

    /**
     * Группы по периоду и предмету — тот же справочник, что у формы зачисления.
     * @private
     * @param {{period_id: string, subject_id: string}} filters
     */
    _loadGroups( filters ) {
        this._groupsRequest?.abort();
        if ( ! filters.period_id || ! filters.subject_id ) {
            TrialAccessModal.populateGroups( [] );
            return;
        }

        this._groupsRequest = $.post( fs_lms_vars.ajaxurl, {
            action:     fs_lms_vars.ajax_actions.getStudentGroups,
            security:   appVars.nonces.manager,
            period_id:  filters.period_id,
            subject_id: filters.subject_id,
        } ).done( ( res ) => {
            TrialAccessModal.populateGroups( res.success ? res.data : [] );
        } );
    },

    /**
     * @private
     * @param {{application_id: string, group_id: string}} data
     */
    _grant( data ) {
        TrialAccessModal.setBusy( true );

        $.post( fs_lms_vars.ajaxurl, {
            action:         data.guest_id ? fs_lms_vars.ajax_actions.grantExamGuestTrial : fs_lms_vars.ajax_actions.grantTrialAccess,
            security:       appVars.nonces.enroll,
            ...data,
        } )
            .done( ( res ) => {
                if ( res.success ) {
                    location.reload();
                    return;
                }
                TrialAccessModal.showError( res.data?.message || res.data || 'Не удалось выдать доступ.' );
                TrialAccessModal.setBusy( false );
            } )
            .fail( () => {
                TrialAccessModal.showError( 'Ошибка соединения.' );
                TrialAccessModal.setBusy( false );
            } );
    },

    /**
     * Продление без подтверждения: действие обратимо снятием и безопасно повторять — сроки складываются.
     * @private
     * @param {HTMLElement} btn - Кнопка «Продлить доступ»
     */
    _extend( btn ) {
        btn.disabled = true;

        $.post( fs_lms_vars.ajaxurl, {
            action:         fs_lms_vars.ajax_actions.extendTrialAccess,
            security:       appVars.nonces.enroll,
            application_id: $( btn ).data( 'id' ),
        } )
            .done( ( res ) => {
                if ( res.success ) {
                    location.reload();
                    return;
                }
                btn.disabled = false;
                TrialAccessModal.showError( res.data?.message || res.data || 'Не удалось продлить доступ.' );
            } )
            .fail( () => {
                btn.disabled = false;
                TrialAccessModal.showError( 'Ошибка соединения с сервером.' );
            } );
    },

    /**
     * @private
     * @param {string|number} id ID заявки
     */
    _confirmRevoke( id, promo ) {
        ConfirmModal.confirm( {
            title:       'Снять временный доступ',
            message:     promo ? 'Промоаккаунт и заявка будут удалены. Результат пробного экзамена сохранится. Продолжить?' : 'Ученик потеряет доступ к группе. Учётка, заведённая для доступа, будет удалена вместе с его работами за это время. Продолжить?',
            confirmText: 'Снять доступ',
            cancelText:  'Отмена',
            size:        'sm',
            isDanger:    true,
        } )
            .then( () => this._revoke( id ) )
            .catch( () => {} );
    },

    /**
     * @private
     * @param {string|number} id ID заявки
     */
    _revoke( id ) {
        $.post( fs_lms_vars.ajaxurl, {
            action:         fs_lms_vars.ajax_actions.revokeTrialAccess,
            security:       appVars.nonces.enroll,
            application_id: id,
        } )
            .done( ( res ) => {
                if ( res.success ) {
                    location.reload();
                    return;
                }
                showNotice( res.data?.message || res.data || 'Не удалось снять доступ.', 'error', $( '.fs-lms-applications, .fs-lms-exam-guests' ) );
            } )
            .fail( () => {
                showNotice( 'Ошибка соединения с сервером.', 'error', $( '.fs-lms-applications' ) );
            } );
    },
};
