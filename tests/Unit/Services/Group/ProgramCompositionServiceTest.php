<?php

declare( strict_types=1 );

namespace Unit\Services\Group;

use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Enums\Log\LogEvent;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\GroupLessonUsageGuard;
use Inc\Services\Group\ProgramCompositionService;
use Inc\Services\Group\ScheduleEventPublisher;
use Inc\Services\Group\LessonScheduleService;
use PHPUnit\Framework\TestCase;
use Tests\Support\GroupLessonFixtures;

/**
 * Состав программы группы: темы, порядок, продолжения и события.
 */
class ProgramCompositionServiceTest extends TestCase {

	use GroupLessonFixtures;

	private GroupLessonRepository&\PHPUnit\Framework\MockObject\MockObject $groupLessons;
	private LessonManager&\PHPUnit\Framework\MockObject\MockObject $lessonManager;
	private GroupsRepository&\PHPUnit\Framework\MockObject\MockObject $groups;
	private LogEventDispatcherInterface&\PHPUnit\Framework\MockObject\MockObject $dispatcher;
	private LessonScheduleService&\PHPUnit\Framework\MockObject\MockObject $schedule;
	private GroupLessonUsageGuard&\PHPUnit\Framework\MockObject\MockObject $usage;
	private ProgramCompositionService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->groupLessons  = $this->createMock( GroupLessonRepository::class );
		$this->lessonManager = $this->createMock( LessonManager::class );
		$this->groups        = $this->createMock( GroupsRepository::class );
		$this->dispatcher    = $this->createMock( LogEventDispatcherInterface::class );
		$this->schedule      = $this->createMock( LessonScheduleService::class );
		$this->usage         = $this->createMock( GroupLessonUsageGuard::class );

		$this->service = new ProgramCompositionService(
			$this->groupLessons,
			$this->lessonManager,
			$this->groups,
			new ScheduleEventPublisher( $this->dispatcher ),
			$this->schedule,
			$this->usage, captureRankingAssignments: false
		);
	}

	public function test_get_program_excludes_individual_lessons(): void {
		$group      = $this->makeRow( 42, 'group' );
		$individual = $this->makeRow( 43, 'individual' );
		$this->groupLessons->method( 'listByGroup' )->with( 5 )->willReturn( array( $group, $individual ) );
		$this->lessonManager->method( 'get' )->willReturn( $this->makeLesson( 'inf' ) );

		$program = $this->service->getProgram( 5 );

		self::assertCount( 1, $program );
		self::assertSame( 42, $program[0]['row']->id );
	}

	public function test_get_program_returns_rows_with_topics(): void {
		$row = $this->makeRow();
		$this->groupLessons->method( 'listByGroup' )->with( 5 )->willReturn( array( $row ) );
		$this->lessonManager->method( 'get' )->willReturn( $this->makeLesson( 'inf' ) );

		$program = $this->service->getProgram( 5 );

		self::assertCount( 1, $program );
		self::assertSame( 'Test lesson', $program[0]['topic'] );
		self::assertSame( $row, $program[0]['row'] );
	}

	public function test_activity_choices_are_compact_ordered_and_exclude_individual_lessons(): void {
		$group = $this->makeRow( 42, 'group' );
		$individual = $this->makeRow( 43, 'individual' );
		$other = $this->makeRow( 44, 'group' );
		$this->groupLessons->expects( self::once() )->method( 'listByGroup' )->with( 5 )->willReturn( array( $group, $individual, $other ) );
		$this->lessonManager->expects( self::never() )->method( 'get' );
		$this->lessonManager->expects( self::once() )->method( 'topicsByIds' )->with( array( (int) $group->lessonId, (int) $other->lessonId ) )->willReturn( array( $group->lessonId => 'Тема' ) );
		self::assertSame( array(
			array( 'row' => array( 'id' => 42, 'scheduledAt' => $group->scheduledAt ), 'topic' => 'Тема' ),
			array( 'row' => array( 'id' => 44, 'scheduledAt' => $other->scheduledAt ), 'topic' => 'Тема' ),
		), $this->service->activityLessonChoices( 5 ) );
	}

	public function test_continue_lesson_inserts_unpinned_row_right_after_origin(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group', null, null, 10 ) ); // position 0
		$this->lessonManager->method( 'get' )->willReturn( $this->makeLesson( 'inf' ) );

		$this->groupLessons->expects( self::once() )->method( 'shiftPositions' )->with( 5, 1 );
		$this->groupLessons->expects( self::once() )->method( 'add' )
			->with( self::callback(
				static fn( $dto ) => false === $dto->isPinned && 42 === $dto->continuedFromId
					&& 1 === $dto->position && null === $dto->scheduledAt
			) )
			->willReturn( 43 );
		// Исходная тема без даты — продолжение ждёт в пуле вместе с ней.

		self::assertSame( 43, $this->service->continueLesson( 42, 99 ) );
	}

	public function test_continue_scheduled_lesson_waits_for_manual_date(): void {
		$origin = new \Inc\DTO\Course\GroupLessonDTO(
			id: 42, groupId: 5, lessonId: 10, position: 6, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: '2026-10-08 10:00:00', endsAt: null, isPinned: false, teacherUserId: null,
			visibility: 'hidden', openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null,
		);
		$this->groupLessons->method( 'find' )->willReturn( $origin );
		$this->groupLessons->expects( self::once() )->method( 'add' )->with( self::callback( static fn( $dto ) => null === $dto->scheduledAt ) )->willReturn( 43 );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );

		self::assertSame( 43, $this->service->continueLesson( 42, 99 ) );
	}

	public function test_continue_lesson_rejects_continuing_a_continuation(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 11, 'group', null, 10 ) );
		$this->groupLessons->expects( self::never() )->method( 'add' );

		self::assertSame( 0, $this->service->continueLesson( 11, 99 ) );
	}

	/** Повторный клик не плодит вторую копию: у темы уже есть продолжение. */
	public function test_continue_lesson_rejects_second_continuation_of_same_origin(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->makeRow( 42, 'group' ),
			$this->makeRow( 43, 'group', null, 42 ),
		) );
		$this->groupLessons->expects( self::never() )->method( 'add' );
		$this->groupLessons->expects( self::never() )->method( 'shiftPositions' );

		self::assertSame( 0, $this->service->continueLesson( 42, 99 ) );
	}

	public function test_continue_lesson_returns_zero_when_not_found(): void {
		$this->groupLessons->method( 'find' )->willReturn( null );
		$this->groupLessons->expects( self::never() )->method( 'add' );

		self::assertSame( 0, $this->service->continueLesson( 999, 1 ) );
	}

	public function test_number_themes_pairs_continuation_with_origin(): void {
		$entries = array(
			array( 'row' => $this->makeRow( 10, 'group', null, null ), 'topic' => '', 'subject' => '' ),
			array( 'row' => $this->makeRow( 11, 'group', null, 10 ), 'topic' => '', 'subject' => '' ),
			array( 'row' => $this->makeRow( 12, 'group', null, null ), 'topic' => '', 'subject' => '' ),
		);

		$numbered = $this->service->numberThemes( $entries );

		self::assertSame( array( 1, 1, 2 ), array_column( $numbered, 'n' ) );
		self::assertSame( array( 1, 2, 1 ), array_column( $numbered, 'part' ) );
		self::assertSame( array( 2, 2, 1 ), array_column( $numbered, 'totalParts' ) );
	}

	/* ── Убрать продолжение ─────────────────────────────────────────────── */

	private function factRow( int $id, ?int $continuedFromId ): \Inc\DTO\Course\GroupLessonDTO {
		return new \Inc\DTO\Course\GroupLessonDTO(
			id: $id, groupId: 5, lessonId: 10, position: 1, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: '2026-10-08 10:00:00', endsAt: null, isPinned: false, teacherUserId: null,
			visibility: 'hidden', openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, continuedFromId: $continuedFromId, hasAttendance: true,
		);
	}

	public function test_remove_continuation_frees_the_slot_then_deletes_the_row(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 43, 'group', null, 42 ) );
		$this->lessonManager->method( 'get' )->willReturn( $this->makeLesson( 'inf' ) );
		$this->usage->method( 'isSafeToRemove' )->willReturn( true );

		// Дата продолжения освобождается ДО удаления строки; другие занятия не сдвигаются.
		$calls = array();
		$this->schedule->expects( self::once() )->method( 'returnToPool' )->with( 43, 99 )
			->willReturnCallback( function () use ( &$calls ): void { $calls[] = 'pool'; } );
		$this->groupLessons->expects( self::once() )->method( 'remove' )->with( 43 )
			->willReturnCallback( function () use ( &$calls ): bool { $calls[] = 'remove'; return true; } );
		$this->dispatcher->expects( self::once() )->method( 'dispatch' )->with( LogEvent::LessonRemovedFromProgram, self::anything() );

		$this->service->removeContinuation( 43, 99 );

		self::assertSame( array( 'pool', 'remove' ), $calls );
	}

	public function test_remove_continuation_refuses_an_origin_row(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 42, 'group' ) );
		$this->groupLessons->expects( self::never() )->method( 'remove' );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->removeContinuation( 42, 99 );
	}

	public function test_remove_continuation_refuses_a_held_lesson(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->factRow( 43, 42 ) );
		$this->groupLessons->expects( self::never() )->method( 'remove' );
		$this->schedule->expects( self::never() )->method( 'returnToPool' );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->removeContinuation( 43, 99 );
	}

	public function test_remove_continuation_refuses_when_students_already_have_data(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 43, 'group', null, 42 ) );
		$this->usage->method( 'isSafeToRemove' )->willReturn( false );
		$this->groupLessons->expects( self::never() )->method( 'remove' );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->removeContinuation( 43, 99 );
	}

	public function test_remove_continuation_refuses_unknown_row(): void {
		$this->groupLessons->method( 'find' )->willReturn( null );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->removeContinuation( 999, 99 );
	}

	/** Старые данные: у темы две продолжения — обе видны в программе, части нумеруются подряд. */
	public function test_number_themes_keeps_every_continuation_of_one_origin(): void {
		$entries = array(
			array( 'row' => $this->makeRow( 10, 'group', null, null ), 'topic' => '', 'subject' => '' ),
			array( 'row' => $this->makeRow( 11, 'group', null, 10 ), 'topic' => '', 'subject' => '' ),
			array( 'row' => $this->makeRow( 12, 'group', null, 10 ), 'topic' => '', 'subject' => '' ),
		);

		$numbered = $this->service->numberThemes( $entries );

		self::assertCount( 3, $numbered );
		self::assertSame( array( 10, 11, 12 ), array_map( static fn( $e ) => $e['row']->id, $numbered ) );
		self::assertSame( array( 1, 2, 3 ), array_column( $numbered, 'part' ) );
		self::assertSame( array( 3, 3, 3 ), array_column( $numbered, 'totalParts' ) );
	}

	public function test_publish_program_locks_and_dispatches(): void {
		$this->groups->expects( self::once() )->method( 'setProgramLocked' )->with( 5, self::anything() );
		$this->dispatcher->expects( self::once() )
			->method( 'dispatch' )
			->with( LogEvent::ScheduleChanged, self::anything() );

		$this->service->publishProgram( 5, 99 );
	}

	public function test_unpublish_program_clears_lock(): void {
		$this->groups->expects( self::once() )->method( 'setProgramLocked' )->with( 5, null );

		$this->service->unpublishProgram( 5, 99 );
	}

	public function test_is_program_locked_reads_group_flag(): void {
		$group                    = new \stdClass();
		$group->program_locked_at = '2026-05-20 10:00:00';
		$this->groups->method( 'findById' )->willReturn( $group );

		self::assertTrue( $this->service->isProgramLocked( 5 ) );
		self::assertSame( '2026-05-20 10:00:00', $this->service->programLockedAt( 5 ) );
	}

	// ── swapTopic: «провели не ту тему» ─────────────────────────────────────

	private function themeRow( int $id, int $lessonId, ?string $scheduledAt, ?array $snapshot = null ): \Inc\DTO\Course\GroupLessonDTO {
		return new \Inc\DTO\Course\GroupLessonDTO(
			id: $id, groupId: 5, lessonId: $lessonId, position: $id, workIdsSnapshot: $snapshot, extraWorkIds: array(),
			scheduledAt: $scheduledAt, endsAt: null, isPinned: false, teacherUserId: null,
			visibility: 'open', openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null,
		);
	}

	public function test_swap_topic_exchanges_lessons_and_keeps_the_lesson_itself(): void {
		$this->groupLessons->method( 'find' )->willReturnMap( array(
			array( 10, $this->themeRow( 10, 111, '2026-10-15 16:15:00' ) ),
			array( 20, $this->themeRow( 20, 222, null ) ),
		) );

		$changes = array();
		$this->groupLessons->method( 'setLessonId' )->willReturnCallback( function ( int $id, int $lessonId ) use ( &$changes ): bool {
			$changes[ $id ] = $lessonId;
			return true;
		} );
		$this->groupLessons->expects( self::never() )->method( 'updateSchedule' );
		$this->groupLessons->expects( self::never() )->method( 'clearSchedule' );

		$this->service->swapTopic( 10, 20, 99 );

		self::assertSame( array( 10 => 222, 20 => 111 ), $changes );
	}

	/** Решения и оценки едут с темой: данные меняются местами, прежняя тема в пуле скрывается, учеников считаем в предупреждении. */
	public function test_swap_topic_moves_learning_data_with_the_theme_and_warns(): void {
		$this->groupLessons->method( 'find' )->willReturnMap( array(
			array( 10, $this->themeRow( 10, 111, '2026-10-15 16:15:00' ) ),
			array( 20, $this->themeRow( 20, 222, null ) ),
		) );
		$this->groupLessons->method( 'countLearningStudents' )->willReturnMap( array( array( 10, 7 ), array( 20, 0 ) ) );
		$this->groupLessons->expects( self::once() )->method( 'swapLearningData' )->with( 10, 20 );
		$this->groupLessons->expects( self::once() )->method( 'setVisibility' )->with( 20, 'hidden', null );

		$warnings = $this->service->swapTopic( 10, 20, 99 );

		self::assertCount( 1, $warnings );
		self::assertStringContainsString( '7', $warnings[0] );
	}

	public function test_enabled_ranking_swap_uses_selective_result_transfer(): void {
		$this->groupLessons->method( 'find' )->willReturnMap( array( array( 10, $this->themeRow( 10, 111, '2026-10-15 16:15:00' ) ), array( 20, $this->themeRow( 20, 222, null ) ) ) );
		$this->groupLessons->method( 'setLessonId' )->willReturn( true );
		$this->groupLessons->method( 'setVisibility' )->willReturn( true );
		$this->groupLessons->method( 'setExtraWorkIds' )->willReturn( true );
		$this->groupLessons->expects( self::never() )->method( 'swapLearningData' );
		$this->groupLessons->expects( self::once() )->method( 'swapLearningDataForTopics' )->with( 10, 20, array( 7 ), array( 8 ) );
		$rankingSwap = $this->createMock( \Inc\Services\Course\RankingTopicSwapService::class );
		$rankingSwap->expects( self::once() )->method( 'swap' )->willReturnCallback( static function ( $first, $second, $firstIds, $secondIds, callable $write ): void { $write( array( 7 ), array( 8 ) ); } );
		$service = new ProgramCompositionService( $this->groupLessons, $this->lessonManager, $this->groups, new ScheduleEventPublisher( $this->dispatcher ), $this->schedule, $this->usage, $rankingSwap, true );
		$service->swapTopic( 10, 20, 99 );
	}

	public function test_swap_topic_requires_pool_row_without_date(): void {
		$this->groupLessons->method( 'find' )->willReturnMap( array(
			array( 10, $this->themeRow( 10, 111, '2026-10-15 16:15:00' ) ),
			array( 20, $this->themeRow( 20, 222, '2026-10-22 16:15:00' ) ),
		) );
		$this->groupLessons->expects( self::never() )->method( 'setLessonId' );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->swapTopic( 10, 20, 99 );
	}

	// ── removeDuplicateTopics: один урок — одна тема ────────────────────────

	private function dupRow( int $id, int $lessonId, ?string $scheduledAt = null, bool $held = false, ?int $continuedFromId = null, string $kind = 'group', ?string $recordingUrl = null ): \Inc\DTO\Course\GroupLessonDTO {
		return new \Inc\DTO\Course\GroupLessonDTO(
			id: $id, groupId: 5, lessonId: $lessonId, position: $id, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: $scheduledAt, endsAt: null, isPinned: false, teacherUserId: null,
			visibility: 'hidden', openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: $recordingUrl,
			createdByUserId: null, updatedByUserId: null, kind: \Inc\Enums\Course\LessonKind::fromValueOrDefault( $kind ),
			continuedFromId: $continuedFromId, hasAttendance: $held,
		);
	}

	/**
	 * Данные учеников по строкам: за перечисленными стоят прогресс, сдачи или попытки.
	 *
	 * @param int[] $engagedIds
	 */
	private function engagedRows( array $engagedIds ): void {
		$this->usage->method( 'hasEngagement' )->willReturnCallback( static fn( int $id ): bool => in_array( $id, $engagedIds, true ) );
		$this->usage->method( 'isSafeToRemove' )->willReturnCallback( static fn( int $id ): bool => ! in_array( $id, $engagedIds, true ) );
	}

	/** Смена курса оставляет проведённый урок на дате и дописывает его же в пул пустой копией — копия уходит. */
	public function test_remove_duplicates_drops_empty_pool_copy_of_a_held_lesson(): void {
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->dupRow( 10, 111, '2026-10-01 16:15:00', true ),
			$this->dupRow( 20, 111 ),
			$this->dupRow( 30, 222 ),
		) );
		$this->engagedRows( array( 10 ) );

		$this->groupLessons->expects( self::once() )->method( 'remove' )->with( 20 )->willReturn( true );

		self::assertSame( 1, $this->service->removeDuplicateTopics( 5 ) );
	}

	/** Копия с данными учеников — отчётность: остаётся она, а пустая уходит. */
	public function test_remove_duplicates_keeps_the_copy_with_student_data(): void {
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->dupRow( 20, 111 ),
			$this->dupRow( 30, 111 ),
		) );
		$this->engagedRows( array( 30 ) );

		$this->groupLessons->expects( self::once() )->method( 'remove' )->with( 20 )->willReturn( true );

		self::assertSame( 1, $this->service->removeDuplicateTopics( 5 ) );
	}

	/** Запись занятия — тоже данные: копия с записью не удаляется, а пустая рядом с ней уходит. */
	public function test_remove_duplicates_keeps_the_copy_with_a_recording(): void {
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->dupRow( 20, 111 ),
			$this->dupRow( 30, 111, null, false, null, 'group', 's3://bucket/key.mp4' ),
		) );
		$this->usage->method( 'hasEngagement' )->willReturn( false );
		$this->usage->method( 'isSafeToRemove' )->willReturn( true );

		$this->groupLessons->expects( self::once() )->method( 'remove' )->with( 20 )->willReturn( true );

		self::assertSame( 1, $this->service->removeDuplicateTopics( 5 ) );
	}

	public function test_remove_duplicates_keeps_the_earliest_of_two_empty_copies(): void {
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->dupRow( 30, 111 ),
			$this->dupRow( 20, 111 ),
		) );
		$this->engagedRows( array() );

		$this->groupLessons->expects( self::once() )->method( 'remove' )->with( 30 )->willReturn( true );

		self::assertSame( 1, $this->service->removeDuplicateTopics( 5 ) );
	}

	/** Не удаляется то, что нельзя терять: копия на дате, проведённая или с данными. */
	public function test_remove_duplicates_never_removes_placed_held_or_engaged_copies(): void {
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->dupRow( 10, 111, '2026-10-01 16:15:00', true ),
			$this->dupRow( 20, 111, '2026-10-08 16:15:00' ),
			$this->dupRow( 30, 111, null, true ),
			$this->dupRow( 40, 111 ),
		) );
		$this->engagedRows( array( 10, 40 ) );

		$this->groupLessons->expects( self::never() )->method( 'remove' );

		self::assertSame( 0, $this->service->removeDuplicateTopics( 5 ) );
	}

	/** Вторая дата темы — не дубль, а исходная строка с продолжением не убирается, даже если она лишняя. */
	public function test_remove_duplicates_respects_continuations(): void {
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->dupRow( 10, 111, '2026-10-01 16:15:00', true ),
			$this->dupRow( 11, 111, '2026-10-08 16:15:00', false, 10 ),
			$this->dupRow( 20, 111 ),
			$this->dupRow( 21, 111, null, false, 20 ),
		) );
		$this->engagedRows( array( 10 ) );

		$this->groupLessons->expects( self::never() )->method( 'remove' );

		self::assertSame( 0, $this->service->removeDuplicateTopics( 5 ) );
	}

	public function test_remove_duplicates_ignores_individual_lessons(): void {
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->dupRow( 10, 111, '2026-10-01 16:15:00', true ),
			$this->dupRow( 20, 111, null, false, null, 'individual' ),
		) );
		$this->engagedRows( array( 10 ) );

		$this->groupLessons->expects( self::never() )->method( 'remove' );

		self::assertSame( 0, $this->service->removeDuplicateTopics( 5 ) );
	}

	/** «Заменить тему занятия» возвращает прежнюю тему в пул; пустая копия того же урока, лежавшая там, не остаётся второй карточкой. */
	public function test_swap_topic_removes_the_empty_copy_left_in_the_pool(): void {
		$this->groupLessons->method( 'find' )->willReturnMap( array(
			array( 10, $this->themeRow( 10, 111, '2026-10-15 16:15:00' ) ),
			array( 20, $this->themeRow( 20, 222, null ) ),
		) );
		// Состояние после обмена: на занятии 222, в пуле 111 с данными и пустая копия 111.
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->dupRow( 10, 222, '2026-10-15 16:15:00', true ),
			$this->dupRow( 20, 111 ),
			$this->dupRow( 30, 111 ),
		) );
		$this->engagedRows( array( 20 ) );

		$this->groupLessons->expects( self::once() )->method( 'remove' )->with( 30 )->willReturn( true );

		$this->service->swapTopic( 10, 20, 99 );
	}

	private function setupGroupAndLesson( string $groupSubject, string $lessonSubject ): void {
		$group              = new \stdClass();
		$group->subject_key = $groupSubject;
		$this->groups->method( 'findById' )->willReturn( $group );
		$this->lessonManager->method( 'get' )->willReturn( $this->makeLesson( $lessonSubject ) );
	}
}
