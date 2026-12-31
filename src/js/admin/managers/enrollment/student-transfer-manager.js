import { userDirectoryRoot, refreshUserDirectory } from '../../modules/user-directory-scope.js';
import { openModal, closeModal, bindEsc, unbindEsc } from '../../modules/modal-base.js';
import { openExistingPopconfirm } from '../../../common/components/popconfirm.js';

const $ = jQuery;

export const StudentTransferManager = {
    init() {
        const dialog = document.getElementById( 'fs-transfer-student' );
        const form = dialog.querySelector( 'form' );
        const source = form.elements.record_id;
        const target = form.elements.group_id;
        const confirm = form.querySelector( '[type="submit"]' );
        const message = dialog.querySelector( '[role="alert"]' );
        const $modal = $( dialog );
        let trigger;
        let records = [];
        let person;
        let saving = false;
        let popup;

        function updateChoices() {
            const selected = records.find( record => record.id === Number( source.value ) );
            target.value = '';
            for ( const option of target.options ) {
                if ( ! option.value ) continue;
                option.disabled = option.dataset.subject !== selected?.subject ||
                    (option.dataset.shared === '1') !== Boolean(selected?.shared) ||
                    records.some( record => record.group === Number( option.value ) );
                option.hidden = option.disabled;
            }
            confirm.disabled = !Array.from( target.options ).some( option => option.value && ! option.disabled );
            message.textContent = confirm.disabled ? 'Для этого зачисления нет другой доступной группы по этому направлению.' : '';
        }

        $( userDirectoryRoot() ).on( 'click', '.js-transfer-student', function () {
            if (saving || popup) return;
            trigger = this.closest( '.fs-row-menu' )?.previousElementSibling || this;
            person = this.dataset.person;
            records = JSON.parse( this.dataset.records );
            dialog.querySelector( '.js-student-name' ).textContent = this.dataset.name;
            source.replaceChildren( ...records.map( record => new Option( record.name, record.id ) ) );
            updateChoices();
            if (this.closest('.fs-user-panel') && typeof dialog.showPopover === 'function') {
                popup = openExistingPopconfirm(trigger, dialog, {
                    focus: source.hidden ? source.nextElementSibling : source, canClose: () => !saving,
                    onClose: () => { popup = undefined; },
                });
                if (popup) return;
            }
            openModal( $modal );
            (source.hidden ? source.nextElementSibling : source).focus();
            bindEsc( 'studentTransfer', close );
        } );
        source.addEventListener( 'change', updateChoices );
        function close() {
            if ( saving ) return;
            if (popup) { popup.close(false); return; }
            unbindEsc( 'studentTransfer' );
            closeModal( $modal, () => trigger?.focus() );
        }
        $modal.on( 'click', '.fs-lms-modal-cancel, .fs-lms-modal-close, .fs-lms-modal-backdrop', close );
        form.addEventListener( 'submit', async event => {
            event.preventDefault();
            if ( saving ) return;
            saving = true;
            $( form.elements ).prop( 'disabled', true );
            message.textContent = 'Переносим результаты…';
            try {
                const response = await $.post( fs_lms_vars.ajaxurl, {
                    action: fs_lms_vars.ajax_actions.transferStudent,
                    security: fs_lms_vars.nonces.expulsion,
                    person_id: person,
                    record_id: source.value,
                    group_id: target.value,
                } );
                if ( response.success ) {
                    popup?.close(true, true);
                    refreshUserDirectory();
                    return;
                }
                message.textContent = response.data?.message || response.data || 'Не удалось перевести ученика.';
            } catch {
                message.textContent = 'Не удалось получить ответ сервера. Обновите список учеников, чтобы проверить группу.';
            } finally {
                saving = false;
                $( form.elements ).prop( 'disabled', false );
                popup?.place();
            }
        } );
    },
};
