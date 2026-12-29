<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Enums\Access\Capability;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Subject\PostTypeResolver;

/** Course preview follows the authoring grants; delivery follows group rights. */
class CoursePreviewAccessGuard {

	public function __construct(
		private readonly GroupsRepository $groups,
		private readonly CourseAuthorAccessService $authorAccess,
		private readonly CourseMaterialAccessService $materials,
		private readonly ContentUsageService $usage,
		private readonly PostManager $posts,
		private readonly GroupLessonRepository $groupLessons,
		private readonly GroupAccessGuard $groupAccess,
	) {}

	/** Открыть предпросмотр курса — только сотрудники с правом авторинга. */
	public function canPreview( int $wpUserId, int $courseId ): bool {
		return null !== $this->authorAccess->forCourse( $courseId, $wpUserId );
	}

	public function canEdit( int $wpUserId, int $courseId ): bool {
		return $this->authorAccess->forCourse( $courseId, $wpUserId )?->canEdit() ?? false;
	}

	/** Видеть программу курса в «Моих курсах»: автор курсов или преподаватель группы с этим курсом. */
	public function canViewProgram( int $wpUserId, int $courseId ): bool {
		if ( $this->canPreview( $wpUserId, $courseId ) || user_can( $wpUserId, Capability::ManageLmsPlatform->value ) ) {
			return true;
		}

		foreach ( $this->groups->findByTeacherId( $wpUserId ) as $g ) {
			if ( (int) ( $g->course_id ?? 0 ) === $courseId ) {
				return true;
			}
		}

		return false;
	}

	/** Dry-run and direct assessment preview must follow the actual material, not just a role. */
	public function canPreviewMaterial( int $actor, int $id, string $expectedKind ): bool {
		if ( $actor <= 0 || $id <= 0 ) {
			return false;
		}
		$post = $this->posts->get( $id );
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}
		$kind = $this->kindFor( $post->post_type );
		if ( $kind !== $expectedKind && ! ( 'task' === $expectedKind && 'problem' === $kind ) ) {
			return false;
		}
		if ( $this->materials->canReadMaterial( $id, $actor ) ) {
			return true;
		}
		// Official variants keep the independent exam administrator scope.
		if ( 'assessment' === $kind && user_can( $actor, Capability::ManageExams->value )
			&& ( user_can( $actor, Capability::Admin->value ) || user_can( $actor, Capability::ManageLmsPlatform->value ) )
			&& AssessmentKind::fromValueOrDefault( (string) ( $this->posts->taskMeta( $id )['kind'] ?? '' ) )->isExam() ) {
			return true;
		}
		if ( ! user_can( $actor, Capability::ManageLmsTeaching->value )
			&& ! user_can( $actor, Capability::ManageLmsPlatform->value ) && ! user_can( $actor, Capability::Admin->value ) ) {
			return false;
		}
		$seen = array();
		return $this->canViewDeliveredMaterial( $actor, $id, $kind, $seen );
	}

	private function canViewDeliveredMaterial( int $actor, int $id, string $kind, array &$seen ): bool {
		if ( isset( $seen[ $id ] ) ) {
			return false;
		}
		$seen[ $id ] = true;
		if ( 'lesson' === $kind ) {
			foreach ( $this->groupLessons->listByLesson( $id ) as $row ) {
				if ( $this->groupAccess->canManage( $row->groupId, $actor ) ) {
					return true;
				}
			}
			return false;
		}
		foreach ( $this->usage->directMaterialParents( $kind, $id ) as $parent ) {
			if ( $this->canViewDeliveredMaterial( $actor, (int) $parent['id'], $this->kindFor( $parent['type'] ), $seen ) ) {
				return true;
			}
		}
		return false;
	}

	private function kindFor( string $postType ): string {
		return PostTypeResolver::isAssessmentPostType( $postType ) ? 'assessment' : ContentUsageService::kindOf( $postType );
	}
}
