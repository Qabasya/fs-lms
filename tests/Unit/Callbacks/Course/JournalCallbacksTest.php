<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Course;

use Inc\Callbacks\Course\JournalCallbacks;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\AttendanceService;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\JournalService;
use Inc\Services\Profile\DashboardService;
use PHPUnit\Framework\TestCase;

class JournalCallbacksTest extends TestCase {

	private AttendanceService&\PHPUnit\Framework\MockObject\MockObject $attendance;
	private JournalService&\PHPUnit\Framework\MockObject\MockObject $journal;
	private GroupLessonRepository&\PHPUnit\Framework\MockObject\MockObject $groupLessons;
	private GroupAccessGuard&\PHPUnit\Framework\MockObject\MockObject $guard;
	private GroupsRepository&\PHPUnit\Framework\MockObject\MockObject $groups;
	private JournalCallbacks $cb;
	private DashboardService&\PHPUnit\Framework\MockObject\MockObject $dashboard;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$this->attendance   = $this->createMock( AttendanceService::class );
		$this->journal      = $this->createMock( JournalService::class );
		$this->groupLessons = $this->createMock( GroupLessonRepository::class );
		$this->guard        = $this->createMock( GroupAccessGuard::class );
		$this->groups       = $this->createMock( GroupsRepository::class );
		$this->dashboard    = $this->createMock( DashboardService::class );
		$this->cb           = new JournalCallbacks( $this->attendance, $this->journal, $this->groupLessons, $this->guard, $this->groups, $this->dashboard );
	}

	public function test_get_journal_returns_payload_when_allowed(): void {
		$this->guard->method( 'canManage' )->willReturn( true );
		$this->journal->method( 'forGroup' )->with( 5 )->willReturn( array( 'students' => array(), 'lessons' => array() ) );
		$_POST = array( 'group_id' => '5' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxGetGroupJournal() );

		self::assertTrue( $r->success );
		self::assertArrayHasKey( 'students', $r->payload );
	}

	public function test_auto_select_returns_the_current_group_and_its_journal_without_dashboard(): void {
		$this->dashboard->expects( self::once() )->method( 'currentJournalGroup' )->with( $this->anything(), false, array( 5, 6 ) )->willReturn( 6 );
		$this->dashboard->expects( self::never() )->method( 'build' );
		$this->guard->method( 'canManage' )->willReturn( true );
		$this->journal->expects( self::once() )->method( 'forGroup' )->with( 6 )->willReturn( array( 'students' => array() ) );
		$_POST = array( 'group_id' => '5', 'auto_select' => '1', 'available_group_ids' => array( '5', '6' ) );
		$r = fs_test_capture_json( fn() => $this->cb->ajaxGetGroupJournal() );
		self::assertTrue( $r->success );
		self::assertSame( 6, $r->payload['group_id'] );
	}

	public function test_auto_select_still_checks_access_and_falls_back(): void {
		$this->dashboard->method( 'currentJournalGroup' )->willReturn( 6 );
		$this->guard->method( 'canManage' )->willReturnCallback( static fn( int $id ): bool => 5 === $id );
		$this->journal->expects( self::once() )->method( 'forGroup' )->with( 5 )->willReturn( array() );
		$_POST = array( 'group_id' => '5', 'auto_select' => '1', 'available_group_ids' => array( '5', '6' ) );
		$r = fs_test_capture_json( fn() => $this->cb->ajaxGetGroupJournal() );
		self::assertSame( 5, $r->payload['group_id'] );
	}

	public function test_get_journal_denied_for_foreign_group(): void {
		$this->guard->method( 'canManage' )->willReturn( false );
		$this->journal->expects( $this->never() )->method( 'forGroup' );
		$_POST = array( 'group_id' => '5' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupJournal() )->success );
	}

	public function test_monthly_journal_is_opt_in_and_checked(): void {
		$this->guard->method( 'canManage' )->willReturn( true );
		$this->journal->expects( self::never() )->method( 'forGroup' );
		$this->journal->expects( self::once() )->method( 'forMonth' )->with( 5, '2026-10' )->willReturn( array( 'paged' => true ) );
		$_POST = array( 'group_id' => '5', 'monthly' => '1', 'month' => '2026-13' );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupJournal() )->success );
		$_POST['month'] = '2026-10';
		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupJournal() )->payload['paged'] );
	}

	public function test_monthly_journal_never_reads_foreign_group(): void {
		$this->guard->method( 'canManage' )->willReturn( false );
		$this->journal->expects( self::never() )->method( 'forMonth' );
		$_POST = array( 'group_id' => '5', 'monthly' => '1', 'month' => '2026-10' );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetGroupJournal() )->success );
	}

	public function test_save_attendance_marks_when_allowed(): void {
		$this->groupLessons->method( 'find' )->with( 10 )->willReturn( $this->row( 10, 5 ) );
		$this->guard->method( 'canWriteJournal' )->with( 5, $this->anything() )->willReturn( true );
		$this->attendance->expects( $this->once() )->method( 'mark' )->with( 10, 900, true, $this->anything() );
		$_POST = array( 'group_lesson_id' => '10', 'student_person_id' => '900', 'is_present' => '1' );

		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxSaveAttendance() )->success );
	}

	public function test_save_attendance_denied_when_lesson_missing(): void {
		$this->groupLessons->method( 'find' )->willReturn( null );
		$this->attendance->expects( $this->never() )->method( 'mark' );
		$_POST = array( 'group_lesson_id' => '10', 'student_person_id' => '900', 'is_present' => '1' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveAttendance() )->success );
	}

	/** Ученик не из дополнительного занятия: сервис отказывает, ответ — ошибка, а не 500. */
	public function test_save_attendance_reports_student_outside_extra_lesson(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->row( 10, 5 ) );
		$this->guard->method( 'canWriteJournal' )->willReturn( true );
		$this->attendance->method( 'mark' )->willThrowException( new \InvalidArgumentException( 'Ученик не участвует в этом дополнительном занятии.' ) );
		$_POST = array( 'group_lesson_id' => '10', 'student_person_id' => '900', 'is_present' => '1' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveAttendance() )->success );
	}

	public function test_save_attendance_blocked_for_future_lesson(): void {
		$future = new GroupLessonDTO(
			id: 10, groupId: 5, lessonId: 1, position: 0, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: '2999-01-01 09:00:00', endsAt: null, isPinned: false, teacherUserId: null, visibility: 'open',
			openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null,
		);
		$this->groupLessons->method( 'find' )->willReturn( $future );
		$this->guard->method( 'canWriteJournal' )->willReturn( true );
		$this->attendance->expects( $this->never() )->method( 'mark' );
		$_POST = array( 'group_lesson_id' => '10', 'student_person_id' => '900', 'is_present' => '1' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveAttendance() )->success );
	}

	public function test_save_attendance_blocked_for_open_group(): void {
		$openGroup              = new \stdClass();
		$openGroup->access_mode = 'open';
		$this->groups->method( 'findById' )->with( 5 )->willReturn( $openGroup );
		$this->groupLessons->method( 'find' )->willReturn( $this->row( 10, 5 ) );
		$this->guard->method( 'canWriteJournal' )->willReturn( true );
		$this->attendance->expects( $this->never() )->method( 'mark' );
		$_POST = array( 'group_lesson_id' => '10', 'student_person_id' => '900', 'is_present' => '1' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveAttendance() )->success );
	}

	public function test_bulk_attendance_marks_all_when_allowed(): void {
		$this->groupLessons->method( 'find' )->with( 10 )->willReturn( $this->row( 10, 5 ) );
		$this->guard->method( 'canWriteJournal' )->willReturn( true );
		$this->attendance->expects( $this->once() )->method( 'markAll' )->with( 10, false, $this->anything() );
		$_POST = array( 'group_lesson_id' => '10', 'is_present' => '0' );

		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxBulkAttendance() )->success );
	}

	private function row( int $id, int $groupId ): GroupLessonDTO {
		return new GroupLessonDTO(
			id: $id, groupId: $groupId, lessonId: 1, position: 0, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: null, endsAt: null, isPinned: false, teacherUserId: null, visibility: 'open',
			openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null,
		);
	}
}
