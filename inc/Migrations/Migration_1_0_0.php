<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

/**
 * Class Migration_1_0_0
 *
 * Монолитная миграция. Разворачивает полную схему плагина (25 таблиц) одним
 * прогоном — целевая точка для установки с нуля (боевых установок со старой
 * схемой нет, цепочку версий можно схлопнуть). Апгрейд-путь для ранее
 * задеплоенных dev-установок (Cleanup-блок ALTER'ов, версионные миграции
 * `Migration_1_1_0`/`AssessmentAnswerUniqueMigration`) снят вместе с ними.
 *
 * @package Inc\Migrations
 *
 * ### Таблицы:
 *
 * - **persons**            — идентификация (ФИО plain, роль, дата рождения)
 * - **person_documents**   — весь PII зашифрован (email, phone, doc, inn, address)
 * - **groups**              — группы; заменяет матрицу из wp_options
 * - **applications**        — заявки на обучение (двухэтапный OTP-флоу)
 * - **student_records**     — факт обучения (зачисление + отчисление + связь родитель→ученик)
 * - **consents**             — согласия на обработку ПДн
 * - **entity_audit_log**     — журнал действий с сущностями
 * - **audit_log**            — журнал действий (зачисление)
 * - **pii_access_log**       — журнал доступа к PII
 * - **export_log**           — журнал экспорта CSV
 * - **data_change_log**      — журнал изменений данных (PII зашифрован)
 * - **consent_change_log**   — журнал изменений согласий
 * - **email_log**            — журнал отправки писем
 * - **auth_log**             — журнал аутентификации
 * - **group_lessons**        — программа группы
 * - **learning_events**      — лента доменных событий обучения
 * - **submissions**          — сдачи работ
 * - **assessment_attempts**  — попытки контрольных / экзаменов
 * - **assessment_answers**   — ответы на задания контрольной
 * - **lesson_progress**      — прохождение шагов урока
 * - **task_attempts**        — история попыток задания
 * - **work_task_checks**     — проверки ответа кнопкой внутри работы (до сдачи)
 * - **attendance**           — посещаемость занятий
 * - **substitutions**        — замены преподавателя
 * - **rooms**                — кабинеты/аудитории
 * - **notifications**        — in-app уведомления кабинета
 * - **exam_\***              — 15 таблиц экзаменов вне курса: проведения, сеансы, участники, участия, записи, источники,
 *                              ключи доступа, гостевые сессии, отчёты школе, outbox, ключи операций, заявки гостей, оплаты,
 *                              ручные разборы. Схема — `Migration_1_0_84::examDdl()` (одна на установку с нуля и на апгрейд)
 */
class Migration_1_0_0 implements MigrationInterface {

	public function __construct() {}

	public function up(): void {
		global $wpdb;

		$cc = $wpdb->get_charset_collate();

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		// ===== 1. persons — идентификация (нечувствительные данные) =====
		$persons = TableName::Persons->prefixed();
		dbDelta(
			"CREATE TABLE $persons (
			id          int unsigned        NOT NULL AUTO_INCREMENT,
			wp_user_id  bigint(20) unsigned DEFAULT NULL,
			last_name   varchar(100)        NOT NULL,
			first_name  varchar(100)        NOT NULL,
			middle_name varchar(100)        DEFAULT NULL,
			birth_date  date                DEFAULT NULL,
			is_student  tinyint(1)          NOT NULL DEFAULT 0,
			school      varchar(255)        DEFAULT NULL,
			grade       varchar(10)         DEFAULT NULL,
			expelled_at datetime            DEFAULT NULL,
			created_at  datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at  datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY wp_user_id (wp_user_id),
			KEY is_student (is_student),
			KEY expelled_at (expelled_at)
		) $cc;"
		);

		// ===== 2. person_documents — весь PII =====
		$person_documents = TableName::PersonDocuments->prefixed();
		dbDelta(
			"CREATE TABLE $person_documents (
			id                int unsigned NOT NULL AUTO_INCREMENT,
			person_id         int unsigned NOT NULL,
			email_enc         blob         DEFAULT NULL,
			email_hash        char(64)     DEFAULT NULL,
			phone_enc         blob         DEFAULT NULL,
			phone_hash        char(64)     DEFAULT NULL,
			doc_type          varchar(30)  DEFAULT NULL,
			doc_number_enc    blob         DEFAULT NULL,
			doc_number_hash   char(64)     DEFAULT NULL,
			doc_issued_by_enc blob         DEFAULT NULL,
			doc_issued_date   date         DEFAULT NULL,
			inn_enc           blob         DEFAULT NULL,
			inn_hash          char(64)     DEFAULT NULL,
			address_enc       blob         DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY person_id (person_id),
			KEY email_hash (email_hash),
			KEY phone_hash (phone_hash),
			KEY doc_number_hash (doc_number_hash),
			KEY inn_hash (inn_hash)
		) $cc;"
		);

		// ===== 3. groups — группы (заменяет матрицу wp_options) =====
		$groups = TableName::Groups->prefixed();
		dbDelta(
			"CREATE TABLE $groups (
			id                 smallint unsigned NOT NULL AUTO_INCREMENT,
			subject_key        varchar(50)       NOT NULL,
			academic_period_id varchar(50)       NOT NULL,
			name               varchar(255)      NOT NULL,
			teacher_id         int unsigned      DEFAULT NULL,
			meetings           json              DEFAULT NULL,
			program_locked_at  datetime          DEFAULT NULL,
			access_mode        enum('scheduled','open','individual') NOT NULL DEFAULT 'scheduled',
			is_shared          tinyint(1)        NOT NULL DEFAULT 0,
			individual_schedule_fixed tinyint(1) NOT NULL DEFAULT 0,
			self_paced_course_id bigint(20) unsigned DEFAULT NULL,
			created_at         datetime          NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at         datetime          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			deleted_at         datetime          DEFAULT NULL,
			course_id          bigint(20) unsigned DEFAULT NULL,
			room_id            int unsigned      DEFAULT NULL,
			broadcast_url      varchar(1000)     DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY subject_key (subject_key),
			KEY academic_period_id (academic_period_id),
			UNIQUE KEY self_paced_course (self_paced_course_id),
			KEY teacher_id (teacher_id)
		) $cc;"
		);

		// ===== 4. applications — заявки на обучение =====
		$applications = TableName::Applications->prefixed();
		dbDelta(
			"CREATE TABLE $applications (
			id                   int unsigned                                                              NOT NULL AUTO_INCREMENT,
			student_person_id    int unsigned                                                              DEFAULT NULL,
			parent_person_id     int unsigned                                                              DEFAULT NULL,
			status               enum('pending_parent','ready_for_review','enrolling','converted','expired','trash') NOT NULL,
			subject_key          varchar(50)                                                               DEFAULT NULL,
			join_code_hash       char(64)                                                                  DEFAULT NULL,
			join_code_enc        blob                                                                      DEFAULT NULL,
			join_code_expires_at datetime                                                                  DEFAULT NULL,
			expires_at           datetime                                                                  DEFAULT NULL,
			trial_owner          tinyint(1)                                                                NOT NULL DEFAULT 0,
			student_email_hash   char(64)                                                                  DEFAULT NULL,
			username_hash        char(64)                                                                  DEFAULT NULL,
			student_data_enc     longblob                                                                  DEFAULT NULL,
			parent_data_enc      longblob                                                                  DEFAULT NULL,
			converted_record_id  int unsigned                                                              DEFAULT NULL,
			parent_submitted_ip  varbinary(16)                                                             DEFAULT NULL,
			parent_submitted_ua  varchar(500)                                                              DEFAULT NULL,
			reviewed_by_user_id  bigint(20) unsigned                                                       DEFAULT NULL,
			created_at           datetime                                                                  NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at           datetime                                                                  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY student_person_id (student_person_id),
			KEY parent_person_id (parent_person_id),
			KEY status (status),
			KEY subject_key (subject_key),
			KEY join_code_hash (join_code_hash),
			KEY student_email_hash (student_email_hash),
			KEY username_hash (username_hash)
		) $cc;"
		);

		// ===== 5. student_records — факт обучения (зачисление + отчисление + связь родитель→ученик) =====
		$student_records = TableName::StudentRecords->prefixed();
		dbDelta(
			"CREATE TABLE $student_records (
			id                  int unsigned        NOT NULL AUTO_INCREMENT,
			student_person_id   int unsigned        NOT NULL,
			parent_person_id    int unsigned        NOT NULL,
			group_id             smallint unsigned   NOT NULL,
			snapshot_last_name   varchar(100)        NOT NULL DEFAULT '',
			snapshot_first_name  varchar(100)        NOT NULL DEFAULT '',
			snapshot_middle_name varchar(100)        DEFAULT NULL,
			snapshot_school      varchar(255)        DEFAULT NULL,
			snapshot_grade       varchar(10)         DEFAULT NULL,
			contract_no          varchar(50)         DEFAULT NULL,
			contract_date       date                DEFAULT NULL,
			order_no            varchar(50)         DEFAULT NULL,
			order_date          date                DEFAULT NULL,
			status              enum('active','finished','expelled','transferred') NOT NULL DEFAULT 'active',
			is_trial            tinyint(1)          NOT NULL DEFAULT 0,
			self_paced_basis_subject varchar(191) DEFAULT NULL,
			enrolled_at        datetime            NOT NULL,
			enrolled_by_user_id bigint(20) unsigned DEFAULT NULL,
			expelled_at         datetime            DEFAULT NULL,
			expelled_by_user_id bigint(20) unsigned DEFAULT NULL,
			expel_reason        varchar(500)        DEFAULT NULL,
			created_at          datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at          datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY student_person_id (student_person_id),
			KEY parent_person_id (parent_person_id),
			KEY group_id (group_id),
			KEY status (status),
			KEY enrolled_at (enrolled_at),
			KEY expelled_at (expelled_at)
		) $cc;"
		);

		// ===== 6. consents — согласия на обработку ПДн =====
		$consents = TableName::Consents->prefixed();
		dbDelta(
			"CREATE TABLE $consents (
			id                   int unsigned        NOT NULL AUTO_INCREMENT,
			application_id       int unsigned        DEFAULT NULL,
			person_id            int unsigned        DEFAULT NULL,
			subject_role         varchar(20)         NOT NULL,
			consent_type         varchar(50)         NOT NULL,
			version              varchar(64)         NOT NULL,
			document_hash        varchar(64)         NOT NULL DEFAULT '',
			ip_address           varchar(45)         NOT NULL,
			user_agent           varchar(500)        NOT NULL DEFAULT '',
			accepted_at          datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			valid_until          datetime            DEFAULT NULL,
			withdrawn_at         datetime            DEFAULT NULL,
			withdrawn_reason     text                DEFAULT NULL,
			signed_for_person_id int unsigned        DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY application_id (application_id),
			KEY person_id (person_id),
			KEY consent_type (consent_type),
			KEY signed_for_person_id (signed_for_person_id)
		) $cc;"
		);

		// ===== 7. entity_audit_log — журнал действий с сущностями =====
		$entity_audit_log = TableName::EntityAuditLog->prefixed();
		dbDelta(
			"CREATE TABLE $entity_audit_log (
			id            int unsigned        NOT NULL AUTO_INCREMENT,
			actor_user_id bigint(20) unsigned DEFAULT NULL,
			actor_role    varchar(50)         DEFAULT NULL,
			operation     varchar(10)         NOT NULL,
			entity_type   varchar(30)         NOT NULL,
			entity_id     varchar(100)         DEFAULT NULL,
			old_label     varchar(255)        DEFAULT NULL,
			actor_ip      varchar(45)         NOT NULL DEFAULT '',
			created_at    datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY actor_user_id (actor_user_id),
			KEY operation (operation),
			KEY entity_combined (entity_type, entity_id)
		) $cc;"
		);

		// ===== 8. audit_log — журнал действий зачисления =====
		$audit_log = TableName::AuditLog->prefixed();
		dbDelta(
			"CREATE TABLE $audit_log (
			id            int unsigned        NOT NULL AUTO_INCREMENT,
			actor_user_id bigint(20) unsigned DEFAULT NULL,
			actor_role    varchar(50)         DEFAULT NULL,
			action        varchar(100)        NOT NULL,
			target_type   varchar(50)         DEFAULT NULL,
			target_id     int unsigned        DEFAULT NULL,
			details_json  longtext            DEFAULT NULL,
			actor_ip      varchar(45)         NOT NULL,
			actor_ua      text                DEFAULT NULL,
			created_at    datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY actor_user_id (actor_user_id),
			KEY action (action),
			KEY target_combined (target_type, target_id)
		) $cc;"
		);

		// ===== 9. pii_access_log — журнал доступа к ПДн =====
		$pii_access_log = TableName::PiiAccessLog->prefixed();
		dbDelta(
			"CREATE TABLE $pii_access_log (
			id             int unsigned        NOT NULL AUTO_INCREMENT,
			actor_user_id  bigint(20) unsigned NOT NULL,
			actor_role     varchar(50)         DEFAULT NULL,
			person_id      int unsigned        NOT NULL,
			fields_accessed text               NOT NULL,
			access_reason  varchar(255)        NOT NULL,
			actor_ip       varchar(45)         NOT NULL,
			actor_ua       text                DEFAULT NULL,
			created_at     datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY actor_user_id (actor_user_id),
			KEY person_id (person_id)
		) $cc;"
		);

		// ===== 10. export_log — журнал экспорта CSV =====
		$export_log = TableName::ExportLog->prefixed();
		dbDelta(
			"CREATE TABLE $export_log (
			id              int unsigned        NOT NULL AUTO_INCREMENT,
			actor_user_id   bigint(20) unsigned NOT NULL,
			actor_role      varchar(50)         DEFAULT NULL,
			operation_type  varchar(10)         NOT NULL DEFAULT 'export',
			data_type       varchar(50)         NOT NULL,
			action_type     varchar(20)         NOT NULL,
			target_ids_json text                DEFAULT NULL,
			actor_ip        varchar(45)         NOT NULL DEFAULT '',
			actor_ua        text                DEFAULT NULL,
			created_at      datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY actor_user_id (actor_user_id),
			KEY data_type (data_type)
		) $cc;"
		);

		// ===== 11. data_change_log — журнал изменений данных (PII зашифрован) =====
		$data_change_log = TableName::DataChangeLog->prefixed();
		dbDelta(
			"CREATE TABLE $data_change_log (
			id               int unsigned        NOT NULL AUTO_INCREMENT,
			actor_user_id    bigint(20) unsigned NOT NULL,
			actor_role       varchar(50)         DEFAULT NULL,
			target_person_id int unsigned        NOT NULL,
			field_name       varchar(100)        NOT NULL,
			old_value_enc    blob                DEFAULT NULL,
			new_value_enc    blob                DEFAULT NULL,
			created_at       datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY actor_user_id (actor_user_id),
			KEY target_person_id (target_person_id)
		) $cc;"
		);

		// ===== 12. consent_change_log — журнал изменений согласий =====
		$consent_change_log = TableName::ConsentChangeLog->prefixed();
		dbDelta(
			"CREATE TABLE $consent_change_log (
			id            int unsigned        NOT NULL AUTO_INCREMENT,
			actor_user_id bigint(20) unsigned DEFAULT NULL,
			actor_role    varchar(50)         DEFAULT NULL,
			person_id     int unsigned        DEFAULT NULL,
			consent_type  varchar(50)         NOT NULL,
			old_hash      varchar(64)         DEFAULT NULL,
			new_hash      varchar(64)         DEFAULT NULL,
			actor_ip      varchar(45)         DEFAULT NULL,
			actor_ua      text                DEFAULT NULL,
			created_at    datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY person_id (person_id),
			KEY consent_type (consent_type)
		) $cc;"
		);

		// ===== 13. email_log — журнал отправки писем =====
		$email_log = TableName::EmailLog->prefixed();
		dbDelta(
			"CREATE TABLE $email_log (
			id               int unsigned        NOT NULL AUTO_INCREMENT,
			actor_user_id    bigint(20) unsigned DEFAULT NULL,
			actor_role       varchar(50)         DEFAULT NULL,
			email_type       varchar(50)         NOT NULL,
			target_person_id int unsigned        DEFAULT NULL,
			recipient_email  varchar(255)        DEFAULT NULL,
			status           varchar(10)         NOT NULL,
			error_message    text                DEFAULT NULL,
			created_at       datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY email_type (email_type),
			KEY status (status)
		) $cc;"
		);

		// ===== 14. auth_log — журнал аутентификации =====
		$auth_log = TableName::AuthLog->prefixed();
		dbDelta(
			"CREATE TABLE $auth_log (
			id               int unsigned NOT NULL AUTO_INCREMENT,
			login_identifier varchar(255) DEFAULT NULL,
			action           varchar(50)  NOT NULL,
			result           varchar(10)  NOT NULL,
			reason           varchar(50)  DEFAULT NULL,
			details          text         DEFAULT NULL,
			actor_ip         varchar(45)  NOT NULL,
			actor_ua         text         DEFAULT NULL,
			created_at       datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY action (action),
			KEY result (result)
		) $cc;"
		);

		// ===== 14a. error_log — журнал ошибок пользователей (Migration_1_0_33) =====
		dbDelta( Migration_1_0_33::errorLogDdl( $cc ) );

		// ===== 14b. content_reports — «Нашли ошибку?» на страницах заданий и статей (Migration_1_0_83) =====
		dbDelta( Migration_1_0_83::contentReportDdl( $cc ) );

		// ===== 14c. exam_log — журнал «Экзамены» (Migration_1_0_89) =====
		dbDelta( Migration_1_0_89::examLogDdl( $cc ) );

		// ===== 15. group_lessons — программа группы (Этап 2) =====
		$group_lessons = TableName::GroupLessons->prefixed();
		dbDelta(
			"CREATE TABLE $group_lessons (
			id                 int unsigned        NOT NULL AUTO_INCREMENT,
			group_id           smallint unsigned   NOT NULL,
			lesson_id          bigint unsigned     DEFAULT NULL,
			label              varchar(150)        DEFAULT NULL,
			position           smallint unsigned   NOT NULL DEFAULT 0,
			work_ids_snapshot  longtext            DEFAULT NULL,
			extra_work_ids     longtext            DEFAULT NULL,
			scheduled_at       datetime            DEFAULT NULL,
			ends_at            datetime            DEFAULT NULL,
			is_pinned          tinyint(1)          NOT NULL DEFAULT 0,
			teacher_user_id    bigint(20) unsigned DEFAULT NULL,
			kind               enum('group','individual') NOT NULL DEFAULT 'group',
			status             enum('scheduled','held','cancelled','moved') NOT NULL DEFAULT 'scheduled',
			student_person_id  int unsigned        DEFAULT NULL,
			room_id            int unsigned        DEFAULT NULL,
			continued_from_id  int unsigned        DEFAULT NULL,
			visibility         enum('hidden','open','archived') NOT NULL DEFAULT 'hidden',
			opened_at          datetime            DEFAULT NULL,
			homework_due_at    datetime            DEFAULT NULL,
			allow_late         tinyint(1)          NOT NULL DEFAULT 1,
			work_deadlines     json                DEFAULT NULL,
			recording_url      varchar(1000)       DEFAULT NULL,
			recording_link     varchar(1000)       DEFAULT NULL,
			recording_skipped  tinyint(1)          NOT NULL DEFAULT 0,
			extra_key          varchar(32)         DEFAULT NULL,
			broadcast_url      varchar(1000)       DEFAULT NULL,
			broadcast_disabled tinyint(1)          NOT NULL DEFAULT 0,
			created_by_user_id bigint(20) unsigned DEFAULT NULL,
			updated_by_user_id bigint(20) unsigned DEFAULT NULL,
			created_at         datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at         datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			step_settings_overrides json           DEFAULT NULL,
			PRIMARY KEY (id),
			KEY group_id (group_id),
			KEY lesson_id (lesson_id),
			KEY group_position (group_id, position),
			KEY kind_student (kind, student_person_id)
		) $cc;"
		);

		// ===== 16. learning_events — лента доменных событий обучения (Этап 2) =====
		$learning_events = TableName::LearningEvents->prefixed();
		dbDelta(
			"CREATE TABLE $learning_events (
			id            int unsigned        NOT NULL AUTO_INCREMENT,
			subject_key   varchar(50)         DEFAULT NULL,
			group_id      smallint unsigned   DEFAULT NULL,
			actor_user_id bigint(20) unsigned DEFAULT NULL,
			actor_role    varchar(50)         DEFAULT NULL,
			action        varchar(40)         NOT NULL,
			entity_type   varchar(30)         DEFAULT NULL,
			entity_id     varchar(100)        DEFAULT NULL,
			is_public     tinyint(1)          NOT NULL DEFAULT 1,
			created_at    datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY group_created (group_id, created_at),
			KEY subject_created (subject_key, created_at),
			KEY actor_user_id (actor_user_id)
		) $cc;"
		);

		// ===== 17. submissions — сдачи работ (Этап 3) =====
		$submissions = TableName::Submissions->prefixed();
		dbDelta(
			"CREATE TABLE $submissions (
			id                  int unsigned         NOT NULL AUTO_INCREMENT,
			student_person_id   int unsigned         NOT NULL,
			group_lesson_id     int unsigned         NOT NULL,
			work_id             bigint unsigned      NOT NULL,
			work_type           enum('practice','independent','homework','survey') NOT NULL,
			task_id             bigint unsigned      DEFAULT NULL,
			answer_text         longtext             DEFAULT NULL,
			attachment_id       bigint unsigned      DEFAULT NULL,
			due_at              datetime             DEFAULT NULL,
			status              enum('assigned','submitted','pending_review','graded','returned') NOT NULL DEFAULT 'assigned',
			score               decimal(6,2)         DEFAULT NULL,
			max_score           decimal(6,2)         DEFAULT NULL,
			feedback            text                 DEFAULT NULL,
			graded_by_user_id   bigint unsigned      DEFAULT NULL,
			submitted_at        datetime             DEFAULT NULL,
			graded_at           datetime             DEFAULT NULL,
			attempt_count       smallint unsigned    NOT NULL DEFAULT 0,
			duration_sec        int unsigned         DEFAULT NULL,
			created_at          datetime             NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at          datetime             NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY student_person_id (student_person_id),
			KEY group_lesson_id (group_lesson_id),
			KEY status (status)
		) $cc;"
		);

		// ===== 18. assessment_attempts — попытки контрольных / экзаменов (Этап 4) =====
		// approved_at/approved_by_user_id (сокрытие ответов до подтверждения, D18):
		// независимый флаг «учитель подтвердил результат», НЕ синоним status=graded —
		// у ЕГЭ (без ручной проверки) graded наступает сразу при сдаче, approved_at
		// требует отдельного явного действия учителя. См. AttemptRevealPolicy.
		$assessment_attempts = TableName::AssessmentAttempts->prefixed();
		dbDelta(
			"CREATE TABLE $assessment_attempts (
			id                  int unsigned         NOT NULL AUTO_INCREMENT,
			assessment_id       bigint unsigned      NOT NULL,
			student_person_id   int unsigned         DEFAULT NULL,
			group_id            smallint unsigned    DEFAULT NULL,
			group_lesson_id     int unsigned         DEFAULT NULL,
			exam_participation_id int unsigned       DEFAULT NULL,
			exam_registration_id  int unsigned       DEFAULT NULL,
			attempt_number      smallint unsigned    NOT NULL,
			started_at          datetime             NOT NULL,
			deadline_at         datetime             NOT NULL,
			submitted_at        datetime             DEFAULT NULL,
			status              enum('in_progress','submitted','graded','expired') NOT NULL DEFAULT 'in_progress',
			total_score         decimal(6,2)         DEFAULT NULL,
			max_score           decimal(6,2)         DEFAULT NULL,
			graded_by_user_id   bigint unsigned      DEFAULT NULL,
			approved_at         datetime             DEFAULT NULL,
			approved_by_user_id bigint unsigned      DEFAULT NULL,
			result_version      int unsigned         NOT NULL DEFAULT 0,
			created_at          datetime             NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at          datetime             NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY attempt (assessment_id, student_person_id, attempt_number),
			UNIQUE KEY exam_participation (exam_participation_id),
			KEY assessment_id (assessment_id),
			KEY student_person_id (student_person_id),
			KEY status (status)
		) $cc;"
		);

		// ===== 19. assessment_answers — ответы на задания контрольной (Этап 4) =====
		$assessment_answers = TableName::AssessmentAnswers->prefixed();
		dbDelta(
			"CREATE TABLE $assessment_answers (
			id                  int unsigned    NOT NULL AUTO_INCREMENT,
			attempt_id          int unsigned    NOT NULL,
			task_id             bigint unsigned NOT NULL,
			answer_text         longtext        DEFAULT NULL,
			is_correct          tinyint(1)      DEFAULT NULL,
			score               decimal(6,2)    DEFAULT NULL,
			max_score           decimal(6,2)    DEFAULT NULL,
			grader_note         text            DEFAULT NULL,
			graded_by_user_id   bigint unsigned DEFAULT NULL,
			graded_at           datetime        DEFAULT NULL,
			criteria_scores     json            DEFAULT NULL,
			first_answered_at   datetime        DEFAULT NULL,
			answered_at         datetime        DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY attempt_task (attempt_id,task_id),
			KEY task_id (task_id)
		) $cc;"
		);

		// ===== 20. lesson_progress — прохождение шагов урока (Этап 1.5, ★) =====
		$lesson_progress = TableName::LessonProgress->prefixed();
		dbDelta(
			"CREATE TABLE $lesson_progress (
			id                  int unsigned    NOT NULL AUTO_INCREMENT,
			student_person_id   int unsigned    NOT NULL,
			group_lesson_id     int unsigned    NOT NULL,
			lesson_id           bigint unsigned NOT NULL,
			step_key            varchar(64)     NOT NULL,
			status              enum('locked','available','viewed','completed','failed') NOT NULL DEFAULT 'locked',
			completed_at        datetime        DEFAULT NULL,
			created_at          datetime        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at          datetime        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY step (student_person_id, group_lesson_id, step_key),
			KEY group_lesson_id (group_lesson_id),
			KEY student_lesson (student_person_id, lesson_id)
		) $cc;"
		);

		// ===== 21. task_attempts — история попыток задания (Этап 6) =====
		$task_attempts = TableName::TaskAttempts->prefixed();
		dbDelta(
			"CREATE TABLE $task_attempts (
			id                int unsigned     NOT NULL AUTO_INCREMENT,
			student_person_id int unsigned     NOT NULL,
			group_lesson_id   int unsigned     NOT NULL,
			step_key          varchar(64)      NOT NULL,
			task_id           bigint unsigned  NOT NULL,
			attempt_number    tinyint unsigned NOT NULL DEFAULT 1,
			answer            json             DEFAULT NULL,
			is_correct        tinyint(1)       DEFAULT NULL,
			score             decimal(5,2)     DEFAULT NULL,
			max_score         decimal(5,2)     DEFAULT NULL,
			item_feedback     json             DEFAULT NULL,
			duration_sec      int unsigned     DEFAULT NULL,
			answered_at       datetime         DEFAULT NULL,
			first_answer_sec  int unsigned     DEFAULT NULL,
			last_answer_sec   int unsigned     DEFAULT NULL,
			created_at        datetime         NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY student_step (student_person_id, group_lesson_id, step_key),
			KEY task_id (task_id)
		) $cc;"
		);

		// ===== 21а. work_task_checks — проверка ответа кнопкой внутри работы =====
		$work_task_checks = TableName::WorkTaskChecks->prefixed();
		dbDelta(
			"CREATE TABLE $work_task_checks (
			id                bigint unsigned  NOT NULL AUTO_INCREMENT,
			student_person_id int unsigned     NOT NULL,
			group_lesson_id   int unsigned     NOT NULL,
			work_id           bigint unsigned  NOT NULL,
			task_id           bigint unsigned  NOT NULL,
			round             smallint unsigned NOT NULL DEFAULT 1,
			answer            json             DEFAULT NULL,
			is_correct        tinyint(1)       NOT NULL DEFAULT 0,
			created_at        datetime         NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY student_work (student_person_id, group_lesson_id, work_id),
			KEY group_lesson_id (group_lesson_id)
		) $cc;"
		);

		// ===== 22. attendance — посещаемость занятий (ЛК преподавателя, Эпик 2) =====
		$attendance = TableName::Attendance->prefixed();
		dbDelta(
			"CREATE TABLE $attendance (
			id                bigint unsigned     NOT NULL AUTO_INCREMENT,
			group_lesson_id   int unsigned        NOT NULL,
			student_person_id bigint unsigned     NOT NULL,
			is_present        tinyint(1)          NOT NULL DEFAULT 1,
			marked_by         bigint(20) unsigned DEFAULT NULL,
			marked_at         datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY uq_lesson_student (group_lesson_id, student_person_id),
			KEY student_person_id (student_person_id)
		) $cc;"
		);

		// ===== 23. substitutions — замены преподавателя (ЛК преподавателя, Эпик 5) =====
		$substitutions = TableName::Substitutions->prefixed();
		dbDelta(
			"CREATE TABLE $substitutions (
			id                    int unsigned        NOT NULL AUTO_INCREMENT,
			group_id              smallint unsigned   NOT NULL,
			original_teacher_id   bigint(20) unsigned DEFAULT NULL,
			substitute_teacher_id bigint(20) unsigned NOT NULL,
			valid_from            date                NOT NULL,
			valid_to              date                NOT NULL,
			reason                varchar(500)        DEFAULT NULL,
			approved_by           bigint(20) unsigned DEFAULT NULL,
			created_at            datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY group_id (group_id),
			KEY substitute_teacher_id (substitute_teacher_id),
			KEY validity (group_id, valid_from, valid_to)
		) $cc;"
		);

		// ===== 24. rooms — кабинеты/аудитории (ЛК преподавателя, Эпик 9) =====
		$rooms = TableName::Rooms->prefixed();
		dbDelta(
			"CREATE TABLE $rooms (
			id               int unsigned NOT NULL AUTO_INCREMENT,
			name             varchar(150) NOT NULL,
			seats            smallint unsigned NOT NULL DEFAULT 0,
			allowed_subjects longtext     DEFAULT NULL,
			is_active        tinyint(1)   NOT NULL DEFAULT 1,
			created_at       datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at       datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			deleted_at       datetime     DEFAULT NULL,
			PRIMARY KEY (id),
			KEY is_active (is_active)
		) $cc;"
		);

		// ===== 25. notifications — in-app уведомления кабинета =====
		$notifications = TableName::Notifications->prefixed();
		dbDelta(
			"CREATE TABLE $notifications (
			id                 bigint unsigned NOT NULL AUTO_INCREMENT,
			recipient_user_id  bigint unsigned NOT NULL,
			type               varchar(40)  NOT NULL,
			group_id           smallint unsigned DEFAULT NULL,
			entity_type        varchar(30)  DEFAULT NULL,
			entity_id          bigint unsigned DEFAULT NULL,
			payload            longtext     DEFAULT NULL,
			url                varchar(500) DEFAULT NULL,
			dedupe_key         varchar(120) NOT NULL,
			created_at         datetime     NOT NULL,
			seen_at            datetime     DEFAULT NULL,
			read_at            datetime     DEFAULT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY recipient_dedupe (recipient_user_id, dedupe_key),
			KEY recipient_created (recipient_user_id, created_at),
			KEY recipient_seen (recipient_user_id, seen_at)
		) $cc;"
		);

		// ===== 26. leads — заявки с лид-форм сайта (принятые и отклонённые) =====
		$leads = TableName::Leads->prefixed();
		dbDelta(
			"CREATE TABLE $leads (
			id                bigint unsigned NOT NULL AUTO_INCREMENT,
			verdict           varchar(10)  NOT NULL,
			reason            varchar(30)  NOT NULL DEFAULT '',
			name_enc          blob         NOT NULL,
			phone_enc         blob         NOT NULL,
			form_id           varchar(30)  NOT NULL DEFAULT '',
			page_url          varchar(500) NOT NULL DEFAULT '',
			ip                varchar(45)  NOT NULL DEFAULT '',
			subnet            varchar(50)  NOT NULL DEFAULT '',
			user_agent        varchar(500) NOT NULL DEFAULT '',
			fill_seconds      int unsigned NOT NULL DEFAULT 0,
			captcha           varchar(12)  NOT NULL DEFAULT '',
			captcha_challenge tinyint(1)   NOT NULL DEFAULT 0,
			is_mobile         tinyint(1)   NOT NULL DEFAULT 0,
			mail_sent         tinyint(1)   DEFAULT NULL,
			received_at       datetime     NOT NULL,
			PRIMARY KEY (id),
			KEY verdict_received (verdict, received_at),
			KEY subnet (subnet)
		) $cc;"
		);

		// ===== 27–41. Экзамены вне курса (15 таблиц) — схема одна на все пути: Migration_1_0_84::examDdl() =====
		foreach ( Migration_1_0_84::examDdl( $cc ) as $sql ) {
			dbDelta( $sql );
		}
	}

	public function down(): void {
		global $wpdb;

		$tables = array(
			// Экзамены — первыми: дочерние таблицы раньше родительских.
			TableName::ExamManualResolutions->prefixed(),
			TableName::ExamPaymentLinks->prefixed(),
			TableName::ExamGuestApplications->prefixed(),
			TableName::ExamOperationKeys->prefixed(),
			TableName::ExamOutbox->prefixed(),
			TableName::ExamReportMembers->prefixed(),
			TableName::ExamReports->prefixed(),
			TableName::ExamGuestSessions->prefixed(),
			TableName::ExamAccessTokens->prefixed(),
			TableName::ExamSources->prefixed(),
			TableName::ExamRegistrations->prefixed(),
			TableName::ExamParticipations->prefixed(),
			TableName::ExamParticipants->prefixed(),
			TableName::ExamSessions->prefixed(),
			TableName::ExamEvents->prefixed(),
			TableName::Leads->prefixed(),
			TableName::Notifications->prefixed(),
			TableName::Rooms->prefixed(),
			TableName::Substitutions->prefixed(),
			TableName::Attendance->prefixed(),
			TableName::WorkTaskChecks->prefixed(),
			TableName::TaskAttempts->prefixed(),
			TableName::LessonProgress->prefixed(),
			TableName::ExamScans->prefixed(),
			TableName::AssessmentAnswers->prefixed(),
			TableName::AssessmentAttempts->prefixed(),
			TableName::Submissions->prefixed(),
			TableName::LearningEvents->prefixed(),
			TableName::GroupLessons->prefixed(),
			TableName::ErrorLog->prefixed(),
			TableName::ContentReport->prefixed(),
			TableName::ExamLog->prefixed(),
			TableName::AuthLog->prefixed(),
			TableName::EmailLog->prefixed(),
			TableName::ConsentChangeLog->prefixed(),
			TableName::DataChangeLog->prefixed(),
			TableName::ExportLog->prefixed(),
			TableName::EntityAuditLog->prefixed(),
			TableName::StudentRecords->prefixed(),
			TableName::PiiAccessLog->prefixed(),
			TableName::AuditLog->prefixed(),
			TableName::Consents->prefixed(),
			TableName::Applications->prefixed(),
			TableName::PersonDocuments->prefixed(),
			TableName::Groups->prefixed(),
			TableName::Persons->prefixed(),
		);

		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DROP TABLE IF EXISTS $table;" );
		}
	}

	public function version(): string {
		return '1.0.0';
	}
}
