/**
 * @fileoverview Модуль управления таблицей студентов с массовыми операциями.
 *
 * @module StudentsTable
 * @description Менеджер таблицы списка студентов с поддержкой:
 *              - Массового выбора через чекбокс "Select All" с состоянием indeterminate
 *              - Массового отчисления студентов из общей группы
 *              - Массового экспорта PII-данных выбранных студентов
 *              - Реактивного обновления строк таблицы при отчислении через кастомные события
 *
 *              Архитектурная особенность: модуль НЕ управляет модалками напрямую,
 *              а РЕАГИРУЕТ на кастомные события от ExpelModalManager (fs:student:expelled,
 *              fs:student:expel-partial). Это реализация паттерна Pub/Sub, где таблица
 *              является "подписчиком", а менеджер отчисления — "издателем".
 *
 * @requires jQuery
 * @requires ExpelModal - модальное окно отчисления студентов
 * @requires PiiExportService - выгрузка ПД с предупреждением и выбором режима паролей
 */

import { userDirectoryRoot } from '../../modules/user-directory-scope.js';
import { ExpelModal } from '../../modals/enrollment/expel-modal.js';
import { PiiExportService } from '../pii-export-service.js';
import { escapeHtml as esc } from '../../modules/utils.js';

const $ = jQuery;

function uncheckStudent($row) {
    const checkbox = $row.find('.js-student-cb')[0];
    if (checkbox?.checked) {
        checkbox.checked = false;
        checkbox.dispatchEvent(new Event('change', { bubbles: true }));
    }
}

/**
 * Менеджер таблицы студентов.
 * Отвечает за UI-взаимодействия в таблице: выбор, массовые действия, реактивное обновление.
 *
 * @namespace StudentsTable
 */
export const StudentsTable = {

    /** @type {boolean} Флаг для предотвращения повторной инициализации */
    _initialized:       false,

    /**
     * Инициализация модуля.
     * Проверяет наличие таблицы студентов на странице и навешивает обработчики событий.
     *
     * @memberof StudentsTable
     * @instance
     * @returns {void}
     */
    init() {
        // Защита от повторной инициализации (паттерн Singleton)
        if ( this._initialized ) return;

        // Guard clause: если таблицы студентов нет на странице, не тратим ресурсы
        if ( ! $( '.fs-lms-students' ).length ) return;

        this._initialized = true;
        this._bindEvents();
    },

    /**
     * Привязка обработчиков событий.
     * Включает:
     * - Синхронизацию чекбоксов (Select All + indeterminate state)
     * - Обработку массовых действий (отчисление, экспорт)
     * - Реактивное обновление строк при отчислении через кастомные события
     *
     * @private
     * @memberof StudentsTable
     * @instance
     * @returns {void}
     */
    _bindEvents() {
        // ==========================================
        // 1. ЧЕКБОКС "SELECT ALL" → ВЫБОР ВСЕХ СТУДЕНТОВ
        // ==========================================
        // Когда пользователь ставит/снимает галочку в чекбоксе "Выбрать всех",
        // синхронизируем состояние всех индивидуальных чекбоксов студентов.
        // 
        // e.currentTarget.checked — булево значение состояния чекбокса "Select All".
        // Мы просто передаем его всем чекбоксам .js-student-cb через .prop('checked', ...).
        $( userDirectoryRoot() ).on( 'change', '#js-select-all-students', ( e ) => {
            $( '.js-student-cb' ).prop( 'checked', e.currentTarget.checked );
        } );

        // ==========================================
        // 2. ИНДИВИДУАЛЬНЫЕ ЧЕКБОКСЫ → ОБНОВЛЕНИЕ "SELECT ALL"
        // ==========================================
        // Когда пользователь ставит/снимает галочку у конкретного студента,
        // нужно обновить состояние чекбокса "Select All".
        // 
        // ПАТТЕРН: ТРЕХСОСТОЯТЕЛЬНЫЙ ЧЕКБОКС (indeterminate state).
        // HTML-чекбокс может находиться в трех состояниях:
        // 1. checked = true    — все студенты выбраны (галочка установлена)
        // 2. checked = false, indeterminate = false — ни один не выбран (пустой)
        // 3. checked = false, indeterminate = true  — выбраны частично (черточка вместо галочки)
        // 
        // Состояние indeterminate — это визуальный индикатор "частичного выбора",
        // который широко используется в файловых менеджерах и email-клиентах.
        // Оно устанавливается через свойство DOM-элемента, а не через атрибут HTML.
        $( userDirectoryRoot() ).on( 'change', '.js-student-cb', () => {
            const total   = $( '.js-student-cb' ).length;
            const checked = $( '.js-student-cb:checked' ).length;

            // Устанавливаем indeterminate, если выбрано больше 0, но меньше всех
            $( '#js-select-all-students' ).prop( 'indeterminate', checked > 0 && checked < total );

            // Устанавливаем checked в true только если выбраны ВСЕ студенты
            $( '#js-select-all-students' ).prop( 'checked', checked === total );
        } );

        // ==========================================
        // 3. КНОПКА "ПРИМЕНИТЬ" МАССОВЫХ ДЕЙСТВИЙ
        // ==========================================
        // Обработчик клика по кнопке применения массового действия.
        // Логика маршрутизации (export vs expel) находится в методе _applyBulk().
        $( userDirectoryRoot() ).on( 'click', '#js-bulk-apply', () => this._applyBulk() );

        // ==========================================
        // 4. РЕАКТИВНОЕ ОБНОВЛЕНИЕ: ПОЛНОЕ ОТЧИСЛЕНИЕ
        // ==========================================
        // ПАТТЕРН: Pub/Sub через кастомные события jQuery.
        // Когда ExpelModalManager успешно отчисляет студента (полностью, без остатка зачислений),
        // он генерирует событие 'fs:student:expelled' с данными { studentId }.
        // 
        // Таблица подписана на это событие и реагирует: находит строку студента 
        // по data-атрибуту data-wp-user-id и плавно удаляет её из DOM через fadeOut.
        // 
        // ПРЕИМУЩЕСТВА ПАТТЕРНА:
        // - ExpelModalManager не знает о существовании StudentsTable (слабая связанность)
        // - Если в будущем появится другой компонент, которому нужно реагировать на отчисление,
        //   он просто подпишется на то же событие без изменения кода менеджера
        // - Легко тестировать: можно программно сгенерировать событие и проверить реакцию
        $( userDirectoryRoot() ).on( 'fs:student:expelled', ( e, { studentId } ) => {
            // Находим строку таблицы по ID пользователя WordPress
            // и плавно удаляем её с анимацией fadeOut (300мс).
            // Колбэк внутри fadeOut вызывается после завершения анимации.
            const $row = $( `tr[data-wp-user-id="${ studentId }"]` );
            uncheckStudent($row);
            $row.fadeOut( 300, function () {
                $( this ).remove();
            } );
        } );

        // ==========================================
        // 5. РЕАКТИВНОЕ ОБНОВЛЕНИЕ: ЧАСТИЧНОЕ ОТЧИСЛЕНИЕ
        // ==========================================
        // Если у студента было несколько зачислений и отчислили только одно из них,
        // генерируется событие 'fs:student:expel-partial' с данными:
        // - studentId: ID студента
        // - remaining: массив оставшихся зачислений
        // 
        // Таблица должна обновить строку студента, показав только оставшиеся зачисления.
        // Это сложная операция, так как нужно обновить несколько колонок и data-атрибуты.
        $( userDirectoryRoot() ).on( 'fs:student:expel-partial', ( e, { studentId, remaining } ) => {
            const $row = $( `tr[data-wp-user-id="${ studentId }"]` );
            if ( ! $row.length ) return; // Если строка не найдена, выходим
            uncheckStudent($row);

            // Формируем HTML для каждой колонки (esc — общий escapeHtml из modules/utils.js).
            // remaining.map() преобразует массив зачислений в массив строк,
            // а join('<br>') объединяет их через HTML-перенос строки.
            // Это создает многострочный контент внутри одной ячейки таблицы.
            const subjectHtml  = remaining.map( r => esc( r.subject_name ) ).join( '<br>' );
            const groupHtml    = remaining.map( r => esc( r.group_title ) ).join( '<br>' );
            const scheduleHtml = remaining.map( r => esc( r.schedule || '—' ) ).join( '<br>' );
            const contractHtml = remaining.map( r => esc( r.contract_no || '—' ) ).join( '<br>' );

            // ОБНОВЛЕНИЕ КОЛОНОК ПО ИНДЕКСУ:
            // Используем .eq(index) для доступа к конкретной ячейке таблицы по её позиции.
            // Индексы колонок (0-based):
            // 0 = чекбокс выбора
            // 1 = ФИО студента
            // 2 = Предмет (обновляем)
            // 3 = Группа (обновляем)
            // 4 = Расписание (обновляем)
            // 5 = Договор (обновляем)
            // 6 = Действия (кнопки)
            // 
            // ВАЖНО: такой подход хрупкий — если изменится структура таблицы (добавится колонка),
            // индексы сломаются. Более надежный способ — использовать data-атрибуты для колонок,
            // но текущая реализация работает, так как структура таблицы стабильна.
            $row.find( 'td' ).eq( 2 ).html( subjectHtml );
            $row.find( 'td' ).eq( 3 ).html( groupHtml );
            $row.find( 'td' ).eq( 4 ).html( scheduleHtml );
            $row.find( 'td' ).eq( 5 ).html( contractHtml );

            // ОБНОВЛЕНИЕ DATA-АТРИБУТА КНОПКИ ОТЧИСЛЕНИЯ:
            // Кнопка отчисления (.js-expel-student) хранит список зачислений в data-атрибуте
            // data-expel-enrollments в виде JSON-строки. После частичного отчисления нужно
            // обновить этот атрибут, чтобы при следующем клике модалка показала только
            // оставшиеся зачисления, а не все (включая уже отчисленные).
            // 
            // Формируем новый массив зачислений с нужными полями и сериализуем в JSON.
            const newEnrollments = remaining.map( r => ( {
                record_id:    r.record_id,
                group_id:     r.group_id,
                subject_name: r.subject_name,
                group_title:  r.group_title,
            } ) );

            // Обновляем атрибут через .attr() (не .data(), так как JSON должен быть в HTML-атрибуте).
            $row.find( '.js-expel-student' ).attr( 'data-expel-enrollments', JSON.stringify( newEnrollments ) );
            const transfer = $row.find( '.js-transfer-student' )[0];
            if ( transfer ) {
                const ids = new Set( remaining.map( record => Number( record.record_id ) ) );
                const records = JSON.parse( transfer.dataset.records ).filter( record => ids.has( record.id ) );
                if ( records.length ) transfer.dataset.records = JSON.stringify( records );
                else transfer.remove();
            }
        } );
    },

    /**
     * Обработка нажатия кнопки "Применить" массовых действий.
     * Маршрутизирует действие к соответствующему обработчику в зависимости от выбранного действия.
     *
     * @private
     * @memberof StudentsTable
     * @instance
     * @returns {void}
     */
    _applyBulk() {
        // Считываем выбранное действие из выпадающего списка массовых действий
        const action = $( '#js-bulk-action' ).val();

        // Маршрутизация: если выбран экспорт — вызываем обработчик экспорта и выходим
        if ( action === 'export' ) {
            this._applyBulkExport();
            return;
        }

        // Если действие не 'expel' — выходим (других массовых действий пока нет)
        if ( action !== 'expel' ) return;

        // Находим все отмеченные чекбоксы студентов
        const $checked = $( '.js-student-cb:checked' );
        if ( ! $checked.length ) return; // Если никто не выбран, выходим

        const students = [];
        $checked.each( (_, el) => {
            let enrollments = [];
            try {
                const raw = $(el).closest('tr').find('.js-expel-student').attr('data-expel-enrollments');
                if (raw) enrollments = JSON.parse(raw);
            } catch { /* Missing records must not authorize expulsion. */ }
            students.push({ id: $(el).val(), name: $(el).data('student-name') || '', enrollments });
        });
        ExpelModal.openBulk(students);
    },

    /**
     * Массовый экспорт PII-данных выбранных студентов.
     * Для каждого выбранного студента отправляет AJAX-запрос на генерацию файла экспорта
     * и инициирует скачивание через динамическое создание элемента <a>.
     *
     * ПАТТЕРН: Программное скачивание файла через <a>.
     * Браузеры не позволяют напрямую скачивать файлы через AJAX (ограничения безопасности).
     * Вместо этого сервер генерирует файл и возвращает URL для скачивания.
     * Мы создаем невидимый элемент <a>, устанавливаем его href на URL файла,
     // программно кликаем по нему (что инициирует скачивание), а затем удаляем элемент.
     *
     * ВАЖНО: при массовом экспорте браузер может заблокировать множественные скачивания.
     * Современные браузеры ограничивают количество автоматических скачиваний с одной страницы
     * (обычно 3-5 файлов). Пользователю может потребоваться разрешить скачивания в настройках.
     *
     * @private
     * @memberof StudentsTable
     * @instance
     * @returns {void}
     */
    _applyBulkExport() {
        const ids = [];
        $( '.js-student-cb:checked' ).each( ( _, el ) => {
            const personId = parseInt(
                $( el ).closest( 'tr' ).find( '.js-export-person' ).data( 'personId' ), 10
            );
            if ( personId ) ids.push( personId );
        } );

        if ( ! ids.length ) return;

        // Предупреждение о ПД и выбор режима паролей — в общем сервисе (A2).
        PiiExportService.exportStudents( ids );
    },

};
