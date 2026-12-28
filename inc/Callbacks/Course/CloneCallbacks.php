<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Managers\Subject\TaskManager;
use Inc\Services\Course\ContentCloneService;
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

	public function __construct(
		private readonly ContentCloneService $cloneService,
		private readonly TaskManager         $taskManager,
		private readonly \Inc\Services\Course\CourseAuthorAccessService $authorAccess,
		private readonly \Inc\Services\Course\CourseMaterialAccessService $materialAccess,
	) {
		parent::__construct();
	}

	public function ajaxCloneLesson(): void {
		$this->authorize( Nonce::Subject, Capability::AuthorLmsCourses );

		$id    = $this->requireInt( 'lesson_id' );
		if ( ! $this->materialAccess->canReadLesson( $id, get_current_user_id() ) ) {
			$this->error( 'Материал недоступен для копирования.' );
			return;
		}
		$newId = $this->cloneService->cloneLesson( $id );

		if ( $newId <= 0 ) {
			$this->error( __( 'Не удалось клонировать урок.', 'fs-lms' ) );
			return;
		}

		$this->success( array( 'id' => $newId ) );
	}

	public function ajaxCloneWork(): void {
		$this->authorize( Nonce::Subject, Capability::AuthorLmsCourses );

		$id    = $this->requireInt( 'work_id' );
		if ( ! $this->materialAccess->canReadMaterial( $id, get_current_user_id() ) ) {
			$this->error( 'Материал недоступен для копирования.' );
			return;
		}
		$target = $this->sanitizeKey( 'target_subject' );
		$newId = '' === $target ? $this->cloneService->cloneWork( $id ) : $this->cloneService->cloneWorkForSubject( $id, $target );

		if ( $newId <= 0 ) {
			$this->error( __( 'Не удалось клонировать работу.', 'fs-lms' ) );
			return;
		}

		$this->success( array( 'id' => $newId ) );
	}

	public function ajaxCloneAssessment(): void {
		$this->authorize( Nonce::Subject, Capability::AuthorLmsCourses );

		$id    = $this->requireInt( 'assessment_id' );
		if ( ! $this->materialAccess->canReadMaterial( $id, get_current_user_id() ) ) {
			$this->error( 'Материал недоступен для копирования.' );
			return;
		}
		$newId = $this->cloneService->cloneAssessment( $id );

		if ( $newId <= 0 ) {
			$this->error( __( 'Не удалось клонировать контрольную.', 'fs-lms' ) );
			return;
		}

		$this->success( array( 'id' => $newId ) );
	}

	public function ajaxCloneCourse(): void {
		$this->authorize( Nonce::Subject, Capability::AuthorLmsCourses );

		$id   = $this->requireInt( 'course_id' );
		if ( null === $this->authorAccess->forCourse( $id, get_current_user_id() ) ) {
			$this->error( 'Курс недоступен для копирования.' );
			return;
		}
		$mode = $this->sanitizeKey( 'mode' );
		if ( ! in_array( $mode, array( 'shallow', 'deep' ), true ) ) {
			$mode = 'shallow';
		}

		$newId = $this->cloneService->cloneCourse( $id, $mode );

		if ( $newId <= 0 ) {
			$this->error( __( 'Не удалось клонировать курс.', 'fs-lms' ) );
			return;
		}

		$this->success( array( 'id' => $newId ) );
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

		$forkId = $this->cloneService->forkLessonForGroup( $groupId, $groupLessonId );

		if ( $forkId <= 0 ) {
			$this->error( __( 'Не удалось форкнуть урок для группы.', 'fs-lms' ) );
			return;
		}

		$this->success( array( 'id' => $forkId ) );
	}
}
