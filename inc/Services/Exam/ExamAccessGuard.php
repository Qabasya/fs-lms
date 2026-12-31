<?php
/**
 * Гейт управления проведениями по правам пользователя.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Exam\ExamEventDTO;
use Inc\DTO\Exam\ExamSessionDTO;
use Inc\DTO\Exam\ExamRegistrationDTO;
use Inc\DTO\Exam\ExamParticipationDTO;
use Inc\DTO\Assessment\AttemptDTO;
use Inc\Enums\Exam\ExamEventStatus;
use Inc\Enums\Exam\ExamSessionStatus;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Repositories\WPDBRepositories\ExamRegistrationRepository;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Managers\Person\UserManager;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\TeacherSubjectsService;

/**
 * Администратор платформы управляет проведениями, преподаватель — назначенными сеансами.
 * Методист получает обезличенную статистику. Группы определяют возможность назначения.
 */
class ExamAccessGuard {

	/** Проверяет область доступа сотрудника через существующее хранилище групп. */
	public function __construct(
		private readonly GroupsRepository $groups,
		private readonly UserManager $users,
		private readonly ExamSessionRepository $sessions,
		private readonly ExamRegistrationRepository $registrations,
		private readonly AssessmentAttemptRepository $attempts,
		private readonly ExamFormatRegistry $formats = new ExamFormatRegistry(),
	) {}

	/**
	 * Глобальный доступ администратора платформы.
	 *
	 * @param int $userId ID пользователя WordPress
	 *
	 * @return bool
	 */
	public function isGlobal( int $userId ): bool {
		return $this->isExamAdministrator( $userId );
	}

	/** Назначать ответственного может администратор платформы с правом работы с экзаменами. */
	public function canAssignResponsible( int $actorUserId ): bool {
		return $this->isExamAdministrator( $actorUserId );
	}

	public function canViewAnonymousStats( int $userId ): bool {
		return user_can( $userId, Capability::ViewExamStats->value );
	}

	public function isExamAdministrator( int $actorUserId ): bool {
		return user_can( $actorUserId, Capability::ManageExams->value )
			&& ( user_can( $actorUserId, Capability::Admin->value ) || user_can( $actorUserId, Capability::ManageLmsPlatform->value ) );
	}

	/** Действующее право преподавателя проводить назначенные ему сеансы. */
	public function canConductOwn( int $userId ): bool {
		return user_can( $userId, Capability::ManageExams->value ) && user_can( $userId, Capability::ManageLmsTeaching->value );
	}

	/** Предметы назначенных сеансов доступны и после смены групп преподавателя. */
	public function assignedSubjectKeys( int $userId ): array {
		return $this->canConductOwn( $userId ) ? TeacherSubjectsService::filterKeys( $userId, $this->sessions->assignedSubjectKeys( $userId ) ) : array();
	}

	public function canConductSession( int $userId, ExamSessionDTO $session, ExamEventDTO $event, bool $teacherView = false ): bool {
		if ( $session->eventId !== $event->id || ! TeacherSubjectsService::allowsSubject( $userId, $event->subjectKey ) ) {
			return false;
		}
		if ( ! $teacherView && $this->isExamAdministrator( $userId ) ) {
			return true;
		}
		// Однажды назначенный преподаватель сохраняет доступ к проверке,
		// даже если его группы сменились после проведения экзамена.
		return $this->canConductOwn( $userId ) && $session->responsibleUserId === $userId
			&& in_array( $event->status, array( ExamEventStatus::Published->value, ExamEventStatus::Completed->value ), true )
			&& ExamSessionStatus::Cancelled->value !== $session->status;
	}

	public function canConductGuestSession( int $userId, ExamSessionDTO $session, ExamEventDTO $event, bool $teacherView = false ): bool {
		return user_can( $userId, Capability::ManageExamGuests->value ) && $this->canConductSession( $userId, $session, $event, $teacherView );
	}

	public function canConductGuestParticipation( int $userId, ExamParticipationDTO $participation, ExamEventDTO $event, bool $teacherView = false ): bool {
		return user_can( $userId, Capability::ManageExamGuests->value ) && $this->canConductParticipation( $userId, $participation, $event, false, $teacherView );
	}

	public function canConductRegistration( int $userId, ExamRegistrationDTO $registration, ExamEventDTO $event, bool $lock = false, bool $teacherView = false ): bool {
		$session = $lock ? $this->sessions->findForUpdate( $registration->sessionId ) : $this->sessions->find( $registration->sessionId );
		return null !== $session && $this->canConductSession( $userId, $session, $event, $teacherView );
	}

	/** Сеанс попытки определяется по её выданной записи, а не по текущему владельцу проведения. */
	public function canConductAttempt( int $userId, AttemptDTO $attempt, ExamParticipationDTO $participation, ExamEventDTO $event, bool $lock = false, bool $teacherView = false ): bool {
		if ( $attempt->examParticipationId !== $participation->id || $participation->eventId !== $event->id ) {
			return false;
		}
		$registrationId = $attempt->examRegistrationId ?? ( $participation->currentAttemptId === $attempt->id ? $participation->activeRegistrationId : null );
		if ( null === $registrationId ) {
			// Старые результаты без привязки к записи остаются доступны администратору.
			return ! $teacherView && $this->isExamAdministrator( $userId );
		}
		$registration = $this->registrations->find( $registrationId );
		return null !== $registration && $registration->participationId === $participation->id
			&& $this->canConductRegistration( $userId, $registration, $event, $lock, $teacherView );
	}

	public function canConductParticipation( int $userId, ExamParticipationDTO $participation, ExamEventDTO $event, bool $lock = false, bool $teacherView = false ): bool {
		if ( $participation->eventId !== $event->id ) {
			return false;
		}
		if ( null !== $participation->currentAttemptId ) {
			$attempt = $this->attempts->find( $participation->currentAttemptId );
			return null !== $attempt && $this->canConductAttempt( $userId, $attempt, $participation, $event, $lock, $teacherView );
		}
		$registration = null !== $participation->activeRegistrationId ? $this->registrations->find( $participation->activeRegistrationId ) : null;
		return null !== $registration && $registration->participationId === $participation->id
			? $this->canConductRegistration( $userId, $registration, $event, $lock, $teacherView )
			: ! $teacherView && $this->isExamAdministrator( $userId );
	}

	/** Новый ответственный — действующий преподаватель этого направления. */
	public function canBeResponsible( int $userId, string $subjectKey ): bool {
		return null !== $this->activeTeacher( $userId ) && ( TeacherSubjectsService::enforcementEnabled()
			? TeacherSubjectsService::allowsSubject( $userId, $subjectKey )
			: in_array( $subjectKey, $this->subjectKeysFor( $userId ), true ) );
	}

	/** @return list<array{id:int,name:string}> */
	public function responsibleChoices( string $subjectKey ): array {
		$choices = array();
		if ( TeacherSubjectsService::enforcementEnabled() ) {
			foreach ( get_users( array( 'role__in' => array( UserRole::FSTeacher->value, 'administrator' ) ) ) as $user ) {
				if ( $this->canBeResponsible( (int) $user->ID, $subjectKey ) ) {
					$choices[ $user->ID ] = array( 'id' => (int) $user->ID, 'name' => $user->display_name ?: $user->user_login );
				}
			}
			uasort( $choices, static fn( array $a, array $b ): int => strcmp( $a['name'], $b['name'] ) );
			return array_values( $choices );
		}
		foreach ( $this->groups->findBySubjectKey( $subjectKey ) as $group ) {
			$id = (int) ( $group->teacher_id ?? 0 );
			if ( $id <= 0 || ! empty( $group->deleted_at ) || isset( $choices[ $id ] ) ) {
				continue;
			}
			$user = $this->activeTeacher( $id );
			if ( null !== $user ) {
				$choices[ $id ] = array( 'id' => $id, 'name' => $user->display_name ?: $user->user_login );
			}
		}
		uasort( $choices, static fn( array $a, array $b ): int => strcmp( $a['name'], $b['name'] ) );
		return array_values( $choices );
	}

	private function activeTeacher( int $userId ): ?\WP_User {
		$user = $this->users->find( $userId );
		if ( null === $user || ! array_intersect( array( UserRole::FSTeacher->value, 'administrator' ), (array) $user->roles )
			|| ! user_can( $userId, Capability::ManageLmsTeaching->value ) || ! user_can( $userId, Capability::ManageExams->value ) ) {
			return null;
		}
		return $user;
	}

	/**
	 * Предметы групп, где пользователь указан учителем.
	 *
	 * Пустой результат означает отсутствие групп и отсутствие прав.
	 * Без запасного варианта «все предметы».
	 *
	 * @param int $userId ID пользователя WordPress (teacher_id в таблице групп)
	 *
	 * @return string[] Ключи предметов (уникальные, отсортированные)
	 */
	public function subjectKeysFor( int $userId ): array {
		$groups   = $this->groups->findByTeacherId( $userId );
		$subjects = array();

		foreach ( $groups as $group ) {
			// Пропускаем удалённые группы
			if ( null !== $group->deleted_at ) {
				continue;
			}

			$subjects[ $group->subject_key ] = true;
		}

		$keys = array_keys( $subjects );
		sort( $keys );
		return TeacherSubjectsService::filterKeys( $userId, $keys );
	}

	/**
	 * Может ли пользователь управлять проведениями этого предмета.
	 *
	 * @param int    $userId    ID пользователя
	 * @param string $subjectKey Ключ предмета
	 *
	 * @return bool
	 */
	public function canManageSubject( int $userId, string $subjectKey ): bool {
		return $this->isExamAdministrator( $userId ) && $this->formats->supportsSubject( $subjectKey );
	}

	/**
	 * Может ли пользователь управлять конкретным проведением.
	 *
	 * Управление проведением доступно администратору платформы.
	 */
	public function canManageEvent( int $userId, ExamEventDTO $event ): bool {
		return $this->isExamAdministrator( $userId );
	}

	/**
	 * Может ли пользователь управлять гостевой записью проведения (источники и ссылки приглашений): право на гостей плюс право на проведение.
	 */
	public function canManageEventGuests( int $userId, ExamEventDTO $event ): bool {
		return user_can( $userId, Capability::ManageExamGuests->value ) && $this->canManageEvent( $userId, $event );
	}

	/**
	 * Разбор оплат гостей доступен администратору с финансовым правом.
	 */
	public function canResolvePayments( int $userId, ExamEventDTO $event ): bool {
		return $this->isExamAdministrator( $userId ) && user_can( $userId, Capability::ResolveExamPayments->value );
	}

	/**
	 * Предметы из переданного списка, которыми пользователь может управлять.
	 *
	 * Для селектора предмета: глобальному пользователю — все, локальному — пересечение.
	 *
	 * @param int      $userId         ID пользователя
	 * @param string[] $allSubjectKeys Все доступные ключи предметов
	 *
	 * @return string[] Управляемые ключи (в исходном порядке)
	 */
	public function manageableSubjectKeys( int $userId, array $allSubjectKeys ): array {
		$examSubjects = array_values( array_filter( $allSubjectKeys, fn ( string $key ): bool => $this->formats->supportsSubject( $key ) ) );

		if ( $this->isGlobal( $userId ) || $this->canViewAnonymousStats( $userId ) ) {
			return TeacherSubjectsService::filterKeys( $userId, $examSubjects );
		}

		return $this->assignedSubjectKeys( $userId );
	}
}
