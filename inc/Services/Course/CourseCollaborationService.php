<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\CourseDTO;
use Inc\Enums\Course\CourseAuthorAccess;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Profile\NotificationType;
use Inc\Enums\Wp\PageRoutes;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Person\UserManager;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Services\Profile\NotificationService;
use Inc\Services\Security\LoginBlockService;
use Inc\Shared\PluginLogger;

class CourseCollaborationService {
	public function __construct(
		private readonly CourseManager $courses,
		private readonly CourseAuthorAccessService $access,
		private readonly UserManager $users,
		private readonly UserRepository $directory,
		private readonly LoginBlockService $blocks,
		private readonly NotificationService $notifications,
	) {}

	private function editableCourse( int $courseId, int $actor ): CourseDTO {
		$course = $this->courses->get( $courseId, true );
		if ( ! $course || ! ( $this->access->mode( $course, $actor )?->canEdit() ?? false ) ) {
			throw new \InvalidArgumentException( 'У вас нет права управлять соавторами курса.' );
		}
		return $course;
	}

	private function person( int $id ): array {
		$user = $this->users->find( $id );
		return array(
			'id' => $id,
			'name' => $user?->display_name ?: 'Пользователь #' . $id,
			'role' => $user && in_array( 'administrator', $user->roles, true ) ? 'Администратор WordPress' : UserRole::FSMethodist->label(),
		);
	}

	public function settings( int $courseId, int $actor ): array {
		$course = $this->editableCourse( $courseId, $actor );
		$rows = array();
		foreach ( $this->courses->collaborators( $courseId ) as $id => $mode ) {
			if ( $id === $course->authorId ) {
				continue;
			}
			$rows[] = $this->person( $id ) + array(
				'mode' => $mode,
				'active' => $this->access->eligibleAuthor( $id ),
				'can_change' => $id !== $actor,
			);
		}
		return array( 'owner' => $this->person( $course->authorId ), 'collaborators' => $rows );
	}

	public function search( int $courseId, int $actor, string $query ): array {
		$course = $this->editableCourse( $courseId, $actor );
		$exclude = array_values( array_unique( array_merge( array( $course->authorId, $actor ), array_keys( $this->courses->collaborators( $courseId ) ) ) ) );
		$result = array();
		$size = 50;
		for ( $offset = 0; count( $result ) < 20; $offset += $size ) {
			$batch = $this->directory->searchCourseAuthors( $query, $exclude, $offset, $size );
			foreach ( $batch as $user ) {
				if ( ! in_array( (int) $user->ID, $exclude, true ) && $this->access->eligibleAuthor( $user->ID ) && ! $this->blocks->userBlocked( $user->ID ) ) {
					$result[] = $this->person( $user->ID );
					if ( count( $result ) >= 20 ) {
						break;
					}
				}
			}
			if ( count( $batch ) < $size ) {
				break;
			}
		}
		return $result;
	}

	public function change( int $courseId, int $actor, int $target, ?CourseAuthorAccess $mode ): array {
		$course = $this->editableCourse( $courseId, $actor );
		if ( null !== $mode && $this->blocks->userBlocked( $target ) ) {
			throw new \InvalidArgumentException( 'Учётная запись сотрудника заблокирована.' );
		}
		if ( $this->access->change( $courseId, $actor, $target, $mode ) ) {
			$key = 'course-access:' . $courseId;
			try {
				if ( null === $mode ) {
					$this->notifications->retract( array( $target ), $key );
				} else {
					$url = add_query_arg( array( 'zone' => 'methodist', 'screen' => 'course-builder', 'course' => $courseId ), PageRoutes::UserProfile->url() );
					$this->notifications->pushFresh( array( $target ), NotificationType::CourseAccessGranted, $key,
						array( 'topic' => $course->title, 'access' => $mode->label() ), $url, null, 'course', $courseId );
				}
			} catch ( \Throwable $error ) {
				PluginLogger::exception( 'CourseAccess', $error, array( 'course_id' => $courseId ), true );
			}
		}
		return $this->settings( $courseId, $actor );
	}
}
