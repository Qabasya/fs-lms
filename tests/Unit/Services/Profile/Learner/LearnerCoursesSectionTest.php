<?php

declare( strict_types=1 );

namespace Unit\Services\Profile\Learner;

use Inc\DTO\Assessment\AttemptDTO;
use Inc\DTO\Course\CourseDTO;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Services\Assessment\ExamLockService;
use Inc\Services\Course\LessonProgressService;
use Inc\Services\Profile\Learner\LearnerContextBuilder;
use Inc\Services\Profile\Learner\LearnerCoursesSection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Баннер «идёт контрольная/экзамен» кабинета: ссылка экзаменной попытки ведёт на станцию по записи, а не на страницу
 * работы курса (по пути курса станция экзамена открылась бы 404).
 */
#[AllowMockObjectsWithoutExpectations]
class LearnerCoursesSectionTest extends TestCase {

	private ExamLockService&MockObject $lock;
	private CourseManager&MockObject $courses;
	private AssessmentManager&MockObject $assessments;
	private LearnerCoursesSection $section;
	private \Inc\Services\Profile\Learner\SelfPacedCourseCatalog $catalog;
	private \Inc\Services\Enrollment\SelfPacedAccessPolicy $access;

	protected function setUp(): void {
		parent::setUp();

		$this->lock        = $this->createMock( ExamLockService::class );
		$this->assessments = $this->createMock( AssessmentManager::class );
		$this->assessments->method( 'examStationUrl' )->willReturnCallback(
			static fn ( int $assessmentId, int $registrationId ): string => "https://site.test/exam-{$assessmentId}/?exam_reg={$registrationId}"
		);

		$this->courses = $this->createMock( CourseManager::class );
		$this->catalog = $this->createMock( \Inc\Services\Profile\Learner\SelfPacedCourseCatalog::class );
		$this->access = $this->createMock( \Inc\Services\Enrollment\SelfPacedAccessPolicy::class );
		$this->section = new LearnerCoursesSection(
			$this->courses,
			$this->createMock( LessonManager::class ),
			$this->createMock( LessonProgressService::class ),
			$this->lock,
			$this->createMock( LearnerContextBuilder::class ),
			$this->assessments,
			$this->catalog,
			$this->access,
		);
	}

	/** @param array<string, mixed> $override */
	private function attempt( array $override = array() ): AttemptDTO {
		return AttemptDTO::fromArray( array_merge( array(
			'id' => 9, 'assessment_id' => 50, 'student_person_id' => 10, 'group_id' => null, 'attempt_number' => 1,
			'status' => 'in_progress', 'started_at' => '2026-03-12 10:00:00', 'deadline_at' => '2026-03-12 13:55:00',
		), $override ) );
	}

	public function test_no_lock_gives_null(): void {
		$this->lock->method( 'getActiveLockingAttempt' )->willReturn( null );

		self::assertNull( $this->section->examLock( 10 ) );
	}

	public function test_exam_lock_url_contains_exam_registration(): void {
		$this->lock->method( 'getActiveLockingAttempt' )->willReturn( $this->attempt( array( 'exam_participation_id' => 7, 'exam_registration_id' => 6 ) ) );

		$banner = $this->section->examLock( 10 );

		self::assertSame( 'https://site.test/exam-50/?exam_reg=6', $banner['url'] );
		self::assertTrue( $banner['is_exam'], 'Для официального экзамена баннер пишет «экзамен», а не «контрольная».' );
	}

	public function test_course_control_lock_links_to_the_assessment_page(): void {
		$this->lock->method( 'getActiveLockingAttempt' )->willReturn( $this->attempt( array( 'group_id' => 5 ) ) );

		$banner = $this->section->examLock( 10 );

		self::assertStringNotContainsString( 'exam_reg', $banner['url'] );
		self::assertFalse( $banner['is_exam'] );
	}

	/** Проведённое занятие не должно теряться за копией той же темы в пуле: у копии нет ни даты, ни ссылки в плеер. */
	public function test_held_row_wins_over_pool_copy_of_the_same_lesson(): void {
		$this->courses->method( 'get' )->willReturn( CourseDTO::fromArray( array(
			'id' => 1,
			'modules' => array( array( 'id' => 'm1', 'title' => 'Модуль', 'lesson_ids' => array( 3744 ) ) ),
		) ) );

		$row = static fn ( int $id, ?string $at ): GroupLessonDTO => GroupLessonDTO::fromArray( array(
			'id' => $id, 'group_id' => 8, 'lesson_id' => 3744, 'position' => $id, 'scheduled_at' => $at,
		) );
		$item = static fn ( int $id, string $date ): array => array(
			'group_lesson_id' => $id, 'topic' => 'Тема', 'date' => $date, 'room' => '', 'status' => 'done', 'accessible' => true, 'scheduled_at' => $date,
			'player_url' => '' === $date ? '' : "https://site.test/lesson/?gl={$id}",
		);

		$courses = $this->section->buildCourses(
			array( 8 => array( 'course_id' => 1, 'room_id' => 0, 'teacher_id' => 0, 'name' => 'КЕГЭ-4', 'subject' => '', 'subject_key' => '' ) ),
			array( 101 => $row( 101, '2026-10-20 18:00:00' ), 250 => $row( 250, null ) ),
			array( 101 => $item( 101, '2026-10-20' ), 250 => $item( 250, '' ) ),
			array(),
			10
		);

		self::assertCount( 1, $courses[0]['lessons'] );
		self::assertArrayNotHasKey( 'modules', $courses[0] );
		self::assertArrayNotHasKey( 'total', $courses[0] );
		self::assertArrayNotHasKey( 'passed', $courses[0] );
		$lesson = $courses[0]['lessons'][0];
		self::assertSame( 'https://site.test/lesson/?gl=101', $lesson['player_url'] );
		self::assertSame( '2026-10-20', $lesson['date'] );
	}

	public function test_schedule_keeps_personal_open_lessons_in_date_order_without_merging_old_continuations(): void {
		$rows = array();
		$items = array();
		foreach ( array(
			10 => array(),
			11 => array( 'continued_from_id' => 10 ),
			12 => array( 'kind' => 'individual', 'student_person_id' => 10 ),
			13 => array( 'kind' => 'individual', 'student_person_id' => 99 ),
			14 => array( 'status' => 'cancelled' ),
			15 => array( 'status' => 'moved' ),
			16 => array(),
		) as $id => $overrides ) {
			$date = "2026-09-{$id}";
			$rows[ $id ] = GroupLessonDTO::fromArray( $overrides + array(
				'id' => $id, 'group_id' => 8, 'lesson_id' => 42, 'position' => $id, 'scheduled_at' => $date . ' 10:00:00',
			) );
			$items[ $id ] = array(
				'date' => $date, 'scheduled_at' => $rows[ $id ]->scheduledAt, 'topic' => 'Разбор',
				'accessible' => 16 !== $id, 'status' => 'done', 'player_url' => "/lesson/?gl={$id}",
			);
		}
		$card = $this->section->buildCourses( array( 8 => $this->group() ), $rows, $items, array(), 10 )[0];
		self::assertSame( array( '/lesson/?gl=12', '/lesson/?gl=11', '/lesson/?gl=10' ), array_column( $card['lessons'], 'player_url' ) );
	}

	private function group( int $selfCourse = 0 ): array {
		return array( 'course_id' => 1, 'room_id' => 0, 'teacher_id' => 0, 'name' => 'Группа', 'subject' => '', 'subject_key' => '', 'self_paced_course_id' => $selfCourse );
	}

	public function test_two_ordinary_groups_of_same_course_keep_distinct_identity(): void {
		$cards = $this->section->buildCourses( array( 8 => $this->group(), 9 => $this->group() ), array(), array(), array(), 10 );
		self::assertSame( array( 'group:8', 'group:9' ), array_column( $cards, 'key' ) );
		self::assertSame( array( 8, 9 ), array_column( $cards, 'id' ) );
		self::assertSame( array( 1, 1 ), array_column( $cards, 'course_id' ) );
		self::assertTrue( $cards[0]['enrolled'] );
	}

	public function test_paused_service_course_retains_progress_but_strips_player_urls(): void {
		$this->courses->method( 'get' )->willReturn( CourseDTO::fromArray( array( 'id' => 1, 'modules' => array( array( 'title' => 'Модуль', 'lesson_ids' => array( 17 ) ) ) ) ) );
		$this->access->expects( self::once() )->method( 'canAccessGroup' )->with( 8, 10 )->willReturn( false );
		$row = GroupLessonDTO::fromArray( array( 'id' => 20, 'group_id' => 8, 'lesson_id' => 17, 'position' => 1 ) );
		$item = array( 'group_lesson_id' => 20, 'topic' => 'Тема', 'date' => '', 'room' => '', 'status' => 'done', 'player_url' => 'https://private/player' );
		$card = $this->section->buildCourses( array( 8 => $this->group( 1 ) ), array( 20 => $row ), array( 20 => $item ), array(), 10 )[0];
		self::assertTrue( $card['access_paused'] );
		self::assertSame( 1, $card['passed'] );
		self::assertSame( '', $card['continue_url'] );
		self::assertSame( '', $card['modules'][0]['lessons'][0]['player_url'] );
		self::assertSame( 'locked', $card['modules'][0]['lessons'][0]['status'] );
		self::assertFalse( $card['can_start'] );
	}

	public function test_exam_lock_overrides_student_start_permission_in_catalog(): void {
		$this->lock->method( 'getActiveLockingAttempt' )->willReturn( $this->attempt() );
		$this->catalog->expects( self::once() )->method( 'offers' )->with( 10, array(), false )->willReturn( array() );
		self::assertSame( array(), $this->section->buildCourses( array(), array(), array(), array(), 10, true ) );
	}
}
