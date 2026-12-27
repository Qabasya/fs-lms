<?php

declare( strict_types=1 );

namespace Unit\Services\Group;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Services\Course\CourseAssignmentService;
use Inc\Services\Course\CourseBuilderService;
use Inc\Services\Group\GroupCalendarService;
use Inc\Services\Group\LessonScheduleService;
use Inc\Services\Group\ScheduledLessonAuthoringService;
use PHPUnit\Framework\TestCase;

class ScheduledLessonAuthoringServiceTest extends TestCase {

	private const START = '2026-12-28 15:00:00';
	private array $calendarData;
	private CourseBuilderService $builder;
	private CourseAssignmentService $assignment;
	private GroupLessonRepository $rows;
	private LessonScheduleService $schedule;
	private ScheduledLessonAuthoringService $service;

	protected function setUp(): void {
		fs_test_reset_posts();
		$posts = new PostManager();
		$calendar = $this->createMock( GroupCalendarService::class );
		$this->calendarData = array( 'course_id' => 3, 'lessonSlots' => array( '2026-12-28' => array( '15:00' ) ), 'themes' => array() );
		$calendar->method( 'getCalendar' )->with( 2, true )->willReturnCallback( fn() => $this->calendarData );
		$this->builder = $this->createMock( CourseBuilderService::class );
		$this->assignment = $this->createMock( CourseAssignmentService::class );
		$this->rows = $this->createMock( GroupLessonRepository::class );
		$this->schedule = $this->createMock( LessonScheduleService::class );
		$this->service = new ScheduledLessonAuthoringService( $calendar, new LessonManager( $posts ), $this->builder, $this->assignment, $this->rows, $this->schedule, $posts );
		$this->builder->method( 'buildTree' )->with( 3 )->willReturn( array( 'id' => 3, 'subject_key' => 'inf', 'modules' => array( array( 'id' => 'm1', 'title' => 'Module', 'lessons' => array( array( 'id' => 9 ) ) ) ) ) );
	}

	private function createDraft(): void {
		fs_test_seed_post( array( 'ID' => 8, 'post_type' => 'inf_lessons', 'post_status' => 'draft', 'post_author' => 42 ) );
		$this->builder->expects( self::once() )->method( 'createDetachedLesson' )->with( 'inf', 'Title' )->willReturn( array( 'id' => 8 ) );
		$result = $this->service->create( 2, 3, 'm1', self::START, 'Title', 42 );
		self::assertSame( array( array( 'id' => 8 ) ), $result['course']['modules'][0]['lessons'] );
	}

	public function test_finish_pins_only_the_new_lesson(): void {
		$this->createDraft();
		$this->builder->expects( self::once() )->method( 'attachDraftLesson' )->with( 3, 'm1', 8, 42 );
		$this->assignment->expects( self::once() )->method( 'syncCourseLessons' )->with( 3, 42 )->willReturn( 2 );
		$this->rows->method( 'listByGroup' )->with( 2, true )->willReturn( array( GroupLessonDTO::fromArray( array( 'id' => 11, 'group_id' => 2, 'lesson_id' => 8, 'position' => 1 ) ) ) );
		$this->schedule->expects( self::once() )->method( 'pinToDate' )->with( 11, self::START, 42, null, 0, '', 8 )->willReturn( array() );
		self::assertSame( array( 'group_lesson_id' => 11, 'warnings' => array() ), $this->service->finish( 2, 8, 42 ) );
	}

	public function test_occupied_slot_preserves_detached_draft(): void {
		$this->createDraft();
		$this->calendarData['themes'] = array( array( 'lesson_id' => 9, 'scheduled_at' => self::START, 'status' => 'scheduled' ) );
		$this->builder->expects( self::never() )->method( 'attachDraftLesson' );
		$this->schedule->expects( self::never() )->method( 'pinToDate' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->finish( 2, 8, 42 );
	}

	public function test_retry_does_not_pin_again(): void {
		$this->createDraft();
		$this->calendarData['themes'] = array( array( 'lesson_id' => 8, 'scheduled_at' => self::START, 'status' => 'scheduled' ) );
		$this->rows->method( 'listByGroup' )->willReturn( array( GroupLessonDTO::fromArray( array( 'id' => 11, 'group_id' => 2, 'lesson_id' => 8, 'position' => 1, 'scheduled_at' => self::START ) ) ) );
		$this->schedule->expects( self::never() )->method( 'pinToDate' );
		self::assertSame( 11, $this->service->finish( 2, 8, 42 )['group_lesson_id'] );
		self::assertSame( 11, $this->service->finish( 2, 8, 42 )['group_lesson_id'] );
	}

	public function test_completed_request_does_not_restore_manually_removed_schedule(): void {
		$this->createDraft();
		$key = \Inc\Enums\Wp\PostMetaName::ScheduledLessonDraft->value;
		update_post_meta( 8, $key, get_post_meta( 8, $key, true ) + array( 'completed' => true, 'group_lesson_id' => 11 ) );
		$this->builder->expects( self::never() )->method( 'attachDraftLesson' );
		$this->schedule->expects( self::never() )->method( 'pinToDate' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->finish( 2, 8, 42 );
	}

	public function test_context_recovers_only_own_unfinished_drafts_for_exact_slot(): void {
		$this->createDraft();
		$key = \Inc\Enums\Wp\PostMetaName::ScheduledLessonDraft->value;
		$marker = get_post_meta( 8, $key, true );
		foreach ( array( 9 => array( 'actor' => 99 ), 10 => array( 'start' => '2026-12-29 15:00:00' ), 11 => array( 'completed' => true ), 12 => array( 'group_id' => 7 ), 13 => array( 'course_id' => 6 ) ) as $id => $change ) {
			fs_test_seed_post( array( 'ID' => $id, 'post_type' => 'inf_lessons', 'post_status' => 'draft', 'post_author' => 42 ), array( $key => array_replace( $marker, $change ) ) );
		}
		fs_test_seed_post( array( 'ID' => 14, 'post_type' => 'inf_lessons', 'post_status' => 'draft', 'post_author' => 99 ), array( $key => $marker ) );
		$context = $this->service->context( 2, 3, self::START, 42 );
		self::assertSame( array( 8 ), array_column( $context['scheduled_drafts'], 'id' ) );
		self::assertSame( 'Module', $context['scheduled_drafts'][0]['module'] );
	}

	public function test_locked_calendar_prevents_new_draft(): void {
		$this->calendarData['locked'] = true;
		$this->builder->expects( self::never() )->method( 'createDetachedLesson' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->create( 2, 3, 'm1', self::START, 'Title', 42 );
	}

	public function test_publish_intent_requires_content_before_assignment(): void {
		$this->createDraft();
		$this->builder->expects( self::never() )->method( 'attachDraftLesson' );
		$this->schedule->expects( self::never() )->method( 'pinToDate' );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->finish( 2, 8, 42, true );
	}
}
