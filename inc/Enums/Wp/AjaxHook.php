<?php

declare( strict_types=1 );

namespace Inc\Enums\Wp;

/**
 * Enum AjaxHook
 *
 * AJAX-хуки плагина с автоматической генерацией имён.
 *
 * Каждый кейс хранит имя метода в PascalCase (например, 'StoreSubject').
 * Преобразование в WordPress-формат (wp_ajax_store_subject) и snake_case для JS
 * происходит автоматически через методы action(), jsAction() и callbackMethod().
 *
 * @package Inc\Enums
 */
enum AjaxHook: string {
	// ==================== SubjectController (Предметы) ====================
	case StoreSubject  = 'store_subject';
	case SaveSubjectExam = 'save_subject_exam';
	case UpdateSubject = 'update_subject';
	case DeleteSubject = 'delete_subject';
	case ToggleSubjectArchive = 'toggle_subject_archive';
	case ExportSubject = 'export_subject';
	case ImportSubject = 'import_subject';
	case PreviewSubjectImport = 'preview_subject_import';
	// Полный пакет переноса предмета (ZIP: контент + медиа + опц. ученики)
	case ExportSubjectBundle  = 'export_subject_bundle';
	case PreviewSubjectBundle = 'preview_subject_bundle';
	case ImportSubjectBundle  = 'import_subject_bundle';

	// ==================== SubjectController (Таксономии) ====================
	case StoreTaxonomy  = 'store_taxonomy';
	case UpdateTaxonomy = 'update_taxonomy';
	case DeleteTaxonomy = 'delete_taxonomy';

	// ==================== BoilerplateController (Полноценный CRUD редактор) ====================
	case SaveBoilerplate   = 'save_boilerplate';
	case DeleteBoilerplate = 'delete_boilerplate';

	// ==================== TaskCreationController (Создание задач в модалке) ====================
	case GetTaskTypes           = 'get_task_types';
	case GetTaskBoilerplates    = 'get_task_boilerplates';
	case GetBoilerplateContent  = 'get_boilerplate_content';
	case CreateTask             = 'create_task';

	// ==================== SubjectController (Прочие хуки) ====================
	case GetPostsTable     = 'get_posts_table';
	case GetTasksByNumber  = 'get_tasks_by_number';
	case GetRecentTasks    = 'get_recent_tasks';
	case GetRecentArticles = 'get_recent_articles';

	// ==================== TemplateManager (Быстрые настройки и структура) ====================
	case GetTemplateStructure   = 'get_template_structure';
	case SaveTaskBoilerplate    = 'save_task_boilerplate';
	case GetTaskBoilerplate     = 'get_boilerplate';
	case UpdateTermTemplate     = 'update_term_template';
	case SetTaskTemplateType    = 'set_task_template_type'; // params: post_id, template_type

	// ==================== AcademicPeriod (Учебные периоды) ====================
	case SaveAcademicPeriod   = 'save_academic_period';
	case GetManageModules            = 'get_manage_modules';
	case GetManageUsers = 'get_manage_users';
	case GetManageGroups = 'get_manage_groups';
	case GetManagePrint = 'get_manage_print';
	case GetManageLog = 'get_manage_log';
	case GetManageErrorLog = 'get_manage_error_log';
	case GetManageSettingsNavigation = 'get_manage_settings_navigation';
	case GetManageDirectories        = 'get_manage_directories';
	case GetManageRoles              = 'get_manage_roles';
	case GetManageEmailTemplates     = 'get_manage_email_templates';
	case GetManageEmailPreview       = 'get_manage_email_preview';
	case GetManageConsents           = 'get_manage_consents';
	case GetManageImport             = 'get_manage_import';
	case GetManageAvatars            = 'get_manage_avatars';
	case GetManageExamSettings       = 'get_manage_exam_settings';
	case GetManageRankingSettings    = 'get_manage_ranking_settings';
	case GetManageConfigSettings     = 'get_manage_config_settings';
	case GetManageIntegrationSettings = 'get_manage_integration_settings';
	case GetManageConsultationSettings = 'get_manage_consultation_settings';
	case SaveManageRoles             = 'save_manage_roles';
	case SaveStaffSubjects           = 'save_staff_subjects';
	case GetRoomDirectory             = 'get_room_directory';

	// ==================== Группы ====================
	case SaveStudentGroup        = 'save_student_group';
	case UpdateStudentGroup      = 'update_student_group';
	case GetGroupStudentsDetail  = 'get_group_students_detail';
	// Эпик 15 — открытые группы: пикер учеников + лёгкая запись существующих.
	case SearchStudentsForGroup  = 'search_students_for_group';  // params: group_id, query
	case AddStudentsToOpenGroup  = 'add_students_to_open_group'; // params: group_id, student_person_ids (CSV из id)
	case PlanSubjectStudentsForGroup = 'plan_subject_students_for_group'; // params: group_id, subject_key; ответ: ids (кого добавить), total, already

	// ==================== Каскадное удаление ====================
	case CheckGroupDeletion   = 'check_group_deletion';
	case DeleteGroup          = 'delete_group';
	case CheckSubjectDeletion = 'check_subject_deletion';
	case CheckPeriodDeletion  = 'check_period_deletion';
	case DeletePeriod         = 'delete_period';
	case HardDeleteStudent    = 'hard_delete_student';

	// ==================== Импорт данных ====================
	case ImportStudentsCsv = 'import_students_csv';
	case ImportManageStudentsCsv = 'import_manage_students_csv';

	// ==================== Настройки: конфигурация ====================
	case SaveConfig              = 'save_config';
	case SaveRankingSettings = 'save_ranking_settings';
	case GenerateKey             = 'generate_key';

	// ==================== Настройки: аватары ====================
	case SaveSubjectColor = 'save_subject_color';
	case SaveAvatar              = 'save_avatar';

	// ==================== Экспорт данных ====================
	case ExportGroups   = 'export_groups';
	case ExportStudents = 'export_students';
	case ExportParents  = 'export_parents';
	case ExportArchive  = 'export_archive';

	// ==================== PrintCenterController (Центр печати) ====================
	case SearchPrintStudents   = 'search_print_students';   // params: query
	case GetPrintStudentRecords = 'get_print_student_records'; // params: student_id — зачисления с родителем
	case GeneratePrintDocument = 'generate_print_document'; // params: document, student_id, record_id
	case SavePrintProgram      = 'save_print_program';      // params: subject_key, program, price

	// ==================== Заявки с сайта (Пользователи → Заявки с сайта) ====================
	case DeleteLeads         = 'delete_leads';          // params: ids[]
	case DeleteRejectedLeads = 'delete_rejected_leads'; // без параметров

	// ==================== Журналы ====================
	case GetLogArchiveStatus   = 'get_log_archive_status';  // без params — что попадёт в архив и состояние последнего архива
	case ExportLogArchive      = 'export_log_archive';      // без params — ZIP тяжёлых журналов (ПД: ManageLmsPlatform + ExportPII)
	case PurgeLogArchive       = 'purge_log_archive';       // без params — удалить то, что вошло в скачанный архив
	case ExportEntityAuditLog  = 'export_entity_audit_log';
	case ExportEnrollmentLog   = 'export_enrollment_log';
	case ExportPiiLog          = 'export_pii_log';
	case ExportExportLog       = 'export_export_log';
	case ExportDataChangeLog   = 'export_data_change_log';
	case ExportConsentChangeLog = 'export_consent_change_log';
	case ExportEmailLog        = 'export_email_log';
	case ExportAuthLog         = 'export_auth_log';
	case UnlockLoginIp         = 'unlock_login_ip';

	// ==================== Настройки: шаблоны писем ====================
	case SaveEmailTemplate   = 'save_email_template';
	case ResetEmailTemplate  = 'reset_email_template';

	// ==================== Настройки: согласия ====================
	case LookupConsentByHash     = 'lookup_consent_by_hash';
	case AddConsentDefinition    = 'add_consent_definition';
	case DeleteConsentDefinition = 'delete_consent_definition';

	// ==================== Настройки: роли (RBAC) ====================
	case SaveUserRoles = 'save_user_roles';

	// ==================== Отчисление ====================
	case TransferStudent = 'transfer_student';
	case ExpelStudent         = 'expel_student';
	case ExportExpelledRecord = 'export_expelled_record';

	// ==================== Система зачисления ====================
	case CreateApplication           = 'create_application';
	case SubmitParentData            = 'submit_parent_data';
	case EnrollStudent               = 'enroll_student';
	case RevealPiiField              = 'reveal_pii_field';
	case RevealAllPersonPii          = 'reveal_all_person_pii';
	case UpdatePerson                = 'update_person';
	case RequestPiiDeletion          = 'request_pii_deletion';
	case SendOtpCode                 = 'send_otp_code';
	case GetApplySession             = 'get_apply_session';
	case MoveApplicationToTrash      = 'move_application_to_trash';
	case RestoreApplicationFromTrash = 'restore_application_from_trash';
	case EmptyApplicationsTrash      = 'empty_applications_trash';
	case DeleteApplication           = 'delete_application';
	case UpdateApplicationData       = 'update_application_data';
	case UpdateReviewData            = 'update_review_data';
	case StartEnrollment             = 'start_enrollment';
	case CancelEnrollment            = 'cancel_enrollment';
	case GetApplicationData          = 'get_application_data';
	case GetStudentGroups            = 'get_student_groups';
	case RevealUserCredentials       = 'reveal_user_credentials';
	case RegenerateUserPassword      = 'regenerate_user_password';
	case UnlockUserLogin             = 'unlock_user_login'; // params: user_id — снять блокировку входа аккаунта со всех адресов
	case GetStudentsByGroup          = 'get_students_by_group';
	case GetPersonData               = 'get_person_data';
	case SelectExistingParent        = 'select_existing_parent';
	case RemoveParentAssignment      = 'remove_parent_assignment';
	case RestoreFromArchive          = 'restore_from_archive';
	case BulkRestoreFromArchive      = 'bulk_restore_from_archive';
	case SearchParents               = 'search_parents';
	// params: application_id — копирование JOIN-ссылки заводит её срок заново (72 ч)
	case TouchJoinLink               = 'touch_join_link';
	// Временный доступ ученика до зачисления. params: application_id, group_id / application_id
	case GrantExamGuestTrial = 'grant_exam_guest_trial';
	case GrantTrialAccess            = 'grant_trial_access';
	case RevokeTrialAccess           = 'revoke_trial_access';
	case ExtendTrialAccess           = 'extend_trial_access'; // params: application_id — срок заявки (а с ним и доступа) +7 суток
	case CheckUsernameAvailable      = 'check_username_available';
	case CheckEmailAvailable         = 'check_email_available';
	// Публичный: события формы родителя (начал, ошибка, отказ сервера, ушёл) — в журнал заявки
	case TrackJoinForm               = 'track_join_form';
	// Публичный: события формы заявки (начал, ошибка, капча, ушёл) — в журнал «Аутентификация»
	case TrackApplyForm              = 'track_apply_form';

	// ==== Банки контента (работы / уроки / курсы) ====
	case GetWorkTaskCandidates     = 'get_work_task_candidates';     // params: subject_key, task_type, collection, scope, search
	case GetWorkCollections        = 'get_work_collections';         // params: subject_key
	case GetLessonWorkCandidates   = 'get_lesson_work_candidates';   // params: subject_key, work_type, scope, search
	case GetCourseLessonCandidates = 'get_course_lesson_candidates'; // params: subject_key, scope, search
	case GetLessonArticles         = 'get_lesson_articles';          // params: subject_key
	case CreateWorkDraft           = 'create_work_draft';            // params: subject_key, title, work_type
	case CreateLessonDraft         = 'create_lesson_draft';          // params: subject_key, title
	case SaveLessonSteps           = 'save_lesson_steps';            // params: lesson_id, subject_key, steps[]
	case GetStepCandidates         = 'get_step_candidates';          // params: subject_key, kind (work|task|assessment|article|lesson), source (subject|bank), search
	case GetWorkItemCandidates     = 'get_work_item_candidates';     // params: subject_key, collection, scope, search, source (subject|all|public)
	case SaveWorkItems             = 'save_work_items';              // params: work_id, item_ids[] (степ-лист работы)
	case RenameWork                = 'rename_work';                  // params: work_id, title, expected_title
	case SaveAssessmentItems       = 'save_assessment_items';        // params: assessment_id, item_ids[] (степ-лист контрольной)
	case GetExamVariants = 'get_exam_variants';
	case SaveExamVariant = 'save_exam_variant';
	case GetTaskPreview            = 'get_task_preview';             // params: task_id, subject_key
	case GetRefPreview             = 'get_ref_preview';              // params: ref_id, ref_type (work|assessment) → title + tasks[]
	case CreateAssessmentTaskDraft = 'create_assessment_task_draft'; // params: subject_key, title
	case CreateProblemDraft        = 'create_problem_draft';         // params: title
	case CreateTaskDraft           = 'create_task_draft';            // params: subject_key, title (черновик subject-задачи из билдера)
	case CreateAssessmentDraft     = 'create_assessment_draft';      // params: subject_key, title
	case CreateArticleDraft        = 'create_article_draft';         // params: subject_key, title

	// ==== Конструктор курса (Course Builder) ====
	case GetBuilderCourses = 'get_builder_courses';
	case GetCourseCollaborators = 'get_course_collaborators';
	case SearchCourseCollaborators = 'search_course_collaborators';
	case ChangeCourseCollaborator = 'change_course_collaborator';
	case CreateOnlineCourseDraft = 'create_online_course_draft';
	case CreateCourseDraft   = 'create_course_draft';   // params: subject_key, title
	case GetCourseBuilder    = 'get_course_builder';    // params: course_id
	case GetBuilderLessons = 'get_builder_lessons';
	case GetBuilderLessonPreview = 'get_builder_lesson_preview'; // params: lesson_id
	case SaveCourseStructure = 'save_course_structure'; // params: course_id, modules[] ({id,title,lesson_ids[]})
	case CreateLessonInModule = 'create_lesson_in_module'; // params: course_id, module_id, title, after_lesson_id?
	case ImportLessonsFromSubject = 'import_lessons_from_subject'; // params: course_id, module_id, lesson_ids[], after_lesson_id?, force?
	case UpdateLessonMeta    = 'update_lesson_meta';    // params: lesson_id, title, published
	case SaveCourseMeta      = 'save_course_meta';      // params: course_id, title, published

	// ==== Пошаговый плеер урока (Этап 1.5) ====
	case MarkStepProgress = 'mark_step_progress'; // params: group_lesson_id, step_key, status (viewed|completed)

	// ==== Интерактивные задания (Этап 6) ====
	case SaveTaskContent   = 'save_task_content';   // params: subject_key, template, title, post_id? (0=create), fs_lms_meta[...] (поля)
	case GetTaskEditorForm = 'get_task_editor_form'; // params: subject_key, template, post_id? → HTML полей шаблона
	case GetTaskAttempts   = 'get_task_attempts';   // params: group_lesson_id, step_key → список попыток всех студентов
	case UploadAnswerFile  = 'upload_answer_file';  // params: attempt_id + $_FILES[answer_file] → attachment_id (Эпик 13, D16: двухшаговая загрузка файла ответа для «Развёрнутого ответа» в контрольных)

	// ==== Предпросмотр курса: «сухой прогон» решения (#5, D-2) ====
	// Только на /course-preview/, гейт CoursePreviewAccessGuard::canPreviewMaterial()
	// (сотрудник или преподаватель с назначенным группе курсом). Проверяют ответ и
	// возвращают вердикт БЕЗ сохранения (нет попыток/прогресса/оценок/гейтов).

	// ==== Контрольные и экзамены (Этап 4) ====
	case StartAttempt      = 'start_attempt';
	case SaveAttemptAnswer = 'save_attempt_answer';
	case SubmitAttempt     = 'submit_attempt';
	case GradeAttempt      = 'grade_attempt';
	case UploadExamScan = 'upload_exam_scan';
	case DownloadExamScan = 'download_exam_scan';
	case DownloadLearnerExamScan = 'download_learner_exam_scan';
	/** D18: учитель утверждает работу ЕГЭ (без ручной проверки) — открывает ответы ученику. */
	case ApproveAttempt    = 'approve_attempt';
	case GetAttemptResult  = 'get_attempt_result';
	// T-preview-4: результат по ответам, присланным прямо из формы, — предпросмотр
	// générique-контрольной (у него нет ни ученика, ни попытки, ни строк в БД).
	case PreviewAttemptResult = 'preview_attempt_result';

	// ==== Сдача работ (Этап 3) ====
	case SaveGrade           = 'save_grade';
	case ReturnSubmission    = 'return_submission';
	// params: submission_id — закрывает проверку работы целиком: «На проверке» → «Проверенные».
	case CompleteReview      = 'complete_review';

	// ==== Пакетная сдача / ручная оценка (Этап 7) ====
	case SubmitBatchWork = 'submit_batch_work'; // params: group_lesson_id, work_id, answers (JSON)
	case PreparePractice = 'prepare_practice';
	case SubmitPracticeTask = 'submit_practice_task';
	case SavePracticeCode = 'save_practice_code';
	case CheckWorkTask   = 'check_work_task';   // params: group_lesson_id, work_id, task_id, answer (JSON)
	// Журнал «Ошибки»: сбой, которого сервер не видел. params: code, message, ref, source_action, page_url, status, snippet
	case ReportClientError = 'report_client_error';
	case ExportErrorLog    = 'export_error_log';
	// Кнопка «Нашли ошибку?» на странице задания/статьи (priv + nopriv). params: post_id, task_id, message
	case ReportContentError = 'report_content_error';
	case GradeBatchTask  = 'grade_batch_task';  // params: submission_id, score, feedback

	// ==== Предпросмотр курса — dry-run проверка (#5), без сохранения ====
	case PreviewCheckTask       = 'preview_check_task';       // params: ref (task id), answer (JSON)
	case PreviewCheckWork       = 'preview_check_work';       // params: ref (work id), answers (JSON)
	case PreviewCheckAssessment = 'preview_check_assessment'; // params: ref (assessment id), answers (JSON)

	// ==== Таблица перевода ЕГЭ (Этап 7, T7.16) ====

	// ==== Программа группы (Этап 2) ====
	case AssignCourse            = 'assign_course';
	case ReplaceProgramTopic     = 'replace_program_topic'; // params: group_lesson_id, pool_group_lesson_id — заменить тему проведённого занятия темой из пула
	case RemoveProgramContinuation = 'remove_program_continuation'; // params: group_lesson_id — убрать продолжение темы (вторую дату)
	case SetLessonExtraWorks     = 'set_lesson_extra_works';
	case GetGroupProgram         = 'get_group_program';
	case GetGroupActivity        = 'get_group_activity';
	case PublishProgram          = 'publish_program';   // params: group_id — опубликовать (заблокировать) КТП (T1.8)
	case UnpublishProgram        = 'unpublish_program'; // params: group_id — снять публикацию КТП (T1.8)

	// ==== КТП / расписание (ЛК преподавателя, Эпик 1) ====
	case GetScheduledLessonContext = 'get_scheduled_lesson_context';
	case CreateScheduledLessonDraft = 'create_scheduled_lesson_draft';
	case GetScheduledLessonDraft = 'get_scheduled_lesson_draft';
	case FinishScheduledLessonDraft = 'finish_scheduled_lesson_draft';
	case PinLesson               = 'pin_lesson';         // params: group_lesson_id, scheduled_at — закрепить тему на дату
	case UnpinLesson             = 'unpin_lesson';       // params: group_lesson_id — вернуть тему в пул, хвост сдвинуть на её место
	case GetGroupCalendar        = 'get_group_calendar'; // params: group_id — слоты периода + выходные + размещённые темы
	case GetWorkDeadlines        = 'get_work_deadlines';  // params: group_lesson_id — работы занятия + текущие per-work дедлайны (T12.3, D13)
	case SaveWorkDeadlines       = 'save_work_deadlines'; // params: group_lesson_id, deadlines (JSON {work_id:'Y-m-d H:i:s'|''}) — не блокируется lock КТП (T12.3, D13)
	case SetRecordingUrl         = 'set_recording_url';   // params: group_lesson_id, recording_url — ручная правка ссылки на запись занятия (З3)
	case SetLessonBroadcast      = 'set_lesson_broadcast';

	// ==== Индивидуальные занятия (ЛК преподавателя, Эпик 4) ====
	case CreateIndividualLesson  = 'create_individual_lesson'; // params: group_id, student_person_id, scheduled_at[, ends_at, lesson_id, label, teacher_user_id, room_id]
	case GetFreeRooms            = 'get_free_rooms'; // params: group_id, scheduled_at[, ends_at] — свободные кабинеты по предмету+времени (Эпик 11 T11.3)
	// НБ-9: режим КТП «Индивидуальные занятия» — слоты + назначение урока из банка.
	case GetIndividualSlots      = 'get_individual_slots'; // params: group_id — инд. занятия группы (ФИО + дата + урок/тема)
	case GetLessonCandidates     = 'get_lesson_candidates'; // params: group_id[, search] — уроки предмета (курс-первыми) для назначения инд. занятию
	case AssignIndividualLesson  = 'assign_individual_lesson'; // params: group_lesson_id, lesson_id — привязать урок банка к инд. занятию
	case UpdateExtraLessons      = 'update_extra_lessons';      // params: group_id, extra_key, student_person_ids[], scheduled_at[, ends_at, room_id, lesson_id] — правка доп. занятия для части группы целиком
	case DeleteExtraLessons      = 'delete_extra_lessons';      // params: group_id, extra_key — отмена доп. занятия целиком
	case UpdateIndividualLesson  = 'update_individual_lesson'; // params: group_lesson_id[, scheduled_at, room_id, student_person_id, lesson_id] — правка инд. занятия (B2)

	// ==== Экран «Группы» / ростер (ЛК преподавателя, Эпик 10 T10.7) ====
	case GetGroupRoster          = 'get_group_roster'; // params: group_id — активные ученики + их индивидуальные занятия

	// ==== «Сводка по ученику» (ЛК преподавателя, Эпик 10 T10.8) ====
	case GetGroupWorkStudent     = 'get_group_work_student';
	case GetStudentSummary       = 'get_student_summary'; // params: group_id, student_person_id — занятия ученика (посещаемость + работы)
	case GetTeacherStudents      = 'get_teacher_students'; // без params — доступные пользователю группы (с направлением) и их активные ученики

	// ==== Деталь работы из сводки (ЛК преподавателя, Эпик 10 T10.9) ====
	case GetWorkDetail           = 'get_work_detail'; // params: source_type (submission|attempt), source_id — условия/ответы/вердикты

	// ==== История попыток «Пройти заново» (.docs/Tasks.md) ====
	case GetWorkAttemptHistory   = 'get_work_attempt_history'; // params: submission_id — прошлые раунды сдачи работы (read-only), пилюли на экране проверки

	// ==== Сброс попыток ученика преподавателем (задача 11) ====
	case ResetAttempts           = 'reset_attempts'; // params: source_type (submission|attempt), source_id — удаляет попытки/сдачи ученика по этой работе/экзамену

	// ==== Экран «Работы» (D3, .docs/Tasks.md): один список работ прошедших занятий ====
	case GetGroupLessonMatrix = 'get_group_lesson_matrix';
	case GetGroupLessonTaskPreview = 'get_group_lesson_task_preview';
	case GetPassedWorks        = 'get_passed_works';         // params: group_id?, type?, status? (pending|missing), sort? (''|submissions), cursor? — порция списка работ: по дате выдачи или по свежести сдач
	case GetPassedWorkStudents = 'get_passed_work_students'; // params: group_lesson_id, work_id — ученики работы занятия (сдали / ждут проверки / не сдали)
	case CreditWork            = 'credit_work';              // params: group_lesson_id, work_id, person_ids[]? — засчитать работу несдавшим (макс. балл)
	case UncreditWork          = 'uncredit_work';            // params: group_lesson_id, work_id, person_id — снять зачёт, выставленный вручную

	// ==== Курс-пикер КТП (ЛК преподавателя, Эпик 11 T11.1) ====
	case GetSubjectCourses       = 'get_subject_courses'; // params: group_id — курсы предмета группы для назначения

	// ==== Замены преподавателя (офис, Эпик 5) ====
	case AssignSubstitute        = 'assign_substitute';        // params: group_id, substitute_teacher_id, valid_from, valid_to[, reason]
	case RevokeSubstitute        = 'revoke_substitute';        // params: substitution_id
	case GetGroupSubstitutions   = 'get_group_substitutions';  // params: group_id

	// ==== Единый экран «Замены» (офис, Эпик 9) ====
	case GetSubstitutionsData    = 'get_substitutions_data';   // params: group_id — замены + преподаватели + кабинеты
	case SetRoomOverride         = 'set_room_override';        // params: group_id, room_id|'', valid_from, valid_to — замена кабинета на период

	// ==== «Главная» кабинета (ЛК преподавателя, Эпик 6) ====
	case GetSubjectRanking = 'get_subject_ranking'; // params: subject_key, group_id? (0 — все), period_from? (from периода; пусто — текущий) — рейтинг направления: места, баллы, группы и список периодов
	case GetProfileDashboard    = 'get_profile_dashboard';    // без params — агрегат по всем группам текущего пользователя
	case GetTaughtCourseProgram = 'get_taught_course_program'; // params: course_id — модули и уроки курса для страницы курса преподавателя (Tasks.md З4)

	// ==== ЛК учащегося/родителя (Эпик 7) ====
	case StartSelfPacedCourse = 'start_self_paced_course';
	case GetLearnerProfile       = 'get_learner_profile';      // [student_person_id] — родитель выбирает ребёнка; ученик игнорит
	case SaveHomeLayout          = 'save_home_layout';         // layout (JSON: sections[], tiles[]|null) — «Кастомизация» главной ученика/родителя, настройка самого смотрящего
	case LogLearnerActivity      = 'log_learner_activity';     // type=page|recording; page | group_lesson_id; [student_person_id] — открытие экрана кабинета / записи занятия (лента «Активность»)

	// ==== Кабинеты / аудитории (офис, Эпик 9) ====
	case GetRooms                = 'get_rooms';                // список кабинетов + группы (для назначения)
	case SaveRoom                = 'save_room';                // [room_id], name, seats, allowed_subjects[], is_active
	case DeleteRoom              = 'delete_room';              // room_id
	case AssignGroupRoom         = 'assign_group_room';        // group_id, room_id|'' — кабинет-по-умолчанию группы

	// ==== Журнал / посещаемость (ЛК преподавателя, Эпик 2) ====
	case GetGroupJournal         = 'get_group_journal';  // params: group_id — ростер × (занятия+работы)
	case SaveAttendance          = 'save_attendance';    // params: group_lesson_id, student_person_id, is_present
	case BulkAttendance          = 'bulk_attendance';    // params: group_lesson_id, is_present — всем в занятии
	case ClearAttendance         = 'clear_attendance';   // params: group_lesson_id, student_person_id — снять отметку (Del в журнале)

	// ==== Клонирование / форк контента (T1.5.11) ====
	case CloneLesson         = 'clone_lesson';
	case CloneWork           = 'clone_work';
	case CloneAssessment     = 'clone_assessment';
	case CloneCourse         = 'clone_course';
	case CloneTask           = 'clone_task';           // params: task_id — копия задания предмета: новый номер, без ответа
	case ForkLessonForGroup  = 'fork_lesson_for_group';


	// ==== Уведомления кабинета ====
	case GetNotifications         = 'get_notifications';          // список 30 последних + пометить seen
	case GetNotificationsCount    = 'get_notifications_count';     // badge-поллинг
	case MarkNotificationRead     = 'mark_notification_read';      // params: id
	case MarkAllNotificationsRead = 'mark_all_notifications_read';

	case FetchAllTasks = 'fetch_all_tasks'; // params: subject_key, offset, per_page, search, filters[taxonomy][]=term_slug

	// ==== Разовый перенос заданий со старой версии сайта ====
	case LegacyTaskImportBatch = 'legacy_task_import_batch'; // params: subject_key, offset, rows (JSON-массив записей батча), author_taxonomy?, year_taxonomy?, level_taxonomy?

	// ==== Массовая правка заданий через CSV (Предметы → Менеджер заданий) ====
	case TaskBulkTemplate    = 'task_bulk_template';     // params: subject_key, task_number? (слаг терма номера задания); ответ: filename, csv (шаблон с текущими значениями)
	case TaskBulkPreview     = 'task_bulk_preview';      // params: subject_key, csv; ответ: отчёт «было → стало» без записи
	case TaskBulkApply       = 'task_bulk_apply';        // params: subject_key, csv; ответ: отчёт применения + snapshot_id
	case TaskBulkSnapshots   = 'task_bulk_snapshots';    // params: subject_key; ответ: список снимков предмета
	case TaskBulkSnapshotCsv = 'task_bulk_snapshot_csv'; // params: snapshot_id; ответ: filename, csv (старый номер → новые данные)
	case TaskBulkRollback    = 'task_bulk_rollback';     // params: snapshot_id; возвращает задания к состоянию снимка

	// ==== Экзамены: кабинет ученика и родителя ====
	case GetLearnerExams        = 'get_learner_exams';        // params: student_person_id? (родитель); ответ: список карточек экзаменов
	case RegisterForExam        = 'register_for_exam';        // params: session_id, request_key (ученик)
	case ChangeExamRegistration = 'change_exam_registration'; // params: session_id (новый), request_key, version? (версия участия из карточки) (ученик)
	case CancelExamRegistration = 'cancel_exam_registration'; // params: event_id, request_key, version? (версия участия из карточки) (ученик)
	case GetExamReview          = 'get_exam_review';          // params: event_id, student_person_id? (родитель); ответ: разбор по правилам раскрытия (attempt_id не принимается)

	// ==== Экзамены: планирование сотрудником (этап 4) ====
	case GetExamPlan            = 'get_exam_plan';            // params: subject_key, event_id?; ответ: events, event (с сеансами), variants, rooms
	case SaveExamSession        = 'save_exam_session';        // params: event_id, session_id?, date, time, assessment_id, room_id, version?
	case DeleteExamSession      = 'delete_exam_session';      // params: session_id
	case SaveExamEvent          = 'save_exam_event';          // params: event_id?, subject_key, title, description, period_from, period_to, registration_opens_at, registration_closes_at, default_assessment_id, guest_registration_enabled, version?
	case PublishExamEvent       = 'publish_exam_event';       // params: event_id, version
	case MoveExamSession        = 'move_exam_session';        // params: session_id, date, time, room_id, reason, version (сеанс с участниками)
	case CancelExamSession      = 'cancel_exam_session';      // params: session_id, reason, version
	case CancelExamEvent        = 'cancel_exam_event';        // params: event_id, reason, version
	case DeleteExamEvent        = 'delete_exam_event';        // params: event_id, version (только проведение без записей участников)
	// ==== Экзамены: проведение сеанса сотрудником (этап 8) ====
	case GetExamConduct                 = 'get_exam_conduct';                   // params: session_id?, event_id?; ответ: доска сеанса (без параметров — идущий или ближайший сеанс)
	case CancelExamRegistrationByStaff  = 'cancel_exam_registration_by_staff';  // params: session_id (для доски), registration_id, reason; ответ: доска
	case TransferExamRegistration       = 'transfer_exam_registration';         // params: session_id (для доски), registration_id, target_session_id, reason; ответ: доска
	case ExtendExamAttempt              = 'extend_exam_attempt';                // params: session_id (для доски), attempt_id, minutes (1…120), reason; ответ: доска
	case ApproveExamAttempts            = 'approve_exam_attempts';              // params: session_id? (для доски), items[][attempt_id, result_version]; ответ: approved, skipped[], board?
	case CorrectExamResult              = 'correct_exam_result';                // params: attempt_id, changes[][task_id, score, feedback?], reason, result_version; ответ: result_version
	case ExportExamParticipants         = 'export_exam_participants';           // params: session_id | participation_ids[]; ответ: url (CSV без контактов; ManageLmsPlatform + ExportPII)
	case GetExamPrintList               = 'get_exam_print_list';                // params: session_id | participation_ids[]; ответ: title, rows (ФИО, источник, сеанс; без контактов; ManageLmsPlatform + ExportPII)
	case GetExamUnregistered            = 'get_exam_unregistered';              // params: session_id; ответ: rows (person_id, name, group, school) — ученики направления без записи (ManageExams)
	case ExportExamUnregistered         = 'export_exam_unregistered';           // params: session_id, person_ids[]?; ответ: url (CSV без контактов; ManageLmsPlatform + ExportPII)
	case GetExamUnregisteredPrintList   = 'get_exam_unregistered_print_list';   // params: session_id, person_ids[]?; ответ: rows (ФИО, источник, сеанс; ManageLmsPlatform + ExportPII)
	case AddExamGuestOnSite             = 'add_exam_guest_on_site';             // params: session_id, source_id, last_name, first_name, middle_name?, phone, messenger?, consents[], request_key, confirmed? (0/1); ответ: status created (pay_url — один раз) | needs_confirmation (candidates)
	case AddExamStudent                 = 'add_exam_student';                   // params: session_id, person_id, request_key; ответ: board — сотрудник записывает ученика на сеанс поверх правил самозаписи, в том числе сверх вместимости (ManageExams)
	case IssueExamResultLink            = 'issue_exam_result_link';             // params: participation_id; ответ: url (один раз, прежний ключ отзывается)
	case RevokeExamResultLink           = 'revoke_exam_result_link';            // params: participation_id, session_id; ответ: board
	case GetExamReports                 = 'get_exam_reports';                   // params: event_id; ответ: reports, blocked (participation_id → причина), sources
	case SaveExamReport                 = 'save_exam_report';                   // params: event_id, title, participation_ids[], recipient_source_id?, days?
	case AddExamReportMember            = 'add_exam_report_member';             // params: report_id, participation_id, version
	case RemoveExamReportMember         = 'remove_exam_report_member';          // params: report_id, participation_id, version
	case IssueExamReportLink            = 'issue_exam_report_link';             // params: report_id; ответ: url (один раз, прежний ключ отзывается)
	case RevokeExamReportLink           = 'revoke_exam_report_link';            // params: report_id, version
	case DeleteExamGuest                = 'delete_exam_guest';                  // params: participant_id, session_id; права ManageExamGuests + ManageLmsPlatform; полное удаление тестовой заявки; ответ: board
	case AnonymizeExamGuest             = 'anonymize_exam_guest';               // params: participant_id, reason, session_id; права ManageExamGuests + ManageLmsPlatform; ответ: board
	case MarkExamLinkPassed             = 'mark_exam_link_passed';              // params: participation_id, purpose (entry|result), session_id, passed? (0 — снять отметку, по умолчанию 1); ответ: board
	case GetExamPaymentQueue            = 'get_exam_payment_queue';             // params: tab (needs_help|resolved); ответ: items
	case ResolveExamPayment             = 'resolve_exam_payment';               // params: application_id, kind (transferred|refunded_outside|other), session_id?, reason, amount?; ответ: items
	case EndExamGuestSession            = 'end_exam_guest_session';             // публичный (nonce ExamGuest): отзыв гостевой сессии и удаление куки; ответ: url нейтральной страницы
	case DeleteExamRegistration         = 'delete_exam_registration';           // params: registration_id, session_id; удаляет отменённую запись ученика без попыток; ответ: board
	case AdmitExamGuest                 = 'admit_exam_guest';                   // params: participation_id, admitted (0|1); ответ: board
	case NotifyExamGuest                = 'notify_exam_guest';                  // params: participation_id, notified (0|1); снятие оповещения снимает и подтверждение записи
	case ConfirmExamGuest               = 'confirm_exam_guest';                 // params: participation_id, session_id, confirmed (0|1); ответ: board
	case IssueExamEntryLink             = 'issue_exam_entry_link';            // params: participation_id; ответ: url (один раз, прежний ключ отзывается)
	case AcceptExamHoldWithoutPayment   = 'accept_exam_hold_without_payment';   // params: session_id (для доски), application_id, reason; ответ: доска
	case IssueExamGuestPayLink          = 'issue_exam_guest_pay_link';          // params: application_id; ответ: pay_url (один раз, прежний ключ отзывается)
	case MarkExamArrival                = 'mark_exam_arrival';                  // params: session_id (для доски), registration_id, arrived (0/1); ответ: доска
	case AssignExamPaperVariant = 'assign_exam_paper_variant';
	case SetExamSeat                    = 'set_exam_seat';                      // params: session_id (для доски), registration_id, seat_no (0 — снять); ответ: доска

	case LogExamClientEvent     = 'log_exam_client_event';    // публичный, БЕЗ nonce (нужен, когда сессия уже потеряна): attempt_id, kind (left_page|save_failed|session_lost|network_error), detail?; всегда success, пишет в журнал «Экзамены»
	case GetExamResults         = 'get_exam_results';         // params: subject_key, event_id?, session_id?, status? (pending_review|ready|approved|all), audience? (student|guest|all), source_id?; ответ: filters, items
	case GetExamStats           = 'get_exam_stats';           // params: subject_key, event_id?, session_id?, audience? (student|guest|all); ответ: filters, format, kpi, tasks
	// ==== Экзамены: гость (публичные, nonce ExamGuest, 11a) ====
	case SubmitExamGuestApplication = 'submit_exam_guest_application'; // params: поля формы, session_id, consents[], request_key, honeypot, form_token; ответ: redirect, hold_expires_at, seconds_left
	case TrackExamSignupForm        = 'track_exam_signup_form';        // публичный (nonce ExamGuest): visit, event (started|invalid|submit_failed|left), fields[], filled, total, seconds, submits, message; всегда success
	case CheckExamApplicationStatus = 'check_exam_application_status'; // params: order_id, key; ответ: статус записи (только владельцу заказа)
	case GetExamSources         = 'get_exam_sources';         // params: event_id; ответ: источники без ключей и хешей
	case SaveExamSource         = 'save_exam_source';         // params: event_id, source_id?, school_name, teacher_name, grade, version?
	case IssueExamSourceLink    = 'issue_exam_source_link';   // params: source_id; ответ: url (один раз)
	case ReissueExamSourceLink  = 'reissue_exam_source_link'; // params: source_id; ответ: url (один раз)
	case RevokeExamSourceLink   = 'revoke_exam_source_link';  // params: source_id
	case ToggleExamSource       = 'toggle_exam_source';       // params: source_id, active
	case DeleteExamSource       = 'delete_exam_source';       // params: source_id (ссылка отзывается и источник удаляется; нельзя, если по нему есть заявки или записи)
	case SetExamPublicRegistration = 'set_exam_public_registration'; // params: event_id, enabled (открытая запись без ссылки школы)

	// ============================ ГЕНЕРАЦИЯ ИМЁН ============================ //

	/**
	 * Возвращает полное имя WordPress AJAX-действия для авторизованных пользователей.
	 *
	 * @return string Например: "wp_ajax_store_subject"
	 */
	public function action(): string {
		return 'wp_ajax_' . $this->toSnakeCase();
	}

	/**
	 * Возвращает полное имя WordPress AJAX-действия для неавторизованных пользователей.
	 *
	 * @return string Например: "wp_ajax_nopriv_store_subject"
	 */
	public function noPrivAction(): string {
		return 'wp_ajax_nopriv_' . $this->toSnakeCase();
	}

	/**
	 * Возвращает имя экшена для использования в JavaScript (параметр action).
	 *
	 * @return string Например: "store_subject"
	 */
	public function jsAction(): string {
		return $this->toSnakeCase();
	}

	/**
	 * Возвращает имя метода в PHP-коллбеке.
	 *
	 * @return string Например: "ajaxStoreSubject"
	 */
	public function callbackMethod(): string {
		return 'ajax' . $this->name;
	}

	/**
	 * Конвертирует PascalCase в snake_case.
	 *
	 * @return string Например: "StoreSubject" → "store_subject"
	 */
	private function toSnakeCase(): string {
		return strtolower( preg_replace( '/(?<!^)[A-Z]/', '_$0', $this->name ) );
	}

	/**
	 * Возвращает массив всех хуков для передачи в JavaScript через wp_localize_script.
	 *
	 * @return array<string, string> Массив [lcfirst(case) => jsAction]
	 */
	public static function toJsArray(): array {
		$actions = array();
		foreach ( self::cases() as $case ) {
			$actions[ lcfirst( $case->name ) ] = $case->jsAction();
		}

		return $actions;
	}
}
