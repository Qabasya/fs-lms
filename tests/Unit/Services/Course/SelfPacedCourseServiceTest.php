<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\DTO\Course\CourseDTO;
use Inc\DTO\Course\ModuleDTO;
use Inc\DTO\Settings\AcademicPeriodDTO;
use Inc\DTO\Subject\SubjectDTO;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\CourseAssignmentService;
use Inc\Services\Course\SelfPacedContentGuard;
use Inc\Services\Course\SelfPacedCourseService;
use PHPUnit\Framework\TestCase;

class SelfPacedCourseServiceTest extends TestCase {
	private CourseManager $courses;
	private PostManager $posts;
	private GroupsRepository $groups;
	private CourseAssignmentService $assignment;
	private GroupLessonRepository $lessons;
	private SelfPacedContentGuard $guard;
	private SelfPacedCourseService $service;

	protected function setUp(): void {
		fs_test_reset_posts();
		$this->posts = $this->getMockBuilder( PostManager::class )->onlyMethods( array( 'clearCache' ) )->getMock();
		$this->courses = new CourseManager( $this->posts );
		$this->groups = $this->createMock( GroupsRepository::class );
		$this->groups->method( 'withSelfPacedLifecycleLock' )->willReturnCallback( static fn( callable $fn ): mixed => $fn() );
		$this->groups->method( 'withCourseTransaction' )->willReturnCallback( static fn( int $id, callable $fn ): mixed => $fn() );
		$this->assignment = $this->createMock( CourseAssignmentService::class );
		$this->lessons = $this->createMock( GroupLessonRepository::class );
		$this->guard = $this->createMock( SelfPacedContentGuard::class );
		$subjects = $this->createMock( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array( SubjectDTO::fromArray( array( 'key' => 'inf', 'name' => 'Информатика' ) ) ) );
		$periods = $this->createMock( AcademicPeriodRepository::class );
		$periods->method( 'getCurrentPeriod' )->willReturn( new AcademicPeriodDTO( '2026', '2026', '2026-09-01', '2027-05-31', true ) );
		$GLOBALS['_test_user_can'][7][\Inc\Enums\Access\Capability::AssignGroupCourses->value] = true;
		$access = $this->createStub( \Inc\Services\Course\CourseAuthorAccessService::class );
		$access->method( 'mode' )->willReturnCallback( static fn( $course, int $actor ) => $course->authorId === $actor ? \Inc\Enums\Course\CourseAuthorAccess::Owner : null );
		$this->service = new SelfPacedCourseService( $this->courses, $this->posts, $this->groups,
			$this->lessons, $this->assignment,
			$this->guard, $subjects, $periods, $access );
		fs_test_seed_post( array( 'ID' => 15, 'post_type' => 'inf_courses', 'post_author' => 7, 'post_status' => 'draft' ),
			array( PostMetaName::Meta->value => array( 'modules' => array() ) ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_test_user_can'][7][\Inc\Enums\Access\Capability::AssignGroupCourses->value] );
		parent::tearDown();
	}

	public function test_old_client_preserves_access_and_existing_group_without_replacement(): void {
		$this->courses->saveAccess( 15, true, array( 'inf' ), 27 );
		$this->groups->expects( self::never() )->method( 'create' );
		$this->groups->method( 'findBySelfPacedCourse' )->willReturn( (object) array(
			'id' => 27, 'self_paced_course_id' => 15, 'course_id' => 15, 'access_mode' => 'open', 'is_shared' => 0, 'deleted_at' => null,
		) );
		$this->assignment->expects( self::once() )->method( 'assign' )->with( 27, 15, 7, \Inc\Enums\Course\AssignmentPolicy::Append, false, null, true );
		self::assertTrue( $this->service->save( 15, null, null, 7, static fn(): bool => true ) );
		$course = $this->courses->get( 15 );
		self::assertTrue( $course->selfPacedEnabled );
		self::assertSame( array( 'inf' ), $course->audienceSubjectKeys );
		self::assertSame( 27, $course->serviceGroupId );
	}

	public function test_online_delivery_uses_one_service_group_and_never_opens_school_enrollment(): void {
		update_post_meta( 15, PostMetaName::CourseOnlineSource->value, 14 );
		update_post_meta( 15, PostMetaName::Meta->value, array( 'modules' => array( array( 'id' => 'm', 'title' => 'M', 'lesson_ids' => array( 10 ) ) ) ) );
		$group = (object) array( 'id' => 27, 'self_paced_course_id' => 15, 'course_id' => 15, 'access_mode' => 'open', 'is_shared' => 0, 'deleted_at' => null );
		$this->groups->method( 'findBySelfPacedCourse' )->willReturnOnConsecutiveCalls( null, $group );
		$this->groups->method( 'findById' )->willReturn( $group );
		$this->groups->expects( self::once() )->method( 'create' )->with( self::callback( static fn( array $row ): bool => 15 === $row['self_paced_course_id'] && 'open' === $row['access_mode'] && '[]' === $row['meetings'] ) )->willReturn( 27 );
		$this->assignment->expects( self::exactly( 2 ) )->method( 'prepareOnlineDelivery' )->with( 27, 15, 7 );
		$this->assignment->expects( self::never() )->method( 'assign' );
		$this->lessons->method( 'listByGroup' )->with( 27, true, true )->willReturn( array( \Inc\DTO\Course\GroupLessonDTO::fromArray( array( 'id' => 101, 'group_id' => 27, 'lesson_id' => 10, 'position' => 0, 'visibility' => 'open' ) ) ) );
		self::assertSame( 27, $this->service->prepareOnlineDeliveryLocked( 15, 7 ) );
		self::assertSame( 27, $this->service->prepareOnlineDeliveryLocked( 15, 7 ) );
		$course = $this->courses->get( 15 );
		self::assertSame( 'draft', $course->status );
		self::assertFalse( $course->selfPacedEnabled );
		self::assertSame( array(), $course->audienceSubjectKeys );
		self::assertSame( 27, $course->serviceGroupId );
	}

	public function test_online_delivery_refuses_incomplete_candidate_before_group_creation(): void {
		update_post_meta( 15, PostMetaName::CourseOnlineSource->value, 14 );
		$this->guard->method( 'onlineProblems' )->willReturn( array( 'Нет уроков' ) );
		$this->groups->expects( self::never() )->method( 'create' );
		$this->assignment->expects( self::never() )->method( 'prepareOnlineDelivery' );
		$this->expectExceptionMessage( 'Нет уроков' );
		$this->service->prepareOnlineDeliveryLocked( 15, 7 );
	}

	public function test_editor_without_assignment_permission_can_save_details_without_changing_access(): void {
		$this->courses->saveAccess( 15, true, array( 'inf' ), 27 );
		unset( $GLOBALS['_test_user_can'][7][\Inc\Enums\Access\Capability::AssignGroupCourses->value] );
		$this->groups->expects( self::never() )->method( 'create' );
		$this->assignment->expects( self::never() )->method( 'assign' );
		self::assertTrue( $this->service->save( 15, null, null, 7, fn(): bool => $this->posts->update( 15, array( 'post_title' => 'Новое название' ) ) ) );
		$course = $this->courses->get( 15 );
		self::assertSame( 'Новое название', $course->title );
		self::assertTrue( $course->selfPacedEnabled );
		self::assertSame( array( 'inf' ), $course->audienceSubjectKeys );
		self::assertSame( 27, $course->serviceGroupId );
	}

	public function test_stale_settings_revision_rejects_before_writing(): void {
		$revision = SelfPacedCourseService::settingsRevision( $this->courses->get( 15 ) );
		$this->posts->update( 15, array( 'post_title' => 'Updated elsewhere' ) );
		$this->groups->expects( self::never() )->method( 'create' );
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Настройки курса изменились' );
		$this->service->save( 15, true, array( 'inf' ), 7, static function (): bool {
			self::fail( 'Stale request must not save details' );
		}, $revision );
	}

	public function test_matching_settings_revision_allows_save(): void {
		$revision = SelfPacedCourseService::settingsRevision( $this->courses->get( 15 ) );
		self::assertTrue( $this->service->save( 15, null, null, 7, static fn(): bool => true, $revision ) );
	}

	public function test_unknown_audience_fails_before_any_group_creation(): void {
		$this->groups->expects( self::never() )->method( 'create' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->save( 15, true, array( 'unknown' ), 7, static fn(): bool => true );
	}

	public function test_different_author_cannot_change_access(): void {
		$this->groups->expects( self::never() )->method( 'create' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->save( 15, true, array( 'inf' ), 99, static fn(): bool => true );
	}

	public function test_failed_group_creation_stops_before_writing_access(): void {
		$this->groups->method( 'create' )->willReturn( 0 );
		$this->assignment->expects( self::never() )->method( 'assign' );
		try {
			$this->service->save( 15, true, array( 'inf' ), 7, static fn(): bool => true );
			self::fail( 'Expected failed preparation' );
		} catch ( \RuntimeException ) {
			self::assertFalse( $this->courses->get( 15 )->selfPacedEnabled );
		}
	}

	public function test_structure_update_does_not_overwrite_separate_access_meta(): void {
		$this->courses->saveAccess( 15, true, array( 'inf' ), 27 );
		$stale = CourseDTO::fromArray( array( 'id' => 15, 'subject_key' => 'inf', 'title' => 'Новое название' ) );
		self::assertTrue( $this->courses->update( 15, $stale ) );
		self::assertSame( 27, $this->courses->get( 15 )->serviceGroupId );
		self::assertTrue( $this->courses->get( 15 )->selfPacedEnabled );
	}

	public function test_created_course_remains_off_even_if_dto_requests_enabled_or_foreign_group(): void {
		$id = $this->courses->create( 'inf', CourseDTO::fromArray( array(
			'self_paced_enabled' => true, 'service_group_id' => 123, 'audience_subject_keys' => array( 'inf' ),
		) ) );
		$course = $this->courses->get( $id );
		self::assertFalse( $course->selfPacedEnabled );
		self::assertSame( 0, $course->serviceGroupId );
		self::assertSame( array( 'inf' ), $course->audienceSubjectKeys );
		self::assertSame( $course->toArray(), CourseDTO::fromArray( $course->toArray() )->toArray() );
	}
}
