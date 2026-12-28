<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Managers\Course\CourseManager;
use Inc\Managers\Wp\PostManager;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Enums\Wp\PostMetaName;

/** Read and write permissions for lesson material, resolved through its actual parents. */
class CourseMaterialAccessService {
	public function __construct(
		private readonly PostManager $posts,
		private readonly CourseManager $courses,
		private readonly ContentUsageService $usage,
		private readonly CourseAuthorAccessService $access,
	) {}

	/**
	 * For a detached lesson only its author may edit or read. Once it belongs
	 * to a course, use that course's access policy; shared lessons require
	 * write access to every containing course.
	 */
	public function canReadLesson( int $lessonId, int $actor ): bool {
		return $this->lessonAccess( $lessonId, $actor, false );
	}

	public function canEditLesson( int $lessonId, int $actor ): bool {
		return $this->lessonAccess( $lessonId, $actor, true );
	}

	public function canReadMaterial( int $postId, int $actor ): bool {
		return $this->materialAccess( $postId, $actor, false );
	}

	public function canEditMaterial( int $postId, int $actor ): bool {
		return $this->materialAccess( $postId, $actor, true );
	}

	private function materialAccess( int $postId, int $actor, bool $write ): bool {
		$post = $this->posts->get( $postId );
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || ! $this->access->eligibleAuthor( $actor ) ) {
			return false;
		}
		$kind = PostTypeResolver::isAssessmentPostType( $post->post_type ) ? 'assessment' : ContentUsageService::kindOf( $post->post_type );
		if ( 'lesson' === $kind ) {
			return $this->lessonAccess( $postId, $actor, $write );
		}
		if ( ! in_array( $kind, array( 'work', 'assessment', 'task', 'problem' ), true ) ) {
			return false;
		}
		if ( 'task' === $kind && 'publish' === $post->post_status ) {
			if ( ! $write ) {
				return true;
			}
			if ( (int) $post->post_author !== $actor ) {
				return false;
			}
		}

		$parents = $this->usage->materialParents( $kind, $postId );
		if ( array() === $parents ) {
			if ( 'assessment' === $kind ) {
				$meta = $this->posts->getMeta( $postId, PostMetaName::Meta->value );
				if ( is_array( $meta ) && \Inc\Enums\Assessment\AssessmentKind::fromValueOrDefault( (string) ( $meta['kind'] ?? '' ) )->isExam() ) {
					// Independent variants use the exam authoring and freeze policies.
					return true;
				}
			}
			if ( ! $write && 'problem' === $kind && ! $this->posts->getMeta( $postId, PostMetaName::ForkedFrom->value ) ) {
				return true; // unattached common assessment bank material
			}
			return (int) $post->post_author === $actor;
		}
		foreach ( $parents as $entry ) {
			$allowed = $this->materialAccess( (int) $entry['id'], $actor, $write );
			if ( $write && ! $allowed ) {
				return false;
			}
			if ( ! $write && $allowed ) {
				return true;
			}
		}
		return $write;
	}

	/** @param array<int,array>|null $parents Preloaded index entries for one lesson. */
	public function lessonAccess( int $lessonId, int $actor, bool $write, ?array $parents = null ): bool {
		$post = $this->posts->get( $lessonId );
		if ( ! $post || ! PostTypeResolver::isLessonPostType( $post->post_type )
			|| in_array( $post->post_status, array( 'trash', 'auto-draft' ), true )
			|| ! $this->access->eligibleAuthor( $actor ) ) {
			return false;
		}

		// A scheduled draft has a declared destination and can be edited only
		// by its author while they retain permission to modify that course.
		$draft = $this->posts->getMeta( $lessonId, PostMetaName::ScheduledLessonDraft->value );
		if ( is_array( $draft ) && empty( $draft['completed'] ) ) {
			if ( (int) ( $draft['actor'] ?? 0 ) !== $actor || (int) $post->post_author !== $actor ) {
				return false;
			}
			return $this->access->forCourse( (int) ( $draft['course_id'] ?? 0 ), $actor )?->canEdit() ?? false;
		}

		$parents ??= $this->usage->usageList( 'lesson', $lessonId );
		if ( array() === $parents ) {
			return (int) $post->post_author === $actor;
		}

		foreach ( $parents as $entry ) {
			$course = $this->courses->get( (int) $entry['id'] );
			$mode = $course ? $this->access->mode( $course, $actor ) : null;
			if ( $write && ( null === $mode || ! $mode->canEdit() ) ) {
				return false;
			}
			if ( ! $write && null !== $mode ) {
				return true;
			}
		}

		return $write;
	}
}
