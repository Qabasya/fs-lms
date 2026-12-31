<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Services\Enrollment\SelfPacedAccessPolicy;
use Inc\Enums\Access\Capability;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\SubstitutionRepository;

class GroupAccessGuard {

	public function __construct(
		private readonly GroupsRepository        $groups,
		private readonly StudentRecordRepository $studentRecords,
		private readonly SubstitutionRepository  $substitutions,
		private readonly SelfPacedAccessPolicy $selfPacedAccess,
	) {}

	/** Может ли пользователь управлять группой (Admin || офис || преподаватель группы/замена). */
	public function canManage( int $groupId, int $userId, bool $teacherView = false ): bool {
		if ( $teacherView ) {
			return $this->canTeachGroup( $groupId, $userId, true );
		}
		if (
			user_can( $userId, Capability::Admin->value ) ||
			user_can( $userId, Capability::ManageLmsPlatform->value )
		) {
			return true;
		}
		return $this->canTeachGroup( $groupId, $userId );
	}

	/** Данные проведения занятия не выдаются лишь на основании права авторинга/назначения курса. */
	public function canTeachGroup( int $groupId, int $userId, bool $teacherView = false ): bool {
		if ( ! user_can( $userId, Capability::ManageLmsTeaching->value ) || ! $this->allowsGroupSubject( $groupId, $userId ) ) {
			return false;
		}
		return ( ! $teacherView && ( user_can( $userId, Capability::Admin->value )
			|| user_can( $userId, Capability::ManageLmsPlatform->value ) ) )
			|| $this->isTeacherOrSubstitute( $groupId, $userId );
	}

	/** Назначение курса ограничено группами методиста и администратора WordPress. */
	public function canPlanGroup( int $groupId, int $userId ): bool {
		return user_can( $userId, Capability::AssignGroupCourses->value )
			&& $this->allowsGroupSubject( $groupId, $userId )
			&& ( user_can( $userId, Capability::Admin->value ) || $this->isTeacherOrSubstitute( $groupId, $userId ) );
	}

	private function allowsGroupSubject( int $groupId, int $userId ): bool {
		return ! TeacherSubjectsService::enforcementEnabled() || TeacherSubjectsService::allowsSubject( $userId, (string) ( $this->groups->findById( $groupId )->subject_key ?? '' ) );
	}

	private function isTeacherOrSubstitute( int $groupId, int $userId ): bool {
		$group = $this->groups->findById( $groupId );
		if ( $group && (int) $group->teacher_id === $userId ) {
			return true;
		}
		// Замещающий получает доступ на чтение сразу при утверждении замены (T1.A),
		// не дожидаясь наступления valid_from; гаснет по valid_to.
		return $this->substitutions->hasUpcomingOrActiveGrant( $userId, $groupId );
	}

	/**
	 * Может ли пользователь ВЕСТИ журнал (посещаемость/оценки) СЕЙЧАС (T5.7).
	 *
	 * В отличие от {@see canManage} (чтение/КТП — доступны и постоянному преподу),
	 * запись в журнал в период активной замены закреплена за ФАКТИЧЕСКИМ преподом:
	 * постоянный препод (`groups.teacher_id`) переходит в read-only, писать может
	 * только замещающий (активный grant) + админ. По истечении замены — снова препод.
	 */
	public function canWriteJournal( int $groupId, int $userId, bool $teacherView = false ): bool {
		if ( ! $this->allowsGroupSubject( $groupId, $userId ) ) {
			return false;
		}
		if ( $teacherView && ! user_can( $userId, Capability::ManageLmsTeaching->value ) ) {
			return false;
		}
		if ( $this->isSelfPacedGroup( $groupId ) ) {
			return false;
		}

		if ( ! $teacherView && (
			user_can( $userId, Capability::Admin->value ) ||
			user_can( $userId, Capability::ManageLmsPlatform->value )
		) ) {
			return true;
		}
		// Замещающий на срок grant — пишет.
		if ( $this->substitutions->hasActiveGrant( $userId, $groupId ) ) {
			return true;
		}
		// Постоянный препод пишет, ТОЛЬКО если сейчас нет активной замены по группе.
		$group = $this->groups->findById( $groupId );
		if ( $group && (int) $group->teacher_id === $userId ) {
			return null === $this->substitutions->findActiveForGroup( $groupId, current_time( 'Y-m-d' ) );
		}
		return false;
	}

	/** Service groups have no ordinary scheduling, KTP or attendance surface. */
	public function isSelfPacedGroup( int $groupId ): bool {
		return (int) ( $this->groups->findById( $groupId )->self_paced_course_id ?? 0 ) > 0;
	}

	/** Есть ли у person хоть одна запись в группе (включая архивированные). */
	public function isMemberEver( int $groupId, int $personId ): bool {
		return $this->selfPacedAccess->canAccessGroup( $groupId, $personId )
			&& (bool) $this->studentRecords->countByGroupAndPerson( $groupId, $personId );
	}

	/** Есть ли у person запись как у родителя члена группы. */
	public function isParentOf( int $groupId, int $parentPersonId ): bool {
		return $this->selfPacedAccess->canParentAccessGroup( $groupId, $parentPersonId )
			&& (bool) $this->studentRecords->countByGroupAndParent( $groupId, $parentPersonId );
	}
}
