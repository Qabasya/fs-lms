<?php
declare(strict_types=1);

namespace Inc\Enums\Settings;

/**
 * Enum OptionName
 *
 * Имена опций WordPress для хранения данных плагина.
 *
 * @package Inc\Enums
 *
 * ### Основные обязанности:
 *
 * 1. **Централизованное хранение ключей опций** — все названия опций в одном месте.
 * 2. **Предотвращение дублирования строк** — единый источник истины для ключей.
 *
 * ### Архитектурная роль:
 *
 * Используется в репозиториях (SubjectsRepository, TaxonomyRepository, SettingsRepository и др.)
 * для получения имени опции при вызовах get_option(), update_option(), delete_option().
 */
enum OptionName: string {
	/** Префикс отдельных постоянных блокировок входа; суффикс — хеш идентификатора. */
	case LoginBlockPrefix = 'fs_lms_login_block_';
	/** Суточная база сравнения мест рейтинга, без автозагрузки. */
	case RankingSnapshot = 'fs_lms_ranking_snapshot';

	/** Опция для хранения списка предметов. */
	case Subjects = 'fs_lms_subjects_list';
	/** Internal rollout switch: enable only after staff assignment audit and endpoint coverage. */
	case StaffSubjectAccess = 'fs_lms_staff_subject_access';

	/** Опция для хранения привязок заданий к шаблонам метабоксов. */
	case Metaboxes = 'fs_lms_custom_metaboxes';

	/** Опция для хранения пользовательских таксономий. */
	case Taxonomy = 'fs_lms_custom_taxonomies';

	/** Опция для хранения типовых условий (boilerplate) заданий. */
	case Boilerplate = 'fs_lms_task_type_boilerplates';

	/** Опция для хранения учебных периодов. */
	case AcademicPeriods = 'fs_lms_academic_periods';

	/** Опция для хранения групп студентов. */
	case StudentGroups = 'fs_lms_student_groups';

	/** Опция для хранения мета-данных привязки студентов к периодам. */
	case StudentPeriodMeta = 'fs_lms_student_period_meta';

	/** Версия схемы БД */
	case SchemaVersion = 'fs_lms_schema_version';

	/** Версия обеспечения гостевых страниц экзаменов. */
	case ExamPagesVersion = 'fs_lms_exam_pages_version';

	/** Версия набора capabilities — пересинхронизация ролей при изменении. */
	case CapsVersion = 'fs_lms_caps_version';

	/** Шаблоны email-писем (редактируются в настройках плагина) */
	case EmailTemplates = 'fs_lms_email_templates';

	/** Определения согласий: [key => ['name' => string, 'page_id' => int]] */
	case ConsentDefinitions = 'fs_lms_consent_definitions';

	/** Конфигурация плагина: DaData-токен, тест-окружение, OTP bypass-код */
	case PluginConfig = 'fs_lms_plugin_config';

	/** Снимки дополнительных работ для рейтинга. */
	case RankingAssignmentSnapshots = 'fs_lms_ranking_assignment_snapshots';

	/** Аватары предметов и групп: ['subject' => [key => attachment_id], 'group' => [id => attachment_id]] */
	case Avatars = 'fs_lms_avatars';

	/** Политика доступа после отчисления: 'retain' (default) | 'block' */
	case ExpulsionRetentionPolicy = 'fs_lms_expulsion_retention_policy';

	/** Страницы лендинга предмета: [subject_key => [page_type => page_id]] */
	case SubjectPages = 'fs_lms_subject_pages';

	/** Состояние архива журналов: последний скачанный архив (граница, объём, ID) и факт очистки */
	case LogArchiveState = 'fs_lms_log_archive_state';

	/** Центр печати — программа и цена предмета для договора: [subject_key => ['program' => ..., 'price' => ...]] */
	case PrintPrograms = 'fs_lms_print_programs';
}
