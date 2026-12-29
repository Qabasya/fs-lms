<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Course\WorkType;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Course\PassedWorksService;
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
	) {
		parent::__construct();
	}

	public function ajaxGetGroupLessonMatrix(): void {
		$this->authorize( Nonce::GradeWork, Capability::ManageLmsTeaching );
		$userId = get_current_user_id();
		$data = $this->passed->lessonMatrix( $this->requireInt( 'group_id' ), $this->sanitizeInt( 'group_lesson_id' ), $userId, $this->isOffice( $userId ) );
		if ( null === $data ) {
			$this->fail( ErrorCode::WorkAccess, 'Занятие недоступно.' );
			return;
		}
		$this->success( $data );
	}

	public function ajaxGetGroupLessonTaskPreview(): void {
		$this->authorize( Nonce::GradeWork, Capability::ManageLmsTeaching );
		$userId = get_current_user_id();
		$data = $this->passed->lessonTaskPreview( $this->requireInt( 'group_lesson_id' ), $this->requireInt( 'work_id' ), $this->requireInt( 'task_id' ), $userId, $this->isOffice( $userId ) );
		if ( null === $data ) {
			$this->fail( ErrorCode::WorkAccess, 'Задание недоступно.' );
			return;
		}
		$this->success( $data );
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
		try {
			$feed = $this->passed->feed(
				$userId,
				$this->isOffice( $userId ),
				$this->sanitizeInt( 'group_id' ),
				$type,
				$status,
				$this->sanitizeText( 'cursor' ),
				$sort
			);
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success( $feed );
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
		return ! $this->sanitizeBool( 'teacher_view' ) && user_can( $userId, Capability::ManageLmsPlatform->value );
	}
}
