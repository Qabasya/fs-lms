<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\DTO\Course\CourseDTO;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\LessonDTO;
use Inc\Enums\Course\LessonKind;
use Inc\DTO\Course\ModuleDTO;
use Inc\Enums\Course\GateState;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Course\CourseNavService;
use Inc\Services\Course\LessonGateResolver;
use PHPUnit\Framework\TestCase;

/**
 * Тесты навигационной read-модели плеера (Эпик 14): оболочка shell() (T14.2)
 * и дерево курса tree() (T14.3).
 */
class CourseNavServiceTest extends TestCase {

	private GroupsRepository        $groups;
	private GroupLessonRepository   $groupLessons;
	private CourseManager           $courses;
	private LessonManager           $lessons;
	private LessonGateResolver      $gate;
	private StudentRecordRepository $records;
	private CourseNavService        $service;

	protected function setUp(): void {
		parent::setUp();
		$this->groups       = $this->createMock( GroupsRepository::class );
		$this->groupLessons = $this->createMock( GroupLessonRepository::class );
		$this->courses      = $this->createMock( CourseManager::class );
		$this->lessons      = $this->createMock( LessonManager::class );
		$this->gate         = $this->createMock( LessonGateResolver::class );
		$this->records      = $this->createMock( StudentRecordRepository::class );

		$this->service = new CourseNavService(
			$this->groups,
			$this->groupLessons,
			$this->courses,
			$this->gate,
			$this->records,
		);
	}

	private function row( int $id, ?int $lessonId, string $kind = 'group', ?int $continuedFromId = null ): GroupLessonDTO {
		return new GroupLessonDTO(
			id: $id, groupId: 1, lessonId: $lessonId, position: $id, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: null, endsAt: null, isPinned: false, teacherUserId: null, visibility: 'open',
			openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, kind: LessonKind::fromValueOrDefault( $kind ), continuedFromId: $continuedFromId,
		);
	}

	/**
	 * Программа: уроки 100/200 в модуле 1, урок 300 в модуле 2, урок 400 вне модулей.
	 * Дополнительно: индивидуальное занятие и строка-продолжение — не считаются.
	 */
	private function arrangeProgram( string $mode = 'scheduled' ): void {
		$this->groups->method( 'findById' )->with( 1 )
			->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'course_id' => 77, 'access_mode' => $mode ) );

		$this->courses->method( 'get' )->with( 77 )->willReturn( new CourseDTO(
			id: 77, subjectKey: 'inf', title: 'Python с нуля', descriptionHtml: '',
			modules: array(
				new ModuleDTO( 'm1', 'Начала', array( 100, 200 ) ),
				new ModuleDTO( 'm2', 'Циклы', array( 300 ) ),
			),
			authorId: 1, status: 'publish',
		) );

		$this->groupLessons->method( 'listByGroup' )->with( 1 )->willReturn( array(
			$this->row( 1, 100 ),
			$this->row( 2, 200 ),
			$this->row( 3, 300 ),
			$this->row( 4, 400 ),                    // вне модулей курса → «Дополнительно»
			$this->row( 5, 100, 'individual' ),      // индивидуальное — не в программе
			$this->row( 6, 200, 'group', 2 ),        // продолжение темы (D14) — не считается
		) );

		$this->lessons->method( 'get' )->willReturnCallback(
			static fn( int $id ): LessonDTO => new LessonDTO(
				id: $id, subjectKey: 'inf', topic: "Тема {$id}", steps: array(), authorId: 1, status: 'publish'
			)
		);

		$this->gate->method( 'resolveLesson' )->willReturn( GateState::Locked );
	}

	/* ── shell() (T14.2) ─────────────────────────────────────────────────── */

	public function test_scheduled_shell_shows_course_and_student_without_module_or_total(): void {
		$this->arrangeProgram();
		$this->records->method( 'findByStudent' )->with( 9 )->willReturn( array(
			new \Inc\DTO\Enrollment\StudentRecordDTO(
				id: 1, studentPersonId: 9, parentPersonId: 0, groupId: 1,
				snapshotLastName: 'Морозов', snapshotFirstName: 'Иван', snapshotMiddleName: null,
				snapshotSchool: null, snapshotGrade: '9 А', contractNo: null, contractDate: null,
				orderNo: null, orderDate: null, status: \Inc\Enums\Enrollment\EnrollmentStatus::Active,
				enrolledAt: '2026-01-01', enrolledByUserId: null, expelledAt: null,
				expelledByUserId: null, expelReason: null,
				createdAt: '2026-01-01', updatedAt: '2026-01-01',
			),
		) );

		$shell = $this->service->shell( 9, $this->row( 2, 200 ) );

		self::assertSame( 'Python с нуля', $shell['course_title'] );
		self::assertSame( '', $shell['module_label'] );
		self::assertNull( $shell['course_progress'] );
		self::assertSame( 'Морозов Иван', $shell['student_name'] );
		self::assertSame( 'Ученик · 9 А', $shell['student_role'] );
	}

	public function test_open_course_preserves_program_order_and_gate(): void {
		$this->arrangeProgram( 'open' );
		$this->records->method( 'findByStudent' )->willReturn( array() );

		$shell = $this->service->shell( 9, $this->row( 2, 200 ) );

		// Следующий после gl=2 — gl=3; гейт замокан как Locked.
		self::assertSame( 3, $shell['next_lesson']['group_lesson_id'] );
		self::assertFalse( $shell['next_lesson']['available'] );
	}

	public function test_next_lesson_uses_only_open_meetings_in_chronological_order(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'access_mode' => 'scheduled' ) );
		$row = static fn( int $id, int $day ): GroupLessonDTO => GroupLessonDTO::fromArray( array(
			'id' => $id, 'position' => $id, 'group_id' => 1, 'lesson_id' => 100 + $id, 'scheduled_at' => "2026-09-{$day} 10:00:00",
		) );
		$current = $row( 2, 10 );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$row( 1, 15 ), $current, $this->row( 3, 300 ), $row( 4, 12 ), $row( 5, 11 ),
		) );
		$this->gate->method( 'resolveLessons' )->willReturn( array( 1 => GateState::Available, 4 => GateState::Available, 5 => GateState::Locked ) );
		self::assertSame( 4, $this->service->shell( 9, $current )['next_lesson']['group_lesson_id'] );
		self::assertNull( $this->service->shell( 9, $row( 1, 15 ) )['next_lesson'] );
	}

	public function test_shell_next_lesson_null_for_last(): void {
		$this->arrangeProgram();
		$this->records->method( 'findByStudent' )->willReturn( array() );

		self::assertNull( $this->service->shell( 9, $this->row( 4, 400 ) )['next_lesson'] );
	}

	/* ── Teacher-режим (Этап 2, ★): studentPersonId=0 — без ученика/прогресса ── */

	/** Как arrangeProgram(), но БЕЗ стаба gate/progress — тест сам проверяет, что их не зовут. */
	private function arrangeProgramWithoutGateOrProgressStub(): void {
		$this->groups->method( 'findById' )->with( 1 )
			->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'course_id' => 77 ) );

		$this->courses->method( 'get' )->with( 77 )->willReturn( new CourseDTO(
			id: 77, subjectKey: 'inf', title: 'Python с нуля', descriptionHtml: '',
			modules: array(
				new ModuleDTO( 'm1', 'Начала', array( 100, 200 ) ),
				new ModuleDTO( 'm2', 'Циклы', array( 300 ) ),
			),
			authorId: 1, status: 'publish',
		) );

		$this->groupLessons->method( 'listByGroup' )->with( 1 )->willReturn( array(
			$this->row( 1, 100 ),
			$this->row( 2, 200 ),
			$this->row( 3, 300 ),
		) );

		$this->lessons->method( 'get' )->willReturnCallback(
			static fn( int $id ): LessonDTO => new LessonDTO(
				id: $id, subjectKey: 'inf', topic: "Тема {$id}", steps: array(), authorId: 1, status: 'publish'
			)
		);
	}

	public function test_shell_teacher_mode_skips_progress_and_opens_next_lesson(): void {
		$this->arrangeProgramWithoutGateOrProgressStub();
		$this->records->expects( $this->never() )->method( 'findByStudent' );
		$this->gate->expects( $this->never() )->method( 'resolveLesson' );

		$shell = $this->service->shell( 0, $this->row( 2, 200 ) );

		self::assertNull( $shell['course_progress'] );
		self::assertSame( '', $shell['student_name'] );
		// Teacher-режим: гейт всегда открыт — следующий урок доступен.
		self::assertSame( 3, $shell['next_lesson']['group_lesson_id'] );
		self::assertTrue( $shell['next_lesson']['available'] );
	}
}
