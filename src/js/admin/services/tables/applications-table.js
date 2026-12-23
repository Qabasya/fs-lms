/**
 * @fileoverview Таблица заявок на вкладке "Заявки" (fs_lms_userlist).
 *
 * @module ApplicationsTable
 * @description Менеджер таблицы заявок, отвечающий за:
 *              - Копирование JOIN-ссылки в буфер обмена с визуальной обратной связью
 *              - Перемещение заявки в корзину с подтверждением
 *              - Восстановление заявки из корзиры
 *              - Полное удаление заявки с подтверждением
 *              - Единую обработку AJAX-запросов через обобщенный метод sendAction
 *
 *              Все операции используют делегирование событий через $( userDirectoryRoot() ).on(...),
 *              так как строки таблицы могут обновляться динамически (AJAX-фильтры, пагинация).
 *              Деструктивные действия (перемещение в корзину, удаление) требуют подтверждения
 *              через ConfirmModal для предотвращения случайных действий пользователя.
 *
 * @requires jQuery
 * @requires ConfirmModal - модальное окно подтверждения действий
 * @requires showNotice - утилита для отображения уведомлений в стиле WordPress
 */

import { userDirectoryRoot, refreshUserDirectory, beginUserDirectoryAction } from '../../modules/user-directory-scope.js';
import { ConfirmModal } from '../../modals/confirm-modal.js';
import { showNotice } from '../../modules/utils.js';
import { copyToClipboard } from '../../../common/utils.js';
import { confirmPopover } from '../../../common/components/popconfirm.js';

// Глобальные переменные WordPress, переданные через wp_localize_script.
// vars содержит общие настройки плагина (ajaxurl, общие actions).
// appVars содержит специфичные для модуля заявок данные (nonces для операций с заявками).
// Разделение на два объекта позволяет использовать разные nonce для разных групп действий,
// что повышает безопасность: если токен для одной операции скомпрометирован,
// злоумышленник не сможет выполнить действия из другой группы.
const vars = window.fs_lms_vars;
const appVars = window.fs_lms_applications_vars;

const $ = jQuery;

/**
 * Менеджер таблицы заявок.
 * Обрабатывает пользовательские действия над заявками: копирование ссылок,
 * перемещение в корзину, восстановление, полное удаление.
 */
export const ApplicationsTable = {

    /**
     * Инициализация менеджера таблицы заявок.
     * Проверяет наличие глобальных переменных и инициализирует зависимые компоненты.
     */
    init() {
        // Guard clause: если appVars не определен (скрипт загружен на странице без заявок),
        // прекращаем инициализацию, чтобы избежать ошибок при обращении к appVars.nonces.
        if (!appVars) {
            return;
        }

        // Инициализируем ConfirmModal, так как он используется для подтверждения
        // перемещения в корзину и удаления. Если не вызвать init(), модалка не будет
        // найдена в DOM и методы confirm() не сработают.
        ConfirmModal.init();
        this.bindEvents();
    },

    /**
     * Привязка обработчиков событий к элементам таблицы.
     * Использует делегирование событий через $( userDirectoryRoot() ).on(...) для поддержки
     * динамически добавляемых строк таблицы.
     *
     * ПОЧЕМУ ДЕЛЕГИРОВАНИЕ:
     * Таблица заявок может обновляться через AJAX (фильтры, сортировка, пагинация).
     * Если бы мы использовали $('.fs-lms-copy-join').on('click', ...), обработчики
     * навешивались бы только на существующие в момент вызова элементы. Новые строки,
     * добавленные после AJAX-обновления, не имели бы обработчиков.
     * Делегирование через $('body') решает эту проблему: обработчик срабатывает
     * для любого элемента .fs-lms-copy-join, даже если он добавлен после инициализации.
     */
    bindEvents() {
        // Копирование JOIN-ссылки в буфер обмена
        $( userDirectoryRoot() ).on('click', '.fs-lms-copy-join', (e) => {
            e.preventDefault();
            this.copyJoinLink(e.currentTarget);
        });

        $( userDirectoryRoot() ).on('click', '[data-join-action]', (e) => {
            e.preventDefault();
            this.manageJoinLink(e.currentTarget);
        });

        // Перемещение заявки в корзину (с подтверждением)
        $( userDirectoryRoot() ).on('click', '.js-trash-application', (e) => {
            e.preventDefault();
            this.confirmTrash(e.currentTarget);
        });

        // Восстановление заявки из корзины (без подтверждения — действие обратимо)
        $( userDirectoryRoot() ).on('click', '.js-restore-application', (e) => {
            e.preventDefault();
            this.restore(e.currentTarget);
        });

        // Полное удаление заявки (с подтверждением — действие необратимо)
        $( userDirectoryRoot() ).on('click', '.js-delete-application', (e) => {
            e.preventDefault();
            this.confirmDelete(e.currentTarget);
        });
    },

    /**
     * Копирование JOIN-ссылки в буфер обмена с визуальной обратной связью.
     *
     * copyToClipboard() пробует Clipboard API и, если он недоступен (страница
     * открыта не по HTTPS — типичный случай на проде без SSL) или отклонён,
     * падает в execCommand-fallback — так копирование работает независимо от схемы.
     *
     * @param {HTMLElement} btn - DOM-элемент кнопки, по которой кликнули.
     *                           Должен иметь data-атрибут data-url с ссылкой для копирования.
     */
    async copyJoinLink(btn) {
        const row = $(btn).closest('tr');
        const buttons = row.find('.fs-lms-copy-join');
        buttons.prop('disabled', true);
        try {
            const response = await $.post(vars.ajaxurl, {
                action: vars.ajax_actions.touchJoinLink,
                security: appVars.nonces.manager,
                application_id: row.data('appId'),
                join_form_type: btn.dataset.joinFormType,
                renew: btn.dataset.renew || '0',
            });
            if (!response.success) {
                showNotice(response.data?.message || response.data || 'Не удалось выдать ссылку.', 'error', $(btn).closest('.wrap'));
                return;
            }
            const selectedType = btn.dataset.joinFormType;
            const otherType = selectedType === 'offer' ? 'contract' : 'offer';
            const labels = { contract: 'Договор', offer: 'Оферта' };
            const primary = buttons.filter('.fs-lms-join-code');
            primary.text(`Продлить (${labels[selectedType]})`)
                .attr('data-join-form-type', selectedType).attr('data-renew', '1');
            buttons.not(primary).text(`Заменить на ${labels[otherType]}`).attr('data-join-form-type', otherType);
            const ok = await copyToClipboard(response.data.join_url);
            row.find('.column-term .fs-lms-term').first()
                .removeClass('fs-text-danger fs-text-warning')
                .text(`Ссылка: до ${response.data.expires_at_local}`);
            showNotice(ok ? `Ссылка скопирована · действует до ${response.data.expires_at_local}` : `Скопируйте ссылку вручную: ${response.data.join_url}`, ok ? 'success' : 'error', $(btn).closest('.wrap'));
        } catch {
            showNotice('Не удалось выдать ссылку — проверьте соединение.', 'error', $(btn).closest('.wrap'));
        } finally {
            buttons.prop('disabled', false);
        }
    },

    /** Manage-only JOIN UI. Mutations never share the read-only copy operation. */
    async manageJoinLink(btn) {
        const cell = btn.closest('[data-join-cell]');
        if (!cell || cell.dataset.busy) return;
        const operation = btn.dataset.joinAction;
        const type = btn.dataset.joinTarget || cell.dataset.joinType;
        const anchor = btn.closest('.fs-row-menu')?.previousElementSibling || btn;
        const feedback = cell.querySelector('[data-join-feedback]');
        const release = beginUserDirectoryAction();
        cell.dataset.busy = '1';
        const controls = [...cell.querySelectorAll('button')];
        const execute = async () => {
            if (!cell.isConnected) return;
            controls.forEach(control => { control.disabled = true; });
            feedback.classList.remove('fs-text-danger');
            feedback.textContent = 'Загрузка…';
            const response = await $.post(vars.ajaxurl, {
                action: vars.ajax_actions.touchJoinLink,
                security: appVars.nonces.manager,
                application_id: cell.closest('tr').dataset.appId,
                join_form_type: type,
                join_operation: operation,
            });
            if (!cell.isConnected) return;
            if (!response.success) {
                throw new Error(response.data?.message || response.data || 'Не удалось получить ссылку.');
            }
            if (operation !== 'copy') {
                cell.dataset.joinIssued = '1';
                cell.dataset.joinLive = '1';
                cell.dataset.joinType = type;
                cell.querySelector('[data-join-badge]').textContent = type === 'offer' ? 'Оферта' : 'Договор';
                const menu = cell.querySelector('[data-join-menu]');
                menu.setAttribute('aria-label', 'Дополнительные действия');
                menu.dataset.tooltip = 'Дополнительные действия';
                const term = cell.querySelector('[data-join-term]');
                term.textContent = 'До ' + response.data.expires_at_display;
                term.classList.toggle('fs-text-danger', response.data.expires_in < 28800);
                term.classList.toggle('fs-text-warning', response.data.expires_in >= 28800 && response.data.expires_in < 86400);
            }
            const copied = await copyToClipboard(response.data.join_url).catch(() => false);
            if (!cell.isConnected) return;
            feedback.textContent = copied ? 'Ссылка скопирована' : 'Не удалось скопировать. Повторите копирование.';
            feedback.classList.toggle('fs-text-danger', !copied);
        };
        try {
            if (operation === 'renew' || operation === 'switch') {
                const message = operation === 'renew' ? 'Продлить срок действия ссылки?' :
                    'Заменить тип анкеты? Прежняя ссылка перестанет действовать.';
                if (!await confirmPopover(anchor, message, operation === 'renew' ? 'Продлить' : 'Заменить', {
                    run: async () => {
                        try { await execute(); }
                        catch (error) {
                            feedback.textContent = '';
                            throw error;
                        }
                    },
                })) return;
            } else await execute();
        } catch (error) {
            if (cell.isConnected) {
                feedback.classList.add('fs-text-danger');
                feedback.textContent = error?.message || 'Не удалось получить ссылку. Проверьте соединение.';
            }
        } finally {
            controls.forEach(control => { control.disabled = false; });
            delete cell.dataset.busy;
            release();
            if (anchor.isConnected && (document.activeElement === document.body || cell.contains(document.activeElement))) anchor.focus({ preventScroll: true });
        }
    },

    /**
     * Показ модального окна подтверждения перед перемещением заявки в корзину.
     *
     * ПАТТЕРН: Двухэтапное деструктивное действие.
     * Вместо немедленного выполнения, мы сначала показываем подтверждение.
     * Это предотвращает случайные удаления/перемещения, которые могут произойти
     * из-за быстрого клика или неправильного позиционирования курсора.
     *
     * @param {HTMLElement} btn - DOM-элемент кнопки "В корзину".
     */
    confirmTrash(btn) {
        if (btn.closest('.fs-user-panel')) {
            confirmPopover(btn, 'Переместить заявку в корзину?', 'В корзину', { danger: true })
                .then(confirmed => { if (confirmed && btn.isConnected) this.moveToTrash(btn); });
            return;
        }
        ConfirmModal.confirm({
            title: 'Подтвердите действие',
            message: 'Переместить заявку в корзину?',
            confirmText: 'В корзину',
            cancelText: 'Отмена',
            size: 'sm', // Маленький размер модалки — вопрос простой, не нужно много места
            isDanger: true, // Красная кнопка подтверждения — визуальный сигнал о деструктивном действии
        })
            .then(() => this.moveToTrash(btn)) // Если пользователь подтвердил — выполняем действие
            .catch(() => {}); // Если отменил — ничего не делаем (пустой catch подавляет ошибку отмены)
    },

    /**
     * Показ модального окна подтверждения перед полным удалением заявки.
     * Текст подтверждения более строгий, чем для корзины, так как действие необратимо.
     *
     * @param {HTMLElement} btn - DOM-элемент кнопки "Удалить".
     */
    confirmDelete(btn) {
        if (btn.closest('.fs-user-panel')) {
            confirmPopover(btn, 'Удалить заявку навсегда? Это действие нельзя отменить.', 'Удалить', { danger: true })
                .then(confirmed => { if (confirmed && btn.isConnected) this.delete(btn); });
            return;
        }
        ConfirmModal.confirm({
            title: 'Подтвердите удаление',
            // Явно указываем на необратимость действия — это критически важно для UX.
            // Пользователь должен понимать, что после подтверждения данные будут потеряны навсегда.
            message: 'Удалить заявку навсегда? Это действие нельзя отменить.',
            confirmText: 'Удалить',
            cancelText: 'Отмена',
            size: 'sm',
            isDanger: true,
        })
            .then(() => this.delete(btn))
            .catch(() => {});
    },

    /**
     * Перемещение заявки в корзину.
     * Делегирует выполнение универсальному методу sendAction.
     *
     * @param {HTMLElement} btn - DOM-элемент кнопки.
     */
    moveToTrash(btn) {
        this.sendAction(
            btn,
            vars.ajax_actions.moveApplicationToTrash, // WordPress AJAX action name
            btn.dataset.id // ID заявки из data-атрибута
        );
    },

    /**
     * Восстановление заявки из корзины.
     * Обратите внимание: восстановление НЕ требует подтверждения, так как это обратимое действие.
     * Если пользователь случайно восстановил заявку, он может снова переместить её в корзину.
     *
     * @param {HTMLElement} btn - DOM-элемент кнопки.
     */
    restore(btn) {
        this.sendAction(
            btn,
            vars.ajax_actions.restoreApplicationFromTrash,
            btn.dataset.id
        );
    },

    /**
     * Полное удаление заявки.
     * Вызывается только после подтверждения через confirmDelete.
     *
     * @param {HTMLElement} btn - DOM-элемент кнопки.
     */
    delete(btn) {
        this.sendAction(
            btn,
            vars.ajax_actions.deleteApplication,
            btn.dataset.id
        );
    },

    /**
     * Универсальный метод для выполнения AJAX-действий над заявками.
     *
     * ПАТТЕРН: DRY (Don't Repeat Yourself).
     * Вместо того чтобы дублировать код AJAX-запроса в moveToTrash, restore и delete,
     * мы вынесли общую логику в один метод. Различия только в имени action и ID заявки.
     * Это упрощает поддержку: если нужно изменить обработку ошибок или добавить логирование,
     * мы правим только один метод, а не три.
     *
     * ПАТТЕРН: Блокировка кнопки через classList.
     * Используем btn.classList.add('disabled') вместо jQuery .prop('disabled', true),
     * так как CSS-класс 'disabled' может иметь дополнительные стили (например, opacity: 0.5),
     * а не только блокировку клика. Это дает более богатую визуальную обратную связь.
     *
     * ПАТТЕРН: Плавное удаление строки таблицы.
     * После успешного действия строка не исчезает мгновенно, а плавно скрывается через fadeOut.
     * Это дает пользователю время осознать, что произошло, и предотвращает "прыжок" интерфейса.
     *
     * @param {HTMLElement} btn - DOM-элемент кнопки, по которой кликнули.
     * @param {string} action - Имя WordPress AJAX action (например, 'moveApplicationToTrash').
     * @param {string|number} applicationId - ID заявки для выполнения действия.
     */
    sendAction(btn, action, applicationId) {
        // Блокируем кнопку через CSS-класс, чтобы предотвратить повторные клики
        // во время выполнения AJAX-запроса. Это защищает от дублирования действий,
        // если пользователь нетерпеливо кликает несколько раз.
        btn.classList.add('disabled');

        $.post(fs_lms_vars.ajaxurl, {
            action, // Сокращенная запись: эквивалентно action: action
            security: appVars.nonces.trash, // Nonce-токен для защиты от CSRF-атак
            application_id: applicationId,
        })
            .done((response) => {
                // WordPress AJAX всегда возвращает объект { success: boolean, data: any }.
                // Проверяем success, чтобы различать успешные и ошибочные ответы сервера.
                if (response.success) {
                    // УСПЕХ: плавно скрываем строку таблицы и удаляем её из DOM.
                    // $(btn).closest('tr') находит родительскую строку таблицы.
                    // fadeOut(300, ...) — анимация исчезновения за 300мс.
                    // Колбэк внутри fadeOut вызывается ПОСЛЕ завершения анимации,
                    // что гарантирует плавный переход без "прыжков" контента.
                    if (userDirectoryRoot() !== document) { refreshUserDirectory(); return; }
                    $(btn).closest('tr').fadeOut(300, function () {
                        $(this).remove();
                    });
                } else {
                    // ОШИБКА СЕРВЕРА: разблокируем кнопку и показываем уведомление.
                    btn.classList.remove('disabled');

                    // Fallback-цепочка для сообщения об ошибке:
                    // 1. response.data?.message — специфичное сообщение от сервера (если есть)
                    // 2. response.data — если сервер вернул просто строку с ошибкой
                    // 3. 'Произошла ошибка.' — дефолтное сообщение, если ничего не найдено
                    // Оператор ?. (optional chaining) предотвращает ошибку, если response.data равен undefined.
                    showNotice(
                        response.data?.message || response.data || 'Произошла ошибка.',
                        'error',
                        $( btn ).closest( '.wrap' ) // Вставляем уведомление в ближайший контейнер .wrap
                    );
                }
            })
            .fail(() => {
                // СЕТЕВАЯ ОШИБКА: потеря интернета, таймаут, ошибка 500 и т.д.
                // Разблокируем кнопку и показываем общее сообщение о проблеме с соединением.
                btn.classList.remove('disabled');
                showNotice( 'Ошибка соединения с сервером.', 'error', $( btn ).closest( '.wrap' ) );
            });
    },
};