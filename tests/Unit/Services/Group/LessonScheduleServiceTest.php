<?php

declare( strict_types=1 );

namespace Unit\Services\Group;

use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Enums\Log\LogEvent;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Group\ScheduleEventPublisher;
use Inc\Services\Group\LessonScheduleService;
use Inc\Services\Group\SessionCalendarService;
use PHPUnit\Framework\TestCase;
use Tests\Support\GroupLessonFixtures;

/**
 * Даты КТП: постановка на дату, закрепление и раскладка.
 */
class LessonScheduleServiceTest extends TestCase {

	use GroupLessonFixtures;

	private GroupLessonRepository&\PHPUnit\Framework\MockObject\MockObject $groupLessons;
	private GroupsRepository&\PHPUnit\Framework\MockObject\MockObject $groups;
	private SessionCalendarService&\PHPUnit\Framework\MockObject\MockObject $calendar;
	private LogEventDispatcherInterface&\PHPUnit\Framework\MockObject\MockObject $dispatcher;
	private LessonScheduleService $service;

	public function test_service_group_cannot_schedule_program(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'self_paced_course_id' => 100 ) );
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->pinToDate( 42, '2026-09-01 10:00:00', 1 );
	}

	protected function setUp(): void {
		parent::setUp();
		$this->groupLessons     = $this->createMock( GroupLessonRepository::class );
		$this->groups           = $this->createMock( GroupsRepository::class );
		$this->calendar         = $this->createMock( SessionCalendarService::class );
		$this->dispatcher       = $this->createMock( LogEventDispatcherInterface::class );
		// Широкий период по умолчанию — большинство тестов проверяют не границы периода,
		// а логику вытеснения/ends_at; тест assertWithinPeriod() переопределяет явно.
		$this->calendar->method( 'periodMeta' )->willReturn( array(
			'period'      => array( 'start_date' => '2026-01-01', 'end_date' => '2026-12-31' ),
			'holidays'    => array(),
			'lessonDays'  => array(),
			'lessonTimes' => array(),
		) );

		$this->service = new LessonScheduleService(
			$this->groupLessons,
			$this->groups,
			$this->calendar,
			new ScheduleEventPublisher( $this->dispatcher ),
			captureRankingAssignments: false
		);
	}

	public function test_schedule_updates_row_and_dispatches_event(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );

		$this->groupLessons->expects( self::once() )
			->method( 'updateSchedule' )
			->with( 42, '2024-06-01 10:00:00', 7 );
		$this->dispatcher->expects( self::once() )
			->method( 'dispatch' )
			->with( LogEvent::ScheduleChanged, self::anything() );

		$this->service->schedule( 42, '2024-06-01 10:00:00', 7, 99 );
	}

	public function test_schedule_saves_first_opening_before_changing_date(): void {
		$row = $this->makeRow();
		$this->groupLessons->method( 'find' )->willReturn( $row );
		$events = array();
		$this->groupLessons->method( 'updateSchedule' )->willReturnCallback( static function () use ( &$events ): bool { $events[] = 'schedule'; return true; } );
		$snapshots = $this->createStub( \Inc\Services\Course\RankingAssignmentSnapshotService::class );
		$snapshots->method( 'synchronized' )->willReturnCallback( static function ( callable $operation ): void { $operation(); } );
		$history = $this->createMock( \Inc\Services\Course\RankingScheduleHistoryService::class );
		$history->expects( self::once() )->method( 'captureBeforeMutation' )->with( $row )->willReturnCallback( static function () use ( &$events ): void { $events[] = 'capture'; } );
		$service = new LessonScheduleService( $this->groupLessons, $this->groups, $this->calendar, new ScheduleEventPublisher( $this->dispatcher ), $snapshots, $history, true );
		$service->schedule( 42, '2026-12-01 10:00:00', 7, 99 );
		self::assertSame( array( 'capture', 'schedule' ), $events );
	}

	public function test_direct_schedule_cannot_combine_two_group_topics(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5 ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->rowWithDate( 2, '2026-09-03 10:00:00' ) ) );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->schedule( 5, '2026-09-03 10:00:00', null, 1 );
	}

	public function test_schedule_throws_when_row_not_found(): void {
		$this->groupLessons->method( 'find' )->willReturn( null );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->schedule( 99, null, null, 1 );
	}

	public function test_pin_marks_row_and_dispatches_event(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );

		$this->groupLessons->expects( self::once() )->method( 'setPinned' )->with( 42, true );
		$this->dispatcher->expects( self::once() )
			->method( 'dispatch' )
			->with( LogEvent::ScheduleChanged, self::anything() );

		$this->service->pin( 42, true, 99 );
	}

	public function test_schedule_is_not_changed_when_history_capture_fails(): void {
		$row = $this->makeRow();
		$this->groupLessons->method( 'find' )->willReturn( $row );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->dispatcher->expects( self::never() )->method( 'dispatch' );
		$snapshots = $this->createStub( \Inc\Services\Course\RankingAssignmentSnapshotService::class );
		$snapshots->method( 'synchronized' )->willReturnCallback( static function ( callable $operation ): void { $operation(); } );
		$history = $this->createStub( \Inc\Services\Course\RankingScheduleHistoryService::class );
		$history->method( 'captureBeforeMutation' )->willThrowException( new \RuntimeException( 'capture failed' ) );
		$service = new LessonScheduleService( $this->groupLessons, $this->groups, $this->calendar, new ScheduleEventPublisher( $this->dispatcher ), $snapshots, $history, true );
		$this->expectException( \RuntimeException::class );
		$service->schedule( 42, '2026-12-01 10:00:00', 7, 99 );
	}

	/** Кабинет при постановке темы не проверяется: автор сам решает, куда ставить тему. */
	public function test_pin_to_date_ignores_room_busy(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group', 7 ) );
		$this->groups->method( 'findById' )->willReturn( new \stdClass() );
		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' );

		$this->service->pinToDate( 42, '2026-05-20 15:00:00', 1 );
	}

	public function test_pin_rejects_a_topic_assigned_in_another_tab(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->rowWithDate( 42, '2026-09-03 10:00:00' ) );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );
		$this->expectExceptionMessage( 'Расписание изменилось.' );
		$this->service->pinToDate( 42, '2026-09-04 10:00:00', 1, expectedDate: '' );
	}

	public function test_pin_rejects_a_topic_replaced_in_another_tab(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->rowWithDate( 42, '2026-09-03 10:00:00' ) );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->expectExceptionMessage( 'Расписание изменилось.' );
		$this->service->pinToDate( 42, '2026-09-04 10:00:00', 1, expectedDate: '2026-09-03 10:00:00', expectedLessonId: 99 );
	}

	public function test_pin_rejects_replacement_if_target_topic_changed_in_another_tab(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5 ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->rowWithDate( 2, '2099-09-03 10:00:00' ) ) );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );
		$this->expectExceptionMessage( 'Расписание изменилось.' );
		$this->service->pinToDate( 5, '2099-09-03 10:00:00', 1, replaceId: 2, expectedDate: '', expectedReplaceLessonId: 99 );
	}

	public function test_return_to_pool_rejects_a_moved_topic(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->rowWithDate( 42, '2099-09-04 10:00:00' ) );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );
		$this->expectExceptionMessage( 'Расписание изменилось.' );
		$this->service->returnToPool( 42, 1, expectedDate: '2099-09-03 10:00:00', expectedLessonId: 10 );
	}

	/* ── Этап 3: строгая замена, вытесняющая занятую дату ────────────────── */

	/** Строка с датой, статусом и (опц.) continuedFromId — для сценариев вытеснения. */
	private function rowWithDate( int $id, string $scheduledAt, string $status = 'scheduled', ?int $continuedFromId = null, ?int $lessonId = null ): \Inc\DTO\Course\GroupLessonDTO {
		return new \Inc\DTO\Course\GroupLessonDTO(
			id: $id, groupId: 5, lessonId: $lessonId ?? ( 100 + ( $continuedFromId ?? $id ) ), position: 0, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: $scheduledAt, endsAt: null, isPinned: false, teacherUserId: null,
			visibility: 'hidden', openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, status: $status, continuedFromId: $continuedFromId,
		);
	}

	public function test_pin_rejects_duplicate_of_already_assigned_topic(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5 ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->rowWithDate( 2, '2099-09-03 10:00:00', lessonId: 10 ) ) );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->expectExceptionMessage( 'Эта тема уже назначена группе.' );
		$this->service->pinToDate( 5, '2099-09-10 10:00:00', 1, expectedDate: '', expectedLessonId: 10 );
	}

	public function test_return_to_pool_keeps_origin_of_held_continuation(): void {
		$origin = $this->rowWithDate( 1, '2026-09-03 10:00:00' );
		$continuation = $this->rowWithDate( 2, '2026-09-10 10:00:00', 'held', 1 );
		$this->groupLessons->method( 'find' )->willReturn( $origin );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $origin, $continuation ) );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );
		$this->expectExceptionMessage( 'У темы есть открытое или проведённое продолжение.' );
		$this->service->returnToPool( 1, 99 );
	}

	public function test_pin_replaces_only_the_confirmed_lesson_and_preserves_other_times(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5 ) );
		$this->groupLessons->method( 'listByGroup' )->with( 5 )->willReturn( array(
			$this->rowWithDate( 1, '2026-09-03 09:00:00', 'held' ),
			$this->rowWithDate( 2, '2026-09-03 10:00:00' ),
			$this->rowWithDate( 3, '2026-09-03 11:00:00' ),
		) );
		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' )->with( 5, '2026-09-03 10:00:00', null, '2026-09-03 11:00:00' );
		$this->groupLessons->expects( self::once() )->method( 'clearSchedule' )->with( 2 );

		$this->service->pinToDate( 5, '2026-09-03 10:00:00', 1, replaceId: 2 );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'conflictingTimes' )]
	public function test_pin_refuses_conflicts_without_changing_the_schedule( string $start, int $replaceId, bool $oldPair ): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5 ) );
		$rows = array( $this->rowWithDate( 2, '2026-09-03 10:00:00' ) );
		if ( $oldPair ) {
			$rows[] = $this->rowWithDate( 3, '2026-09-03 10:00:00' );
		}
		$this->groupLessons->method( 'listByGroup' )->willReturn( $rows );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->pinToDate( 5, '2026-09-03 ' . $start, 1, replaceId: $replaceId );
	}

	public static function conflictingTimes(): array {
		return array(
			'no confirmation' => array( '10:00:00', 0, false ),
			'partial overlap' => array( '10:30:00', 2, false ),
			'changed topic'   => array( '10:00:00', 4, false ),
			'moved topic'     => array( '12:00:00', 2, false ),
			'old pair'        => array( '10:00:00', 2, true ),
		);
	}

	/** Дата свободна — никого вытеснять не нужно, clearSchedule() не зовётся. */
	public function test_pin_to_date_does_not_evict_when_day_is_free(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );
		$this->groups->method( 'findById' )->willReturn( new \stdClass() );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );

		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );

		$this->service->pinToDate( 42, '2026-05-20 15:00:00', 1 );
	}

	/** Проведённое занятие (held) на дате — drop отклоняется, ничего не меняется. */
	public function test_pin_to_date_rejects_when_held_lesson_occupies_the_day(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5, 'group' ) );
		$this->groups->method( 'findById' )->willReturn( new \stdClass() );

		$held = $this->rowWithDate( 2, '2026-09-03 10:00:00', 'held' );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $held ) );

		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->pinToDate( 5, '2026-09-03 10:00:00', 1, replaceId: 2 );
	}

	/** Индивидуальные занятия на этой дате — не вытесняются, отдельный трек. */
	public function test_pin_to_date_ignores_individual_lessons_on_the_same_day(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5, 'group' ) );
		$this->groups->method( 'findById' )->willReturn( new \stdClass() );

		$individual = $this->makeRow( 2, 'individual' );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $individual ) );

		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );

		$this->service->pinToDate( 5, '2026-09-03 10:00:00', 1 );
	}

	public function test_pin_does_not_silently_clear_a_legacy_continuation(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5 ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->rowWithDate( 2, '2026-09-03 10:00:00' ),
			$this->rowWithDate( 3, '2026-09-10 10:00:00', 'scheduled', 2 ),
		) );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->pinToDate( 5, '2026-09-03 10:00:00', 1, replaceId: 2 );
	}

	/** ends_at после pinToDate() — из слота периода, а не NULL (побочный баг разбора). */
	public function test_pin_to_date_resolves_ends_at_from_generated_slot(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );
		$this->groups->method( 'findById' )->willReturn( new \stdClass() );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );
		$this->calendar->method( 'generate' )->with( 5 )->willReturn( array(
			array( 'scheduled_at' => '2026-05-20 15:00:00', 'ends_at' => '2026-05-20 16:30:00', 'room' => 0 ),
		) );

		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' )
			->with( 42, '2026-05-20 15:00:00', null, '2026-05-20 16:30:00' );

		$this->service->pinToDate( 42, '2026-05-20 15:00:00', 1 );
	}

	/* ── Этап 4: урок вне расписания ──────────────────────────────────────── */

	/** Явный ends_at (модалка урока вне расписания) — приоритет над авто-расчётом. */
	public function test_pin_to_date_uses_explicit_ends_at_when_given(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );
		$this->groups->method( 'findById' )->willReturn( new \stdClass() );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );
		$this->calendar->expects( self::never() )->method( 'generate' ); // авто-расчёт не нужен

		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' )
			->with( 42, '2026-05-20 11:00:00', null, '2026-05-20 13:00:00' );

		$this->service->pinToDate( 42, '2026-05-20 11:00:00', 1, '2026-05-20 13:00:00' );
	}

	/** Дата за пределами периода — отклоняется, ничего не пишется. */
	public function test_pin_to_date_warns_date_outside_period(): void {
		$this->calendar = $this->createMock( SessionCalendarService::class );
		$this->calendar->method( 'periodMeta' )->willReturn( array(
			'period' => array( 'start_date' => '2026-09-01', 'end_date' => '2026-12-31' ),
			'holidays' => array(), 'lessonDays' => array(), 'lessonTimes' => array(),
		) );
		$service = new LessonScheduleService(
			$this->groupLessons, $this->groups, $this->calendar,
			new ScheduleEventPublisher( $this->dispatcher ),
			captureRankingAssignments: false
		);
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );
		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' );

		$warnings = $service->pinToDate( 42, '2026-08-15 11:00:00', 1 );
		self::assertNotEmpty( $warnings );
	}

	/** День — выходной периода — предупреждение, тема ставится. */
	public function test_pin_to_date_warns_holiday(): void {
		$this->calendar = $this->createMock( SessionCalendarService::class );
		$this->calendar->method( 'periodMeta' )->willReturn( array(
			'period' => array( 'start_date' => '2026-01-01', 'end_date' => '2026-12-31' ),
			'holidays' => array( '2026-11-04' ), 'lessonDays' => array(), 'lessonTimes' => array(),
		) );
		$service = new LessonScheduleService(
			$this->groupLessons, $this->groups, $this->calendar,
			new ScheduleEventPublisher( $this->dispatcher ),
			captureRankingAssignments: false
		);
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );
		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' );

		$warnings = $service->pinToDate( 42, '2026-11-04 11:00:00', 1, '2026-11-04 12:00:00' );
		self::assertNotEmpty( $warnings );
	}

	/** Без периода у группы — предупреждение, тема ставится. */
	public function test_pin_to_date_warns_when_group_has_no_period(): void {
		$this->calendar = $this->createMock( SessionCalendarService::class );
		$this->calendar->method( 'periodMeta' )->willReturn( array(
			'period' => null, 'holidays' => array(), 'lessonDays' => array(), 'lessonTimes' => array(),
		) );
		$service = new LessonScheduleService(
			$this->groupLessons, $this->groups, $this->calendar,
			new ScheduleEventPublisher( $this->dispatcher ),
			captureRankingAssignments: false
		);
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );

		$warnings = $service->pinToDate( 42, '2026-05-20 11:00:00', 1 );
		self::assertNotEmpty( $warnings );
	}

	/** Время закрепления пересекается с индивидуальным занятием того же дня — предупреждение, тема ставится. */
	public function test_pin_to_date_warns_overlap_with_individual_lesson_same_day(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5, 'group' ) );
		$this->groups->method( 'findById' )->willReturn( new \stdClass() );

		$individual = new \Inc\DTO\Course\GroupLessonDTO(
			id: 9, groupId: 5, lessonId: 10, position: 0, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: '2026-09-03 11:30:00', endsAt: '2026-09-03 12:30:00', isPinned: true, teacherUserId: null,
			visibility: 'hidden', openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, kind: \Inc\Enums\Course\LessonKind::Individual,
		);
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $individual ) );
		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' );

		// 11:00–12:00 пересекается с 11:30–12:30.
		$warnings = $this->service->pinToDate( 5, '2026-09-03 11:00:00', 1, '2026-09-03 12:00:00' );
		self::assertNotEmpty( $warnings );
	}

	/** Не пересекается — окна впритык (12:00 == конец индивидуального) проходят без ошибки. */
	public function test_pin_to_date_allows_adjacent_individual_lesson_same_day(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5, 'group' ) );
		$this->groups->method( 'findById' )->willReturn( new \stdClass() );

		$individual = new \Inc\DTO\Course\GroupLessonDTO(
			id: 9, groupId: 5, lessonId: 10, position: 0, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: '2026-09-03 12:00:00', endsAt: '2026-09-03 13:00:00', isPinned: true, teacherUserId: null,
			visibility: 'hidden', openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, kind: \Inc\Enums\Course\LessonKind::Individual,
		);
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $individual ) );
		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' );

		$this->service->pinToDate( 5, '2026-09-03 11:00:00', 1, '2026-09-03 12:00:00' );
	}

	/** День без слота (Этап 4): ends_at считается по длительности встречи того же дня недели. */
	public function test_pin_to_date_resolves_ends_at_from_meeting_duration_when_no_slot(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );
		$this->groups->method( 'findById' )->willReturn( new \stdClass() );
		$this->groups->method( 'getMeetings' )->willReturn( array(
			array( 'weekday' => 3, 'time' => '16:00', 'duration_min' => 90 ), // среда
		) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );
		$this->calendar->method( 'generate' )->willReturn( array() );

		// 2026-05-20 — среда (N=3), совпадает с meeting выше → 90 минут.
		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' )
			->with( 42, '2026-05-20 11:00:00', null, '2026-05-20 12:30:00' );

		$this->service->pinToDate( 42, '2026-05-20 11:00:00', 1 );
	}

	/* ── Возврат темы в пул (drag из календаря в банк) + сдвиг хвоста ────── */

	/** Размещённая строка с полным окном занятия (дата/конец/кабинет). */
	private function placedRow(
		int $id,
		string $scheduledAt,
		string $status = 'scheduled',
		bool $isPinned = false,
		?int $roomId = null,
		?int $continuedFromId = null,
		string $kind = 'group',
		int $position = 0
	): \Inc\DTO\Course\GroupLessonDTO {
		return new \Inc\DTO\Course\GroupLessonDTO(
			id: $id, groupId: 5, lessonId: 10, position: $position, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: $scheduledAt, endsAt: substr( $scheduledAt, 0, 11 ) . '11:30:00', isPinned: $isPinned,
			teacherUserId: null, visibility: 'hidden', openedAt: null, homeworkDueAt: null, allowLate: true,
			recordingUrl: null, createdByUserId: null, updatedByUserId: null,
			kind: \Inc\Enums\Course\LessonKind::fromValueOrDefault( $kind ), status: $status,
			roomId: $roomId, continuedFromId: $continuedFromId,
		);
	}

	/** Снятая тема уходит в пул, следующие сохраняют даты. */
	public function test_return_to_pool_preserves_other_dates(): void {
		$dragged = $this->placedRow( 1, '2026-09-03 10:00:00', roomId: 7 );
		$second  = $this->placedRow( 2, '2026-09-10 10:00:00', roomId: 8 );
		$third   = $this->placedRow( 3, '2026-09-17 10:00:00', roomId: 9 );

		$this->groupLessons->method( 'find' )->willReturn( $dragged );
		$this->groupLessons->method( 'listByGroup' )->with( 5 )->willReturn( array( $dragged, $second, $third ) );

		$this->groupLessons->expects( self::once() )->method( 'clearSchedule' )->with( 1 );

		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );

		$this->service->returnToPool( 1, 99 );
	}

	/** Закреплённая вручную тема — якорь: хвост за ней не едет. */
	public function test_return_to_pool_preserves_pinned_lesson(): void {
		$dragged = $this->placedRow( 1, '2026-09-03 10:00:00' );
		$pinned  = $this->placedRow( 2, '2026-09-10 10:00:00', isPinned: true );
		$third   = $this->placedRow( 3, '2026-09-17 10:00:00' );

		$this->groupLessons->method( 'find' )->willReturn( $dragged );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $dragged, $pinned, $third ) );

		$this->groupLessons->expects( self::once() )->method( 'clearSchedule' )->with( 1 );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );

		$this->service->returnToPool( 1, 99 );
	}

	/** Проведённое занятие — тоже якорь: сдвиг останавливается на нём. */
	public function test_return_to_pool_preserves_held_lesson(): void {
		$dragged = $this->placedRow( 1, '2026-09-03 10:00:00' );
		$held    = $this->placedRow( 2, '2026-09-10 10:00:00', 'held' );

		$this->groupLessons->method( 'find' )->willReturn( $dragged );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $dragged, $held ) );

		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );

		$this->service->returnToPool( 1, 99 );
	}

	/** Индивидуальные занятия к последовательности курса не относятся — не двигаются. */
	public function test_return_to_pool_ignores_individual_lessons(): void {
		$dragged    = $this->placedRow( 1, '2026-09-03 10:00:00' );
		$individual = $this->placedRow( 2, '2026-09-04 10:00:00', kind: 'individual' );

		$this->groupLessons->method( 'find' )->willReturn( $dragged );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $dragged, $individual ) );

		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );

		$this->service->returnToPool( 1, 99 );
	}

	/** T12.6: продолжение уходит в пул вместе с оригиналом, другие даты не меняются. */
	public function test_return_to_pool_frees_continuation_window_too(): void {
		$origin       = $this->placedRow( 1, '2026-09-03 10:00:00' );
		$between      = $this->placedRow( 2, '2026-09-10 10:00:00' );
		$continuation = $this->placedRow( 3, '2026-09-17 10:00:00', continuedFromId: 1 );
		$tail         = $this->placedRow( 4, '2026-09-24 10:00:00' );

		$this->groupLessons->method( 'find' )->willReturn( $origin );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $origin, $between, $continuation, $tail ) );

		$cleared = array();
		$this->groupLessons->method( 'clearSchedule' )->willReturnCallback(
			function ( int $id ) use ( &$cleared ) {
				$cleared[] = $id;
				return true;
			}
		);

		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );

		$this->service->returnToPool( 1, 99 );
		self::assertSame( array( 1, 3 ), $cleared );
	}

	/** Проведённое занятие в пул не возвращается — это факт, а не план. */
	public function test_return_to_pool_preserves_legacy_pair_with_attendance_on_other_topic(): void {
		$first = $this->rowWithDate( 1, '2026-09-03 10:00:00' );
		$other = $this->attendedRow( 2, '2026-09-03 10:00:00', 1 );
		$this->groupLessons->method( 'find' )->willReturn( $first );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $first, $other ) );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->returnToPool( 1, 1 );
	}

	public function test_return_to_pool_rejects_held_row(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->placedRow( 1, '2026-09-03 10:00:00', 'held' ) );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->returnToPool( 1, 99 );
	}

	/** Тема и так в пуле — no-op, событие не дёргаем. */
	public function test_return_to_pool_is_noop_for_row_without_date(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 1, 'group' ) );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );
		$this->dispatcher->expects( self::never() )->method( 'dispatch' );

		$this->service->returnToPool( 1, 99 );
	}

	private function attendedRow( int $id, string $scheduledAt, int $position ): \Inc\DTO\Course\GroupLessonDTO {
		return new \Inc\DTO\Course\GroupLessonDTO(
			id: $id, groupId: 5, lessonId: 10, position: $position, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: $scheduledAt, endsAt: null, isPinned: false, teacherUserId: null, visibility: 'hidden',
			openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, hasAttendance: true,
		);
	}

	/** Занятие с отмеченной посещаемостью — факт журнала: в пул не возвращается. */
	public function test_return_to_pool_rejects_lesson_with_attendance(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->attendedRow( 1, '2026-09-10 10:00:00', 0 ) );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->returnToPool( 1, 99 );
	}

	// ===== Индивидуальная группа (access_mode = 'individual') =====

	private function individualGroup(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 5, 'access_mode' => 'individual' ) );
	}

	/** Любой день: выходной и дата вне периода не мешают. */
	public function test_individual_group_pins_to_holiday_outside_period(): void {
		$this->calendar = $this->createMock( SessionCalendarService::class );
		$this->calendar->method( 'periodMeta' )->willReturn( array(
			'period' => array( 'start_date' => '2026-09-01', 'end_date' => '2026-12-31' ),
			'holidays' => array( '2026-11-04' ), 'lessonDays' => array(), 'lessonTimes' => array(),
		) );
		$service = new LessonScheduleService(
			$this->groupLessons, $this->groups, $this->calendar,
			new ScheduleEventPublisher( $this->dispatcher ),
			captureRankingAssignments: false
		);
		$this->individualGroup();
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );

		$this->groupLessons->expects( self::exactly( 2 ) )->method( 'updateSchedule' );

		$service->pinToDate( 42, '2026-11-04 11:00:00', 1, '2026-11-04 12:00:00' ); // выходной
		$service->pinToDate( 42, '2027-03-02 16:00:00', 1, '2027-03-02 17:00:00' ); // за границей периода
	}

	/** Время — явное: дата без времени отклоняется, угадывать слот нечего. */
	public function test_individual_group_requires_time(): void {
		$this->individualGroup();
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->pinToDate( 42, '2026-11-04', 1 );
	}

	/** Два занятия в один день уживаются: прежнее не вытесняется в пул. */
	public function test_individual_group_keeps_existing_lesson_on_the_day(): void {
		$this->individualGroup();
		$moved    = $this->makeRow( 42, 'group' );
		$existing = $this->placedRow( 7, '2026-09-10 10:00:00' );
		$this->groupLessons->method( 'find' )->willReturn( $moved );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $existing ) );

		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );
		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' );

		$this->service->pinToDate( 42, '2026-09-10 16:00:00', 1, '2026-09-10 17:00:00' );
	}

	/** Перенос уже проведённого занятия (ученик просит сдвинуть) разрешён: строка и её журнал остаются. */
	public function test_individual_group_moves_held_lesson(): void {
		$this->individualGroup();
		$held = $this->attendedRow( 42, '2026-09-10 10:00:00', 0 );
		$this->groupLessons->method( 'find' )->willReturn( $held );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );

		$this->groupLessons->expects( self::once() )->method( 'updateSchedule' )
			->with( 42, '2026-09-12 12:00:00', null, '2026-09-12 13:00:00' );

		$this->service->pinToDate( 42, '2026-09-12 12:00:00', 1, '2026-09-12 13:00:00' );
	}

	public function test_individual_group_return_to_pool_does_not_shift_tail(): void {
		$this->individualGroup();
		$first  = $this->placedRow( 1, '2026-09-03 10:00:00' );
		$second = $this->placedRow( 2, '2026-09-10 10:00:00' );
		$this->groupLessons->method( 'find' )->willReturn( $first );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $first, $second ) );

		$this->groupLessons->expects( self::once() )->method( 'clearSchedule' )->with( 1 );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );

		$this->service->returnToPool( 1, 99 );
	}

	/** Новый урок курса не раздвигает даты индивидуальных занятий. */
}
