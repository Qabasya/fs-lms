<?php
declare(strict_types=1);

namespace Inc\Enums\Access;

/**
 * Capability для административного доступа.
 *
 * @package Inc\Core\Config
 */
enum Capability: string {

	/** Existing WordPress right of authenticated learners. */
	case Read = 'read';

// ===== Администрирование =====

	/** Базовое право администратора WordPress для доступа к настройкам */
	case Admin = 'manage_options';

	/** Управление терминами таксономий — штатная WP-капабилити рубрик. */
	case ManageTerms = 'manage_categories';

	/** Штатное право WordPress на загрузку файлов в медиатеку. */
	case UploadFiles = 'upload_files';

	/** Право управления платформой LMS (административные страницы плагина) */
	case ManageLmsPlatform = 'manage_lms_platform';

	/**
	 * Право работы с разделом «Предметы»: таксономии предмета, типовые условия
	 * и шаблоны заданий, CRUD самого предмета, импорт/экспорт и перенос пакетом.
	 *
	 * Отдельное право, а не `Admin`/`ManageLmsPlatform`: раздел наполняет
	 * методист, которому нечего делать в остальной платформе (заявки, ПД,
	 * зачисление), и не должен требовать `manage_options` — с ним методист
	 * получил бы всю админку WordPress.
	 */
	case ManageSubjects = 'manage_lms_subjects';

	/** Право назначения LMS-ролей пользователям (только administrator) */
	case ManageLmsRoles = 'manage_lms_roles';

	// ===== Авторинг и проведение =====

	/** Право авторинга: создание/редактирование курсов, уроков, работ, контрольных, задач */
	case AuthorLmsCourses = 'author_lms_courses';

	/** Право управления статьями LMS */
	case ManageLmsArticles = 'manage_lms_articles';

	/** Назначение и смена курса обычной группы в КТП (методист). */
	case AssignGroupCourses = 'assign_lms_group_courses';

	/** Право проведения обучения (оценивание, журнал, расписание) */
	case ManageLmsTeaching = 'manage_lms_teaching';

	/** Право управления расписанием/заменами преподавателей (только офис, Эпик 5) */
	case ManageSchedule = 'manage_lms_schedule';

	// ===== Статистика =====

	/** Право просмотра статистики LMS */
	case ViewLMSStats = 'view_lms_stats';

	// ===== Управление заявками =====

	/** Право управления заявками на обучение */
	case ManageApplications = 'manage_applications';

	/** Право зачисления студентов */
	case EnrollStudent = 'enroll_student';

	// ===== PII (Персональные данные) =====

	/** Право просмотра персональных данных */
	case ViewPII = 'view_pii';

	/** Право экспорта персональных данных */
	case ExportPII = 'export_pii';

	/** Право управления данными о людях (создание, редактирование, удаление) */
	case ManagePersons = 'manage_persons';

	// ===== Экзамены =====

	/** Право управления проведениями экзаменов (создание, публикация, результаты) */
	case ManageExams = 'manage_lms_exams';

	/** Обезличенная методическая статистика экзаменов. */
	case ViewExamStats = 'view_lms_exam_stats';

	/** Право управления гостевыми заявками на экзамены */
	case ManageExamGuests = 'manage_lms_exam_guests';

	/** Право публикации результатов экзаменов */
	case ShareExamResults = 'share_lms_exam_results';

	/** Право разборки проблемных платежей гостей (очередь "Оплачено, требуется помощь") */
	case ResolveExamPayments = 'resolve_lms_exam_payments';
}
