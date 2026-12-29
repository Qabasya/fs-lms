<?php

declare( strict_types=1 );

namespace Inc\Cli;

use Inc\Contracts\ServiceInterface;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Course\WorkManager;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Wp\PostManager;
use Inc\Enums\Course\StepType;
use Inc\Services\Subject\PostTypeResolver;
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
		private readonly LessonManager $lessons,
		private readonly WorkManager $works,
		private readonly AssessmentManager $assessments,
		private readonly PostManager $posts,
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
		WP_CLI::line( json_encode( $this->inventory(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
	}

	public function inventory(): array {
		$inventory = array();
		$byMaterial = array( 'lesson' => array(), 'work' => array(), 'assessment' => array(), 'task' => array() );
		foreach ( $this->subjects->readAll() as $subject ) {
			foreach ( $this->courses->getBankBySubject( $subject->key, array( 'limit' => -1, 'status' => array( 'draft', 'publish', 'private', 'pending', 'future', 'fs_archived' ) ) ) as $course ) {
				$inventory[ $course->id ] = array(
					'course_id' => $course->id,
					'subject' => $course->subjectKey,
					'author_id' => $course->authorId,
					'owner_eligible' => $this->access->eligibleAuthor( $course->authorId ),
					'group_count' => count( $this->groups->findByCourse( $course->id ) ),
					'collaborator_ids' => array_keys( $this->courses->collaborators( $course->id ) ),
				);
				foreach ( array_unique( $course->lessonIds() ) as $lessonId ) {
					$byMaterial['lesson'][ $lessonId ][ $course->id ] = $course->id;
					$lesson = $this->lessons->get( $lessonId );
					if ( ! $lesson ) {
						continue;
					}
					foreach ( $lesson->steps as $step ) {
						$ref = (int) ( $step->payload['ref'] ?? 0 );
						if ( $ref <= 0 ) {
							continue;
						}
						if ( StepType::Work === $step->type ) {
							$byMaterial['work'][ $ref ][ $course->id ] = $course->id;
							$tasks = $this->works->get( $ref )?->itemIds ?? array();
						} elseif ( StepType::Assessment === $step->type ) {
							$byMaterial['assessment'][ $ref ][ $course->id ] = $course->id;
							$tasks = $this->assessments->get( $ref )?->taskIds ?? array();
						} else {
							continue;
						}
						foreach ( $tasks as $taskId ) {
							$byMaterial['task'][ $taskId ][ $course->id ] = $course->id;
						}
					}
				}
			}
		}

		$shared = array_map( static fn( array $refs ): array => array_map( 'array_values', array_filter( $refs, static fn( array $ids ): bool => count( $ids ) > 1 ) ), $byMaterial );
		$sharedTasks = array();
		foreach ( $shared['task'] as $taskId => $ids ) {
			$post = $this->posts->get( (int) $taskId );
			$sharedTasks[ $taskId ] = array(
				'course_ids' => $ids,
				'public_trainer' => $post && PostTypeResolver::isTaskPostType( $post->post_type ) && 'publish' === $post->post_status && empty( $post->post_password ),
			);
		}
		return array(
			'courses' => array_values( $inventory ),
			'lessons_shared_between_courses' => $shared['lesson'],
			'works_shared_between_courses' => $shared['work'],
			'assessments_shared_between_courses' => $shared['assessment'],
			'tasks_shared_between_courses' => $sharedTasks,
		);
	}
}
