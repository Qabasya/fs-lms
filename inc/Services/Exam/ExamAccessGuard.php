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

/**
 * Гейт управления проведениями по правам пользователя.
 *
 * **Глобальный доступ** — методист и администратор управляют проведениями любого предмета.
 *
 * **Локальный доступ** — преподаватель управляет проведениями только своих предметов
 * (предметы групп, где он указан учителем). Запасного варианта нет: пустой результат
 * `subjectKeysFor()` означает отсутствие групп и, как следствие, отсутствие прав.
 *
 * **Офис не может управлять проведениями** — у офисного пользователя нет `ManageExams`,
 * даже если есть `ManageSubjects`.
 *
 * **Замены** не даруют права: только администратор может передать право через смену
 * преподавателя в группе (не в рамках этапа 1).
 *
 * @package Inc\Services\Exam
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
	 * Глобальный доступ: методист или администратор на экзамены.
	 *
	 * @param int $userId ID пользователя WordPress
	 *
	 * @return bool
	 */
	public function isGlobal( int $userId ): bool {
		// Должен иметь ManageExams И (Admin OR ManageSubjects)
		if ( ! user_can( $userId, Capability::ManageExams->value ) ) {
			return false;
		}

		return user_can( $userId, Capability::Admin->value ) ||
				user_can( $userId, Capability::ManageSubjects->value );
	}

	/** Назначать ответственного может администратор платформы с правом работы с экзаменами. */
	public function canAssignResponsible( int $actorUserId ): bool {
		return $this->isExamAdministrator( $actorUserId );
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
		return $this->canConductOwn( $userId ) ? $this->sessions->assignedSubjectKeys( $userId ) : array();
	}

	public function canConductSession( int $userId, ExamSessionDTO $session, ExamEventDTO $event ): bool {
		if ( $session->eventId !== $event->id ) {
			return false;
		}
		if ( $this->isExamAdministrator( $userId ) ) {
			return true;
		}
		// Однажды назначенный преподаватель сохраняет доступ к проверке,
		// даже если его группы сменились после проведения экзамена.
		return $this->canConductOwn( $userId ) && $session->responsibleUserId === $userId
			&& in_array( $event->status, array( ExamEventStatus::Published->value, ExamEventStatus::Completed->value ), true )
			&& ExamSessionStatus::Cancelled->value !== $session->status;
	}

	public function canConductGuestSession( int $userId, ExamSessionDTO $session, ExamEventDTO $event ): bool {
		return user_can( $userId, Capability::ManageExamGuests->value ) && $this->canConductSession( $userId, $session, $event );
	}

	public function canConductGuestParticipation( int $userId, ExamParticipationDTO $participation, ExamEventDTO $event ): bool {
		return user_can( $userId, Capability::ManageExamGuests->value ) && $this->canConductParticipation( $userId, $participation, $event );
	}

	public function canConductRegistration( int $userId, ExamRegistrationDTO $registration, ExamEventDTO $event, bool $lock = false ): bool {
		$session = $lock ? $this->sessions->findForUpdate( $registration->sessionId ) : $this->sessions->find( $registration->sessionId );
		return null !== $session && $this->canConductSession( $userId, $session, $event );
	}

	/** Сеанс попытки определяется по её выданной записи, а не по текущему владельцу проведения. */
	public function canConductAttempt( int $userId, AttemptDTO $attempt, ExamParticipationDTO $participation, ExamEventDTO $event, bool $lock = false ): bool {
		if ( $attempt->examParticipationId !== $participation->id || $participation->eventId !== $event->id ) {
			return false;
		}
		$registrationId = $attempt->examRegistrationId ?? ( $participation->currentAttemptId === $attempt->id ? $participation->activeRegistrationId : null );
		if ( null === $registrationId ) {
			// Старые результаты без привязки к записи остаются доступны администратору.
			return $this->isExamAdministrator( $userId );
		}
		$registration = $this->registrations->find( $registrationId );
		return null !== $registration && $registration->participationId === $participation->id
			&& $this->canConductRegistration( $userId, $registration, $event, $lock );
	}

	public function canConductParticipation( int $userId, ExamParticipationDTO $participation, ExamEventDTO $event, bool $lock = false ): bool {
		if ( $participation->eventId !== $event->id ) {
			return false;
		}
		if ( null !== $participation->currentAttemptId ) {
			$attempt = $this->attempts->find( $participation->currentAttemptId );
			return null !== $attempt && $this->canConductAttempt( $userId, $attempt, $participation, $event, $lock );
		}
		$registration = null !== $participation->activeRegistrationId ? $this->registrations->find( $participation->activeRegistrationId ) : null;
		return null !== $registration && $registration->participationId === $participation->id
			? $this->canConductRegistration( $userId, $registration, $event, $lock )
			: $this->isExamAdministrator( $userId );
	}

	/** Новый ответственный — действующий преподаватель этого направления. */
	public function canBeResponsible( int $userId, string $subjectKey ): bool {
		return null !== $this->activeTeacher( $userId ) && in_array( $subjectKey, $this->subjectKeysFor( $userId ), true );
	}

	/** @return list<array{id:int,name:string}> */
	public function responsibleChoices( string $subjectKey ): array {
		$choices = array();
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
		return $keys;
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
		// Экзамены вне курса доступны для предметов с настроенным форматом.
		if ( ! $this->formats->supportsSubject( $subjectKey ) ) {
			return false;
		}

		// Сначала проверяем наличие базового права
		if ( ! user_can( $userId, Capability::ManageExams->value ) ) {
			return false;
		}

		// Если глобальный доступ — может управлять
		if ( $this->isGlobal( $userId ) ) {
			return true;
		}

		// Иначе только свои предметы
		return in_array( $subjectKey, $this->subjectKeysFor( $userId ), true );
	}

	/**
	 * Может ли пользователь управлять конкретным проведением.
	 *
	 * Глобальный доступ — любым. Преподаватель — только своим (владелец проведения) и только пока предмет проведения
	 * остаётся его предметом: учитель того же предмета чужим проведением не управляет (SPEC §3).
	 */
	public function canManageEvent( int $userId, ExamEventDTO $event ): bool {
		if ( $this->isGlobal( $userId ) ) {
			return true;
		}

		return $event->ownerUserId === $userId && $this->canManageSubject( $userId, $event->subjectKey );
	}

	/**
	 * Может ли пользователь управлять гостевой записью проведения (источники и ссылки приглашений): право на гостей плюс право на проведение.
	 */
	public function canManageEventGuests( int $userId, ExamEventDTO $event ): bool {
		return user_can( $userId, Capability::ManageExamGuests->value ) && $this->canManageEvent( $userId, $event );
	}

	/**
	 * Может ли пользователь разбирать оплаты гостей проведения: офис и администратор (`ResolveExamPayments`) — любого проведения,
	 * преподаватель (`ManageExams`) — только своего.
	 */
	public function canResolvePayments( int $userId, ExamEventDTO $event ): bool {
		return user_can( $userId, Capability::ResolveExamPayments->value )
			|| ( user_can( $userId, Capability::ManageExams->value ) && $this->canManageEvent( $userId, $event ) );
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

		if ( $this->isGlobal( $userId ) ) {
			return $examSubjects;
		}

		$mySubjects = $this->subjectKeysFor( $userId );
		return array_values( array_intersect( $examSubjects, $mySubjects ) );
	}
}
