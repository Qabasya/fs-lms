<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Enums\Course\CourseAuthorAccess;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Wp\PostManager;
use Inc\Services\Subject\PostTypeResolver;

/** Apply the same authoring policy to standard WordPress post capabilities. */
class CourseNativeAccessService {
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
		if ( ! $post || ! $this->isAuthoringType( $post->post_type ) ) {
			return $caps;
		}
		// Student delivery and public reading have their own access policy.
		if ( 'read_post' === $cap && ! $this->access->eligibleAuthor( $actor ) ) {
			return $caps;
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

	private function isAuthoringType( string $type ): bool {
		return PostTypeResolver::isCoursePostType( $type )
			|| PostTypeResolver::isLessonPostType( $type )
			|| PostTypeResolver::isWorkPostType( $type )
			|| PostTypeResolver::isAssessmentPostType( $type )
			|| PostTypeResolver::isTaskPostType( $type )
			|| PostTypeResolver::isProblemPostType( $type );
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
