<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Managers\Subject\TaskManager;
use Inc\Services\Course\ContentCloneService;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\GroupLessonUsageGuard;
use Inc\Services\Group\ProgramCompositionService;
use Inc\Shared\Traits\ProgramAccess;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class CloneCallbacks
 *
 * AJAX-обработчики клонирования / форка контента (T1.5.11).
 *
 * Право — `AuthorLmsCourses`, как у форка урока для группы ниже: клонирование
 * урока, работы, контрольной и курса это авторинг, а не администрирование.
 * Раньше здесь стоял `Admin` (`manage_options`), и методист — единственная
 * роль, чья работа и есть авторинг, — не мог размножить даже собственный урок.
 *
 * @package Inc\Callbacks\Course
 */
class CloneCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;
	use ProgramAccess;

	public function __construct(
		private readonly ContentCloneService $cloneService,
		private readonly TaskManager         $taskManager,
		private readonly \Inc\Services\Course\CourseMaterialAccessService $materialAccess,
		private readonly GroupAccessGuard $groupAccess,
		private readonly ProgramCompositionService $program,
		private readonly GroupLessonUsageGuard $groupUsage,
	) {
		parent::__construct();
	}

	public function ajaxCloneLesson(): void {
		$this->authorize( Nonce::Subject, Capability::AuthorLmsCourses );
		$this->duplicate( 'lesson', $this->requireInt( 'lesson_id' ) );
	}

	public function ajaxCloneWork(): void {
		$this->authorize( Nonce::Subject, Capability::AuthorLmsCourses );
		$this->duplicate( 'work', $this->requireInt( 'work_id' ), $this->sanitizeKey( 'target_subject' ) );
	}

	public function ajaxCloneAssessment(): void {
		$this->authorize( Nonce::Subject, Capability::AuthorLmsCourses );
		$this->duplicate( 'assessment', $this->requireInt( 'assessment_id' ) );
	}

	public function ajaxCloneCourse(): void {
		$this->authorize( Nonce::Subject, Capability::AuthorLmsCourses );
		$id = $this->requireInt( 'course_id' );
		$mode = $this->sanitizeKey( 'mode' );
		$this->duplicate( 'course', $id, '', 'shallow' === $mode ? 'shallow' : 'deep' );
	}

	private function duplicate( string $kind, int $id, string $target = '', string $mode = 'deep' ): void {
		try {
			$copy = $this->cloneService->duplicateBankMaterial( $kind, $id, $target, $mode );
		} catch ( \InvalidArgumentException | \RuntimeException $error ) {
			$this->error( $error->getMessage() );
			return;
		}
		if ( $copy <= 0 ) {
			$this->error( 'Не удалось создать копию.' );
			return;
		}
		$this->success( array( 'id' => $copy ) );
	}

	protected function accessGuard(): GroupAccessGuard {
		return $this->groupAccess;
	}

	protected function programService(): ProgramCompositionService {
		return $this->program;
	}

	/**
	 * Копия задания предмета (кнопка «Дублировать задание» в редакторе задания):
	 * новый номер в серии, те же поля, эталонный ответ не переносится.
	 */
	public function ajaxCloneTask(): void {
		$this->authorize( Nonce::Subject, Capability::AuthorLmsCourses );

		$id = $this->requireInt( 'task_id' );
		if ( ! $this->materialAccess->canReadMaterial( $id, get_current_user_id() ) ) {
			$this->error( 'Материал недоступен для копирования.' );
			return;
		}

		try {
			$newId = $this->taskManager->duplicate( $id );
		} catch ( \RuntimeException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success( array( 'id' => $newId ) );
	}

	public function ajaxForkLessonForGroup(): void {
		$this->authorize( Nonce::Manager, Capability::AuthorLmsCourses );

		$groupId       = $this->requireInt( 'group_id' );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );

		$row = $this->requireProgramRow( $groupLessonId, null, true );
		if ( $row->groupId !== $groupId || ! $row->lessonId || ! $this->materialAccess->canEditLesson( $row->lessonId, get_current_user_id() ) ) {
			$this->error( 'Нет доступа к уроку группы.' );
			return;
		}
		$this->denyIfProgramLocked( $groupId );
		if ( $row->isPublished() || $row->isFact() || $this->groupUsage->hasEngagement( $groupLessonId ) ) {
			$this->error( 'Нельзя заменить материал уже выданного занятия.' );
			return;
		}
		$forkId = $this->cloneService->forkLessonForGroup( $groupId, $groupLessonId );

		if ( $forkId <= 0 ) {
			$this->error( __( 'Не удалось форкнуть урок для группы.', 'fs-lms' ) );
			return;
		}

		$this->success( array( 'id' => $forkId ) );
	}
}
