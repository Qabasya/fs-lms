import { openModal, closeModal, bindEsc, unbindEsc } from '../../modules/modal-base.js';
import { openExistingPopconfirm } from '../../../common/components/popconfirm.js';
import { showModalError, clearModalError } from '../../modules/utils.js';

const $ = jQuery;

/** Choose restore mode; Manage can keep the form open until its request succeeds. */
export const RestoreArchiveModal = {
    $modal: null,
    _eventsBound: false,
    _resolve: null,
    _reject: null,

    _setup() {
        if (!this.$modal?.length) this.$modal = $('#fs-restore-archive-modal');
        if (!this.$modal.length) return false;
        if (!this._eventsBound) {
            this._eventsBound = true;
            this.$modal.on('click', '#ram-confirm-btn', async () => {
                if (this._saving || !this._resolve) return;
                const withParent = this.$modal.find('input[name="ram-mode"]:checked').val() === '1';
                const resolve = this._resolve;
                if (this._execute) {
                    this._saving = true;
                    const button = this.$modal.find('#ram-confirm-btn');
                    const radios = this.$modal.find('input[name="ram-mode"]:enabled');
                    button.prop('disabled', true);
                    radios.prop('disabled', true);
                    clearModalError(this.$modal);
                    try {
                        await this._execute(withParent);
                    } catch (error) {
                        showModalError(error.message || 'Ошибка восстановления.', this.$modal);
                        this._popup?.place();
                        return;
                    } finally {
                        this._saving = false;
                        button.prop('disabled', false);
                        radios.prop('disabled', false);
                    }
                }
                this._close(true);
                resolve({ withParent });
            });
            this.$modal.on('click', '.fs-lms-modal-backdrop, .fs-lms-modal-cancel, .js-modal-close', () => this._cancel());
        }
        return true;
    },

    init() { this._setup(); },

    choose(hasParent = true, { anchor = null, execute = null } = {}) {
        if (!this._setup()) return Promise.reject(new Error('Форма восстановления недоступна.'));
        if (this._resolve || this._saving) return Promise.reject('cancel');
        return new Promise((resolve, reject) => {
            this._resolve = resolve;
            this._reject = reject;
            this._execute = execute;
            clearModalError(this.$modal);
            this.$modal.find('#ram-mode-with-parent').prop('disabled', !hasParent);
            this.$modal.find('#ram-with-parent-label').toggleClass('fs-radio-label--disabled', !hasParent);
            this.$modal.find('#ram-with-parent-text').text(hasParent
                ? 'С данными родителя — заявка сразу готова к проверке'
                : 'С данными родителя — нет данных в системе');
            this.$modal.find('input[name="ram-mode"][value="0"]').prop('checked', true);
            if (anchor) {
                this._popup = openExistingPopconfirm(anchor, this.$modal[0], {
                    focus: this.$modal.find('input[name="ram-mode"]:checked')[0],
                    canClose: () => !this._saving,
                    onClose: confirmed => {
                        this._popup = null;
                        const rejectChoice = this._reject;
                        this._reset();
                        if (!confirmed) rejectChoice?.('cancel');
                    },
                });
                if (this._popup) return;
                // Do not open a second layer if another anchored form is busy.
                if (!this._resolve) return;
            }
            bindEsc('restore_archive', () => this._cancel());
            openModal(this.$modal);
        });
    },

    _cancel() {
        if (this._saving) return;
        const reject = this._reject;
        this._close(false);
        reject?.('cancel');
    },

    _reset() {
        this._resolve = null;
        this._reject = null;
        this._execute = null;
    },

    _close(confirmed) {
        if (this._popup) { this._popup.close(confirmed, confirmed); return; }
        unbindEsc('restore_archive');
        closeModal(this.$modal);
        this._reset();
    },
};
