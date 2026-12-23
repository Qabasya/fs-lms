import { userDirectoryRoot, refreshUserDirectory } from '../../modules/user-directory-scope.js';
import { debounce } from '../../../common/utils.js';
import { searchParents, selectExistingParent, removeParentAssignment } from '../../managers/enrollment-api.js';
/**
 * @module SelectParentModal
 * @description UI-компонент модального окна для поиска и назначения существующего родителя
 *              к заявке на зачисление. Реализует полноценный UX-флоу:
 *              - Открытие модалки с привязкой к конкретной заявке
 *              - Поиск родителей по имени/email через AJAX
 *              - Отображение результатов в динамически генерируемой таблице
 *              - Выбор родителя и назначение его на заявку
 *              - Снятие назначения родителя с подтверждением
 *              - Обновление строки таблицы заявок БЕЗ перезагрузки страницы
 *
 *              Ключевая особенность: после успешного назначения/снятия родителя
 *              строка таблицы обновляется через DOM-манипуляции, что создает
 *              ощущение мгновенного отклика интерфейса (SPA-подобное поведение).
 *
 * @requires jQuery
 * @requires openModal, closeModal, bindEsc, unbindEsc - базовые утилиты управления модальными окнами
 * @requires AlertModal - модальное окно для отображения ошибок
 * @requires ConfirmModal - модальное окно для подтверждения деструктивных действий
 */

import { openModal, closeModal, bindEsc, unbindEsc } from '../../modules/modal-base.js';
import { AlertModal } from '../alert-modal.js';
import { ConfirmModal } from '../confirm-modal.js';
import { confirmPopover } from '../../../common/components/popconfirm.js';

const $ = jQuery;

/** Минимальная длина запроса для живого поиска. */
const MIN_QUERY = 2;

/** Задержка живого поиска, мс. */
const SEARCH_DEBOUNCE_MS = 250;

/**
 * Простой debounce: откладывает вызов fn, пока ввод не «успокоится».
 * @param {Function} fn
 * @param {number} ms
 * @returns {Function}
 */

/**
 * UI-компонент модального окна выбора существующего родителя для заявки.
 * Работает автономно: сам обрабатывает AJAX-запросы и обновление DOM,
 * в отличие от других модалок, которые делегируют бизнес-логику менеджеру.
 */
export const SelectParentModal = {
    /** @type {jQuery|null} Ссылка на основной контейнер модального окна */
    $modal: null,

    /** @type {boolean} Флаг для предотвращения повторной инициализации */
    _initialized: false,

    /**
     * Инициализация компонента.
     * Выполняет проверку существования модалки и навешивает события.
     */
    init() {
        // Защита от повторной инициализации (паттерн Singleton)
        if ( this._initialized ) return;

        this.$modal = $( '#fs-select-parent-modal' );
        if ( ! this.$modal.length ) return; // Если модалки нет в DOM, прекращаем инициализацию

        this._initialized = true;
        this._bindEvents();
    },

    /**
     * Привязка обработчиков событий.
     * Используется неймспейсинг '.spm' для всех делегированных событий,
     * чтобы можно было точечно удалить их через $( userDirectoryRoot() ).off('click.spm').
     * @private
     */
    _bindEvents() {
        // ДЕЛЕГИРОВАНИЕ СОБЫТИЙ ДЛЯ КНОПКИ ОТКРЫТИЯ МОДАЛКИ:
        // Кнопки .js-select-existing-parent могут быть добавлены в DOM динамически
        // (например, после AJAX-обновления таблицы заявок), поэтому используем делегирование.
        $( userDirectoryRoot() ).on( 'click.spm', '.js-select-existing-parent', ( e ) => {
            e.preventDefault();
            // Считываем ID заявки из data-атрибута кнопки
            const appId = $( e.currentTarget ).data( 'application-id' );
            this.open( appId );
        } );

        // ДЕЛЕГИРОВАНИЕ ДЛЯ КНОПКИ СНЯТИЯ НАЗНАЧЕНИЯ:
        // Кнопка находится в динамически обновляемой таблице.
        $( userDirectoryRoot() ).on( 'click.spm', '.js-remove-parent-assignment', ( e ) => {
            e.preventDefault();
            const appId = $( e.currentTarget ).data( 'application-id' );
            this._removeParent( appId, e.currentTarget );
        } );

        // Закрытие модалки при клике на фон, кнопку отмены или крестик
        this.$modal.on( 'click', '.fs-lms-modal-backdrop, .fs-lms-modal-cancel, .js-modal-close, .fs-close', ( e ) => {
            e.preventDefault();
            this.close();
        } );

        // ЖИВОЙ ПОИСК ПО ВВОДУ:
        // По мере набора (с debounce) запускаем поиск, как только введено >= MIN_QUERY символов.
        // Пока символов меньше — прячем результаты, чтобы не мигать «Ничего не найдено».
        const modal = this.$modal;
        const liveSearch = debounce( () => {
            if (this.$modal === modal && modal[0]?.isConnected && !modal.hasClass('hidden')) this._search();
        }, SEARCH_DEBOUNCE_MS );
        this.$modal.on( 'input', '#spm-search', () => {
            const query = this.$modal.find( '#spm-search' ).val().trim();
            if ( query.length < MIN_QUERY ) {
                this.$modal.find( '#spm-table' ).prop( 'hidden', true );
                this.$modal.find( '#spm-no-results' ).prop( 'hidden', true );
                return;
            }
            liveSearch();
        } );

        // ОБРАБОТКА КЛАВИШИ ENTER В ПОЛЕ ПОИСКА:
        // Нажатие Enter запускает поиск немедленно (без ожидания debounce).
        this.$modal.on( 'keydown', '#spm-search', ( e ) => {
            if ( e.key === 'Enter' ) {
                e.preventDefault(); // Предотвращаем возможную отправку формы
                this._search();
            }
        } );

        // ДЕЛЕГИРОВАНИЕ ДЛЯ КНОПОК "ВЫБРАТЬ" В РЕЗУЛЬТАТАХ ПОИСКА:
        // Эти кнопки создаются динамически в методе _search() при генерации HTML таблицы,
        // поэтому прямая привязка невозможна — используем делегирование.
        this.$modal.on( 'click', '.js-spm-select', ( e ) => {
            e.preventDefault();
            const personId = $( e.currentTarget ).data( 'person-id' );
            this._selectParent( personId );
        } );
    },

    /**
     * Открытие модального окна для выбора родителя.
     * Сбрасывает состояние поиска и подготавливает модалку к работе.
     *
     * @param {string|number} applicationId - ID заявки, для которой назначается родитель.
     */
    open( applicationId ) {
        // Сохраняем ID заявки в скрытом поле формы.
        // Это нужно, чтобы при последующих AJAX-запросах (_selectParent) 
        // знать, к какой заявке привязывать выбранного родителя.
        this.$modal.find( '#spm-application-id' ).val( applicationId );

        // Сбрасываем поле поиска к пустому значению
        this.$modal.find( '#spm-search' ).val( '' );

        // СКРЫТИЕ РЕЗУЛЬТАТОВ ПРЕДЫДУЩЕГО ПОИСКА:
        // Если пользователь открывает модалку повторно (для другой заявки),
        // нужно скрыть таблицу результатов и сообщение "ничего не найдено" 
        // от предыдущего поиска, чтобы не вводить пользователя в заблуждение.
        this.$modal.find( '#spm-table' ).prop( 'hidden', true );
        this.$modal.find( '#spm-no-results' ).prop( 'hidden', true );

        // Привязываем клавишу ESC с уникальным неймспейсом 'select_parent'
        bindEsc( 'select_parent', () => this.close() );

        // Открываем модалку через базовую утилиту
        openModal( this.$modal );
    },

    /**
     * Закрытие модального окна и отвязка глобальных обработчиков.
     */
    close() {
        unbindEsc( 'select_parent' );
        closeModal( this.$modal );
    },

    /**
     * Выполнение AJAX-запроса для поиска родителей по имени или email.
     * Результаты отображаются в динамически генерируемой HTML-таблице.
     * @private
     */
    _search() {
        // Получаем поисковый запрос и удаляем пробелы по краям
        const query = this.$modal.find( '#spm-search' ).val().trim();

        // Безопасное получение глобальных переменных WordPress.
        searchParents( query ).then(
            ( res ) => {
                // Если сервер вернул ошибку, просто выходим — не показываем уведомление,
                // так как это может быть штатная ситуация (например, слишком короткий запрос).
                if ( ! res.success ) { return; }

                const rows = res.data ?? [];

                // ОЧИСТКА ТАБЛИЦЫ РЕЗУЛЬТАТОВ:
                // Метод .empty() удаляет все дочерние элементы из tbody,
                // подготавливая его для новых результатов поиска.
                const $tbody = this.$modal.find( '#spm-tbody' ).empty();

                // ОБРАБОТКА ПУСТОГО РЕЗУЛЬТАТА:
                // Если поиск не вернул ни одной записи, скрываем таблицу 
                // и показываем специальное сообщение "Ничего не найдено".
                if ( rows.length === 0 ) {
                    this.$modal.find( '#spm-table' ).prop( 'hidden', true );
                    this.$modal.find( '#spm-no-results' ).prop( 'hidden', false );
                    return;
                }

                // ГЕНЕРАЦИЯ HTML ТАБЛИЦЫ:
                // Проходим по каждому результату и создаем строку таблицы.
                // Используем шаблонные строки (template literals) для читаемости.
                rows.forEach( ( r ) => {
                    // Защита от некорректных данных: пропускаем записи без person_id
                    if ( ! r.person_id ) return;

                    $tbody.append(
                        `<tr>
                            <td>${ r.display_name ?? '' }</td>
                            <td>${ r.email ?? '' }</td>
                            <td>
                                <button type="button"
                                    class="button button-small js-spm-select"
                                    data-person-id="${ r.person_id }">
                                    Выбрать
                                </button>
                            </td>
                        </tr>`
                    );
                } );

                // ПОКАЗ ТАБЛИЦЫ РЕЗУЛЬТАТОВ:
                // Скрываем сообщение "ничего не найдено" и показываем таблицу
                this.$modal.find( '#spm-no-results' ).prop( 'hidden', true );
                this.$modal.find( '#spm-table' ).prop( 'hidden', false );
            },
            // Ошибку поиска намеренно проглатываем: «fire and forget» —
            // пользователь может повторить попытку, нажав «Найти» ещё раз.
            () => {}
        );
    },

    /**
     * Назначение выбранного родителя на заявку.
     * Выполняет AJAX-запрос и обновляет строку таблицы без перезагрузки страницы.
     *
     * @private
     * @param {string|number} personId - ID выбранного родителя.
     */
    _selectParent( personId ) {
        // Считываем ID заявки из скрытого поля (установленного при открытии модалки)
        const appId = this.$modal.find( '#spm-application-id' ).val();

        selectExistingParent( appId, personId ).then(
            ( res ) => {
                if ( ! res.success ) {
                    // Используем AlertModal для показа ошибки вместо alert().
                    // Это соответствует единому стилю приложения и выглядит профессиональнее.
                    AlertModal.show( res.data || 'Ошибка назначения родителя.' );
                    return;
                }

                // Закрываем модалку после успешного назначения
                this.close();

                // Назначение сразу отправляет заявку на проверку: у строки другие статус и кнопки
                // (ссылка родителю больше не нужна), поэтому страница перезагружается целиком.
                refreshUserDirectory();
            },
            () => AlertModal.show( 'Сетевая ошибка.' )
        );
    },

    /**
     * Снятие назначения родителя с заявки.
     * Использует async/await с ConfirmModal для линейного и читаемого кода.
     *
     * ПАТТЕРН: async/await с промисифицированным ConfirmModal.
     * Вместо вложенных .then()/.catch() мы используем try/catch,
     * что делает код похожим на синхронный и легко читаемым.
     *
     * @private
     * @param {string|number} appId - ID заявки.
     */
    async _removeParent( appId, trigger ) {
        // ПАТТЕРН: Подтверждение через await.
        // ConfirmModal.confirm() возвращает Promise, который разрешается при подтверждении
        // и отклоняется при отмене. Мы ждем результата через await.
        try {
            if (trigger?.closest('.fs-user-panel')) {
                const anchor = trigger.closest('.fs-row-menu')?.previousElementSibling || trigger;
                if (!await confirmPopover(anchor, 'Снять назначение родителя? JOIN-ссылка будет обновлена.', 'Снять', { danger: true })) return;
                if (!anchor.isConnected) return;
            } else await ConfirmModal.confirm( {
                message:     'Снять назначение родителя? JOIN-ссылка будет обновлена.',
                confirmText: 'Снять',
                isDanger:    true, // Красная кнопка для визуального обозначения опасного действия
            } );
        } catch {
            // Если пользователь нажал "Отмена" или закрыл модалку, 
            // Promise отклоняется, и мы попадаем в catch.
            // Просто выходим без выполнения AJAX-запроса.
            return;
        }

        // Пользователь подтвердил — снимаем назначение.
        removeParentAssignment( appId ).then(
            ( res ) => {
                if ( ! res.success ) {
                    AlertModal.show( res.data || 'Ошибка снятия назначения.' );
                    return;
                }

                // Перезагружаем таблицу с новым состоянием JOIN-ссылки.
                refreshUserDirectory();
            },
            () => AlertModal.show( 'Сетевая ошибка.' )
        );
    },

};
