<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\DTO\Course\GradebookEntryDTO;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\Enums\Course\GradeBadge;
use Inc\DTO\Enrollment\StudentRecordDTO;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Course\AttendanceService;
use Inc\Services\Course\GradebookService;
use Inc\Services\Course\JournalService;
use Inc\Services\Course\LessonProgressService;
use PHPUnit\Framework\TestCase;

class JournalServiceTest extends TestCase {

	private StudentRecordRepository&\PHPUnit\Framework\MockObject\MockObject $records;
	private GroupLessonRepository&\PHPUnit\Framework\MockObject\MockObject $groupLessons;
	private LessonManager&\PHPUnit\Framework\MockObject\MockObject $lessons;
	private AttendanceService&\PHPUnit\Framework\MockObject\MockObject $attendance;
	private GradebookService&\PHPUnit\Framework\MockObject\MockObject $gradebook;
	private RoomRepository&\PHPUnit\Framework\MockObject\MockObject $rooms;
	private GroupsRepository&\PHPUnit\Framework\MockObject\MockObject $groups;
	private LessonProgressService&\PHPUnit\Framework\MockObject\MockObject $progress;
	private JournalService $service;
	private \Inc\Services\Group\SessionCalendarService&\PHPUnit\Framework\MockObject\MockObject $calendar;

	protected function setUp(): void {
		parent::setUp();
		$this->records      = $this->createMock( StudentRecordRepository::class );
		$this->groupLessons = $this->createMock( GroupLessonRepository::class );
		$this->lessons      = $this->createMock( LessonManager::class );
		$this->attendance   = $this->createMock( AttendanceService::class );
		$this->gradebook    = $this->createMock( GradebookService::class );
		$this->rooms        = $this->createMock( RoomRepository::class );
		$this->groups       = $this->createMock( GroupsRepository::class );
		$this->progress     = $this->createMock( LessonProgressService::class );

		$this->rooms->method( 'findAll' )->willReturn( array() );

		$this->calendar = $this->createMock( \Inc\Services\Group\SessionCalendarService::class );
		$this->service = new JournalService(
			$this->records,
			$this->groupLessons,
			$this->lessons,
			$this->attendance,
			$this->gradebook,
			$this->rooms,
			$this->groups,
			$this->progress,
			$this->calendar,
		);
	}

	public function test_calendar_adds_future_unassigned_slots_without_duplicate_columns(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'scheduled' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->glRow( 10, 20, '2099-01-05 10:00:00' ) ) );
		$this->calendar->method( 'generate' )->willReturn( array(
			array( 'scheduled_at' => '2099-01-05 10:00:00', 'room' => 0 ),
			array( 'scheduled_at' => '2099-01-05 12:00:00', 'room' => 0 ),
			array( 'scheduled_at' => '2099-01-12 10:00:00', 'room' => 0 ),
		) );
		$result = $this->service->forGroup( 5 );
		self::assertSame( array( 10, null, null ), array_column( $result['lessons'], 'group_lesson_id' ) );
		self::assertTrue( $result['lessons'][1]['no_topic'] );
		self::assertSame( '2099-01-05 12:00:00', $result['lessons'][1]['scheduled_at'] );
	}

	public function test_scheduled_group_uses_attendance_service_matrix(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'scheduled' ) );
		$this->records->method( 'findActiveByGroupId' )->willReturn( array( $this->studentRecord( 1 ) ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->glRow( 10, 20 ) ) );

		$this->attendance->expects( self::once() )
			->method( 'matrixForGroup' )
			->with( 5 )
			->willReturn( array( 10 => array( 1 => true ) ) );
		$this->progress->expects( self::never() )->method( 'completedLessons' );

		$result = $this->service->forGroup( 5 );

		self::assertSame( array( 10 => array( 1 => true ) ), $result['attendance'] );
	}

	public function test_open_group_synthesizes_attendance_from_step_completion(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'open' ) );
		$this->records->method( 'findActiveByGroupId' )->willReturn( array(
			$this->studentRecord( 1 ),
			$this->studentRecord( 2 ),
		) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->glRow( 10, 20 ) ) );

		$this->attendance->expects( self::never() )->method( 'matrixForGroup' );
		$this->progress->method( 'completedLessons' )
			->willReturnCallback(
				static fn( int $personId, array $rows ): array => array(
					10 => 1 === $personId,
				)
			);

		$result = $this->service->forGroup( 5 );

		// Ученик 1 прошёл все шаги — «+»; ученик 2 — ячейка отсутствует (не «false»).
		self::assertSame( array( 10 => array( 1 => true ) ), $result['attendance'] );
		self::assertTrue( $result['open'] );
	}

	public function test_open_group_with_no_completed_lessons_returns_empty_matrix(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'open' ) );
		$this->records->method( 'findActiveByGroupId' )->willReturn( array( $this->studentRecord( 1 ) ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->glRow( 10, 20 ) ) );
		$this->progress->method( 'completedLessons' )->willReturn( array( 10 => false ) );

		$result = $this->service->forGroup( 5 );

		self::assertSame( array(), $result['attendance'] );
	}

	/** Строки программы читаются один раз на сборку журнала (столбцы + доп. занятия + матрица). */
	public function test_program_rows_are_read_once(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'open' ) );
		$this->records->method( 'findActiveByGroupId' )->willReturn( array( $this->studentRecord( 1 ) ) );
		$this->groupLessons->expects( self::once() )
			->method( 'listByGroup' )
			->with( 5 )
			->willReturn( array( $this->glRow( 10, 20 ) ) );
		$this->progress->method( 'completedLessons' )->willReturn( array() );

		$this->service->forGroup( 5 );
	}

	/**
	 * Этап 4 (Tasks.md): урок вне расписания — обычная строка `group_lessons` с
	 * датой и `is_pinned=1`, ничем структурно не отличается для журнала от
	 * планового занятия (то же `scheduledAt`) — попадает в столбцы наравне с ним,
	 * отдельной ветки в forGroup() для него нет.
	 */
	public function test_off_schedule_lesson_appears_as_regular_column(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'scheduled' ) );
		$this->records->method( 'findActiveByGroupId' )->willReturn( array( $this->studentRecord( 1 ) ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->glRow( 10, 20, scheduledAt: '2026-09-05 16:00:00', isPinned: true ),
		) );
		$this->attendance->method( 'matrixForGroup' )->willReturn( array( 10 => array( 1 => true ) ) );

		$result = $this->service->forGroup( 5 );

		self::assertCount( 1, $result['lessons'] );
		self::assertSame( 10, $result['lessons'][0]['group_lesson_id'] );
		self::assertSame( '2026-09-05', $result['lessons'][0]['date'] );
		self::assertSame( array( 10 => array( 1 => true ) ), $result['attendance'] );
	}

	/** Журнал — отчёт о реальных занятиях: отметки не пропадают, даже если в КТП сняли дату. */
	public function test_lesson_with_attendance_stays_in_journal_without_date(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'scheduled' ) );
		$this->records->method( 'findActiveByGroupId' )->willReturn( array( $this->studentRecord( 1 ) ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->glRow( 10, 20, hasAttendance: true ),
			$this->glRow( 11, 21 ),
		) );
		$this->attendance->method( 'matrixForGroup' )->willReturn( array( 10 => array( 1 => true ) ) );
		$this->attendance->method( 'firstMarkedAt' )->with( 10 )->willReturn( '2026-09-10 17:05:00' );

		$result = $this->service->forGroup( 5 );

		self::assertCount( 1, $result['lessons'] );
		self::assertSame( 10, $result['lessons'][0]['group_lesson_id'] );
		self::assertSame( '2026-09-10', $result['lessons'][0]['date'] );
	}

	public function test_scheduled_columns_follow_dates_instead_of_program_order(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'scheduled' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->glRow( 10, 20, '2026-11-18 10:00:00' ),
			$this->glRow( 11, 21, '2026-11-04 10:00:00' ),
			$this->glRow( 12, 22, '2026-11-07 10:00:00' ),
			$this->glRow( 13, 23, '2026-11-07 12:00:00' ),
		) );

		$result = $this->service->forGroup( 5 );

		self::assertSame( array( 11, 12, 13, 10 ), array_column( $result['lessons'], 'group_lesson_id' ) );
	}

	public function test_two_topics_share_a_column_and_work_results(): void {
		$slot = array( 'group_id' => 5, 'scheduled_at' => '2026-12-02 16:00:00' );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			GroupLessonDTO::fromArray( $slot + array( 'id' => 10, 'position' => 1, 'label' => 'Тема 11' ) ),
			GroupLessonDTO::fromArray( $slot + array( 'id' => 11, 'position' => 2, 'label' => 'Тема 12', 'session_head_id' => 10 ) ),
		) );
		$this->gradebook->method( 'forGroup' )->willReturn( array(
			new GradebookEntryDTO( 1, 5, 'work', 21, 'Работа 1', '', 3, 5, null, groupLessonId: 10, badge: GradeBadge::Practice ),
			new GradebookEntryDTO( 1, 5, 'work', 22, 'Работа 2', '', 4, 5, null, groupLessonId: 11, badge: GradeBadge::Homework ),
		) );

		$result = $this->service->forGroup( 5 );
		self::assertSame( array( 10 ), array_column( $result['lessons'], 'group_lesson_id' ) );
		self::assertSame( 'Тема 11 / Тема 12', $result['lessons'][0]['topic'] );
		self::assertSame( array( 'Работа 1', 'Работа 2' ), array_column( ( (array) $result['cell_works'] )[10][1], 'title' ) );
	}

	public function test_open_columns_keep_program_order(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'open' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->glRow( 10, 20, '2026-11-18 10:00:00' ),
			$this->glRow( 11, 21, '2026-11-04 10:00:00' ),
		) );

		self::assertSame( array( 10, 11 ), array_column( $this->service->forGroup( 5 )['lessons'], 'group_lesson_id' ) );
	}

	public function test_monthly_projection_reads_only_visible_columns_and_keeps_group_wide_types(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'scheduled' ) );
		$this->records->method( 'findActiveByGroupId' )->willReturn( array( $this->studentRecord( 1 ) ) );
		$rows = array(
			$this->glRow( 10, 20, '2026-10-04 10:00:00' ),
			GroupLessonDTO::fromArray( array( 'group_id' => 5, 'id' => 11, 'position' => 2, 'label' => 'Вторая тема', 'session_head_id' => 10, 'scheduled_at' => '2026-10-04 10:00:00' ) ),
			$this->glRow( 12, 21, '2026-11-05 10:00:00' ),
			$this->extraRow( 59, 1 ), $this->extraRow( 60, 2 ),
		);
		$this->groupLessons->method( 'listByGroup' )->willReturn( $rows );
		$this->calendar->method( 'generate' )->willReturn( array( array( 'scheduled_at' => '2099-01-01 10:00:00', 'room' => 0 ) ) );
		$this->lessons->expects( self::never() )->method( 'get' );
		$this->lessons->method( 'topicsByIds' )->willReturn( array( 20 => 'Первая тема', 21 => 'Другой месяц' ) );
		$this->attendance->expects( self::never() )->method( 'matrixForGroup' );
		$this->attendance->expects( self::once() )->method( 'matrixForColumns' )->with( 5, $rows, array( 10, 60 ) )->willReturn( array( 10 => array( 1 => true ), 60 => array( 1 => false ) ) );
		$this->gradebook->expects( self::never() )->method( 'forGroup' );
		$this->gradebook->method( 'journalBadges' )->with( 5 )->willReturn( array( 'ПР' => true, 'КР' => true ) );
		$this->gradebook->expects( self::once() )->method( 'forGroupLessons' )->with( 5, array( 10, 60, 11 ) )->willReturn( array(
			new GradebookEntryDTO( 1, 5, 'work', 22, 'Работа второй темы', '', 4, 5, null, groupLessonId: 11, badge: GradeBadge::Practice ),
		) );
		$result = $this->service->forMonth( 5, '2026-10' );
		self::assertTrue( $result['paged'] );
		self::assertSame( array( '2026-10', '2026-11', '2099-01' ), $result['months'] );
		self::assertSame( '2026-10', $result['month'] );
		self::assertSame( array( 10, 60 ), array_column( $result['lessons'], 'group_lesson_id' ) );
		self::assertSame( 'Первая тема / Вторая тема', $result['lessons'][0]['topic'] );
		self::assertSame( array( 'ПР', 'КР' ), $result['types'] );
		self::assertSame( 'Работа второй темы', ((array) $result['cell_works'])[10][1][0]['title'] );
		self::assertSame( array( 10 => array( 1 => true ), 60 => array( 1 => false ) ), $result['attendance'] );
	}

	public function test_monthly_selects_last_past_month_and_keeps_undated_fact_separately(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'scheduled' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->glRow( 10, 20, '2000-10-01 10:00:00' ),
			$this->glRow( 11, 21, '2099-11-01 10:00:00' ),
			$this->glRow( 12, 22, hasAttendance: true ),
		) );
		$this->attendance->method( 'firstMarkedAt' )->with( 12 )->willReturn( null );
		self::assertSame( '2000-10', $this->service->forMonth( 5 )['month'] );
		$result = $this->service->forMonth( 5, 'undated' );
		self::assertSame( array( '2000-10', '2099-11', 'undated' ), $result['months'] );
		self::assertSame( array( 12 ), array_column( $result['lessons'], 'group_lesson_id' ) );
	}

	public function test_monthly_flag_does_not_paginate_open_group(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'open' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->glRow( 10, 20 ), $this->glRow( 11, 21 ) ) );
		$this->gradebook->expects( self::once() )->method( 'forGroup' )->with( 5 );
		$this->gradebook->expects( self::never() )->method( 'forGroupLessons' );
		$result = $this->service->forMonth( 5, '2026-10' );
		self::assertFalse( $result['paged'] );
		self::assertSame( array( 10, 11 ), array_column( $result['lessons'], 'group_lesson_id' ) );
	}

	private function extraRow( int $id, int $personId, string $at = '2026-10-22 15:00:00' ): GroupLessonDTO {
		return GroupLessonDTO::fromArray( array(
			'id' => $id, 'group_id' => 5, 'lesson_id' => null, 'position' => 0, 'kind' => 'individual', 'status' => 'scheduled',
			'visibility' => 'open', 'scheduled_at' => $at, 'student_person_id' => $personId, 'extra_key' => 'k1', 'label' => 'Доп. занятие',
		) );
	}

	/** Дополнительное занятие для части группы — один столбец журнала (ключ — строка с наибольшим ID), а не столбец на каждого. */
	public function test_extra_lesson_is_one_journal_column_with_its_students(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'scheduled' ) );
		$this->records->method( 'findActiveByGroupId' )->willReturn( array( $this->studentRecord( 1 ), $this->studentRecord( 2 ), $this->studentRecord( 3 ) ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->glRow( 10, 20, '2026-10-20 10:00:00' ),
			$this->extraRow( 59, 1 ),
			$this->extraRow( 60, 2 ),
			$this->glRow( 11, 21, '2026-10-24 10:00:00' ),
		) );
		$this->attendance->method( 'matrixForGroup' )->willReturn( array( 60 => array( 1 => true ) ) );

		$result = $this->service->forGroup( 5 );

		self::assertSame( array( 10, 60, 11 ), array_column( $result['lessons'], 'group_lesson_id' ) );
		$extra = $result['lessons'][1];
		self::assertSame( '2026-10-22', $extra['date'] );
		self::assertSame( 'Доп. занятие', $extra['topic'] );
		self::assertEqualsCanonicalizing( array( 1, 2 ), $extra['extra_students'] );
		self::assertArrayNotHasKey( 'extra_students', $result['lessons'][0] );
	}

	public function test_regular_individual_lesson_without_extra_key_still_has_no_column(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'scheduled' ) );
		$this->records->method( 'findActiveByGroupId' )->willReturn( array( $this->studentRecord( 1 ) ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			GroupLessonDTO::fromArray( array( 'id' => 70, 'group_id' => 5, 'kind' => 'individual', 'student_person_id' => 1, 'scheduled_at' => '2026-10-22 15:00:00', 'visibility' => 'open', 'status' => 'scheduled', 'position' => 0 ) ),
		) );
		$this->attendance->method( 'matrixForGroup' )->willReturn( array() );

		self::assertSame( array(), $this->service->forGroup( 5 )['lessons'] );
	}

	private function glRow( int $id, int $lessonId, ?string $scheduledAt = null, bool $isPinned = false, bool $hasAttendance = false ): GroupLessonDTO {
		return new GroupLessonDTO(
			id: $id, groupId: 5, lessonId: $lessonId, position: 0, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: $scheduledAt, endsAt: null, isPinned: $isPinned, teacherUserId: null, visibility: 'open',
			openedAt: '2026-01-01 00:00:00', homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, hasAttendance: $hasAttendance,
		);
	}

	private function studentRecord( int $personId ): StudentRecordDTO {
		return StudentRecordDTO::fromArray( array(
			'id'                 => $personId,
			'student_person_id'  => $personId,
			'parent_person_id'   => 0,
			'group_id'           => 5,
			'snapshot_last_name' => 'Тест',
			'snapshot_first_name' => 'Ученик',
			'status'             => 'active',
			'enrolled_at'        => '2026-01-01 00:00:00',
			'created_at'         => '2026-01-01 00:00:00',
			'updated_at'         => '2026-01-01 00:00:00',
		) );
	}
}
