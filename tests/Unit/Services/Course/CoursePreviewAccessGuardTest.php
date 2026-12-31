<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Enums\Access\Capability;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\CoursePreviewAccessGuard;
use Inc\Services\Course\CourseMaterialAccessService;
use Inc\Services\Course\ContentUsageService;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use PHPUnit\Framework\TestCase;

/**
 * Доступ к предпросмотру курса: открытие конкретного курса (`canPreview`) и
 * проверка конкретных материалов через авторство или доставку группе.
 */
class CoursePreviewAccessGuardTest extends TestCase {

	private $groups;
	private $authorAccess;
	private $materials;
	private $usage;
	private $posts;
	private $groupLessons;
	private $groupAccess;
	private CoursePreviewAccessGuard $guard;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['_test_user_can'] = array();

		$this->groups = $this->createMock( GroupsRepository::class );
		$this->authorAccess = $this->createMock( \Inc\Services\Course\CourseAuthorAccessService::class );
		$this->materials = $this->createMock( CourseMaterialAccessService::class );
		$this->usage = $this->createMock( ContentUsageService::class );
		$this->posts = $this->createMock( PostManager::class );
		$this->groupLessons = $this->createMock( GroupLessonRepository::class );
		$this->groupAccess = $this->createMock( GroupAccessGuard::class );
		$this->guard = new CoursePreviewAccessGuard( $this->groups, $this->authorAccess, $this->materials, $this->usage, $this->posts, $this->groupLessons, $this->groupAccess );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_test_user_can'] );
		parent::tearDown();
	}

	/** @param array<int, int> $courseIds course_id каждой группы преподавателя */
	private function teacherGroups( array $courseIds ): void {
		$this->groups->method( 'findByTeacherId' )->willReturn(
			array_map( static fn( int $id ): object => (object) array( 'course_id' => $id ), $courseIds )
		);
	}

	// ── canPreview ──────────────────────────────────────────────────────────

	public function test_staff_can_preview_only_explicitly_accessible_courses(): void {
		$GLOBALS['_test_user_can'][7] = array( Capability::AuthorLmsCourses->value => true );
		$this->groups->expects( self::never() )->method( 'findByTeacherId' );

		$this->authorAccess->method( 'forCourse' )->willReturnCallback( static fn( int $courseId ) => 12 === $courseId ? \Inc\Enums\Course\CourseAuthorAccess::View : null );
		self::assertFalse( $this->guard->canPreview( 7, 999 ) );
		self::assertTrue( $this->guard->canPreview( 7, 12 ) );
		self::assertFalse( $this->guard->canEdit( 7, 12 ) );
	}

	public function test_teacher_cannot_preview_even_own_group_course(): void {
		// Предпросмотр — только для авторов курсов; преподаватель смотрит урок группы.
		$this->teacherGroups( array( 12 ) );

		self::assertFalse( $this->guard->canPreview( 7, 12 ) );
	}

	// ── canViewProgram ──────────────────────────────────────────────────────

	public function test_teaching_groups_for_course_exclude_foreign_and_deleted_groups(): void {
		$this->groups->method( 'findByCourse' )->with( 12 )->willReturn( array(
			(object) array( 'id' => 1 ), (object) array( 'id' => 2 ), (object) array( 'id' => 3, 'deleted_at' => '2026-01-01' ),
		) );
		$this->groupAccess->expects( $this->exactly( 2 ) )->method( 'canTeachGroup' )->willReturnCallback( static function ( int $groupId, int $userId, bool $teacherView ): bool {
			self::assertSame( 7, $userId );
			self::assertTrue( $teacherView );
			return 2 === $groupId;
		} );
		self::assertSame( array( 2 ), array_column( $this->guard->teachingGroupsForCourse( 7, 12 ), 'id' ) );
	}

	public function test_teacher_views_program_only_of_own_group_course(): void {
		$this->teacherGroups( array( 12 ) );

		self::assertTrue( $this->guard->canViewProgram( 7, 12 ) );
		self::assertFalse( $this->guard->canViewProgram( 7, 13 ) );
	}

	public function test_platform_staff_views_program_in_delivery_context(): void {
		$GLOBALS['_test_user_can'][7] = array( Capability::ManageLmsPlatform->value => true );
		$this->groups->expects( self::never() )->method( 'findByTeacherId' );

		self::assertTrue( $this->guard->canViewProgram( 7, 999 ) );
	}

	private function material( string $type = 'inf_works' ): void {
		$this->posts->method( 'get' )->willReturn( new \WP_Post( array( 'ID' => 55, 'post_type' => $type, 'post_status' => 'publish' ) ) );
	}

	public function test_author_access_is_rechecked_for_material_and_wrong_kind_denied(): void {
		$this->material();
		$this->materials->method( 'canReadMaterial' )->with( 55, 7 )->willReturn( true, false );
		self::assertFalse( $this->guard->canPreviewMaterial( 7, 55, 'assessment' ) );
		self::assertTrue( $this->guard->canPreviewMaterial( 7, 55, 'work' ) );
		self::assertFalse( $this->guard->canPreviewMaterial( 7, 55, 'work' ) );
	}

	public function test_teacher_only_uses_exact_delivery_scope(): void {
		$this->material( 'fs_lms_problems' );
		$GLOBALS['_test_user_can'][7] = array( Capability::ManageLmsTeaching->value => true );
		$this->materials->method( 'canReadMaterial' )->willReturn( false );
		$this->usage->method( 'directMaterialParents' )->willReturnMap( array(
			array( 'problem', 55, array( array( 'id' => 11, 'type' => 'inf_works' ) ) ),
			array( 'work', 11, array( array( 'id' => 12, 'type' => 'inf_lessons' ) ) ),
		) );
		$this->groupLessons->method( 'listByLesson' )->with( 12 )->willReturn( array( (object) array( 'groupId' => 18 ) ) );
		$this->groupAccess->method( 'canManage' )->with( 18, 7 )->willReturn( true, false );
		self::assertTrue( $this->guard->canPreviewMaterial( 7, 55, 'task' ) );
		self::assertFalse( $this->guard->canPreviewMaterial( 7, 55, 'task' ) );
	}

	public function test_platform_role_does_not_grant_unassigned_course_assessment(): void {
		$this->material( 'inf_assessments' );
		$GLOBALS['_test_user_can'][7] = array( Capability::ManageLmsPlatform->value => true );
		self::assertFalse( $this->guard->canPreviewMaterial( 7, 55, 'assessment' ) );
	}

	public function test_student_cannot_use_preview_even_for_published_task(): void {
		$this->material( 'inf_tasks' );
		self::assertFalse( $this->guard->canPreviewMaterial( 7, 55, 'task' ) );
		self::assertFalse( $this->guard->canPreviewMaterial( 0, 55, 'task' ) );
	}
}
