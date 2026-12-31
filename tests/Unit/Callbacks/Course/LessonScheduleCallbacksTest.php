<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Course;

use Inc\Callbacks\Course\LessonScheduleCallbacks;
use Inc\Enums\Access\Capability;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Group\GroupCalendarService;
use Inc\Services\Group\ProgramCompositionService;
use Inc\Services\Group\LessonScheduleService;
use Inc\Services\Group\ScheduledLessonAuthoringService;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProgramRowFixtures;

/**
 * Даты КТП: раскладка, закрепление темы, календарь и свободные кабинеты.
 */
class LessonScheduleCallbacksTest extends TestCase {

	use ProgramRowFixtures;

	private LessonScheduleService     $schedule;
	private GroupCalendarService      $calendar;
	private ProgramCompositionService $program;
	private GroupAccessGuard          $guard;
	private LessonScheduleCallbacks   $cb;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$this->schedule = $this->createMock( LessonScheduleService::class );
		$this->calendar = $this->createMock( GroupCalendarService::class );
		$this->program  = $this->createMock( ProgramCompositionService::class );
		$this->guard    = $this->createMock( GroupAccessGuard::class );

		$this->cb = new LessonScheduleCallbacks( $this->schedule, $this->calendar, $this->program, $this->guard );
	}

	public function test_teacher_calendar_does_not_inherit_planning_access(): void {
		$this->guard->expects( $this->once() )->method( 'canTeachGroup' )->with( 5, $this->anything(), true )->willReturn( false );
		$this->guard->expects( $this->never() )->method( 'canPlanGroup' );
		$this->calendar->expects( $this->never() )->method( 'getCalendar' );
		$_POST = array( 'group_id' => '5', 'teacher_view' => '1' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupCalendar() )->success );
	}

	public function test_bulk_scheduling_actions_are_not_available(): void {
		self::assertFalse( method_exists( $this->cb, 'ajaxReflowSchedule' ) );
		self::assertFalse( method_exists( $this->cb, 'ajaxUnscheduleGroup' ) );
	}

	public function test_scheduled_authoring_requires_both_caps_group_access_and_unlocked_program(): void {
		$authoring = $this->createMock( ScheduledLessonAuthoringService::class );
		$authoring->expects( self::once() )->method( 'finish' )->with( 5, 10, 42, true )->willReturn( array( 'group_lesson_id' => 11 ) );
		$cb = new LessonScheduleCallbacks( $this->schedule, $this->calendar, $this->program, $this->guard, $authoring );
		$this->guard->method( 'canTeachGroup' )->willReturnCallback( static fn( int $groupId ): bool => 6 !== $groupId );
		$this->program->method( 'isProgramLocked' )->willReturnCallback( static fn( int $groupId ): bool => 7 === $groupId );
		$GLOBALS['_fs_test_user_id'] = 42;
		$_POST = array( 'group_id' => '5', 'lesson_id' => '10', 'publish_requested' => '1' );
		try {
			foreach ( array( Capability::ManageLmsTeaching, Capability::AuthorLmsCourses ) as $only ) {
				$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap === $only->value;
				self::assertFalse( fs_test_capture_json( fn() => $cb->ajaxFinishScheduledLessonDraft() )->success );
			}
			$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
			foreach ( array( 6, 7 ) as $groupId ) {
				$_POST['group_id'] = (string) $groupId;
				self::assertFalse( fs_test_capture_json( fn() => $cb->ajaxFinishScheduledLessonDraft() )->success );
			}
			$_POST['group_id'] = '5';
			self::assertTrue( fs_test_capture_json( fn() => $cb->ajaxFinishScheduledLessonDraft() )->success );
		} finally {
			unset( $GLOBALS['_fs_test_can_callback'] );
			fs_test_reset_ajax();
		}
	}

	public function test_pin_lesson_rejects_legacy_together_without_modifying_schedule(): void {
		$this->program->method( 'getProgramRow' )->with( 42 )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->schedule->expects( $this->never() )->method( 'pinToDate' );
		$_POST = array( 'group_lesson_id' => '42', 'scheduled_at' => '2026-05-20', 'on_conflict' => 'together' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxPinLesson() )->success );
	}

	public function test_pin_lesson_delegates_to_pin_to_date(): void {
		$this->program->method( 'getProgramRow' )->with( 42 )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->schedule->expects( $this->once() )->method( 'pinToDate' )->with( 42, '2026-05-20', $this->anything(), null, 0 );
		$_POST = array( 'group_lesson_id' => '42', 'scheduled_at' => '2026-05-20' );

		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxPinLesson() )->success );
	}

	public function test_pin_lesson_passes_confirmed_replacement_id(): void {
		$this->program->method( 'getProgramRow' )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->schedule->expects( self::once() )->method( 'pinToDate' )->with( 42, '2026-05-20 10:00:00', self::anything(), null, 7 );
		$_POST = array( 'group_lesson_id' => '42', 'scheduled_at' => '2026-05-20 10:00:00', 'replace_group_lesson_id' => '7' );
		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxPinLesson() )->success );
	}

	public function test_pin_lesson_passes_expected_schedule_and_topic(): void {
		$this->program->method( 'getProgramRow' )->with( 42 )->willReturn( $this->programRow() );
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->schedule->expects( self::once() )->method( 'pinToDate' )->with( 42, '2026-05-20 10:00:00', self::anything(), null, 0, '', 12 );
		$_POST = array( 'group_lesson_id' => '42', 'scheduled_at' => '2026-05-20 10:00:00', 'expected_scheduled_at' => '', 'expected_lesson_id' => '12' );
		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxPinLesson() )->success );
	}

	public function test_pin_lesson_denied_when_row_missing(): void {
		$this->program->method( 'getProgramRow' )->willReturn( null );
		$this->schedule->expects( $this->never() )->method( 'pinToDate' );
		$_POST = array( 'group_lesson_id' => '42', 'scheduled_at' => '2026-05-20' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxPinLesson() )->success );
	}

	public function test_get_group_calendar_returns_payload(): void {
		$this->guard->method( 'canPlanGroup' )->willReturn( true );
		$this->calendar->method( 'getCalendar' )->with( 5, false )->willReturn( array( 'themes' => array(), 'assigned' => true ) );
		$_POST = array( 'group_id' => '5' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxGetGroupCalendar() );

		self::assertTrue( $r->success );
		self::assertTrue( $r->payload['assigned'] );
	}

	public function test_planning_view_with_dual_role_excludes_delivery_details(): void {
		$this->guard->method( 'canPlanGroup' )->willReturnCallback( static fn( int $id ): bool => 5 === $id );
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->calendar->expects( self::once() )->method( 'getCalendar' )->with( 5, false )->willReturn( array( 'assigned' => true ) );
		$_POST = array( 'group_id' => '6', 'planning_view' => '1' );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupCalendar() )->success );
		$_POST['group_id'] = '5';
		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupCalendar() )->success );
	}

	public function test_live_header_requires_teaching_access_to_selected_group(): void {
		$this->guard->method( 'canPlanGroup' )->willReturn( true );
		$this->guard->method( 'canTeachGroup' )->willReturnCallback( static fn( int $id ): bool => 5 === $id );
		$this->calendar->expects( self::never() )->method( 'getCalendar' );
		$this->calendar->expects( self::once() )->method( 'liveForToday' )->with( 5 )->willReturn( array( 'lessons' => array() ) );
		$_POST = array( 'group_id' => '6', 'live_only' => '1' );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupCalendar() )->success );
		$_POST['group_id'] = '5';
		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupCalendar() )->success );
	}

	public function test_get_group_calendar_checks_real_teacher_group_scope(): void {
		$userId = 42;
		$GLOBALS['_fs_test_user_id'] = $userId;
		$GLOBALS['_test_user_can'][ $userId ] = \Inc\Enums\Access\UserRole::FSTeacher->capabilities();
		$groups = $this->createStub( \Inc\Repositories\WPDBRepositories\GroupsRepository::class );
		$groups->method( 'findById' )->willReturnMap( array(
			array( 5, (object) array( 'teacher_id' => $userId ) ),
			array( 6, (object) array( 'teacher_id' => 99 ) ),
			array( 7, (object) array( 'teacher_id' => 99 ) ),
		) );
		$substitutions = $this->createStub( \Inc\Repositories\WPDBRepositories\SubstitutionRepository::class );
		$substitutions->method( 'hasUpcomingOrActiveGrant' )->willReturnCallback( static fn( int $uid, int $gid ): bool => $uid === 42 && $gid === 7 );
		$guard = new GroupAccessGuard( $groups, $this->createStub( \Inc\Repositories\WPDBRepositories\StudentRecordRepository::class ), $substitutions, $this->createStub( \Inc\Services\Enrollment\SelfPacedAccessPolicy::class ) );
		$cb = new LessonScheduleCallbacks( $this->schedule, $this->calendar, $this->program, $guard );
		$this->calendar->expects( $this->exactly( 2 ) )->method( 'getCalendar' )->willReturnMap( array(
			array( 5, true, array( 'assigned' => false ) ),
			array( 7, true, array( 'assigned' => false ) ),
		) );
		try {
			foreach ( array( 5 => true, 6 => false, 7 => true ) as $groupId => $allowed ) {
				$_POST = array( 'group_id' => (string) $groupId );
				self::assertSame( $allowed, fs_test_capture_json( fn() => $cb->ajaxGetGroupCalendar() )->success );
			}
		} finally {
			unset( $GLOBALS['_test_user_can'][ $userId ], $GLOBALS['_fs_test_user_id'] );
		}
	}

	public function test_pin_lesson_denied_for_foreign_group_even_with_authoring_access(): void {
		$this->program->method( 'getProgramRow' )->willReturn( $this->programRow() );
		$this->guard->method( 'canPlanGroup' )->willReturn( true );
		$this->guard->method( 'canTeachGroup' )->willReturn( false );
		$this->schedule->expects( $this->never() )->method( 'pinToDate' );
		$_POST = array( 'group_lesson_id' => '42', 'scheduled_at' => '2026-05-20' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxPinLesson() )->success );
	}

	public function test_get_free_rooms_returns_rooms(): void {
		$this->guard->method( 'canTeachGroup' )->willReturn( true );
		$this->calendar->expects( $this->once() )
			->method( 'freeRoomsForGroup' )
			->with( 1, '2026-05-20 15:00:00', null )
			->willReturn( array( array( 'id' => 3, 'name' => '315' ) ) );
		$_POST = array( 'group_id' => '1', 'scheduled_at' => '2026-05-20 15:00:00' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxGetFreeRooms() );

		self::assertTrue( $r->success );
		self::assertSame( '315', $r->payload['rooms'][0]['name'] );
	}

	public function test_get_free_rooms_denied_when_not_manager(): void {
		$this->guard->method( 'canTeachGroup' )->willReturn( false );
		$this->calendar->expects( $this->never() )->method( 'freeRoomsForGroup' );
		$_POST = array( 'group_id' => '1', 'scheduled_at' => '2026-05-20 15:00:00' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetFreeRooms() )->success );
	}
}
