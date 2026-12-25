<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Course;

use Inc\Callbacks\Course\ProgramCallbacks;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\Log\LearningEventRepository;
use Inc\Services\Course\CourseAssignmentService;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\LessonVisibilityService;
use Inc\Services\Group\ProgramCompositionService;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProgramRowFixtures;

/**
 * Состав КТП: назначение курса, темы, видимость, публикация, лента событий.
 */
class ProgramCallbacksTest extends TestCase {

	use ProgramRowFixtures;

	private ProgramCompositionService $program;
	private CourseAssignmentService   $assignment;
	private GroupAccessGuard          $guard;
	private LearningEventRepository   $events;
	private ProgramCallbacks          $cb;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$this->program      = $this->createMock( ProgramCompositionService::class );
		$this->assignment   = $this->createMock( CourseAssignmentService::class );
		$this->guard        = $this->createMock( GroupAccessGuard::class );
		$this->events       = $this->createMock( LearningEventRepository::class );

		$this->cb = new ProgramCallbacks(
			$this->program, $this->assignment, $this->guard, $this->events,
			$this->createMock( \Inc\Services\Log\ActivityEventDetailResolver::class ),
		);
	}

	public function test_teacher_cannot_assign_or_list_courses_even_with_group_access(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap === \Inc\Enums\Access\Capability::ManageLmsTeaching->value;
		$this->guard->method( 'canManage' )->willReturn( true );
		$this->assignment->expects( self::never() )->method( 'assign' );
		$this->assignment->expects( self::never() )->method( 'coursesForGroup' );
		$_POST = array( 'group_id' => '5', 'course_id' => '7' );
		try {
			self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxAssignCourse() )->success );
			self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetSubjectCourses() )->success );
		} finally {
			unset( $GLOBALS['_fs_test_can_callback'] );
		}
	}

	public function test_assign_course_delegates_with_parsed_ids(): void {
		$this->guard->method( 'canManage' )->willReturn( true );
		$this->assignment->expects( $this->once() )
			->method( 'assign' )
			->with( 5, 7, $this->anything(), $this->anything() )
			->willReturn( 3 );

		$_POST = array( 'group_id' => '5', 'course_id' => '7', 'policy' => 'replace' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxAssignCourse() );

		self::assertTrue( $r->success );
		self::assertSame( 3, $r->payload['added'] );
	}

	public function test_assign_course_denied_when_not_manager(): void {
		$this->guard->method( 'canManage' )->willReturn( false );
		$this->assignment->expects( $this->never() )->method( 'assign' );
		$_POST = array( 'group_id' => '5', 'course_id' => '7' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxAssignCourse() )->success );
	}

	public function test_assign_course_missing_param_errors(): void {
		$this->assignment->expects( $this->never() )->method( 'assign' );
		$_POST = array();

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxAssignCourse() )->success );
	}

	public function test_get_subject_courses_returns_courses(): void {
		$this->guard->method( 'canManage' )->willReturn( true );
		$this->assignment->expects( $this->once() )
			->method( 'coursesForGroup' )
			->with( 1 )
			->willReturn( array( array( 'id' => 7, 'title' => 'Python' ) ) );
		$_POST = array( 'group_id' => '1' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxGetSubjectCourses() );

		self::assertTrue( $r->success );
		self::assertSame( 'Python', $r->payload['courses'][0]['title'] );
	}

	public function test_get_subject_courses_denied_when_not_manager(): void {
		$this->guard->method( 'canManage' )->willReturn( false );
		$this->assignment->expects( $this->never() )->method( 'coursesForGroup' );
		$_POST = array( 'group_id' => '1' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetSubjectCourses() )->success );
	}

	public function test_compact_program_uses_same_group_permission_and_does_not_read_full_program(): void {
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->program->expects( self::once() )->method( 'activityLessonChoices' )->with( 5 )->willReturn( array( array( 'row' => array( 'id' => 42, 'scheduledAt' => null ), 'topic' => 'Тема' ) ) );
		$this->program->expects( self::never() )->method( 'getProgram' );
		$_POST = array( 'group_id' => '5', 'compact' => '1' );
		$result = fs_test_capture_json( fn() => $this->cb->ajaxGetGroupProgram() );
		self::assertTrue( $result->success );
		self::assertSame( 42, $result->payload[0]['row']['id'] );
	}

	public function test_compact_program_denied_for_foreign_group(): void {
		$this->guard->method( 'canTeachGroup' )->willReturn( false );
		$this->program->expects( self::never() )->method( 'activityLessonChoices' );
		$_POST = array( 'group_id' => '5', 'compact' => '1' );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupProgram() )->success );
	}

	public function test_get_group_activity_returns_events_payload(): void {
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->events->method( 'listByGroup' )->willReturn( array() );
		$this->events->method( 'countByGroup' )->willReturn( 0 );
		$_POST = array( 'group_id' => '5' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxGetGroupActivity() );

		self::assertTrue( $r->success );
		self::assertSame( array(), $r->payload['events'] );
		self::assertSame( 0, $r->payload['total'] );
		self::assertSame( 1, $r->payload['page'] );
	}

	public function test_get_group_activity_filters_by_feed(): void {
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$actions = \Inc\Enums\Log\ActivityFeed::Course->actions();
		$this->events->expects( $this->once() )->method( 'listByGroup' )->with( 5, 1, 20, $actions )->willReturn( array() );
		$this->events->expects( $this->once() )->method( 'countByGroup' )->with( 5, $actions )->willReturn( 0 );
		$_POST = array( 'group_id' => '5', 'feed' => 'course' );

		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupActivity() )->success );
	}

	/* ── Lock КТП (T1.8) ─────────────────────────────────────────────────── */

	public function test_publish_program_delegates_and_returns_locked(): void {
		$this->guard->method( 'canManage' )->willReturn( true );
		$this->program->expects( $this->once() )->method( 'publishProgram' )->with( 5, $this->anything() );
		$this->program->method( 'programLockedAt' )->willReturn( '2026-07-02 10:00:00' );
		$_POST = array( 'group_id' => '5' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxPublishProgram() );

		self::assertTrue( $r->success );
		self::assertTrue( $r->payload['locked'] );
	}

	public function test_unpublish_program_delegates(): void {
		$this->guard->method( 'canManage' )->willReturn( true );
		$this->program->expects( $this->once() )->method( 'unpublishProgram' )->with( 5, $this->anything() );
		$_POST = array( 'group_id' => '5' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxUnpublishProgram() );

		self::assertTrue( $r->success );
		self::assertFalse( $r->payload['locked'] );
	}

	public function test_publication_changes_denied_for_foreign_group(): void {
		$this->guard->method( 'canManage' )->with( 6, $this->anything() )->willReturn( false );
		$this->program->expects( $this->never() )->method( 'publishProgram' );
		$this->program->expects( $this->never() )->method( 'unpublishProgram' );
		$_POST = array( 'group_id' => '6' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxPublishProgram() )->success );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxUnpublishProgram() )->success );
	}

	/* ── Продолжение темы (T12.6, D14) ───────────────────────────────────── */

	public function test_continue_program_lesson_delegates(): void {
		$this->program->method( 'getProgramRow' )->with( 42 )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->with( 5, $this->anything() )->willReturn( true );
		$this->program->expects( $this->once() )->method( 'continueLesson' )->with( 42, $this->anything() )->willReturn( 43 );
		$_POST = array( 'group_lesson_id' => '42' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxContinueProgramLesson() );

		self::assertTrue( $r->success );
		self::assertSame( 43, $r->payload['group_lesson_id'] );
	}

	public function test_continue_program_lesson_denied_when_not_manager(): void {
		$this->program->method( 'getProgramRow' )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->willReturn( false );
		$this->program->expects( $this->never() )->method( 'continueLesson' );
		$_POST = array( 'group_lesson_id' => '42' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxContinueProgramLesson() )->success );
	}

	public function test_published_program_rejects_all_topic_edits(): void {
		$this->program->method( 'getProgramRow' )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->program->expects( $this->exactly( 3 ) )->method( 'isProgramLocked' )->with( 5 )->willReturn( true );
		foreach ( array( 'continueLesson', 'removeContinuation', 'swapTopic' ) as $method ) {
			$this->program->expects( $this->never() )->method( $method );
		}
		$_POST = array( 'group_lesson_id' => '42', 'pool_group_lesson_id' => '44' );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxContinueProgramLesson() )->success );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxRemoveProgramContinuation() )->success );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxReplaceProgramTopic() )->success );
	}

	public function test_remove_continuation_delegates_on_unlocked_program(): void {
		$this->program->method( 'getProgramRow' )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->program->method( 'isProgramLocked' )->willReturn( false );
		$this->program->expects( $this->once() )->method( 'removeContinuation' )->with( 42, $this->anything() );
		$_POST = array( 'group_lesson_id' => '42' );

		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxRemoveProgramContinuation() )->success );
	}

	public function test_remove_continuation_denied_when_not_manager(): void {
		$this->program->method( 'getProgramRow' )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->willReturn( false );
		$this->program->expects( $this->never() )->method( 'removeContinuation' );
		$_POST = array( 'group_lesson_id' => '42' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxRemoveProgramContinuation() )->success );
	}

	public function test_remove_continuation_reports_service_refusal(): void {
		$this->program->method( 'getProgramRow' )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->program->method( 'removeContinuation' )->willThrowException( new \InvalidArgumentException( 'Занятие уже состоялось.' ) );
		$_POST = array( 'group_lesson_id' => '42' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxRemoveProgramContinuation() );

		self::assertFalse( $r->success );
	}

	public function test_continue_program_lesson_errors_when_service_returns_zero(): void {
		$this->program->method( 'getProgramRow' )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->program->method( 'continueLesson' )->willReturn( 0 );
		$_POST = array( 'group_lesson_id' => '42' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxContinueProgramLesson() )->success );
	}
}
