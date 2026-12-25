<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Course\WorkType;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Course\PassedWorksService;
use Inc\Services\Profile\DashboardService;
use Inc\Shared\Traits\AjaxResponse;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class PassedWorksCallbacks
 *
 * AJAX экрана «Работы»: порции списка работ прошедших занятий, ученики работы и «Засчитать».
 *
 * @package Inc\Callbacks\Course
 */
class PassedWorksCallbacks extends BaseController {

	use AjaxResponse;
	use Authorizer;
	use Sanitizer;

	public function __construct(
		private readonly PassedWorksService $passed,
		private readonly DashboardService $dashboard,
	) {
		parent::__construct();
	}

	/**
	 * Порция списка работ прошедших занятий, новые сверху.
	 * Params: group_id? (0 — все группы пользователя), type? (значение WorkType), status? (pending|missing),
	 * sort? ('' — по дате выдачи, submissions — по свежести сдач), cursor? (метка из прошлой порции).
	 */
	public function ajaxGetPassedWorks(): void {
		$this->authorize( Nonce::GradeWork, Capability::ManageLmsTeaching );

		$type   = $this->sanitizeKey( 'type' );
		$status = $this->sanitizeKey( 'status' );
		$sort   = $this->sanitizeKey( 'sort' );
		if ( ( '' !== $type && null === WorkType::tryFrom( $type ) )
			|| ! in_array( $status, array( '', PassedWorksService::STATUS_PENDING, PassedWorksService::STATUS_MISSING ), true )
			|| ! in_array( $sort, array( '', PassedWorksService::SORT_SUBMISSIONS ), true ) ) {
			$this->error( 'Некорректные параметры.' );
			return;
		}

		$userId = get_current_user_id();
		$allGroups = $this->isOffice( $userId );
		$groupId = $this->sanitizeInt( 'group_id' );
		$cursor = $this->sanitizeText( 'cursor' );
		$auto = $this->sanitizeBool( 'auto_select' ) && 0 === $groupId && '' === $cursor;
		if ( $auto ) {
			try {
				$visible = $this->sanitizeIntList( 'available_group_ids' );
				$selected = $this->dashboard->currentWorksGroup( $userId, $allGroups, $visible );
				$groupId = in_array( $selected, $visible, true ) ? (int) $selected : 0;
			} catch ( \RuntimeException ) {
				$groupId = 0;
			}
			if ( 0 === $groupId ) {
				// An unresolved picker is not the legacy group_id=0 "all groups" feed.
				$this->success( array( 'items' => array(), 'next' => null, 'pending_total' => null, 'selected_group_id' => 0, 'selected_type' => $type ) );
				return;
			}
			$type = WorkType::Independent->value;
		}
		try {
			$feed = $this->passed->feed( $userId, $allGroups, $groupId, $type, $status, $cursor, $sort );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success( $auto ? $feed + array( 'selected_group_id' => $groupId, 'selected_type' => $type ) : $feed );
	}

	/** Ученики работы занятия: сдавшие и нет. Params: group_lesson_id, work_id. */
	public function ajaxGetPassedWorkStudents(): void {
		$this->authorize( Nonce::GradeWork, Capability::ManageLmsTeaching );

		$userId   = get_current_user_id();
		$students = $this->passed->students(
			$this->requireInt( 'group_lesson_id' ),
			$this->requireInt( 'work_id' ),
			$userId,
			$this->isOffice( $userId )
		);
		if ( null === $students ) {
			$this->error( 'Занятие недоступно.' );
			return;
		}

		$this->success( $students );
	}

	/** Засчитывает работу несдавшим. Params: group_lesson_id, work_id, person_ids[]? (пусто — всем несдавшим). */
	public function ajaxCreditWork(): void {
		$this->authorize( Nonce::GradeWork, Capability::ManageLmsTeaching );

		$userId = get_current_user_id();
		try {
			$credited = $this->passed->credit(
				$this->requireInt( 'group_lesson_id' ),
				$this->requireInt( 'work_id' ),
				$this->sanitizeIntList( 'person_ids' ),
				$userId,
				$this->isOffice( $userId )
			);
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}
		if ( null === $credited ) {
			$this->error( 'Занятие недоступно.' );
			return;
		}

		$this->success( array( 'credited' => $credited ) );
	}

	/** Снимает зачёт, выставленный вручную. Params: group_lesson_id, work_id, person_id. */
	public function ajaxUncreditWork(): void {
		$this->authorize( Nonce::GradeWork, Capability::ManageLmsTeaching );

		$userId  = get_current_user_id();
		$revoked = $this->passed->uncredit(
			$this->requireInt( 'group_lesson_id' ),
			$this->requireInt( 'work_id' ),
			$this->requireInt( 'person_id' ),
			$userId,
			$this->isOffice( $userId )
		);
		if ( null === $revoked ) {
			$this->error( 'Занятие недоступно.' );
			return;
		}
		if ( ! $revoked ) {
			$this->error( 'Зачёт не найден: работу ученик сдавал сам либо зачёт уже снят.' );
			return;
		}

		$this->success();
	}

	/** Офис видит все группы, препод — свои + активные замены (как DashboardCallbacks). */
	private function isOffice( int $userId ): bool {
		return user_can( $userId, Capability::ManageLmsPlatform->value );
	}
}
