/**
 * @module StudentPersonModalManager
 * @description Менеджер для управления модальным окном просмотра и редактирования данных студента.
 *              Отвечает за:
 *              - Отображение данных студента с маскированием персональных данных (PII)
 *              - Раскрытие полных данных по запросу администратора
 *              - Редактирование и сохранение изменений
 *              - Экспорт персональных данных в файл
 *              - Регенерацию пароля для связанного пользователя WordPress
 *              - Динамическую синхронизацию кнопки отчисления с актуальными зачислениями студента
 *              - Подписку на глобальные события системы (отчисление, частичное отчисление)
 *
 * @requires jQuery
 * @requires StudentPersonModal - UI-компонент модального окна
 */

import { userDirectoryRoot } from '../../../modules/user-directory-scope.js';
import { StudentPersonModal } from '../../../modals/enrollment/person/student-person-modal.js';
import { createPersonActions } from './person-modal-actions.js';
import { PiiExportService } from '../../../services/pii-export-service.js';

const $ = jQuery;

// Геттеры для глобальных переменных WordPress.
const NONCES   = () => fs_lms_applications_vars.nonces;
const ACTIONS  = () => fs_lms_vars.ajax_actions;
const AJAX_URL = () => fs_lms_vars.ajaxurl;

// AJAX-действия модалки; различия ролей — список полей и предложение нового пароля.
const actions = createPersonActions( StudentPersonModal, {
    editableFields: [
        'last_name', 'first_name', 'middle_name',
        'phone', 'email', 'birth_date',
        'login', 'password',
        'school',
        'doc_number', 'inn',
    ],
    offerRegenerate: true,
} );

/**
 * Основной объект-менеджер.
 * Методы с префиксом `_` — внутренние, не предназначены для вызова извне.
 */
export const StudentPersonModalManager = {

    /**
     * Флаг инициализации для предотвращения повторного навешивания обработчиков событий.
     * @private
     * @type {boolean}
     */
    _initialized: false,

    /**
     * Инициализация менеджера.
     * Точка входа, вызывается при загрузке страницы.
     */
    init() {
        // Защита от повторной инициализации (паттерн Singleton).
        // В сложных приложениях скрипты могут подгружаться несколько раз, 
        // и без этой проверки один клик вызовет 2, 3, 10 одинаковых действий.
        if ( this._initialized ) return;

        StudentPersonModal.init();

        // Дополнительная проверка: если сам UI-компонент не инициализировался, 
        // не навешиваем обработчики событий менеджера.
        // Это предотвращает ситуации, когда обработчики ссылаются на неинициализированный DOM.
        if ( ! StudentPersonModal._initialized ) return;

        this._initialized = true;
        this._bindEvents();
    },

    /**
     * Привязка обработчиков событий.
     * Используется неймспейсинг событий (например, 'click.spmm') для точечного управления обработчиками.
     * Это позволяет в будущем удалить только обработчики этого модуля через $( userDirectoryRoot() ).off('click.spmm'),
     * не затрагивая другие части системы.
     * @private
     */
    _bindEvents() {
        // Открытие модального окна при клике на кнопку просмотра студента.
        // Селектор [data-person-type="student"] гарантирует, что обработчик сработает 
        // только для студентов, а не для родителей (у которых person-type="parent").
        $( userDirectoryRoot() ).on( 'click.spmm', '.js-view-person[data-person-type="student"]', ( e ) => {
            e.preventDefault();
            this._openModal( $( e.currentTarget ) );
        } );

        // Раскрытие всех маскированных персональных данных (без перехода в режим редактирования)
        $( userDirectoryRoot() ).on( 'click.spmm_reveal', '#fs-student-person-modal .js-reveal-all', ( e ) => {
            e.preventDefault();
            this._revealAll();
        } );

        // Включение режима редактирования с предварительной загрузкой полных данных
        $( userDirectoryRoot() ).on( 'click.spmm_edit', '#fs-student-person-modal .js-pmm-edit', ( e ) => {
            e.preventDefault();
            this._startEditing();
        } );

        // Отмена редактирования и возврат к режиму просмотра
        $( userDirectoryRoot() ).on( 'click.spmm_cancel', '#fs-student-person-modal .js-pmm-cancel', ( e ) => {
            e.preventDefault();
            StudentPersonModal.setEditing( false );
        } );

        // Сохранение изменений данных студента
        $( userDirectoryRoot() ).on( 'click.spmm_save', '#fs-student-person-modal .js-pmm-save', ( e ) => {
            e.preventDefault();
            this._save();
        } );

        // Снятие блокировки входа аккаунта студента (после серии неверных паролей)
        $( userDirectoryRoot() ).on( 'click.spmm_unlock', '#fs-student-person-modal .js-pmm-unlock', ( e ) => {
            e.preventDefault();
            actions.unlockLogin( StudentPersonModal.getWpUserId(), $( e.currentTarget ) );
        } );

        // Экспорт персональных данных студента в файл
        $( userDirectoryRoot() ).on( 'click.spmm_export', '.js-export-person[data-person-type="student"]', ( e ) => {
            e.preventDefault();
            const personId = parseInt( $( e.currentTarget ).data( 'personId' ), 10 );
            if ( personId ) this._export( personId );
        } );

        // Подписка на кастомное событие полного отчисления студента.
        // Если студент отчислен полностью (не осталось ни одного зачисления), закрываем модалку.
        $( userDirectoryRoot() ).on( 'fs:student:expelled', () => {
            StudentPersonModal.close();
        } );

        // Подписка на событие частичного отчисления (удалено одно из нескольких зачислений).
        // Также закрываем модалку, так как данные устарели и требуют перезагрузки.
        $( userDirectoryRoot() ).on( 'fs:student:expel-partial', () => {
            StudentPersonModal.close();
        } );

        // Подписка на событие регенерации пароля (может быть вызвано из других частей системы).
        // Деструктуризация { wpUserId, $btn } извлекает параметры события.
        $( userDirectoryRoot() ).on( 'fs-lms:spm-regenerate-password', ( e, { wpUserId, $btn } ) => {
            this._regeneratePassword( wpUserId, $btn );
        } );
    },

    /**
     * Открытие модального окна с данными студента.
     * Сначала заполняет модалку базовыми данными из DOM (мгновенно),
     * затем загружает через AJAX дополнительные данные: расписание, маскированные PII,
     * список всех зачислений и логин.
     * @private
     * @param {jQuery} $btn - jQuery-объект кнопки, на которую нажали.
     */
    _openModal( $btn ) {
        const personId = parseInt( $btn.data( 'personId' ), 10 ) || 0;
        const wpUserId = parseInt( $btn.data( 'wpUserId' ), 10 ) || 0;

        // Извлекаем дополнительные данные из data-атрибутов строки таблицы.
        // Оператор || {} предотвращает ошибки, если атрибут отсутствует.
        const rowData  = $btn.closest( 'tr' ).data( 'enrollment' ) || {};

        // Сбрасываем состояние модалки перед открытием, чтобы очистить данные от предыдущего просмотра
        StudentPersonModal.reset();
        StudentPersonModal.setPersonId( personId );
        StudentPersonModal.setWpUserId( wpUserId );

        const studentName = $btn.data( 'displayName' ) || '';

        // ДИНАМИЧЕСКОЕ ОБНОВЛЕНИЕ DATA-АТРИБУТОВ КНОПКИ ОТЧИСЛЕНИЯ.
        // Это критически важный момент: кнопка отчисления находится ВНУТРИ модалки, 
        // и её data-атрибуты должны соответствовать текущему студенту.
        // 
        // ВАЖНО: используем И .data(), И .attr() одновременно.
        // - .data() обновляет внутренний кэш jQuery (используется при чтении через .data())
        // - .attr() обновляет реальный HTML-атрибут (используется при чтении через .attr() или в селекторах)
        // Если обновить только одно из двух, часть кода будет читать старые значения.
        $( '#fs-student-person-modal .js-expel-student' )
            .data( 'expel-student-id', wpUserId )
            .data( 'expel-student-name', studentName )
            .attr( 'data-expel-student-id', wpUserId )
            .attr( 'data-expel-student-name', studentName )
            .removeAttr( 'data-expel-enrollments' ); // Очищаем старые зачисления, загрузим новые через AJAX

        // МГНОВЕННОЕ ЗАПОЛНЕНИЕ: Сразу показываем данные из строки таблицы, 
        // не дожидаясь AJAX-запроса. Это создает ощущение мгновенного отклика интерфейса.
        // Пользователь видит модалку с данными за миллисекунды, а детальные данные подгружаются фоном.
        StudentPersonModal.fill( {
            display_name:  $btn.data( 'displayName' )      || '',
            last_name:     rowData.student_last_name        || '',
            first_name:    rowData.student_first_name       || '',
            middle_name:   rowData.student_middle_name      || '',
            email:         $btn.data( 'email' )             || '',
            login:         $btn.data( 'userLogin' )         || '',
            phone:         rowData.student_phone            || '',
            contract_no:   rowData.contract_no              || '',
            subject:       rowData.subject                  || '',
            group:         rowData.group                    || '',
            schedule:      rowData.schedule                 || '',
            school:        rowData.student_school           || '',
            grade:         String( rowData.student_grade    || '' ), // Явное преобразование в строку для безопасности типов
            birth_date:    rowData.student_birth_date       || '',
            guardian_name: rowData.guardian_full_name       || '',
        } );

        StudentPersonModal.open();

        // Если personId отсутствует (новый студент или тестовые данные), не делаем AJAX-запрос
        if ( ! personId ) return;

        // LAZY LOADING: Загружаем детальные данные только при открытии модалки.
        // Это оптимизирует производительность: не нужно загружать PII и расписание 
        // для всех студентов в таблице сразу.
        $.post( AJAX_URL(), {
            action:    ACTIONS().getPersonData,
            person_id: personId,
            security:  NONCES().manager,
        } ).done( ( res ) => {
            if ( ! res.success ) return;

            // Извлекаем массив зачислений и маскированные PII с fallback на пустые значения.
            // Оператор ?? (nullish coalescing) предпочтительнее || здесь, так как он различает 
            // null/undefined и другие falsy-значения (0, false, ''). Если, например, 
            // enrollments — это пустой массив [], оператор || заменил бы его на {}, 
            // а ?? оставит как есть.
            const enrollments = res.data.enrollments ?? [];
            const enr = enrollments[ 0 ] ?? {}; // Первое зачение — основное, отображается в шапке
            const pii = res.data.masked_pii ?? {};

            // Перезаполняем модалку более точными данными с сервера.
            // Это может перезаписать значения из rowData, если они отличаются 
            // (например, если данные в таблице были кэшированы и устарели).
            StudentPersonModal.fill( {
                last_name:     enr.last_name     ?? '',
                first_name:    enr.first_name    ?? '',
                middle_name:   enr.middle_name   ?? '',
                schedule:      enr.schedule      ?? '',
                subject:       enr.subject_name  ?? '',
                group:         enr.group_title   ?? '',
                contract_no:   enr.contract_no   ?? '',
                birth_date:    enr.birth_date    ?? '',
                school:        enr.school        ?? '',
                grade:         enr.grade         ?? '',
                doc_number:    pii.doc_number    ?? '',
                inn:           pii.inn           ?? '',
                phone:         pii.phone         ?? '',
                email:         res.data.email    ?? '',
                // Безопасное извлечение имени представителя из массива.
                // Цепочка (res.data.representatives ?? [])[0]?.name предотвращает ошибки, 
                // если representatives — undefined или пустой массив.
                guardian_name: ( res.data.representatives ?? [] )[ 0 ]?.name ?? '',
                login:         res.data.login    ?? '',
                password:      res.data.password ?? '',
            } );

            // ДОПОЛНИТЕЛЬНЫЕ ЗАЧИСЛЕНИЯ: Если у студента несколько предметов (2+), 
            // бэкенд возвращает их все в массиве enrollments. Первое мы уже отобразили в шапке, 
            // остальные добавляем отдельными строками через специальный метод модалки.
            // Метод .slice(1) создает копию массива без первого элемента.
            enrollments.slice( 1 ).forEach( ( e ) => {
                StudentPersonModal.addEnrollmentRow( {
                    contract_no: e.contract_no  ?? '',
                    subject:     e.subject_name ?? '',
                    group:       e.group_title  ?? '',
                    schedule:    e.schedule     ?? '',
                } );
            } );

            // СИНХРОНИЗАЦИЯ КНОПКИ ОТЧИСЛЕНИЯ: Формируем массив активных зачислений 
            // и сериализуем его в JSON для передачи через data-атрибут.
            // Это позволяет модулю ExpelModalManager знать, какие именно зачисления 
            // можно удалить, и показывать пользователю список при подтверждении.
            const activeEnrollments = enrollments.map( ( e ) => ( {
                record_id:    e.record_id,
                subject_name: e.subject_name ?? '',
                group_title:  e.group_title  ?? '',
            } ) );

            // Обновляем data-атрибут кнопки отчисления.
            // Здесь используем только .attr(), так как JSON.stringify всегда возвращает строку, 
            // и .data() в данном случае не нужен — значение будет прочитано через .attr() в ExpelModalManager.
            $( '#fs-student-person-modal .js-expel-student' )
                .attr( 'data-expel-enrollments', JSON.stringify( activeEnrollments ) );
        } );
    },

    /**
     * Включение режима редактирования с предварительной загрузкой полных (немаскированных) данных.
     * Параллельно запрашивает PII и учетные данные пользователя WordPress.
     * @private
     */
    _startEditing() {
        actions.startEditing();
    },

    /**
     * Раскрытие всех маскированных данных без включения режима редактирования.
     * Используется для просмотра полных данных без возможности их изменения.
     * @private
     */
    _revealAll() {
        actions.revealAll();
    },

    /**
     * Сохранение изменений данных студента.
     * Фильтрует поля перед отправкой, исключая маскированные значения и неразрешенные поля.
     * @private
     */
    _save() {
        actions.save();
    },

    /**
     * Экспорт персональных данных студента в файл.
     * Получает URL для скачивания и перенаправляет браузер на него.
     * @private
     * @param {number} personId - ID студента.
     */
    _export( personId ) {
        if ( ! personId ) return;

        // Единичный экспорт идёт через тот же сервис, что и массовый: одно
        // предупреждение о ПД и один флаг паролей на все точки выгрузки (A2).
        PiiExportService.exportStudents( [ personId ] );
    },

    /**
     * Регенерация пароля для связанного пользователя WordPress.
     * @private
     * @param {number} wpUserId - ID пользователя WordPress.
     * @param {jQuery} $btn - jQuery-объект кнопки, на которую нажали.
     */
    _regeneratePassword( wpUserId, $btn ) {
        actions.regeneratePassword( wpUserId, $btn );
    },
};