<?php

declare( strict_types=1 );

namespace Unit\Services\Group;

use Inc\DTO\Settings\AcademicPeriodDTO;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Services\Group\SessionCalendarService;
use PHPUnit\Framework\TestCase;
use Tests\Support\GroupLessonFixtures;

class SessionCalendarServiceTest extends TestCase {

	use GroupLessonFixtures;

	private GroupsRepository&\PHPUnit\Framework\MockObject\MockObject $groups;
	private GroupLessonRepository&\PHPUnit\Framework\MockObject\MockObject $groupLessons;
	private AcademicPeriodRepository&\PHPUnit\Framework\MockObject\MockObject $periods;
	private RoomRepository&\PHPUnit\Framework\MockObject\MockObject $rooms;
	private SessionCalendarService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->groups       = $this->createMock( GroupsRepository::class );
		$this->groupLessons = $this->createMock( GroupLessonRepository::class );
		$this->periods      = $this->createMock( AcademicPeriodRepository::class );
		$this->rooms        = $this->createMock( RoomRepository::class );
		$this->service       = new SessionCalendarService(
			$this->groups, $this->groupLessons, $this->periods,
			new \Inc\Services\Course\RoomAvailabilityService(
				$this->rooms,
				$this->createMock( \Inc\Repositories\WPDBRepositories\ExamSessionRepository::class ),
				new \Inc\Services\Exam\ExamTime( $this->createMock( \Inc\Contracts\ClockInterface::class ) )
			),
		);
	}

	public function test_generate_respects_period_boundaries_and_holidays(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 5, 'academic_period_id' => 'p' ) );
		$this->groups->method( 'getMeetings' )->willReturn( array(
			array( 'weekday' => 6, 'time' => '09:00', 'duration_min' => 60, 'room' => 2 ),
			array( 'weekday' => 6, 'time' => '11:00', 'duration_min' => 45, 'room' => 3 ),
		) );
		$this->periods->method( 'getById' )->willReturn( new AcademicPeriodDTO(
			id: 'p', name: 'Test', start_date: '2026-05-02', end_date: '2026-05-16',
			holidays: array( '2026-05-09' ),
		) );
		$slots = $this->service->generate( 5 );
		self::assertSame(
			array( '2026-05-02 09:00:00', '2026-05-02 11:00:00', '2026-05-16 09:00:00', '2026-05-16 11:00:00' ),
			array_column( $slots, 'scheduled_at' )
		);
		self::assertSame( array( 2, 3, 2, 3 ), array_column( $slots, 'room' ) );
	}

	/** Группа без meetings/периода — generate() возвращает 0 слотов. */
	private function stubEmptySchedule(): void {
		$this->groups->method( 'findById' )->willReturn( null );
	}

	/** Этап 2: 3 строки-претендента, 0 слотов (нет расписания) — 3 не поместились. */
	public function test_reflow_reports_unplaced_when_slots_missing(): void {
		$this->stubEmptySchedule();
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->makeRow( 1 ),
			$this->makeRow( 2 ),
			$this->makeRow( 3 ),
		) );
		$this->groupLessons->expects( self::once() )->method( 'applySlots' )->with( 5, array() );

		$result = $this->service->reflow( 5 );

		self::assertSame( 0, $result->conflicts );
		self::assertSame( 0, $result->slots );
		self::assertSame( 3, $result->consuming );
		self::assertSame( 3, $result->unplaced );
	}

	/** completeness() — то же число, но без побочных эффектов (applySlots не вызывается). */
	public function test_completeness_is_read_only(): void {
		$this->stubEmptySchedule();
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->makeRow( 1 ),
			$this->makeRow( 2 ),
		) );
		$this->groupLessons->expects( self::never() )->method( 'applySlots' );

		$result = $this->service->completeness( 5 );

		self::assertSame( array( 'slots' => 0, 'consuming' => 2, 'unplaced' => 2 ), $result );
	}

	/** Пиннутые и индивидуальные не считаются «претендентами» на слот. */
	public function test_completeness_excludes_pinned_and_individual(): void {
		$this->stubEmptySchedule();
		$pinned = $this->makeRow( 1 );
		$pinned = new \Inc\DTO\Course\GroupLessonDTO(
			id: 1, groupId: 5, lessonId: 10, position: 0, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: '2026-09-01 10:00:00', endsAt: null, isPinned: true, teacherUserId: null,
			visibility: 'hidden', openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null,
		);
		$individual = $this->makeRow( 2, 'individual' );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $pinned, $individual ) );

		$result = $this->service->completeness( 5 );

		self::assertSame( array( 'slots' => 0, 'consuming' => 0, 'unplaced' => 0 ), $result );
	}

	/** T12.4: periodMeta() отдаёт время занятия по дате ('16:00–17:30') из слотов. */
	public function test_period_meta_returns_lesson_times_per_date(): void {
		$group              = new \stdClass();
		$group->academic_period_id = 'period1';
		$this->groups->method( 'findById' )->with( 5 )->willReturn( $group );
		$this->groups->method( 'getMeetings' )->with( 5 )->willReturn( array(
			array( 'weekday' => 4, 'time' => '16:00', 'duration_min' => 90 ),
		) );
		$this->periods->method( 'getById' )->with( 'period1' )->willReturn( new AcademicPeriodDTO(
			id: 'period1', name: 'Test', start_date: '2026-07-02', end_date: '2026-07-09',
		) );

		$meta = $this->service->periodMeta( 5 );

		self::assertSame( array( '2026-07-02', '2026-07-09' ), $meta['lessonDays'] );
		self::assertSame(
			array( '2026-07-02' => '16:00–17:30', '2026-07-09' => '16:00–17:30' ),
			$meta['lessonTimes']
		);
	}

	/** Два занятия в один день (два meeting-слота на один weekday) — время берётся у первого. */
	public function test_period_meta_takes_first_slot_time_when_two_meetings_share_a_date(): void {
		$group              = new \stdClass();
		$group->academic_period_id = 'period1';
		$this->groups->method( 'findById' )->willReturn( $group );
		$this->groups->method( 'getMeetings' )->willReturn( array(
			array( 'weekday' => 4, 'time' => '09:00', 'duration_min' => 60 ),
			array( 'weekday' => 4, 'time' => '16:00', 'duration_min' => 90 ),
		) );
		$this->periods->method( 'getById' )->willReturn( new AcademicPeriodDTO(
			id: 'period1', name: 'Test', start_date: '2026-07-02', end_date: '2026-07-02',
		) );

		$meta = $this->service->periodMeta( 5 );

		self::assertSame( array( '2026-07-02' => '09:00–10:00' ), $meta['lessonTimes'] );
	}

	public function test_period_meta_returns_empty_for_missing_group(): void {
		$this->groups->method( 'findById' )->willReturn( null );

		$meta = $this->service->periodMeta( 99 );

		self::assertSame( array(), $meta['lessonDays'] );
		self::assertSame( array(), $meta['lessonTimes'] );
		self::assertNull( $meta['period'] );
	}

	/** Индивидуальная группа: слотов нет, даже если в `meetings` остались записи (после смены режима). */
	public function test_individual_group_generates_no_slots_even_with_legacy_meetings(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 5, 'academic_period_id' => 'p', 'access_mode' => 'individual' ) );
		$this->groups->expects( self::never() )->method( 'getMeetings' );

		self::assertSame( array(), $this->service->generate( 5 ) );
	}
}
