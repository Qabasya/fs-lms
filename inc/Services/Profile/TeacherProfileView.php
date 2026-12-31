<?php

declare( strict_types=1 );

namespace Inc\Services\Profile;

use Inc\Contracts\ProfileViewInterface;
use Inc\DTO\Profile\ProfileContext;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Course\AccessMode;
use Inc\Enums\Course\GroupType;
use Inc\Enums\Course\WorkType;
use Inc\Enums\Subject\TaskTemplate;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Wp\PageRoutes;
use Inc\Managers\Course\CourseManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\TeacherGroupResolver;
use Inc\Services\Course\TeacherSubjectsService;
use Inc\Services\Exam\ExamAccessGuard;
use Inc\Services\Profile\Learner\LearnerRankingSection;

/**
 * Class TeacherProfileView
 *
 * Витрина преподавателя: его инструменты — Главная, Журнал, КТП.
 * Группы препода рендерятся в сайдбаре отдельным блоком (фронт).
 * Офис (`FSOffice`) дополнительно получает экран «Замены» (Эпики 5+9).
 * Раздел «Мои экзамены» показывается **по праву** (`ManageExams`, `ResolveExamPayments`), а не по роли: администратор WordPress
 * без LMS-роли получает витрину офиса, но обязан видеть экзамены; офис без `ManageExams` видит только «Оплаты гостей».
 *
 * @package Inc\Services\Profile
 *
 * Витрина отвечает и за меню (`nav`/`screens`), и за блоки конфига своих
 * экранов: раньше вторая половина жила в {@see ProfileViewResolver::teacherConfig()},
 * из-за чего резолвер знал устройство чужого экрана (аудит §2.3).
 */
final class TeacherProfileView implements ProfileViewInterface {

	/**
	 * @param GroupsRepository   $groups   Группы (препод — свои, офис — все)
	 * @param CourseManager      $courses  Курсы для блока «Мои курсы»
	 * @param SubjectRepository  $subjects Названия предметов
	 */
	public function __construct(
		private readonly GroupsRepository  $groups,
		private readonly CourseManager     $courses,
		private readonly SubjectRepository $subjects,
		private readonly ExamAccessGuard   $examGuard,
		private readonly RankingAccessService $rankingAccess,
		private readonly LearnerRankingSection $ranking,
		private readonly TeacherGroupResolver $teacherGroups,
	) {}

	public function builderConfig( ProfileContext $context ): array {
		$subjects = array();
		foreach ( $this->subjects->readActive() as $subject ) {
			if ( ! TeacherSubjectsService::allowsSubject( $context->wpUserId, $subject->key ) ) {
				continue;
			}
			$subjects[] = array( 'key' => $subject->key, 'name' => $subject->name );
		}
		$templates = array();
		foreach ( WorkType::cases() as $type ) {
			$templates[ $type->value ] = array_map( static fn( TaskTemplate $template ): array => array(
				'value' => $template->value,
				'label' => TaskTemplate::Standard === $template ? 'Текст' : $template->label(),
			), $type->allowedTemplates() );
		}
		$assignment = $this->coursePickerConfig( $context->wpUserId );
		$groups = array();
		if ( null !== $assignment ) {
			$rows = $this->isWpAdministrator( $context ) ? $this->groups->findAll() : $this->assignedGroupRows( $context );
			foreach ( $rows as $group ) {
				if ( ! empty( $group->self_paced_course_id ) || ! empty( $group->deleted_at ) ) {
					continue;
				}
				$groups[] = array(
					'id' => (int) $group->id,
					'name' => (string) $group->name,
					'subject_key' => (string) $group->subject_key,
					'course_id' => (int) ( $group->course_id ?? 0 ),
					'locked' => ! empty( $group->program_locked_at ),
				);
			}
		}
		return array(
			'assignment' => $assignment,
			'assignmentGroups' => $groups,
			'audienceSubjects' => array_values( array_map( static fn( $subject ): array => array( 'key' => $subject->key, 'name' => $subject->name, 'archived' => $subject->archived ), array_filter( $this->subjects->readAll(), static fn( $subject ): bool => TeacherSubjectsService::allowsSubject( $context->wpUserId, $subject->key ) ) ) ),
			'subjects' => $subjects,
			'taskTemplates' => $templates,
			'preview' => PageRoutes::CoursePreview->url(),
			'copy' => array( 'nonce' => Nonce::Subject->create(), 'actions' => array( 'clone' => AjaxHook::CloneWork->jsAction(), 'cloneAssessment' => AjaxHook::CloneAssessment->jsAction() ) ),
			'task' => array( 'nonce' => Nonce::TaskContent->create(), 'actions' => array(
				'getForm' => AjaxHook::GetTaskEditorForm->jsAction(),
				'save' => AjaxHook::SaveTaskContent->jsAction(),
			) ),
			'maxSteps' => \Inc\Services\Course\LessonAuthoringService::MAX_STEPS_PER_LESSON,
			'course' => array( 'nonce' => Nonce::AuthorCourse->create(), 'actions' => array(
				'getList' => AjaxHook::GetBuilderCourses->jsAction(),
				'getTree' => AjaxHook::GetCourseBuilder->jsAction(),
				'getCollaborators' => AjaxHook::GetCourseCollaborators->jsAction(),
				'searchCollaborators' => AjaxHook::SearchCourseCollaborators->jsAction(),
				'changeCollaborator' => AjaxHook::ChangeCourseCollaborator->jsAction(),
				'lessonPreview' => AjaxHook::GetBuilderLessonPreview->jsAction(),
				'getLessonList' => AjaxHook::GetBuilderLessons->jsAction(),
				'create' => AjaxHook::CreateCourseDraft->jsAction(),
				'createOnline' => AjaxHook::CreateOnlineCourseDraft->jsAction(),
				'save' => AjaxHook::SaveCourseMeta->jsAction(),
				'structure' => AjaxHook::SaveCourseStructure->jsAction(),
				'addLesson' => AjaxHook::CreateLessonInModule->jsAction(),
				'importLessons' => AjaxHook::ImportLessonsFromSubject->jsAction(),
				'updateLesson' => AjaxHook::UpdateLessonMeta->jsAction(),
			) ),
			'lesson' => array( 'nonce' => Nonce::AuthorLesson->create(), 'actions' => array(
				'save' => AjaxHook::SaveLessonSteps->jsAction(),
				'getWorks' => AjaxHook::GetLessonWorkCandidates->jsAction(),
				'getCandidates' => AjaxHook::GetStepCandidates->jsAction(),
			) ),
			'work' => array( 'nonce' => Nonce::AuthorWork->create(), 'actions' => array(
				'create' => AjaxHook::CreateWorkDraft->jsAction(),
				'getItems' => AjaxHook::GetWorkItemCandidates->jsAction(),
				'save' => AjaxHook::SaveWorkItems->jsAction(),
				'rename' => AjaxHook::RenameWork->jsAction(),
			) ),
			'variant' => array( 'nonce' => Nonce::AuthorAssessment->create(), 'actions' => array(
				'list' => AjaxHook::GetExamVariants->jsAction(),
				'save' => AjaxHook::SaveExamVariant->jsAction(),
				'saveItems' => AjaxHook::SaveAssessmentItems->jsAction(),
			) ),
			'variantCopy' => array( 'nonce' => Nonce::Subject->create(), 'actions' => array( 'clone' => AjaxHook::CloneAssessment->jsAction() ) ),
			'previewApi' => array( 'nonce' => Nonce::AuthorAssessment->create(), 'actions' => array(
				'getRef' => AjaxHook::GetRefPreview->jsAction(),
				'getTask' => AjaxHook::GetTaskPreview->jsAction(),
			) ),
		);
	}

	public function navigation( ProfileContext $context ): array {
		if ( UserRole::FSMethodist === $context->role ) {
			$examNav = user_can( $context->wpUserId, Capability::ViewExamStats->value ) ? array( array( 'key' => 'exam-stats', 'label' => 'Статистика экзаменов' ) ) : array();
			return array( 'nav' => array( array( 'key' => 'ktp', 'label' => 'КТП и расписание' ) ), 'screens' => array_merge( array( 'ktp' ), array_column( $examNav, 'key' ) ), 'examNav' => $examNav );
		}
		// T12.7: пункт «Группы» убран из меню — экран остаётся в $screens (маршрут жив),
		// вход теперь только кликом по группе в сайдбарном блоке «Мои группы» (D10, openGroupsFor).
		$nav = array(
			array( 'key' => 'dashboard', 'label' => 'Главная' ),
			array( 'key' => 'ranking', 'label' => 'Рейтинг' ),
			array( 'key' => 'activity', 'label' => 'Активность' ),
		);
		// teacher-courses — страница курса (Tasks.md З4): вход кликом по курсу в сайдбаре, не из меню.
		$screens = array( 'dashboard', 'groups', 'journal', 'works', 'summary', 'ktp', 'activity', 'teacher-courses', 'ranking' );

		// Замены (кабинет + педагог) — офисный инструмент, препод не видит.
		if ( UserRole::FSOffice === $context->role ) {
			$nav[]     = array( 'key' => 'substitutions', 'label' => 'Замены' );
			$screens[] = 'substitutions';
		}

		// «Мои экзамены» — своя секция сайдбара, в общий `nav` пункты не попадают.
		// Предметы назначенных сеансов остаются в меню после смены групп преподавателя.
		$canExams    = user_can( $context->wpUserId, Capability::ManageExams->value ) && array() !== $this->manageableExamSubjects( $context );
		$canPayments = user_can( $context->wpUserId, Capability::ResolveExamPayments->value );
		$examNav     = array();
		if ( $canExams ) {
			$examNav = array(
				array( 'key' => 'exam-conduct', 'label' => 'Проведение экзамена' ),
				array( 'key' => 'exam-stats',   'label' => 'Статистика' ),
				array( 'key' => 'exam-plan',    'label' => 'Назначить экзамен' ),
				array( 'key' => 'exam-results', 'label' => 'Результаты' ),
			);
		}
		if ( ! $this->examGuard->isExamAdministrator( $context->wpUserId ) ) {
			$examNav = array_values( array_filter( $examNav, static fn ( array $item ): bool => 'exam-conduct' === $item['key'] ) );
		}
		if ( $this->examGuard->canViewAnonymousStats( $context->wpUserId ) && ! in_array( 'exam-stats', array_column( $examNav, 'key' ), true ) ) {
			$examNav[] = array( 'key' => 'exam-stats', 'label' => 'Статистика экзаменов' );
		}
		if ( $canPayments ) {
			$examNav[] = array( 'key' => 'exam-payments', 'label' => 'Оплаты гостей' );
		}
		$screens = array_merge( $screens, array_column( $examNav, 'key' ) );

		return array( 'nav' => $nav, 'screens' => $screens, 'examNav' => $examNav );
	}

	/** В преподавательской зоне даже совмещённая роль видит свои группы и замены. */
	public function teachingGroups( ProfileContext $context ): array {
		$rows = $this->assignedGroupRows( $context );
		$groups = $this->groupList( $rows );
		return array( 'groups' => $groups, 'ktpGroups' => $groups, 'coursesTaught' => $this->coursesTaught( $rows ) );
	}

	/** КТП методиста использует только разрешённые для назначения группы. */
	public function planningConfig( ProfileContext $context ): array {
		$courses = $this->coursePickerConfig( $context->wpUserId );
		$rows = null === $courses ? array() : ( $this->isWpAdministrator( $context ) ? $this->groups->findAll() : $this->assignedGroupRows( $context ) );
		$rows = array_filter( $rows, static fn( $group ): bool => empty( $group->self_paced_course_id ) && empty( $group->deleted_at ) );
		return array(
			'groups' => array_values( $this->groupList( $rows, false ) ),
			'schedule' => $this->scheduleConfig( false ),
			'courses' => $courses,
		);
	}

	public function build( ProfileContext $context ): array {
		$navigation = $this->navigation( $context );
		if ( UserRole::FSMethodist === $context->role ) {
			return array_merge( $navigation, $this->planningConfig( $context ), $navigation['examNav'] ? array( 'exams' => $this->examsConfig( $context ) ) : array() );
		}
		$config = array_merge( $navigation, $this->teacherConfig( $context ) );
		if ( array() !== $navigation['examNav'] ) {
			$config['exams'] = $this->examsConfig( $context );
		}

		return $config;
	}

	/**
	 * Экзаменационные предметы, по которым сотрудник может вести экзамены.
	 *
	 * @return string[]
	 */
	private function manageableExamSubjects( ProfileContext $context ): array {
		$all = array_map( static fn ( $subject ): string => (string) $subject->key, $this->subjects->readActive() );

		return array_values( array_unique( array_merge(
			$this->examGuard->manageableSubjectKeys( $context->wpUserId, $all ),
			$this->examGuard->assignedSubjectKeys( $context->wpUserId )
		) ) );
	}

	/**
	 * Блок конфига экранов экзаменов: nonce сотрудника, экшены, предметы, по которым он может назначать, готовность гостевой записи.
	 *
	 * @return array<string, mixed>
	 */
	private function examsConfig( ProfileContext $context ): array {
		$allowed = $this->manageableExamSubjects( $context );

		$subjects = array();
		foreach ( $allowed as $key ) {
			$subjects[] = array( 'key' => (string) $key, 'name' => $this->subjectName( (string) $key ) );
		}

		return array(
			'nonce'            => Nonce::ExamManage->create(),
			'actions'          => array(
				'getPlan'           => AjaxHook::GetExamPlan->jsAction(),
				'saveSession'       => AjaxHook::SaveExamSession->jsAction(),
				'deleteSession'     => AjaxHook::DeleteExamSession->jsAction(),
				'saveEvent'         => AjaxHook::SaveExamEvent->jsAction(),
				'publishEvent'      => AjaxHook::PublishExamEvent->jsAction(),
				'moveSession'       => AjaxHook::MoveExamSession->jsAction(),
				'cancelSession'     => AjaxHook::CancelExamSession->jsAction(),
				'cancelEvent'       => AjaxHook::CancelExamEvent->jsAction(),
				'deleteEvent'       => AjaxHook::DeleteExamEvent->jsAction(),
				'getSources'        => AjaxHook::GetExamSources->jsAction(),
				'saveSource'        => AjaxHook::SaveExamSource->jsAction(),
				'issueSourceLink'   => AjaxHook::IssueExamSourceLink->jsAction(),
				'reissueSourceLink' => AjaxHook::ReissueExamSourceLink->jsAction(),
				'revokeSourceLink'  => AjaxHook::RevokeExamSourceLink->jsAction(),
				'toggleSource'      => AjaxHook::ToggleExamSource->jsAction(),
				'deleteSource'      => AjaxHook::DeleteExamSource->jsAction(),
				'setPublicRegistration' => AjaxHook::SetExamPublicRegistration->jsAction(),
				'getConduct'        => AjaxHook::GetExamConduct->jsAction(),
				'getResults'        => AjaxHook::GetExamResults->jsAction(),
				'getStats'          => AjaxHook::GetExamStats->jsAction(),
				'cancelRegistration' => AjaxHook::CancelExamRegistrationByStaff->jsAction(),
				'transferRegistration' => AjaxHook::TransferExamRegistration->jsAction(),
				'extendAttempt'     => AjaxHook::ExtendExamAttempt->jsAction(),
				'markArrival'       => AjaxHook::MarkExamArrival->jsAction(),
				'setSeat'           => AjaxHook::SetExamSeat->jsAction(),
				'assignPaperVariant' => AjaxHook::AssignExamPaperVariant->jsAction(),
				'addGuest'          => AjaxHook::AddExamGuestOnSite->jsAction(),
				'addStudent'        => AjaxHook::AddExamStudent->jsAction(),
				'issuePayLink'      => AjaxHook::IssueExamGuestPayLink->jsAction(),
				'acceptHold'        => AjaxHook::AcceptExamHoldWithoutPayment->jsAction(),
				'admitGuest'        => AjaxHook::AdmitExamGuest->jsAction(),
				'confirmGuest'      => AjaxHook::ConfirmExamGuest->jsAction(),
				'deleteRegistration' => AjaxHook::DeleteExamRegistration->jsAction(),
				'issueEntryLink'    => AjaxHook::IssueExamEntryLink->jsAction(),
				'issueResultLink'   => AjaxHook::IssueExamResultLink->jsAction(),
				'anonymizeGuest'    => AjaxHook::AnonymizeExamGuest->jsAction(),
				'deleteGuest'       => AjaxHook::DeleteExamGuest->jsAction(),
				'markLinkPassed'    => AjaxHook::MarkExamLinkPassed->jsAction(),
				'getPaymentQueue'   => AjaxHook::GetExamPaymentQueue->jsAction(),
				'resolvePayment'    => AjaxHook::ResolveExamPayment->jsAction(),
				'getReports'        => AjaxHook::GetExamReports->jsAction(),
				'saveReport'        => AjaxHook::SaveExamReport->jsAction(),
				'addReportMember'   => AjaxHook::AddExamReportMember->jsAction(),
				'removeReportMember' => AjaxHook::RemoveExamReportMember->jsAction(),
				'issueReportLink'   => AjaxHook::IssueExamReportLink->jsAction(),
				'revokeReportLink'  => AjaxHook::RevokeExamReportLink->jsAction(),
				'revokeResultLink'  => AjaxHook::RevokeExamResultLink->jsAction(),
				'approveAttempts'   => AjaxHook::ApproveExamAttempts->jsAction(),
				'correctResult'     => AjaxHook::CorrectExamResult->jsAction(),
				'exportParticipants' => AjaxHook::ExportExamParticipants->jsAction(),
				'printList'         => AjaxHook::GetExamPrintList->jsAction(),
				'getUnregistered'   => AjaxHook::GetExamUnregistered->jsAction(),
				'exportUnregistered' => AjaxHook::ExportExamUnregistered->jsAction(),
				'printUnregistered' => AjaxHook::GetExamUnregisteredPrintList->jsAction(),
			),
			'subjects'         => $subjects,
			'assignedSubjectKeys' => $this->examGuard->assignedSubjectKeys( $context->wpUserId ),
			// Выгрузка и печать списка участников — только при обоих экспортных правах (стандарт выгрузки ПД).
			// Вкладка «Гость» в «Добавить участника» — только при праве на гостей; сервер проверит его снова.
			'canManageGuests'  => user_can( $context->wpUserId, Capability::ManageExamGuests->value ),
			// «Создать отчёт» на экране «Результаты» — только с правом выдавать результаты школам; сервер проверит его снова.
			// «Удалить данные гостя» — оба права (раздел и персональные данные); сервер проверит их снова.
			'canAnonymizeGuests' => user_can( $context->wpUserId, Capability::ManageExamGuests->value ) && user_can( $context->wpUserId, Capability::ManageLmsPlatform->value ),
			'canShareResults'  => user_can( $context->wpUserId, Capability::ShareExamResults->value ),
			'canExportPii'     => user_can( $context->wpUserId, Capability::ManageLmsPlatform->value ) && user_can( $context->wpUserId, Capability::ExportPII->value ),
		);
	}

	/**
	 * Блоки экранов препода/офиса: группы, расписание, журнал, ростер,
	 * сводка, оценивание, дашборд; офису дополнительно — «Замены».
	 *
	 * Препод видит свои группы; FSOffice — ВСЕ группы (доступ к любой
	 * и так разрешён `canManage` по `ManageLmsPlatform`).
	 *
	 * @return array<string, mixed>
	 */
	private function teacherConfig( ProfileContext $context ): array {
		$rows = ( UserRole::FSOffice === $context->role )
			? $this->groups->findAll()
			: $this->groups->findByTeacherId( $context->wpUserId );
		$rows = array_values( array_filter( $rows, static fn( $group ): bool => TeacherSubjectsService::allowsSubject( $context->wpUserId, (string) ( $group->subject_key ?? '' ) ) ) );

		$config = array(
			'ranking' => array(
				'nonce' => Nonce::SaveSchedule->create(),
				'actions' => array( 'getRanking' => AjaxHook::GetSubjectRanking->jsAction() ),
				'subjects' => $this->rankingAccess->subjectsFor( $context->wpUserId ),
				// Варианты селекта периода (начавшиеся периоды текущего учебного года), чтобы рейтинг прошлых периодов открывался сразу.
				'periods' => $this->ranking->periodsFor( current_time( 'mysql' ) ),
			),
			'groups'   => $this->groupList( UserRole::FSOffice === $context->role ? $rows : $this->withCoveringGroups( $rows, $context ) ),
			// «Мои курсы» (#15-B): курсы, назначенные хотя бы одной из групп выше —
			// дедуп по course_id, т.к. несколько групп могут вести один курс.
			'coursesTaught'    => $this->coursesTaught( $rows ),
			'coursePreviewUrl' => PageRoutes::CoursePreview->url(),
			'schedule' => $this->scheduleConfig( true ),
			'courses' => $this->coursePickerConfig( $context->wpUserId ),
			'journal'  => array(
				'nonce'   => Nonce::SaveSchedule->create(),
				'actions' => array(
					'getJournal'     => AjaxHook::GetGroupJournal->jsAction(),
					'saveAttendance' => AjaxHook::SaveAttendance->jsAction(),
					'bulkAttendance' => AjaxHook::BulkAttendance->jsAction(),
					'clearAttendance' => AjaxHook::ClearAttendance->jsAction(),
				),
			),
			// Экран «Группы» (ростер + создание индивидуальных занятий, T10.7).
			// Блок назван `roster`, т.к. ключ `groups` занят списком групп сайдбара.
			'roster'   => array(
				'nonce'   => Nonce::SaveSchedule->create(),
				'actions' => array(
					'getRoster'        => AjaxHook::GetGroupRoster->jsAction(),
					'createIndividual' => AjaxHook::CreateIndividualLesson->jsAction(),
					'getFreeRooms'     => AjaxHook::GetFreeRooms->jsAction(),
					'lessonCandidates' => AjaxHook::GetLessonCandidates->jsAction(),
					'updateIndividual' => AjaxHook::UpdateIndividualLesson->jsAction(),
				),
			),
			// «Сводка по ученику» (T10.8, D8) — группы и ученики для выбора + занятия ученика.
			'summary'  => array(
				'nonce'   => Nonce::SaveSchedule->create(),
				'actions' => array(
					'getSummary'  => AjaxHook::GetStudentSummary->jsAction(),
					'getGroupWorkStudent' => AjaxHook::GetGroupWorkStudent->jsAction(),
					'getStudents' => AjaxHook::GetTeacherStudents->jsAction(),
				),
			),
			// Экран «Работы» (D3): один список работ прошедших занятий порциями + ученики работы.
			// review/attemptGrade ниже переиспользуются переходом в деталь работы (D2).
			'works'    => array(
				'nonce'   => Nonce::GradeWork->create(),
				'actions' => array(
					'getLessonMatrix'    => AjaxHook::GetGroupLessonMatrix->jsAction(),
					'getLessonTaskPreview' => AjaxHook::GetGroupLessonTaskPreview->jsAction(),
					'getPassedWorks'     => AjaxHook::GetPassedWorks->jsAction(),
					'getPassedStudents'  => AjaxHook::GetPassedWorkStudents->jsAction(),
					'creditWork'         => AjaxHook::CreditWork->jsAction(),
					'uncreditWork'       => AjaxHook::UncreditWork->jsAction(),
				),
			),
			// Деталь работы + оценивание (нонс GradeWork) для «Сводки по ученику» (T10.9).
			'review'   => array(
				'nonce'   => Nonce::GradeWork->create(),
				'actions' => array(
					'getDetail'         => AjaxHook::GetWorkDetail->jsAction(),
					'saveGrade'         => AjaxHook::SaveGrade->jsAction(),
					'returnSubmission'  => AjaxHook::ReturnSubmission->jsAction(),
					// Tasks.md, п. 6: «Проверка завершена» — перевод сдачи в «Проверенные».
					'completeReview'    => AjaxHook::CompleteReview->jsAction(),
					'resetAttempts'     => AjaxHook::ResetAttempts->jsAction(),
					// «Пройти заново»: история прошлых раундов сдачи (.docs/Tasks.md).
					'getAttemptHistory' => AjaxHook::GetWorkAttemptHistory->jsAction(),
				),
			),
			// Пооответное оценивание попытки экзамена (T11.9) — отдельный нонс GradeAttempt.
			'attemptGrade' => array(
				'nonce'   => Nonce::GradeAttempt->create(),
				'actions' => array(
					'gradeAttempt'   => AjaxHook::GradeAttempt->jsAction(),
					'uploadScan' => AjaxHook::UploadExamScan->jsAction(),
					// D18: «Утвердить работу» — открывает ответы ученику для ЕГЭ (без ручной проверки).
					'approveAttempt' => AjaxHook::ApproveAttempt->jsAction(),
				),
			),
			// D4: поштучное оценивание задания «Развёрнутый ответ» внутри submission-работы —
			// переиспользует уже существующий Этап-7 эндпоинт GradeBatchTask (пишет в
			// per-task строку submissions и пересчитывает агрегат), ранее не подключённый
			// ни к одному экрану кабинета.
			'batchGrade' => array(
				'nonce'   => Nonce::GradeBatch->create(),
				'actions' => array(
					'gradeTask' => AjaxHook::GradeBatchTask->jsAction(),
				),
			),
			'dashboard' => array(
				'nonce'   => Nonce::SaveSchedule->create(),
				'actions' => array(
					'getDashboard' => AjaxHook::GetProfileDashboard->jsAction(),
				),
			),
			// Страница курса преподавателя (Tasks.md З4): программа курса по клику в «Мои курсы».
			// Ключ не `courses`: он занят курс-пикером КТП выше (дубль затирал getCourses).
			'taughtCourses' => array(
				'nonce'   => Nonce::SaveSchedule->create(),
				'actions' => array(
					'getProgram' => AjaxHook::GetTaughtCourseProgram->jsAction(),
				),
			),
			// Экран «Активность»: лента событий группы и история решений задач.
			// Три под-блока, потому что домены разные и нонс у каждого свой —
			// createApi() принимает ровно пару {nonce, actions}.
			'activity' => array(
				'events'   => array(
					'nonce'   => Nonce::GroupActivity->create(),
					'actions' => array( 'getEvents' => AjaxHook::GetGroupActivity->jsAction() ),
				),
				'program'  => array(
					'nonce'   => Nonce::SaveSchedule->create(),
					'actions' => array( 'getProgram' => AjaxHook::GetGroupProgram->jsAction() ),
				),
				'attempts' => array(
					'nonce'   => Nonce::TaskAttempts->create(),
					'actions' => array( 'getAttempts' => AjaxHook::GetTaskAttempts->jsAction() ),
				),
			),
		);

		if ( user_can( $context->wpUserId, Capability::AuthorLmsCourses->value ) && user_can( $context->wpUserId, Capability::ManageLmsTeaching->value ) ) {
			$config['scheduleAuthor'] = $this->builderConfig( $context );
			$config['schedule']['actions'] += array(
				'getScheduledContext' => AjaxHook::GetScheduledLessonContext->jsAction(),
				'createScheduledDraft' => AjaxHook::CreateScheduledLessonDraft->jsAction(),
				'getScheduledDraft' => AjaxHook::GetScheduledLessonDraft->jsAction(),
				'finishScheduledDraft' => AjaxHook::FinishScheduledLessonDraft->jsAction(),
			);
		}

		// Витрина офиса уже содержит все группы. Для администратора с витриной
		// преподавателя расширяем только КТП, сохраняя остальные списки.
		if ( UserRole::FSTeacher === $context->role && $this->isWpAdministrator( $context ) ) {
			$config['ktpGroups'] = $this->groupList( $this->groups->findAll() );
		}

		// Экран «Замены» — только офис (кабинет + педагог).
		if ( UserRole::FSOffice === $context->role ) {
			$config['substitutions'] = array(
				'nonce'   => Nonce::Substitution->create(),
				'actions' => array(
					'getData'      => AjaxHook::GetSubstitutionsData->jsAction(),
					// Переключение группы — только её замены, без списков преподавателей/кабинетов.
					'getGroupSubs' => AjaxHook::GetGroupSubstitutions->jsAction(),
					'assign'       => AjaxHook::AssignSubstitute->jsAction(),
					'revoke'       => AjaxHook::RevokeSubstitute->jsAction(),
					'setRoom'      => AjaxHook::SetRoomOverride->jsAction(),
				),
			);
		}

		return $config;
	}

	/** В WordPress администратор имеет права платформы и без явной роли lms_office. */
	private function isWpAdministrator( ProfileContext $context ): bool {
		return in_array( 'administrator', get_userdata( $context->wpUserId )->roles ?? array(), true );
	}

	/** Свои группы и группы с действующим/будущим замещением. */
	private function assignedGroupRows( ProfileContext $context ): array {
		return $this->withCoveringGroups( $this->groups->findByTeacherId( $context->wpUserId ), $context );
	}

	/** Группы с действующим/будущим замещением также присутствуют в переходах с главной. */
	private function withCoveringGroups( array $rows, ProfileContext $context ): array {
		$rows = array_values( array_filter( $rows, static fn( $group ): bool => TeacherSubjectsService::allowsSubject( $context->wpUserId, (string) ( $group->subject_key ?? '' ) ) ) );
		$byId = array_column( $rows, null, 'id' );
		foreach ( $this->teacherGroups->idsFor( $context->wpUserId, false ) as $groupId ) {
			if ( isset( $byId[ $groupId ] ) ) {
				continue;
			}
			$group = $this->groups->findById( $groupId );
			if ( $group && empty( $group->self_paced_course_id ) ) {
				$byId[ $groupId ] = $group;
			}
		}
		return array_values( $byId );
	}

	private function groupList( array $rows, bool $canTeach = true ): array {
		return array_map(
			fn( $g ): array => array(
				'id'          => (int) $g->id,
				'name'        => ! empty( $g->self_paced_course_id ) ? ( $this->courses->get( (int) $g->self_paced_course_id )?->title ?? 'Самостоятельный курс' ) : $g->name,
				'self_paced_course_id' => ! empty( $g->self_paced_course_id ) ? (int) $g->self_paced_course_id : null,
				'course_id' => (int) ( $g->course_id ?? 0 ),
				'service_course_title' => ! empty( $g->self_paced_course_id ) ? ( $this->courses->get( (int) $g->self_paced_course_id )?->title ?? 'Самостоятельный курс' ) : '',
				'subject'     => $this->subjectName( (string) $g->subject_key ),
				'subject_key' => (string) $g->subject_key, // ключ настроенного цвета предмета
				'avatar'      => $this->courses->avatarUrl( (int) ( $g->course_id ?? 0 ) ), // аватар курса группы
				'broadcast_url' => $canTeach ? (string) ( $g->broadcast_url ?? '' ) : '', // ссылка по умолчанию в модалке доп. занятия
				// Эпик 15: открытая группа — фронт скрывает КТП/посещаемость.
				'access_mode' => AccessMode::fromValueOrDefault( (string) ( $g->access_mode ?? '' ) )->value,
				'group_type' => GroupType::fromGroup( $g )->value,
			),
			$rows
		);
	}

	private function scheduleConfig( bool $canTeach ): array {
		$config = array(
			'nonce'   => Nonce::SaveSchedule->create(),
			'actions' => array(
				'getCalendar'   => AjaxHook::GetGroupCalendar->jsAction(),
				'pin'           => AjaxHook::PinLesson->jsAction(),
				'unpin'         => AjaxHook::UnpinLesson->jsAction(),
				'getProgram'    => AjaxHook::GetGroupProgram->jsAction(),
				'publish'       => AjaxHook::PublishProgram->jsAction(),
				'unpublish'     => AjaxHook::UnpublishProgram->jsAction(),
				'getDeadlines'  => AjaxHook::GetWorkDeadlines->jsAction(),
				'saveDeadlines' => AjaxHook::SaveWorkDeadlines->jsAction(),
				'setRecordingUrl' => AjaxHook::SetRecordingUrl->jsAction(),
				'setLessonBroadcast' => AjaxHook::SetLessonBroadcast->jsAction(),
				'replaceTopic'  => AjaxHook::ReplaceProgramTopic->jsAction(),
				'removeContinuation' => AjaxHook::RemoveProgramContinuation->jsAction(),
				'getIndividual'    => AjaxHook::GetIndividualSlots->jsAction(),
				'lessonCandidates' => AjaxHook::GetLessonCandidates->jsAction(),
				'assignLesson'     => AjaxHook::AssignIndividualLesson->jsAction(),
				'createIndividual' => AjaxHook::CreateIndividualLesson->jsAction(),
				'getFreeRooms'     => AjaxHook::GetFreeRooms->jsAction(),
				'updateIndividual' => AjaxHook::UpdateIndividualLesson->jsAction(),
				'updateExtra'      => AjaxHook::UpdateExtraLessons->jsAction(),
				'deleteExtra'      => AjaxHook::DeleteExtraLessons->jsAction(),
				'getRoster'        => AjaxHook::GetGroupRoster->jsAction(),
			),
		);
		$config['canTeach'] = $canTeach;
		if ( ! $canTeach ) {
			$config['actions'] = array_intersect_key( $config['actions'], array_flip( array( 'getCalendar', 'publish', 'unpublish' ) ) );
		}
		return $config;
	}

	private function coursePickerConfig( int $userId ): ?array {
		if ( ! user_can( $userId, Capability::AssignGroupCourses->value ) ) {
			return null;
		}
		return array(
			'nonce' => Nonce::AssignCourse->create(),
			'actions' => array(
				'getCourses' => AjaxHook::GetSubjectCourses->jsAction(),
				'assignCourse' => AjaxHook::AssignCourse->jsAction(),
			),
		);
	}

	/**
	 * Дедуп курсов по `course_id` из сырых строк групп (#15-B): несколько групп
	 * могут вести один курс — в сайдбаре он должен быть одной строкой.
	 *
	 * @param object[] $rows Строки групп (raw stdClass, `GroupsRepository`).
	 * @return array<int, array{id:int, title:string, subject_key:string, avatar:string, group_ids:int[]}>
	 */
	private function coursesTaught( array $rows ): array {
		$courses = array();
		foreach ( $rows as $g ) {
			$courseId = (int) ( $g->course_id ?? 0 );
			if ( $courseId <= 0 ) {
				continue;
			}
			if ( ! isset( $courses[ $courseId ] ) ) {
				$course = $this->courses->get( $courseId );
				if ( null === $course ) {
					continue;
				}
				$courses[ $courseId ] = array(
					'id'              => $courseId,
					'title'           => $course->title,
					'subject_key'     => (string) $g->subject_key,
					'avatar'          => $this->courses->avatarUrl( $courseId ),
					'group_ids'       => array(),
				);
			}
			$courses[ $courseId ]['group_ids'][] = (int) $g->id;
		}

		return array_values( $courses );
	}

	/** Человекочитаемое имя предмета (fallback — слаг), как в LearnerService (#12). */
	private function subjectName( string $key ): string {
		return $this->subjects->getByKey( $key )?->name ?? $key;
	}

}
