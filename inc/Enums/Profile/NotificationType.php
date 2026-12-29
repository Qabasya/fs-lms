<?php

declare( strict_types=1 );

namespace Inc\Enums\Profile;

/**
 * Каталог типов in-app уведомлений кабинета (V1).
 *
 * Тексты плиток собираются сервером ({@see \Inc\Services\Profile\NotificationService::toClientArray()});
 * клиент по значению этого enum выбирает только иконку ({@see \Inc\Enums\Ui\Icon} зеркало в
 * `src/js/common/icons.js`) и цвет кружка (по {@see self::tone()}).
 */
enum NotificationType: string {

	case VideoUploaded      = 'video_uploaded';
	case DeadlineSoon       = 'deadline_soon';
	case DeadlineMissed     = 'deadline_missed';
	case LessonSoon         = 'lesson_soon';
	case WorkGraded         = 'work_graded';
	case WorkReturned       = 'work_returned';
	case AttemptGraded      = 'attempt_graded';
	case ReviewNeeded       = 'review_needed';
	case SubstituteAssigned = 'substitute_assigned';
	case AttendanceMissed   = 'attendance_missed';
	/** Этап 5 (Tasks.md): урок вне расписания открылся ученикам. */
	case LessonOpened       = 'lesson_opened';
	/** Ученикам группы — при утверждении замены преподавателя (Tasks.md, блок B). */
	case SubstituteAssignedStudent = 'substitute_assigned_student';
	/** Ученикам (+эффективному преподавателю) — при разовой замене кабинета занятия/периода. */
	case RoomChanged        = 'room_changed';
	/** Ученику — преподаватель сбросил его попытки/сдачи по работе/экзамену (2026-08-21). */
	case AttemptReset       = 'attempt_reset';
	/** Преподавателю — ученик сдал домашнюю работу (только тип «домашнее задание»). */
	case HomeworkSubmitted  = 'homework_submitted';
	/** Преподавателю — изменения курса доехали до КТП группы (уроки добавлены/убраны). */
	case ProgramUpdated     = 'program_updated';
	case CourseAccessGranted = 'course_access_granted';
	/** Преподавателю — в группу зачислен новый ученик. */
	case StudentJoined      = 'student_joined';
	/** Преподавателю — через час после окончания занятия посещаемость так и не отмечена. */
	case JournalNotFilled   = 'journal_not_filled';
	/** Преподавателю — через 3 часа после окончания занятия запись так и не прикреплена (модуль видеозаписей включён). */
	case RecordingMissing   = 'recording_missing';
	/** Родителю — ученик пропустил подряд больше двух занятий; администратору — уже два. */
	case AbsenceStreak      = 'absence_streak';
	/** Администратору — через сутки после занятия журнал посещаемости так и не заполнен. */
	case JournalOverdue     = 'journal_overdue';
	case MissingTopic = 'missing_topic';
	case MissingTopicTeacher = 'missing_topic_teacher';
	/** Администратору — ученик не сдал к сроку третью подряд домашнюю работу. */
	case HomeworkStreak     = 'homework_streak';
	/** Администратору — работа ждёт проверки 48 часов после «Сдана работа — нужна проверка». */
	case ReviewOverdue      = 'review_overdue';
	/** Администратору — преподаватель не заходил в систему во время своего занятия, замены нет. */
	case TeacherAbsent      = 'teacher_absent';

	// ===== Экзамены вне курса (этап 9): только кабинет, письма не отправляются =====
	case ExamRegistrationOpened = 'exam_registration_opened';
	case ExamRegistrationConfirmed = 'exam_registration_confirmed';
	case ExamRegistrationChanged = 'exam_registration_changed';
	case ExamRegistrationCancelled = 'exam_registration_cancelled';
	case ExamMissed = 'exam_missed';
	case ExamTomorrow = 'exam_tomorrow';
	case ExamSoon = 'exam_soon';
	case ExamEntryOpened = 'exam_entry_opened';
	case ExamWorkAccepted = 'exam_work_accepted';
	case ExamWorkSubmitted = 'exam_work_submitted';
	case ExamApproved = 'exam_approved';
	case ExamResultCorrected = 'exam_result_corrected';
	case ExamExtended = 'exam_extended';
	case ExamSessionMoved = 'exam_session_moved';
	case ExamSessionCancelled = 'exam_session_cancelled';
	case ExamPaymentNeedsHelp = 'exam_payment_needs_help';
	case ExamGuestAcceptedManually = 'exam_guest_accepted_manually';
	case ExamReconcileFailed = 'exam_reconcile_failed';
	case ExamSourceLimit = 'exam_source_limit';
	case ExamStaffRegistration = 'exam_staff_registration';

	/** Ученику — назначено или перенесено дополнительное занятие вне расписания. */
	case ExtraLessonScheduled = 'extra_lesson_scheduled';
	/** Ученику — дополнительное занятие отменено. */
	case ExtraLessonCancelled = 'extra_lesson_cancelled';

	/** Ученику — ему выдан временный доступ: полный откроется, когда родитель заполнит анкету. */
	case TrialAccess = 'trial_access';

	/** Заголовок плитки уведомления. */
	public function title(): string {
		return match ( $this ) {
			self::VideoUploaded      => 'Появилась запись занятия',
			self::DeadlineSoon       => 'Дедлайн через 24 часа',
			self::DeadlineMissed     => 'Дедлайн пропущен',
			self::LessonSoon         => 'Занятие через 30 минут',
			self::WorkGraded         => 'Работа проверена',
			self::WorkReturned       => 'Работа возвращена на доработку',
			self::AttemptGraded      => 'Экзамен проверен',
			self::ReviewNeeded       => 'Сдана работа — нужна проверка',
			self::SubstituteAssigned => 'Вам назначена замена',
			self::AttendanceMissed   => 'Пропущено занятие',
			self::LessonOpened       => 'Урок начался',
			self::SubstituteAssignedStudent => 'Замена преподавателя',
			self::RoomChanged        => 'Изменился кабинет',
			self::AttemptReset       => 'Попытка сброшена',
			self::HomeworkSubmitted  => 'Сдана домашняя работа',
			self::ProgramUpdated     => 'Курс обновился в КТП',
			self::CourseAccessGranted => 'Вам предоставлен доступ к курсу',
			self::StudentJoined      => 'Новый ученик в группе',
			self::JournalNotFilled   => 'Не заполнен журнал',
			self::RecordingMissing   => 'Не прикреплена запись занятия',
			self::AbsenceStreak      => 'Ученик не посещает занятия!',
			self::MissingTopicTeacher => 'Внимание! Для следующего занятия еще не назначена тема',
			self::MissingTopic => 'Преподаватель не назначил тему',
			self::JournalOverdue     => 'Преподаватель не заполнил журнал',
			self::HomeworkStreak     => 'Ученик не сдаёт работы',
			self::ReviewOverdue      => 'Работа не проверена 48 часов',
			self::TeacherAbsent      => 'Преподавателя нет на месте',
			self::ExamRegistrationOpened => 'Открыта запись на экзамен',
			self::ExamRegistrationConfirmed => 'Запись на экзамен подтверждена',
			self::ExamRegistrationChanged => 'Запись на экзамен изменена',
			self::ExamRegistrationCancelled => 'Запись на экзамен отменена',
			self::ExamMissed => 'Экзамен пропущен, запись аннулирована',
			self::ExamTomorrow => 'Завтра экзамен',
			self::ExamSoon => 'Экзамен скоро начнётся',
			self::ExamEntryOpened => 'Вход на экзамен открыт',
			self::ExamWorkAccepted => 'Работа принята',
			self::ExamWorkSubmitted => 'Экзамен сдан — нужна проверка',
			self::ExamApproved => 'Работа утверждена',
			self::ExamResultCorrected => 'Результат исправлен',
			self::ExamExtended => 'Время экзамена продлено',
			self::ExamSessionMoved => 'Сеанс экзамена перенесён',
			self::ExamSessionCancelled => 'Сеанс экзамена отменён',
			self::ExamPaymentNeedsHelp => 'Оплачено, требуется помощь',
			self::ExamGuestAcceptedManually => 'Гость допущен без оплаты',
			self::ExamReconcileFailed => 'Сбой сверки оплаты',
			self::ExamSourceLimit => 'Превышен лимит заявок по ссылке',
			self::ExamStaffRegistration => 'Новая запись на экзамен',
			self::TrialAccess => 'Временный доступ',
			self::ExtraLessonScheduled => 'Дополнительное занятие',
			self::ExtraLessonCancelled => 'Дополнительное занятие отменено',
		};
	}

	/** Цвет кружка плитки: ok — позитивное, warn — требует внимания, err — негативное, info — нейтральное. */
	public function tone(): string {
		return match ( $this ) {
			self::VideoUploaded, self::LessonSoon, self::SubstituteAssigned, self::LessonOpened,
			self::SubstituteAssignedStudent, self::RoomChanged, self::AttemptReset,
			self::ProgramUpdated, self::CourseAccessGranted, self::StudentJoined                      => 'info',
			self::WorkGraded, self::AttemptGraded, self::HomeworkSubmitted => 'ok',
			self::DeadlineSoon, self::WorkReturned, self::ReviewNeeded,
			self::JournalNotFilled, self::RecordingMissing, self::JournalOverdue, self::ReviewOverdue => 'warn',
			self::DeadlineMissed, self::AttendanceMissed, self::AbsenceStreak,
			self::MissingTopicTeacher, self::MissingTopic, self::HomeworkStreak, self::TeacherAbsent                      => 'err',
			self::ExtraLessonScheduled => 'info',
			self::ExtraLessonCancelled => 'warn',
			self::ExamRegistrationOpened, self::ExamRegistrationChanged, self::ExamTomorrow, self::ExamEntryOpened, self::ExamResultCorrected, self::ExamExtended, self::ExamStaffRegistration => 'info',
			self::ExamRegistrationConfirmed, self::ExamWorkAccepted, self::ExamApproved => 'ok',
			self::ExamRegistrationCancelled, self::ExamSoon, self::ExamWorkSubmitted, self::ExamSessionMoved, self::ExamSourceLimit, self::ExamGuestAcceptedManually, self::TrialAccess => 'warn',
			self::ExamMissed, self::ExamSessionCancelled, self::ExamPaymentNeedsHelp, self::ExamReconcileFailed => 'err',
		};
	}
}
