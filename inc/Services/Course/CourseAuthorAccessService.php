<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\CourseDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Course\CourseAuthorAccess;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Person\UserManager;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Shared\PluginLogger;

/** Object-level authoring policy. A role alone never grants access to a course. */
class CourseAuthorAccessService {
	public function __construct(
		private readonly CourseManager $courses,
		private readonly UserManager $users,
		private readonly GroupsRepository $groups,
	) {}

	public function eligibleAuthor( int $userId ): bool {
		if ( $userId <= 0 ) {
			return false;
		}
		$user = $this->users->find( $userId );
		return null !== $user
			&& UserRole::hasMethodistRole( $user->roles )
			&& user_can( $userId, Capability::AuthorLmsCourses->value );
	}

	public function mode( CourseDTO $course, int $userId ): ?CourseAuthorAccess {
		if ( ! in_array( $course->status, array( 'draft', 'publish', 'private', ContentLifecycleService::STATUS_ARCHIVED ), true )
			|| ! $this->eligibleAuthor( $userId ) || ! TeacherSubjectsService::allowsSubject( $userId, $course->subjectKey ) ) {
			return null;
		}
		if ( $course->authorId === $userId ) {
			return CourseAuthorAccess::Owner;
		}

		$mode = $this->courses->collaborators( $course->id )[ $userId ] ?? '';
		return CourseAuthorAccess::tryFrom( $mode );
	}

	public function forCourse( int $courseId, int $userId ): ?CourseAuthorAccess {
		$course = $this->courses->get( $courseId, true );
		return null === $course ? null : $this->mode( $course, $userId );
	}

	/**
	 * Explicit administrator recovery. It is reserved for courses whose
	 * original author is no longer an eligible account, so it cannot be
	 * used to silently seize somebody else's active course.
	 */
	public function recoverOwner( int $courseId, int $actor, int $newOwner ): void {
		if ( $actor <= 0 || ! user_can( $actor, Capability::Admin->value ) || ! $this->eligibleAuthor( $newOwner ) ) {
			throw new \InvalidArgumentException( 'Восстановление требует администратора и действующего методиста.' );
		}
		$previous = $this->groups->withCourseTransaction( $courseId, function () use ( $courseId, $newOwner ): int {
			$course = $this->courses->get( $courseId, true );
			if ( ! $course || $this->eligibleAuthor( $course->authorId ) || ! TeacherSubjectsService::allowsSubject( $newOwner, $course->subjectKey ) ) {
				throw new \InvalidArgumentException( 'У курса уже есть действующий автор.' );
			}
			$this->courses->recoverOwner( $courseId, $newOwner );
			$grants = $this->courses->collaborators( $courseId );
			if ( isset( $grants[ $newOwner ] ) ) {
				unset( $grants[ $newOwner ] );
				$this->courses->saveCollaborators( $courseId, $grants );
			}
			return $course->authorId;
		} );
		PluginLogger::warning( 'CourseAccess', 'Восстановлен владелец курса', array(
			'course_id' => $courseId,
			'actor_id' => $actor,
			'previous_author_id' => $previous,
			'new_author_id' => $newOwner,
		) );
	}

	/**
	 * Change one grant using a fresh read under the existing course row lock.
	 * Null revokes access. Returns false for an identical retry.
	 */
	public function change( int $courseId, int $actorId, int $targetId, ?CourseAuthorAccess $mode ): bool {
		if ( $targetId <= 0 || $targetId === $actorId || CourseAuthorAccess::Owner === $mode ) {
			throw new \InvalidArgumentException( 'Нельзя изменить права этого сотрудника.' );
		}
		$change = $this->groups->withCourseTransaction( $courseId, function () use ( $courseId, $actorId, $targetId, $mode ): ?array {
			$course = $this->courses->get( $courseId, true );
			$access = $course ? $this->mode( $course, $actorId ) : null;
			if ( null === $access || ! $access->canEdit() || $course->authorId === $targetId ) {
				throw new \InvalidArgumentException( 'Нет права управлять соавторами курса.' );
			}
			if ( null !== $mode && ( ! $this->eligibleAuthor( $targetId ) || ! TeacherSubjectsService::allowsSubject( $targetId, $course->subjectKey ) ) ) {
				throw new \InvalidArgumentException( 'Сотруднику нужна действующая роль методиста.' );
			}

			$grants = $this->courses->collaborators( $courseId );
			$before = $grants[ $targetId ] ?? null;
			$after = $mode?->value;
			if ( $before === $after ) {
				return null;
			}
			if ( null === $after ) {
				unset( $grants[ $targetId ] );
			} else {
				$grants[ $targetId ] = $after;
			}
			$this->courses->saveCollaborators( $courseId, $grants );
			return array( 'previous' => $before, 'mode' => $after );
		} );

		if ( null === $change ) {
			return false;
		}
		PluginLogger::warning( 'CourseAccess', 'Изменены права соавтора', array(
			'course_id' => $courseId,
			'actor_id' => $actorId,
			'collaborator_id' => $targetId,
		) + $change );
		return true;
	}
}
