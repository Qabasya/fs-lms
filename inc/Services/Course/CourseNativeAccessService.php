<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Enums\Course\CourseAuthorAccess;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Wp\PostManager;
use Inc\Services\Subject\PostTypeResolver;

/** Apply the same authoring policy to standard WordPress post capabilities. */
class CourseNativeAccessService {
	private const LIST_STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future', 'fs_archived', 'trash', 'auto-draft' );

	/** One list-table request uses the same visible rows for the query and counts. */
	private array $nativeRows = array();
	public function __construct(
		private readonly PostManager $posts,
		private readonly CourseManager $courses,
		private readonly CourseAuthorAccessService $access,
		private readonly CourseMaterialAccessService $material,
	) {}

	public function mapCapabilities( array $caps, string $cap, int $actor, array $args ): array {
		if ( ! in_array( $cap, array( 'edit_post', 'delete_post', 'read_post' ), true ) || empty( $args[0] ) ) {
			return $caps;
		}
		$post = $this->posts->get( (int) $args[0] );
		if ( $post && 'attachment' === $post->post_type && (int) $post->post_parent > 0 ) {
			$parent = $this->posts->get( (int) $post->post_parent );
			if ( $parent && $this->isAuthoringType( $parent->post_type ) ) {
				$allowed = 'read_post' === $cap ? $this->canReadAttachmentParent( $parent, $actor )
					: $this->material->canEditMaterial( $parent->ID, $actor );
				return $allowed ? $caps : array( 'do_not_allow' );
			}
		}
		if ( ! $post || ! $this->isAuthoringType( $post->post_type ) ) {
			return $caps;
		}
		// Published trainer tasks remain readable through their public route.
		if ( 'read_post' === $cap && 'publish' === $post->post_status && PostTypeResolver::isTaskPostType( $post->post_type ) ) {
			return $caps;
		}
		if ( ! TeacherSubjectsService::allowsPost( $actor, $post ) ) {
			return array( 'do_not_allow' );
		}
		if ( in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) && (int) $post->post_author === $actor && $this->access->eligibleAuthor( $actor ) ) {
			return $caps;
		}

		if ( PostTypeResolver::isCoursePostType( $post->post_type ) ) {
			$mode = $this->access->forCourse( $post->ID, $actor );
			$allowed = match ( $cap ) {
				'read_post' => null !== $mode,
				'delete_post' => CourseAuthorAccess::Owner === $mode,
				default => $mode?->canEdit() ?? false,
			};
		} else {
			$allowed = 'read_post' === $cap
				? $this->material->canReadMaterial( $post->ID, $actor )
				: $this->material->canEditMaterial( $post->ID, $actor );
		}
		return $allowed ? $caps : array( 'do_not_allow' );
	}

	public function isAuthoringType( string $type ): bool {
		return PostTypeResolver::isCoursePostType( $type )
			|| PostTypeResolver::isLessonPostType( $type )
			|| PostTypeResolver::isWorkPostType( $type )
			|| PostTypeResolver::isAssessmentPostType( $type )
			|| PostTypeResolver::isTaskPostType( $type )
			|| PostTypeResolver::isProblemPostType( $type );
	}

	private function canReadAttachmentParent( \WP_Post $parent, int $actor ): bool {
		return ( 'publish' === $parent->post_status && PostTypeResolver::isTaskPostType( $parent->post_type ) )
			|| $this->material->canReadMaterial( $parent->ID, $actor );
	}

	/** Media-library and REST media queries also respect access to their registered parent. */
	public function filterMediaList( array $args ): array {
		$excluded = array_map( 'intval', (array) ( $args['post_parent__not_in'] ?? array() ) );
		$actor = get_current_user_id();
		foreach ( $this->posts->attachmentParentIds() as $id ) {
			$parent = $this->posts->get( $id );
			if ( $parent && $this->isAuthoringType( $parent->post_type ) && ! $this->canReadAttachmentParent( $parent, $actor ) ) {
				$excluded[] = $id;
			}
		}
		if ( $excluded ) {
			$args['post_parent__not_in'] = array_values( array_unique( $excluded ) );
			if ( ! empty( $args['post_parent__in'] ) ) {
				$allowedParents = array_values( array_diff( $args['post_parent__in'], $excluded ) );
				if ( ! $allowedParents ) {
					$args['post__in'] = array( 0 );
				}
				$args['post_parent__in'] = $allowedParents;
			}
			if ( isset( $args['post_parent'] ) && in_array( (int) $args['post_parent'], $excluded, true ) ) {
				$args['post__in'] = array( 0 );
			}
		}
		return $args;
	}

	/** Restrict native list queries before WordPress calculates found_posts. */
	public function filterNativeList( \WP_Query $query ): void {
		$type = $query->get( 'post_type' );
		if ( ! is_admin() || wp_doing_ajax() || ! $query->is_main_query() || ! is_string( $type ) ) {
			return;
		}
		if ( 'attachment' === $type ) {
			foreach ( $this->filterMediaList( $query->query_vars ) as $key => $value ) {
				$query->set( $key, $value );
			}
			return;
		}
		if ( ! $this->isAuthoringType( $type ) ) {
			return;
		}
		$query->set( 'post__in', $this->restrictIds( $this->visibleNativeRows( $type, get_current_user_id() ), (array) $query->get( 'post__in' ), (array) $query->get( 'post__not_in' ) ) );
	}

	public function filterNativeCounts( object $counts, string $type ): object {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! is_admin() || 'edit' !== ( $screen->base ?? '' ) || $type !== ( $screen->post_type ?? '' ) || ! $this->isAuthoringType( $type ) ) {
			return $counts;
		}
		return $this->countsFor( $counts, $type, get_current_user_id() );
	}

	public function countsFor( object $counts, string $type, int $actor ): object {
		$result = clone $counts;
		foreach ( $result as $status => $count ) {
			$result->{$status} = 0;
		}
		foreach ( $this->visibleNativeRows( $type, $actor ) as $post ) {
			if ( isset( $result->{$post->post_status} ) ) {
				$result->{$post->post_status}++;
			}
		}
		return $result;
	}

	/** REST collections of public task CPTs may also request drafts in edit context. */
	public function filterRestList( array $args, \WP_REST_Request $request, string $type ): array {
		$statuses = (array) ( $args['post_status'] ?? 'publish' );
		if ( array( 'publish' ) === $statuses && 'edit' !== $request->get_param( 'context' ) ) {
			return $args;
		}
		$rows = $this->visibleNativeRows( $type, get_current_user_id() );
		$args['post__in'] = $this->restrictIds( $rows, (array) ( $args['post__in'] ?? array() ), (array) ( $args['post__not_in'] ?? array() ) );
		return $args;
	}

	/** @return \WP_Post[] */
	private function visibleNativeRows( string $type, int $actor ): array {
		$key = $type . ':' . $actor;
		if ( isset( $this->nativeRows[ $key ] ) ) {
			return $this->nativeRows[ $key ];
		}
		$rows = array();
		if ( $this->access->eligibleAuthor( $actor ) ) {
			foreach ( $this->posts->search( $type, array( 'status' => self::LIST_STATUSES, 'limit' => -1 ) ) as $post ) {
				if ( ! TeacherSubjectsService::allowsPost( $actor, $post ) ) {
					continue;
				}
				if ( $this->posts->getMeta( $post->ID, PostMetaName::TaskBundleParentId->value ) ) {
					continue;
				}
				$nativeDraft = in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) && (int) $post->post_author === $actor;
				$allowed = PostTypeResolver::isCoursePostType( $type )
					? null !== $this->access->forCourse( $post->ID, $actor )
					: $this->material->canReadMaterial( $post->ID, $actor );
				if ( $nativeDraft || $allowed ) {
					$rows[] = $post;
				}
			}
		}
		return $this->nativeRows[ $key ] = $rows;
	}

	private function restrictIds( array $rows, array $included, array $excluded ): array {
		$ids = array_map( static fn( \WP_Post $post ): int => $post->ID, $rows );
		if ( array() !== $included ) {
			$ids = array_intersect( array_map( 'intval', $included ), $ids );
		}
		$ids = array_values( array_diff( $ids, array_map( 'intval', $excluded ) ) );
		return $ids ?: array( 0 );
	}

	/** Native quick edits and REST updates cannot transfer course ownership as an editor. */
	public function preserveOwner( array $data, array $postarr ): array {
		$id = (int) ( $postarr['ID'] ?? 0 );
		$actor = get_current_user_id();
		if ( $id <= 0 || $actor <= 0 ) {
			return $data;
		}
		$course = $this->courses->get( $id );
		if ( ! $course ) {
			return $data;
		}
		$mode = $this->access->mode( $course, $actor );
		if ( CourseAuthorAccess::Owner !== $mode
			&& ! ( defined( 'WP_CLI' ) && WP_CLI && user_can( $actor, \Inc\Enums\Access\Capability::Admin->value )
				&& ! $this->access->eligibleAuthor( $course->authorId ) ) ) {
			$data['post_author'] = $course->authorId;
		}
		return $data;
	}
}
