/**
 * @module RoomModalManager
 * @description Оркестратор модалки кабинета (Эпик 9) — близнец AcademicPeriodModalManager.
 *              Биндит «+»/изменить/удалить, шлёт AJAX (save_room/delete_room), после успеха
 *              обновляет фрагмент таблицы тем же шаблоном, что при первой загрузке.
 */

import { RoomModal } from '../../modals/enrollment/room-modal.js';
import { ConfirmModal } from '../../modals/confirm-modal.js';
import { showNotice } from '../../modules/utils.js';

const $ = jQuery;

export const RoomModalManager = {
    _initialized: false,
    _saving: false,
    _refreshId: 0,
    _deleting: new Set(),

    init() {
        if (this._initialized || !$('#fs-room-directory').length) return;
        this._initialized = true;
        RoomModal.init();
        ConfirmModal.init();
        this._bindEvents();
    },

    _bindEvents() {
        $(document).on('click', '.js-add-room', (e) => { e.preventDefault(); RoomModal.open('add'); });
        $(document).on('click', '.js-edit-room', (e) => this._handleEdit(e));
        $(document).on('click', '.js-delete-room', (e) => this._handleDelete(e));
        RoomModal.onSave((formData) => this._handleSave(formData));
    },

    _handleEdit(e) {
        e.preventDefault();
        const $link = $(e.currentTarget);
        RoomModal.open('edit', {
            id:       $link.data('id'),
            name:     $link.data('name'),
            seats:    $link.data('seats'),
            subjects: $link.data('subjects'),
        });
    },

    _handleSave(formData) {
        if (!formData.name || this._saving) { return; }
        this._saving = true;
        RoomModal.setSaveState(true);
        $.post(fs_lms_vars.ajaxurl, {
            action:           fs_lms_vars.ajax_actions.saveRoom,
            security:         fs_lms_vars.nonces.room,
            room_id:          formData.id || 0,
            name:             formData.name,
            seats:            formData.seats,
            is_active:        '1',
            allowed_subjects: formData.subjects,
        })
            .done((res) => {
                if (res && res.success) {
                    RoomModal.close();
                    this.refresh();
                } else {
                    showNotice((res && res.data) || 'Не удалось сохранить кабинет.', 'error', RoomModal.$modal.find('.fs-lms-modal-body'));
                    RoomModal.setSaveState(false);
                }
            })
            .fail(() => {
                showNotice('Ошибка сети.', 'error', RoomModal.$modal.find('.fs-lms-modal-body'));
                RoomModal.setSaveState(false);
            })
            .always(() => { this._saving = false; });
    },

    async _handleDelete(e) {
        e.preventDefault();
        const $link = $(e.currentTarget);
        const id    = $link.data('id');
        const name  = $link.data('name');
        if (this._deleting.has(id)) return;
        this._deleting.add(id);
        try {
            try {
                await ConfirmModal.confirm({
                    title: 'Удалить кабинет?',
                    message: `Кабинет «${name}» будет удалён. Занятия сохранятся, но кабинет исчезнет из списка.`,
                    size: 'sm', isDanger: true, confirmText: 'Удалить', cancelText: 'Отмена',
                });
            } catch { return; }
            const res = await $.post(fs_lms_vars.ajaxurl, {
                action:   fs_lms_vars.ajax_actions.deleteRoom,
                security: fs_lms_vars.nonces.room,
                room_id:  id,
            });
            if (res?.success) this.refresh();
            else showNotice(res?.data?.message || 'Не удалось удалить кабинет.', 'error', $('#fs-room-directory-notice'));
        } catch {
            showNotice('Ошибка сети.', 'error', $('#fs-room-directory-notice'));
        } finally {
            this._deleting.delete(id);
        }
    },

    refresh() {
        const directory = document.getElementById('fs-room-directory');
        const notice = document.getElementById('fs-room-directory-notice');
        const request = ++this._refreshId;
        directory.setAttribute('aria-busy', 'true');
        notice.replaceChildren();
        const showRetry = () => {
            if (request !== this._refreshId) return;
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'button-link';
            retry.textContent = 'Обновить список';
            retry.addEventListener('click', () => this.refresh());
            notice.replaceChildren('Изменения сохранены. Не удалось обновить список. ', retry);
        };
        $.post(fs_lms_vars.ajaxurl, {
            action:   fs_lms_vars.ajax_actions.getRoomDirectory,
            security: fs_lms_vars.nonces.room,
        })
            .done((res) => {
                if (request !== this._refreshId) return;
                if (!res?.success || typeof res.data?.html !== 'string' || !res.data.html.trim()) { showRetry(); return; }
                const active = document.activeElement;
                const restoreFocus = directory.contains(active);
                const row = active?.closest('tr[id]')?.id;
                const scrollLeft = directory.querySelector('.fs-table-scroll')?.scrollLeft || 0;
                directory.innerHTML = res.data.html;
                const scroll = directory.querySelector('.fs-table-scroll');
                if (scroll) scroll.scrollLeft = scrollLeft;
                if (restoreFocus) {
                    const edit = row && document.getElementById(row)?.querySelector('.js-edit-room');
                    (edit || directory.querySelector('.js-add-room'))?.focus({ preventScroll: true });
                }
                notice.textContent = 'Список кабинетов обновлён.';
            })
            .fail(showRetry)
            .always(() => { if (request === this._refreshId) directory.removeAttribute('aria-busy'); });
    },
};
