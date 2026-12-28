<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Course\CourseAuthorAccess;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Course\CourseCollaborationService;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;
use Inc\Shared\PluginLogger;

class CourseCollaboratorCallbacks extends BaseController {
	use Authorizer;
	use Sanitizer;

	public function __construct( private readonly CourseCollaborationService $collaboration ) {
		parent::__construct();
	}

	public function ajaxGetCourseCollaborators(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );
		try {
			$this->success( $this->collaboration->settings( $this->requireInt( 'course_id' ), get_current_user_id() ) );
		} catch ( \InvalidArgumentException $error ) {
			$this->error( $error->getMessage() );
		}
	}

	public function ajaxSearchCourseCollaborators(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );
		try {
			$this->success( array( 'users' => $this->collaboration->search( $this->requireInt( 'course_id' ), get_current_user_id(), $this->sanitizeText( 'search' ) ) ) );
		} catch ( \InvalidArgumentException $error ) {
			$this->error( $error->getMessage() );
		}
	}

	public function ajaxChangeCourseCollaborator(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );
		$courseId = $this->requireInt( 'course_id' );
		$target = $this->requireInt( 'user_id' );
		$value = $this->requireKey( 'mode' );
		$mode = CourseAuthorAccess::tryFrom( $value );
		if ( ! in_array( $value, array( 'view', 'edit', 'revoke' ), true ) ) {
			$this->error( 'Неизвестный режим доступа.' );
			return;
		}
		try {
			$this->success( $this->collaboration->change( $courseId, get_current_user_id(), $target, $mode ) );
		} catch ( \InvalidArgumentException $error ) {
			$this->error( $error->getMessage() );
		} catch ( \Throwable $error ) {
			PluginLogger::exception( 'CourseAccess', $error, array( 'course_id' => $courseId ), true );
			$this->error( 'Не удалось сохранить права. Обновите список соавторов и повторите.' );
		}
	}
}
