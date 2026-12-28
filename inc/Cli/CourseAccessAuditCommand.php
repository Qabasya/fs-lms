<?php

declare( strict_types=1 );

namespace Inc\Cli;

use Inc\Contracts\ServiceInterface;
use Inc\Managers\Course\CourseManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\CourseAuthorAccessService;
use WP_CLI;

/** Read-only inventory of legacy ownership and shared material before tightening access. */
class CourseAccessAuditCommand implements ServiceInterface {
	public function __construct(
		private readonly CourseManager $courses,
		private readonly SubjectRepository $subjects,
		private readonly GroupsRepository $groups,
		private readonly CourseAuthorAccessService $access,
	) {}

	public function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'fs-lms course access-audit', array( $this, 'run' ) );
			WP_CLI::add_command( 'fs-lms course recover-owner', array( $this, 'recover' ) );
		}
	}

	/**
	 * Recover a course whose author no longer has the methodist role.
	 *
	 * ## OPTIONS
	 *
	 * <course-id>
	 * : Course ID.
	 *
	 * <owner-id>
	 * : ID of the new eligible owner. Run with --user=<administrator>.
	 */
	public function recover( array $args ): void {
		try {
			$this->access->recoverOwner( (int) $args[0], get_current_user_id(), (int) $args[1] );
			WP_CLI::success( 'Владелец курса восстановлен.' );
		} catch ( \Throwable $error ) {
			WP_CLI::error( $error->getMessage() );
		}
	}

	public function run(): void {
		$inventory = array();
		$byLesson = array();
		foreach ( $this->subjects->readAll() as $subject ) {
			foreach ( $this->courses->getBankBySubject( $subject->key, array( 'limit' => -1, 'status' => array( 'draft', 'publish', 'private' ) ) ) as $course ) {
				$inventory[ $course->id ] = array(
					'course_id' => $course->id,
					'subject' => $course->subjectKey,
					'author_id' => $course->authorId,
					'owner_eligible' => $this->access->eligibleAuthor( $course->authorId ),
					'group_count' => count( $this->groups->findByCourse( $course->id ) ),
					'collaborator_ids' => array_keys( $this->courses->collaborators( $course->id ) ),
				);
				foreach ( array_unique( $course->lessonIds() ) as $lessonId ) {
					$byLesson[ $lessonId ][] = $course->id;
				}
			}
		}

		WP_CLI::line( json_encode( array(
			'courses' => array_values( $inventory ),
			'lessons_shared_between_courses' => array_filter( $byLesson, static fn( array $ids ): bool => count( $ids ) > 1 ),
		), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
	}
}
