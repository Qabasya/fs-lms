<?php

declare( strict_types=1 );

namespace Unit\Services\Group;

use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Services\Course\EffectiveTeacherResolver;
use Inc\Services\Course\RoomAvailabilityService;
use Inc\Services\Group\GroupCalendarService;
use Inc\Services\Group\ProgramCompositionService;
use Inc\Services\Group\ScheduleEventPublisher;
use Inc\Services\Group\SessionCalendarService;
use PHPUnit\Framework\TestCase;
use Tests\Support\GroupLessonFixtures;

/**
 * Представление КТП: нумерация тем и продолжений в календаре группы.
 */
class GroupCalendarServiceTest extends TestCase {

	use GroupLessonFixtures;

	private GroupLessonRepository&\PHPUnit\Framework\MockObject\MockObject $groupLessons;
	private GroupsRepository&\PHPUnit\Framework\MockObject\MockObject $groups;
	private RoomRepository&\PHPUnit\Framework\MockObject\MockObject $rooms;
	private SessionCalendarService&\PHPUnit\Framework\MockObject\MockObject $calendar;
	private LessonManager&\PHPUnit\Framework\MockObject\MockObject $lessonManager;
	private GroupCalendarService $service;
	private \Inc\Managers\Course\CourseManager $courses;
	private \Inc\Services\Group\IndividualLessonService $individual;

	public function test_service_group_calendar_is_rejected_before_reading_program(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'self_paced_course_id' => 100 ) );
		$this->groupLessons->expects( self::never() )->method( 'listByGroup' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->getCalendar( 5 );
	}

	protected function setUp(): void {
		parent::setUp();
		$this->groupLessons  = $this->createMock( GroupLessonRepository::class );
		$this->groups        = $this->createMock( GroupsRepository::class );
		$this->rooms         = $this->createMock( RoomRepository::class );
		$this->calendar      = $this->createMock( SessionCalendarService::class );
		$this->lessonManager = $this->createMock( LessonManager::class );
		$this->courses = $this->createMock( \Inc\Managers\Course\CourseManager::class );
		$this->individual = $this->createMock( \Inc\Services\Group\IndividualLessonService::class );

		$program = new ProgramCompositionService(
			$this->groupLessons,
			$this->lessonManager,
			$this->groups,
			new ScheduleEventPublisher( $this->createMock( LogEventDispatcherInterface::class ) ),
			$this->createMock( \Inc\Services\Group\LessonScheduleService::class ),
			$this->createMock( \Inc\Services\Course\GroupLessonUsageGuard::class ), captureRankingAssignments: false
		);

		$this->service = new GroupCalendarService(
			$this->groups,
			$this->rooms,
			$this->createMock( RoomAvailabilityService::class ),
			$this->calendar,
			$this->createMock( EffectiveTeacherResolver::class ),
			$program,
			$this->lessonManager,
			$this->individual,
			$this->courses,
			$this->groupLessons,
		);
	}

	public function test_header_gets_only_today_with_actual_lesson_and_empty_slot(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 5 ) );
		$this->groupLessons->expects( self::never() )->method( 'listByGroup' );
		$this->groupLessons->expects( self::once() )->method( 'listByGroupAndDay' )->with( 5, '2024-01-01' )->willReturn( array(
			$this->rowScheduledOn( 11, '2024-01-01 11:00:00' ), // уже закончилось
			$this->rowScheduledOn( 12, '2024-01-01 11:30:00' ),
			\Inc\DTO\Course\GroupLessonDTO::fromArray( array(
				'id' => 13, 'group_id' => 5, 'position' => 3, 'status' => 'cancelled', 'scheduled_at' => '2024-01-01 14:00:00',
			) ),
		) );
		$this->calendar->method( 'generate' )->with( 5, '2024-01-01' )->willReturn( array(
			array( 'scheduled_at' => '2024-01-01 11:30:00', 'ends_at' => '2024-01-01 13:00:00' ),
			array( 'scheduled_at' => '2024-01-01 14:00:00', 'ends_at' => '2024-01-01 15:00:00' ),
			array( 'scheduled_at' => '2024-01-01 16:00:00', 'ends_at' => '2024-01-01 17:30:00' ),
			array( 'scheduled_at' => '2024-01-08 16:00:00', 'ends_at' => '2024-01-08 17:30:00' ),
		) );

		$live = $this->service->liveForToday( 5 );
		self::assertSame( array( 12, 0 ), array_column( $live['lessons'], 'group_lesson_id' ) );
		self::assertStringContainsString( 'gl=12', $live['lessons'][0]['player_url'] );
		self::assertSame( 1800, $live['lessons'][0]['end'] - $live['now'] );
		self::assertSame( '', $live['lessons'][1]['player_url'] );
		self::assertSame( '2024-01-01 16:00:00', $live['lessons'][1]['scheduled_at'] );
	}

	public function test_full_calendar_returns_the_same_live_lesson_without_reloading_attendance(): void {
		$this->stubCalendarDeps();
		$this->groupLessons->expects( self::never() )->method( 'listByGroupAndDay' );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->rowScheduledOn( 14, '2024-01-01 12:00:00' ),
			$this->rowScheduledOn( 15, '2024-01-02 12:00:00' ),
		) );
		$data = $this->service->getCalendar( 5 );
		self::assertSame( array( 14 ), array_column( $data['live']['lessons'], 'group_lesson_id' ) );
		self::assertSame( $data['themes'][0]['player_url'], $data['live']['lessons'][0]['player_url'] );
	}

	public function test_assignment_calendar_does_not_expose_student_names_or_delivery_links(): void {
		$this->stubCalendarDeps();
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->makeRow() ) );
		$this->individual->method( 'getExtraLessons' )->with( 5 )->willReturn( array( array(
			'extra_key' => 'abc', 'topic' => 'Дополнительная тема',
			'students' => array( array( 'person_id' => 17, 'name' => 'Ученик' ) ),
			'broadcast_url' => 'https://example.test/broadcast', 'player_url' => 'https://example.test/player',
		) ) );

		$data = $this->service->getCalendar( 5, false );
		self::assertFalse( $data['can_teach'] );
		self::assertSame( array(), $data['live'] );
		self::assertSame( '', $data['themes'][0]['player_url'] );
		self::assertNull( $data['themes'][0]['recording_url'] );
		self::assertSame( 1, $data['extras'][0]['student_count'] );
		foreach ( array( 'students', 'broadcast_url', 'player_url' ) as $key ) {
			self::assertArrayNotHasKey( $key, $data['extras'][0] );
		}
		$teacher = $this->service->getCalendar( 5, true );
		self::assertTrue( $teacher['can_teach'] );
		self::assertSame( 17, $teacher['extras'][0]['students'][0]['person_id'] );
	}

	public function test_get_calendar_gives_continuation_pair_shared_number_and_parts(): void {
		$this->stubCalendarDeps();
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->makeRow( 10, 'group', null, null ),  // origin
			$this->makeRow( 11, 'group', null, 10 ),    // continuation of 10
			$this->makeRow( 12, 'group', null, null ),  // standalone theme
		) );

		$themes = $this->service->getCalendar( 5 )['themes'];

		self::assertSame( 1, $themes[0]['n'] );
		self::assertSame( 1, $themes[0]['part'] );
		self::assertSame( 2, $themes[0]['total_parts'] );

		self::assertSame( 1, $themes[1]['n'] ); // тот же номер — общая тема
		self::assertSame( 2, $themes[1]['part'] );
		self::assertSame( 2, $themes[1]['total_parts'] );

		self::assertSame( 2, $themes[2]['n'] ); // следующая отдельная тема
		self::assertSame( 1, $themes[2]['part'] );
		self::assertSame( 1, $themes[2]['total_parts'] );
	}

	/** Продолжение с удалённым (отсутствующим) оригиналом деградирует до самостоятельной темы. */
	public function test_get_calendar_orphan_continuation_degrades_to_standalone(): void {
		$this->stubCalendarDeps();
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->makeRow( 20, 'group', null, 999 ), // continuedFromId=999 — такой строки нет
		) );

		$themes = $this->service->getCalendar( 5 )['themes'];

		self::assertSame( 1, $themes[0]['n'] );
		self::assertSame( 1, $themes[0]['part'] );
		self::assertSame( 1, $themes[0]['total_parts'] );
	}

	/** Этап 4: тема с датой на дне вне lessonDays помечается off_schedule. */
	public function test_get_calendar_marks_off_schedule_theme(): void {
		$this->stubCalendarDeps( lessonDays: array( '2026-09-01' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->rowScheduledOn( 10, '2026-09-01 10:00:00' ), // плановый день
			$this->rowScheduledOn( 11, '2026-09-05 10:00:00' ), // вне расписания
		) );

		$themes = $this->service->getCalendar( 5 )['themes'];

		self::assertFalse( $themes[0]['off_schedule'] );
		self::assertTrue( $themes[1]['off_schedule'] );
	}

	/** Тема без даты — не «вне расписания», просто ещё не размещена. */
	public function test_get_calendar_unscheduled_theme_is_not_off_schedule(): void {
		$this->stubCalendarDeps();
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->makeRow( 10 ) ) );

		$themes = $this->service->getCalendar( 5 )['themes'];

		self::assertFalse( $themes[0]['off_schedule'] );
	}

	public function test_legacy_meeting_with_attendance_on_one_topic_protects_both_cards(): void {
		$this->stubCalendarDeps();
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->rowScheduledOn( 10, '2099-09-01 10:00:00' ),
			$this->rowScheduledOn( 11, '2099-09-01 10:00:00', true ),
			$this->rowScheduledOn( 12, '2099-09-01 12:00:00' ),
		) );
		$themes = $this->service->getCalendar( 5 )['themes'];
		self::assertSame( array( false, false, true ), array_column( $themes, 'can_move' ) );
		self::assertSame( array( false, false, true ), array_column( $themes, 'can_replace' ) );
	}

	public function test_legacy_future_meeting_allows_removing_extra_topic_but_not_replacement(): void {
		$this->stubCalendarDeps();
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->rowScheduledOn( 10, '2099-09-01 10:00:00' ),
			$this->rowScheduledOn( 11, '2099-09-01 10:00:00' ),
		) );
		$themes = $this->service->getCalendar( 5 )['themes'];
		self::assertSame( array( true, true ), array_column( $themes, 'can_move' ) );
		self::assertSame( array( false, false ), array_column( $themes, 'can_replace' ) );
	}

	private function rowScheduledOn( int $id, string $scheduledAt, bool $hasAttendance = false ): \Inc\DTO\Course\GroupLessonDTO {
		return new \Inc\DTO\Course\GroupLessonDTO(
			id: $id, groupId: 5, lessonId: 10, position: $id, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: $scheduledAt, endsAt: null, isPinned: true, teacherUserId: null,
			visibility: 'hidden', openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, hasAttendance: $hasAttendance,
		);
	}

	/**
	 * @param string[]                                      $lessonDays
	 */
	private function stubCalendarDeps(
		array $lessonDays = array()
	): void {
		$this->groups->method( 'findById' )->willReturn( new \stdClass() );
		$this->calendar->method( 'periodMeta' )->willReturn( array(
			'period' => null, 'holidays' => array(), 'lessonDays' => $lessonDays, 'lessonTimes' => array(),
		) );
		$this->lessonManager->method( 'get' )->willReturn( null );
		$this->rooms->method( 'findAll' )->willReturn( array() );
	}
}
