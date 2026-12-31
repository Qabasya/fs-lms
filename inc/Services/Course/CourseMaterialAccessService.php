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

	/**
	 * Adding a live reference is not copying: it would grant the readers of the
	 * destination access to the original. Only its owners may widen that scope.
	 * Published trainer tasks and the unattached common problem bank remain shared.
	 */
	public function canLinkMaterial( int $sourceId, int $destinationId, int $actor ): bool {
		if ( ! $this->canReadMaterial( $sourceId, $actor ) ) {
			return false;
		}
		$post = $this->posts->get( $sourceId );
		if ( ! $post ) {
			return false;
		}
		if ( 'publish' === $post->post_status && PostTypeResolver::isTaskPostType( $post->post_type ) ) {
			return true;
		}
		if ( PostTypeResolver::isProblemPostType( $post->post_type ) && ! $this->posts->getMeta( $sourceId, PostMetaName::ForkedFrom->value )
			&& ! $this->usage->materialParents( 'problem', $sourceId ) ) {
			return true;
		}
		$seen = array();
		$sourceRoots = $this->materialRoots( $sourceId, $seen );
		$seen = array();
		$destinationRoots = $this->materialRoots( $destinationId, $seen );
		if ( ! $sourceRoots || ! $destinationRoots ) {
			return false;
		}
		if ( ! array_diff( $destinationRoots, $sourceRoots ) ) {
			return true;
		}
		foreach ( $sourceRoots as $id ) {
			$root = $this->posts->get( $id );
			if ( ! $root || ( PostTypeResolver::isCoursePostType( $root->post_type )
				? \Inc\Enums\Course\CourseAuthorAccess::Owner !== $this->access->forCourse( $id, $actor )
				: (int) $root->post_author !== $actor ) ) {
				return false;
			}
		}
		return true;
	}

	/** @return int[] Terminal authoring scopes: owning courses or detached materials. */
	private function materialRoots( int $id, array &$seen ): array {
		if ( isset( $seen[ $id ] ) ) {
			return array();
		}
		$seen[ $id ] = true;
		$post = $this->posts->get( $id );
		if ( ! $post ) {
			return array();
		}
		if ( PostTypeResolver::isCoursePostType( $post->post_type ) ) {
			return array( $id );
		}
		$kind = PostTypeResolver::isAssessmentPostType( $post->post_type ) ? 'assessment' : ContentUsageService::kindOf( $post->post_type );
		$parents = $this->usage->materialParents( $kind, $id );
		if ( ! $parents ) {
			return array( $id );
		}
		$roots = array();
		foreach ( $parents as $entry ) {
			$roots = array_merge( $roots, $this->materialRoots( (int) $entry['id'], $seen ) );
		}
		return array_values( array_unique( $roots ) );
	}

	/** A shared reference may only be copied by the owner of every containing course. */
	public function canShareLesson( int $lessonId, int $actor ): bool {
		if ( ! $this->canEditLesson( $lessonId, $actor ) ) {
			return false;
		}
		foreach ( $this->usage->usageList( 'lesson', $lessonId ) as $entry ) {
			if ( \Inc\Enums\Course\CourseAuthorAccess::Owner !== $this->access->forCourse( (int) $entry['id'], $actor ) ) {
				return false;
			}
		}
		return true;
	}

	/** Filter authoring references used in list-table menus without changing the deletion index. */
	public function readableUsageIndex( array $index, int $actor ): array {
		return array_values( array_filter( $index, fn( array $row ): bool => $this->canReadMaterial( (int) $row[0], $actor ) ) );
	}

	/** Search bank records, applying the object policy before taking the requested page. */
	public function searchReadable( string $postType, array $opts, int $actor ): array {
		$limit = (int) ( $opts['limit'] ?? 50 );
		$offset = max( 0, (int) ( $opts['offset'] ?? 0 ) );
		$batchSize = 100;
		$visible = array();
		$seen = 0;
		for ( $raw = 0; ; $raw += $batchSize ) {
			$batch = $this->posts->search( $postType, array_replace( $opts, array( 'limit' => $batchSize, 'offset' => $raw ) ) );
			foreach ( $batch as $post ) {
				if ( ! $this->canReadMaterial( $post->ID, $actor ) ) {
					continue;
				}
				if ( $seen++ < $offset ) {
					continue;
				}
				$visible[] = $post;
				if ( $limit > 0 && count( $visible ) >= $limit ) {
					return $visible;
				}
			}
			if ( count( $batch ) < $batchSize ) {
				return $visible;
			}
		}
	}

	private function materialAccess( int $postId, int $actor, bool $write ): bool {
		$post = $this->posts->get( $postId );
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || ! $this->access->eligibleAuthor( $actor ) || ! TeacherSubjectsService::allowsPost( $actor, $post ) ) {
			return false;
		}
		if ( PostTypeResolver::isCoursePostType( $post->post_type ) ) {
			$mode = $this->access->forCourse( $postId, $actor );
			return $write ? ( $mode?->canEdit() ?? false ) : null !== $mode;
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
			|| ! $this->access->eligibleAuthor( $actor ) || ! TeacherSubjectsService::allowsPost( $actor, $post ) ) {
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
