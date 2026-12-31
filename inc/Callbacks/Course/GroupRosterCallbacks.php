<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\StudentSummaryService;
use Inc\Services\Group\GroupRosterService;
use Inc\Services\Group\StudentDirectoryService;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class GroupRosterCallbacks
 *
 * AJAX ростера группы: состав активных учеников и сводка по ученику.
 *
 * @package Inc\Callbacks\Course
 */
class GroupRosterCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	/**
	 * @param GroupRosterService     $roster    Ростер группы
	 * @param StudentSummaryService  $summary   Сводка по ученику
	 * @param GroupAccessGuard       $guard     Доступ к группе
	 * @param StudentDirectoryService $directory Пикер «направление → группа → ученик» (Tasks.md п. 2)
	 */
	public function __construct(
		private readonly GroupRosterService      $roster,
		private readonly StudentSummaryService   $summary,
		private readonly GroupAccessGuard        $guard,
		private readonly StudentDirectoryService $directory,
	) {
		parent::__construct();
	}

	/**
	 * Ростер группы для экрана «Группы» (Эпик 10 T10.7): активные ученики + их
	 * индивидуальные занятия. Params: group_id.
	 */
	public function ajaxGetGroupRoster(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupId = $this->requireInt( 'group_id' );

		// Ordinary group roster is a scheduling surface, not course participant access.
		if ( $this->guard->isSelfPacedGroup( $groupId ) ) {
			$this->error( __( 'Состав самостоятельного курса доступен через сводку по ученику.', 'fs-lms' ) );
			return;
		}

		$this->requireGroupAccess( $groupId );

		$data = $this->roster->forGroup( $groupId );
		$data['can_create_individual'] = $this->guard->canTeachGroup( $groupId, get_current_user_id(), $this->sanitizeBool( 'teacher_view' ) );
		$this->success( $data );
	}

	/**
	 * Сводка по ученику (Эпик 10 T10.8, D8): занятия ученика с посещаемостью и
	 * результатами работ. Params: group_id, student_person_id.
	 */
	public function ajaxGetStudentSummary(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupId  = $this->requireInt( 'group_id' );
		$personId = $this->requireInt( 'student_person_id' );

		$this->requireGroupAccess( $groupId );

		$userId = get_current_user_id();
		if ( ! $this->directory->canViewStudentSummary( $groupId, $personId, $userId, $this->isOffice( $userId ) ) ) {
			$this->error( __( 'Нет доступа к сводке ученика.', 'fs-lms' ) );
			return;
		}
		$summary = $this->summary->forStudent( $groupId, $personId );
		$summary['can_write'] = $this->guard->canWriteJournal( $groupId, $userId, $this->sanitizeBool( 'teacher_view' ) );
		$this->success( $summary );
	}

	/** Group-scoped student picker and selected student's summary in one request. */
	public function ajaxGetGroupWorkStudent(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupId = $this->requireInt( 'group_id' );
		if ( ! $this->guard->canManage( $groupId, get_current_user_id(), $this->sanitizeBool( 'teacher_view' ) ) ) {
			$this->fail( ErrorCode::WorkAccess, 'Нет доступа к группе.' );
			return;
		}
		$userId = get_current_user_id();
		$directory = $this->directory->forTeacher( $userId, $this->isOffice( $userId ), $groupId );
		$students = $directory['students'];
		usort( $students, static fn( array $a, array $b ): int => strcmp( $a['name'], $b['name'] ) );
		$personId = $this->sanitizeInt( 'student_person_id' ) ?: (int) ( $students[0]['person_id'] ?? 0 );
		if ( 0 !== $personId && ! in_array( $personId, array_column( $students, 'person_id' ), true ) ) {
			$this->fail( ErrorCode::WorkAccess, 'Ученик недоступен.' );
			return;
		}
		$summary = $personId ? $this->summary->forStudent( $groupId, $personId ) : array( 'lessons' => array() );
		$summary['can_write'] = $this->guard->canWriteJournal( $groupId, $userId, $this->sanitizeBool( 'teacher_view' ) );
		$this->success( array( 'students' => $students, 'person_id' => $personId, 'summary' => $summary ) );
	}

	/**
	 * Пикер «Сводки по ученику» (Tasks.md п. 2): доступные пользователю группы
	 * с направлением и их активные ученики — каскад и поиск строит клиент.
	 * Необязательный group_id ограничивает список одной доступной группой.
	 */
	public function ajaxGetTeacherStudents(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );

		$userId = get_current_user_id();
		$groupId = $this->sanitizeInt( 'group_id' );
		if ( $groupId ) {
			$this->requireGroupAccess( $groupId );
		}
		$this->success( $this->directory->forTeacher( $userId, $this->isOffice( $userId ), $groupId ?: null ) );
	}

	/**
	 * Прерывает ответ, если у текущего пользователя нет доступа к группе.
	 *
	 * @param int $groupId ID группы
	 *
	 * @return void
	 */
	private function requireGroupAccess( int $groupId ): void {
		if ( ! $this->guard->canManage( $groupId, get_current_user_id(), $this->sanitizeBool( 'teacher_view' ) ) ) {
			$this->error( __( 'Нет доступа к группе.', 'fs-lms' ) );
		}
	}

	/** Офис видит все группы, препод — свои + активные замены (как PassedWorksCallbacks). */
	private function isOffice( int $userId ): bool {
		return ! $this->sanitizeBool( 'teacher_view' ) && user_can( $userId, Capability::ManageLmsPlatform->value );
	}
}
