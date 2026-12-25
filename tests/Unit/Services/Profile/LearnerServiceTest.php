<?php

declare( strict_types=1 );

namespace Unit\Services\Profile;

use Inc\Contracts\ClockInterface;
use Inc\DTO\Course\AttendanceDTO;
use Inc\DTO\Course\GradebookEntryDTO;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\AttendanceRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Services\Course\EffectiveTeacherResolver;
use Inc\Services\Course\EffectiveWorksResolver;
use Inc\Services\Course\GradebookService;
use Inc\Services\Course\LessonGateResolver;
use Inc\Services\Course\LessonProgressService;
use Inc\Services\Profile\LearnerService;
use PHPUnit\Framework\TestCase;

class LearnerServiceTest extends TestCase {

	private $records;
	private $groups;
	private $groupLessons;
	private $lessons;
	private $gradebook;
	private $attendance;
	private $attempts;
	private $clock;
	private $submissions;
	private $worksResolver;
	private $gate;
	private $progress;
	private $subjects;
	private $rooms;
	private $courses;
	private $effectiveTeacher;
	private $examLock;
	private LearnerService $service;
	private \Inc\Services\Exam\LearnerExamsService $examsService;
	/** @var array<int, array<string, mixed>> События экзаменов, которые отдаёт сервис «Моих экзаменов». */
	private array $examEvents = array();

	/** @var array<string, string> Даты экзаменов из настроек плагина (по ключу предмета). */
	private array $examDates = array();
	/** @var array<int, array<string, mixed>> Карточки экзаменов кабинета. */
	private array $examCards = array();
	private \Inc\Services\Shared\PluginConfig&\PHPUnit\Framework\MockObject\Stub $examConfig;

	protected function setUp(): void {
		parent::setUp();
		$this->records      = $this->createMock( StudentRecordRepository::class );
		$this->groups       = $this->createMock( GroupsRepository::class );
		$this->groupLessons = $this->createMock( GroupLessonRepository::class );
		$this->groups->method( 'findByIds' )->willReturnCallback( function ( array $ids ): array {
			$result = array();
			foreach ( $ids as $id ) { $result[ $id ] = $this->groups->findById( $id ); }
			return $result;
		} );
		$this->groupLessons->method( 'listByGroups' )->willReturnCallback( function ( array $ids ): array {
			$result = array();
			foreach ( $ids as $id ) { $result[ $id ] = $this->groupLessons->listByGroup( $id ); }
			return $result;
		} );
		$this->lessons      = $this->createMock( LessonManager::class );
		$this->courses      = $this->createMock( CourseManager::class );
		$this->gradebook    = $this->createMock( GradebookService::class );
		$this->attendance   = $this->createMock( AttendanceRepository::class );
		$this->attempts     = $this->createMock( AssessmentAttemptRepository::class );
		$this->clock        = $this->createMock( ClockInterface::class );
		$this->clock->method( 'now' )->willReturn( '2026-05-20 10:00:00' );
		// Не стабим дефолт на listByStudentAndGroupLesson/resolve — PHPUnit сам возвращает []
		// для нестабленных вызовов (тип возврата array); так тестовые overrides не глушатся.
		$this->submissions   = $this->createMock( SubmissionRepository::class );
		$this->worksResolver = $this->createMock( EffectiveWorksResolver::class );
		$this->gate          = $this->createMock( LessonGateResolver::class );
		$this->progress      = $this->createMock( LessonProgressService::class );
		$this->subjects      = $this->createMock( SubjectRepository::class );
		$this->rooms         = $this->createMock( RoomRepository::class );
		$this->rooms->method( 'findAll' )->willReturn( array() );
		$this->gate->method( 'resolveLesson' )->willReturn( \Inc\Enums\Course\GateState::Available );
		$this->effectiveTeacher = $this->createMock( EffectiveTeacherResolver::class );
		$this->examLock         = $this->createMock( \Inc\Services\Assessment\ExamLockService::class );
		// Т14.3: LearnerService — фасад над секциями; собираем реальные секции из моков,
		// чтобы тесты по-прежнему проверяли сквозную сборку кабинета.
		$contextBuilder = new \Inc\Services\Profile\Learner\LearnerContextBuilder(
			$this->records, $this->groups, $this->groupLessons, $this->lessons, $this->courses,
			$this->subjects, $this->rooms, $this->clock, $this->effectiveTeacher,
			$this->progress, $this->gate, $this->createMock( \Inc\Services\Course\LiveLessonService::class ),
		);
$visibility = $this->createStub( \Inc\Services\Course\LessonVisibilityService::class );
		$visibility->method( 'effectiveVisibility' )->willReturnCallback( static fn( $row ) => $row->visibility );
		$homework = new \Inc\Services\Course\HomeworkDeadlineService( $this->worksResolver, $visibility, $this->groupLessons );

		$this->examsService = $this->createStub( \Inc\Services\Exam\LearnerExamsService::class );
		$this->examsService->method( 'upcomingEvents' )->willReturnCallback( fn (): array => $this->examEvents );
		$this->examsService->method( 'latestApprovedResultCard' )->willReturnCallback( fn (): ?array => $this->examCards[0] ?? null );
		$this->examConfig = $this->createStub( \Inc\Services\Shared\PluginConfig::class );
		$this->examConfig->method( 'examDates' )->willReturnCallback( fn (): array => $this->examDates );
		$this->service = new LearnerService(
			$contextBuilder,
			new \Inc\Services\Profile\Learner\LearnerScheduleSection( $this->submissions, $this->worksResolver, new \Inc\Services\Course\LessonWorkLink( $this->lessons ), $homework, $this->createStub( \Inc\Services\Course\SubmissionService::class ) ),
			new \Inc\Services\Profile\Learner\LearnerPerformanceSection(
				$this->gradebook, $this->attendance, $this->submissions, $this->attempts, new \Inc\Services\Course\LessonWorkLink( $this->lessons ), $homework,
				$this->createStub( \Inc\Services\Course\WorkMarksService::class ), $this->createStub( \Inc\Managers\Assessment\AssessmentManager::class ),
				new \Inc\Services\Assessment\AttemptRevealPolicy( $this->createStub( \Inc\Repositories\WPDBRepositories\ExamParticipationRepository::class ), $this->createStub( \Inc\Repositories\WPDBRepositories\ExamAccessTokenRepository::class ), $this->createStub( \Inc\Services\Exam\ExamResultStatusService::class ) ),
				$this->createStub( \Inc\Services\Course\ContinuationWorkProgressService::class )
			),
			new \Inc\Services\Profile\Learner\LearnerCoursesSection(
				$this->courses, $this->lessons, $this->progress, $this->examLock, $contextBuilder, $this->createStub( \Inc\Managers\Assessment\AssessmentManager::class ),
				$this->createStub( \Inc\Services\Profile\Learner\SelfPacedCourseCatalog::class ),
				$this->createStub( \Inc\Services\Enrollment\SelfPacedAccessPolicy::class ),
			),
			$this->examsService,
			new \Inc\Services\Profile\Learner\ExamCountdownSection( $this->examConfig ),
			new \Inc\Services\Profile\Learner\LearnerHighlightsSection(),
			$this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ),
		);
	}

	public function test_build_aggregates_groups_grades_attendance(): void {
		$this->records->method( 'findActiveByStudent' )->with( 9001 )->willReturn( array(
			(object) array( 'groupId' => 1 ),
		) );
		$this->groups->method( 'findById' )->with( 1 )
			->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf' ) );
		$this->groupLessons->method( 'listByGroup' )->with( 1 )->willReturn( array(
			$this->row( 10, '2026-05-10 09:00:00' ), // прошлое
			$this->row( 11, '2026-05-25 09:00:00' ), // будущее → upcoming
		) );
		$this->lessons->method( 'get' )->willReturn( null );
		$this->gradebook->method( 'forStudent' )->with( 9001 )->willReturn( array(
			new GradebookEntryDTO( 9001, 1, 'work', 5, 'Практика №1', 'practice', 8.0, 10.0, '2026-05-12 12:00:00', 'fraction' ),
		) );
		$this->attendance->method( 'listByStudent' )->with( 9001 )->willReturn( array(
			$this->att( 10, true ),
			$this->att( 11, false ),
		) );

		$d = $this->service->build( 9001 )->toArray();

		self::assertCount( 1, $d['groups'] );
		self::assertSame( 'Г1', $d['groups'][0]['name'] );
		self::assertCount( 1, $d['upcoming'] );
		self::assertCount( 1, $d['grades'] );
		self::assertSame( '8/10', $d['grades'][0]['value'] );
		self::assertSame( 2, $d['attendance']['total'] );
		self::assertSame( 1, $d['attendance']['present'] );
		self::assertSame( 50, $d['attendance']['percent'] );
	}

	public function test_build_empty_when_no_groups(): void {
		$this->records->method( 'findActiveByStudent' )->willReturn( array() );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array() );

		$d = $this->service->build( 9001 )->toArray();

		self::assertSame( array(), $d['groups'] );
		self::assertNull( $d['attendance']['percent'] );
	}

	/* ── T12.2 (D13): per-work дедлайны ──────────────────────────────────── */

	public function test_build_marks_past_due_work_as_overdue_but_keeps_it(): void {
		$this->records->method( 'findActiveByStudent' )->with( 9001 )->willReturn( array(
			(object) array( 'groupId' => 1 ),
		) );
		$this->groups->method( 'findById' )->with( 1 )
			->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf' ) );
		// now = '2026-05-20 10:00:00' (setUp) — дедлайн в прошлом.
		$this->groupLessons->method( 'listByGroup' )->with( 1 )->willReturn( array(
			$this->row( 10, '2026-05-10 09:00:00', '2026-05-15 12:00:00' ),
		) );
		$this->lessons->method( 'get' )->willReturn( null );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array() );

		$work = new \Inc\DTO\Course\WorkDTO(
			id: 501, subjectKey: 'inf', title: 'Практика №1', workType: \Inc\Enums\Course\WorkType::Practice,
			itemIds: array(), instructions: '', authorId: 1, status: 'publish',
		);
		$this->worksResolver->method( 'resolve' )->willReturn( array( $work ) );

		$d = $this->service->build( 9001 )->toArray();

		self::assertCount( 1, $d['deadlines'] );
		self::assertSame( 'Практика №1', $d['deadlines'][0]['topic'] );
		self::assertTrue( $d['deadlines'][0]['overdue'] );
	}

	public function test_build_hides_deadline_for_already_submitted_work(): void {
		$this->records->method( 'findActiveByStudent' )->willReturn( array(
			(object) array( 'groupId' => 1 ),
		) );
		$this->groups->method( 'findById' )
			->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->row( 10, '2026-05-10 09:00:00', '2026-05-25 12:00:00' ),
		) );
		$this->lessons->method( 'get' )->willReturn( null );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array() );

		$work = new \Inc\DTO\Course\WorkDTO(
			id: 501, subjectKey: 'inf', title: 'Практика №1', workType: \Inc\Enums\Course\WorkType::Practice,
			itemIds: array(), instructions: '', authorId: 1, status: 'publish',
		);
		$this->worksResolver->method( 'resolve' )->willReturn( array( $work ) );
		$this->submissions->method( 'listByGroupLessons' )->with( array( 10 ), 9001 )->willReturn( array( 10 => array( $this->submission( 501 ) ) ) );

		$d = $this->service->build( 9001 )->toArray();

		self::assertSame( array(), $d['deadlines'] );
	}

	/** Сдача с агрегатом вердиктов (`task_id => {verdict}`) и числом израсходованных попыток. */
	private function submittedWithVerdicts( int $workId, array $verdicts, int $attempts = 1 ): \Inc\DTO\Course\SubmissionDTO {
		return new \Inc\DTO\Course\SubmissionDTO(
			id: 1, studentPersonId: 9001, groupLessonId: 10, workId: $workId,
			workType: \Inc\Enums\Course\WorkType::Homework, taskId: null, answerText: (string) wp_json_encode( $verdicts ),
			attachmentId: null, dueAt: null, status: \Inc\Enums\Course\SubmissionStatus::Graded,
			score: null, maxScore: null, feedback: null, gradedByUserId: null,
			submittedAt: '2026-05-12 10:00:00', gradedAt: null, createdAt: '', updatedAt: '', attemptCount: $attempts,
		);
	}

	/** @return array<string, mixed>[] Дедлайны ученика с одной сданной домашней работой на двух заданиях */
	private function deadlinesForSubmittedHomework( array $verdicts, string $due = '2026-05-25 12:00:00', int $maxAttempts = 0, int $attempts = 1 ): array {
		$this->records->method( 'findActiveByStudent' )->willReturn( array( (object) array( 'groupId' => 1 ) ) );
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->row( 10, '2026-05-10 09:00:00', $due ) ) );
		$this->lessons->method( 'get' )->willReturn( null );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array() );
		$work = new \Inc\DTO\Course\WorkDTO(
			id: 501, subjectKey: 'inf', title: 'ДЗ №1', workType: \Inc\Enums\Course\WorkType::Homework,
			itemIds: array( 101, 102 ), instructions: '', authorId: 1, status: 'publish', maxAttempts: $maxAttempts,
		);
		$this->worksResolver->method( 'resolve' )->willReturn( array( $work ) );
		$this->submissions->method( 'listByGroupLessons' )->willReturn( array( 10 => array( $this->submittedWithVerdicts( 501, $verdicts, $attempts ) ) ) );

		return $this->service->build( 9001 )->toArray()['deadlines'];
	}

	/** Сданная, но не полностью верная работа остаётся в дедлайнах: «Осталось: N из M». */
	public function test_partly_wrong_submitted_homework_stays_in_deadlines_with_remaining_count(): void {
		$deadlines = $this->deadlinesForSubmittedHomework( array( 101 => array( 'verdict' => 'correct' ), 102 => array( 'verdict' => 'incorrect' ) ) );

		self::assertCount( 1, $deadlines );
		self::assertSame( 1, $deadlines[0]['remaining'] );
		self::assertSame( 2, $deadlines[0]['total'] );
		self::assertSame( 102, $deadlines[0]['first_task_id'] );
	}

	public function test_task_without_verdict_counts_as_unsolved(): void {
		$deadlines = $this->deadlinesForSubmittedHomework( array( 101 => array( 'verdict' => 'correct' ) ) );

		self::assertSame( 1, $deadlines[0]['remaining'] );
		self::assertSame( 102, $deadlines[0]['first_task_id'] );
	}

	public function test_fully_correct_submitted_homework_leaves_deadlines(): void {
		self::assertSame( array(), $this->deadlinesForSubmittedHomework( array( 101 => array( 'verdict' => 'correct' ), 102 => array( 'verdict' => 'correct' ) ) ) );
	}

	/** Срок вышел или попытки закончились — работу из дедлайнов убираем. */
	public function test_submitted_homework_leaves_deadlines_when_past_due_or_attempts_are_over(): void {
		$wrong = array( 101 => array( 'verdict' => 'incorrect' ), 102 => array( 'verdict' => 'incorrect' ) );

		self::assertSame( array(), $this->deadlinesForSubmittedHomework( $wrong, '2026-05-10 12:00:00' ) );
	}

	public function test_submitted_homework_leaves_deadlines_when_attempts_are_exhausted(): void {
		$wrong = array( 101 => array( 'verdict' => 'incorrect' ), 102 => array( 'verdict' => 'incorrect' ) );

		self::assertSame( array(), $this->deadlinesForSubmittedHomework( $wrong, '2026-05-25 12:00:00', 2, 2 ) );
	}

	public function test_build_lists_missed_homework_due_at_next_lesson(): void {
		$this->records->method( 'findActiveByStudent' )->willReturn( array(
			(object) array( 'groupId' => 1 ),
		) );
		$this->groups->method( 'findById' )
			->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf' ) );
		// now = '2026-05-20 10:00:00': ДЗ занятия 10-го без дедлайна — срок к занятию 17-го.
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->row( 10, '2026-05-10 09:00:00' ),
			$this->row( 11, '2026-05-17 09:00:00' ),
		) );
		$this->lessons->method( 'get' )->willReturn( null );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array( $this->att( 10, false ) ) );

		$work = new \Inc\DTO\Course\WorkDTO(
			id: 501, subjectKey: 'inf', title: 'ДЗ №1', workType: \Inc\Enums\Course\WorkType::Homework,
			itemIds: array( 1, 2 ), instructions: '', authorId: 1, status: 'publish',
		);
		$this->worksResolver->method( 'resolve' )->willReturnCallback(
			static fn( $row ) => 10 === $row->id ? array( $work ) : array()
		);

		$d = $this->service->build( 9001 )->toArray();

		self::assertCount( 1, $d['grades'] );
		self::assertSame( 'missed', $d['grades'][0]['display'] );
		self::assertSame( '2026-05-17 09:00:00', $d['grades'][0]['due_at'] );
		self::assertSame( '2026-05-17 09:00:00', $d['deadlines'][0]['due_at'] );
		self::assertTrue( $d['deadlines'][0]['overdue'] );
		self::assertSame( array(), $d['recent'] );

		// «Мои оценки» группируют по занятию, карточка — с прочерками по заданиям.
		self::assertSame( 10, $d['grades'][0]['group_lesson_id'] );
		self::assertSame( 'ДЗ', $d['grades'][0]['badge'] );
		self::assertSame( array( 'missed', 'missed' ), $d['grades'][0]['marks'] );

		// Строка посещаемости несёт группу и работы занятия.
		self::assertSame( 'Г1', $d['attendance']['rows'][0]['group_name'] );
		self::assertSame( 'missed', $d['attendance']['rows'][0]['works'][0]['display'] );
	}

	private function submission( int $workId ): \Inc\DTO\Course\SubmissionDTO {
		return new \Inc\DTO\Course\SubmissionDTO(
			id: 1, studentPersonId: 9001, groupLessonId: 10, workId: $workId,
			workType: \Inc\Enums\Course\WorkType::Practice, taskId: null, answerText: 'x',
			attachmentId: null, dueAt: null, status: \Inc\Enums\Course\SubmissionStatus::Submitted,
			score: null, maxScore: null, feedback: null, gradedByUserId: null,
			submittedAt: '2026-05-12 10:00:00', gradedAt: null, createdAt: '', updatedAt: '',
		);
	}

	private function row( int $id, string $scheduledAt, ?string $homeworkDueAt = null, ?int $lessonId = null ): GroupLessonDTO {
		return new GroupLessonDTO(
			id: $id, groupId: 1, lessonId: $lessonId, position: 0, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: $scheduledAt, endsAt: null, isPinned: false, teacherUserId: null, visibility: 'open',
			openedAt: null, homeworkDueAt: $homeworkDueAt, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, label: 'Тема ' . $id,
		);
	}

	/** Ученик с одной группой и занятиями в указанные даты (время 09:00). @param string[] $dates */
	private function arrangeFutureLessons( array $dates ): void {
		$this->records->method( 'findActiveByStudent' )->willReturn( array( (object) array( 'groupId' => 1 ) ) );
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf' ) );
		$id   = 10;
		$rows = array();
		foreach ( $dates as $date ) {
			$rows[] = $this->row( $id++, $date . ' 09:00:00' );
		}
		$this->groupLessons->method( 'listByGroup' )->willReturn( $rows );
		$this->lessons->method( 'get' )->willReturn( null );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array() );
	}

	/** @return array<string, mixed> */
	private function examEvent( int $eventId, string $date, string $start ): array {
		return array(
			'kind' => 'exam', 'event_id' => $eventId, 'title' => 'Пробный ЕГЭ', 'date' => $date, 'start' => $start, 'end' => '13:55',
			'room' => null, 'room_name' => null, 'state' => 'registered', 'deadline' => null, 'group_name' => 'Экзамен', 'topic' => 'Пробный ЕГЭ',
		);
	}

	public function test_exam_event_is_merged_into_upcoming_in_time_order(): void {
		$this->arrangeFutureLessons( array( '2026-05-21', '2026-05-23' ) );
		$this->examEvents = array( $this->examEvent( 5, '2026-05-22', '10:00' ) );

		$upcoming = $this->service->build( 9001 )->toArray()['upcoming'];

		self::assertSame( array( '2026-05-21', '2026-05-22', '2026-05-23' ), array_column( $upcoming, 'date' ) );
		self::assertSame( 'exam', $upcoming[1]['kind'] );
		self::assertSame( 5, $upcoming[1]['event_id'] );
		self::assertSame( 'Экзамен', $upcoming[1]['group_name'], 'Поля, которые читает строка расписания, на месте.' );
	}

	public function test_exam_and_lesson_on_one_day_are_ordered_by_start_time(): void {
		$this->arrangeFutureLessons( array( '2026-05-22' ) ); // занятие в 09:00
		$this->examEvents = array( $this->examEvent( 5, '2026-05-22', '08:30' ) );

		$upcoming = $this->service->build( 9001 )->toArray()['upcoming'];

		self::assertSame( array( 'exam', 'group' ), array( $upcoming[0]['kind'], $upcoming[1]['kind'] ?? null ), 'Экзамен в 08:30 раньше занятия в 09:00.' );
	}

	public function test_upcoming_still_limited_to_six(): void {
		$this->arrangeFutureLessons( array( '2026-05-21', '2026-05-22', '2026-05-23', '2026-05-24', '2026-05-25', '2026-05-26', '2026-05-27' ) );
		$this->examEvents = array( $this->examEvent( 5, '2026-05-20', '15:00' ), $this->examEvent( 6, '2026-05-28', '10:00' ) );

		$upcoming = $this->service->build( 9001 )->toArray()['upcoming'];

		self::assertCount( 6, $upcoming, 'Слияние не раздувает ленту сверх шести.' );
		self::assertSame( 'exam', $upcoming[0]['kind'], 'Ближайшее событие — экзамен 20 мая.' );
		self::assertNotContains( '2026-05-28', array_column( $upcoming, 'date' ), 'Дальний экзамен вытеснен обрезкой после сортировки, а не до неё.' );
	}
	/* ── T14.13: вход в плеер из «Мои курсы» ─────────────────────────────── */

	public function test_build_lessons_carry_player_url_and_status(): void {
		$this->records->method( 'findActiveByStudent' )->with( 9001 )->willReturn( array(
			(object) array( 'groupId' => 1 ),
		) );
		$this->groups->method( 'findById' )->with( 1 )
			->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf' ) );
		$this->groupLessons->method( 'listByGroup' )->with( 1 )->willReturn( array(
			$this->row( 10, '2026-05-10 09:00:00', null, 500 ), // с контентом → плеер
			$this->row( 11, '2026-05-25 09:00:00' ),            // без lessonId → без плеера
		) );
		$this->lessons->method( 'get' )->willReturn( null );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array() );
		$this->progress->method( 'isLessonCompleted' )->with( 9001, 10 )->willReturn( true );

		$lessons = $this->service->build( 9001 )->toArray()['lessons'];
		$byId    = array_column( $lessons, null, 'group_lesson_id' );

		self::assertSame( 'done', $byId[10]['status'] );
		self::assertStringContainsString( 'gid=1', $byId[10]['player_url'] );
		self::assertStringContainsString( 'gl=10', $byId[10]['player_url'] );
		self::assertSame( '', $byId[11]['player_url'] );
		self::assertSame( '', $byId[11]['status'] );
	}

	private function att( int $glid, bool $present ): AttendanceDTO {
		return new AttendanceDTO( 1, $glid, 9001, $present, 99, '2026-05-10 12:00:00' );
	}

	/* ── №1 (D17.1): recency-сортировка «Мои курсы» ──────────────────────── */

	public function test_courses_sorted_by_recent_activity_first(): void {
		// Порядок зачисления: сначала группа 1, затем 2.
		$this->records->method( 'findActiveByStudent' )->willReturn( array(
			(object) array( 'groupId' => 1 ),
			(object) array( 'groupId' => 2 ),
		) );
		$this->groups->method( 'findById' )->willReturnCallback(
			fn( int $id ) => (object) array( 'id' => $id, 'name' => 'Г' . $id, 'subject_key' => 'inf' )
		);
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );
		$this->courses->method( 'get' )->willReturn( null );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array() );
		// Группа 2 — более свежая активность, чем 1.
		$this->progress->method( 'latestActivityByStudent' )->with( 9001 )->willReturn( array(
			1 => '2026-05-01 10:00:00',
			2 => '2026-05-19 10:00:00',
		) );

		$courses = $this->service->build( 9001 )->toArray()['courses'];

		self::assertSame( 2, $courses[0]['id'] );
		self::assertSame( 1, $courses[1]['id'] );
	}

	public function test_courses_without_activity_keep_enrollment_order(): void {
		$this->records->method( 'findActiveByStudent' )->willReturn( array(
			(object) array( 'groupId' => 1 ),
			(object) array( 'groupId' => 2 ),
		) );
		$this->groups->method( 'findById' )->willReturnCallback(
			fn( int $id ) => (object) array( 'id' => $id, 'name' => 'Г' . $id, 'subject_key' => 'inf' )
		);
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );
		$this->courses->method( 'get' )->willReturn( null );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array() );
		$this->progress->method( 'latestActivityByStudent' )->willReturn( array() );

		$courses = $this->service->build( 9001 )->toArray()['courses'];

		self::assertSame( 1, $courses[0]['id'] );
		self::assertSame( 2, $courses[1]['id'] );
	}

	/* ── №2 (D17.2): открытые группы вне блока групп, но остаются курсами ── */

	public function test_shared_group_is_hidden_but_its_lesson_remains_available(): void {
		$this->records->method( 'findActiveByStudent' )->willReturn( array( (object) array( 'groupId' => 1 ) ) );
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 1, 'name' => 'Общая группа', 'subject_key' => 'inf', 'is_shared' => 1 ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->row( 11, '2026-05-25 09:00:00' ) ) );
		$data = $this->service->build( 9001 )->toArray();
		self::assertSame( array(), $data['groups'] );
		self::assertCount( 1, $data['lessons'] );
		self::assertSame( '', $data['lessons'][0]['group_name'] );
		self::assertCount( 1, $data['courses'] );
		self::assertSame( '', $data['courses'][0]['code'] );
	}

	public function test_open_groups_hidden_from_groups_but_kept_as_courses(): void {
		$this->records->method( 'findActiveByStudent' )->willReturn( array(
			(object) array( 'groupId' => 1 ),
			(object) array( 'groupId' => 2 ),
		) );
		$this->groups->method( 'findById' )->willReturnCallback(
			fn( int $id ) => (object) array(
				'id'          => $id,
				'name'        => 'Г' . $id,
				'subject_key' => 'inf',
				'access_mode' => 2 === $id ? 'open' : 'scheduled',
			)
		);
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );
		$this->courses->method( 'get' )->willReturn( null );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array() );

		$d = $this->service->build( 9001 )->toArray();

		// В блоке групп — только не-open (Г1).
		self::assertCount( 1, $d['groups'] );
		self::assertSame( 'Г1', $d['groups'][0]['name'] );
		// Курсы — оба; открытая группа помечена бейджем open.
		self::assertCount( 2, $d['courses'] );
		$open = array_values( array_filter( $d['courses'], static fn( $c ) => 2 === $c['id'] ) )[0];
		self::assertTrue( $open['open'] );
	}

	private function arrangeOneGroup(): void {
		$this->records->method( 'findActiveByStudent' )->willReturn( array( (object) array( 'groupId' => 1 ) ) );
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf_ege' ) );
		$this->subjects->method( 'getByKey' )->willReturn( new \Inc\DTO\Subject\SubjectDTO( key: 'inf_ege', name: 'Информатика ЕГЭ' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );
		$this->gradebook->method( 'forStudent' )->willReturn( array() );
		$this->attendance->method( 'listByStudent' )->willReturn( array() );
	}

	/** «До экзамена» по предмету группы: дата из настроек плагина, в ответе кабинета — `exam_countdown`. */
	public function test_dashboard_carries_exam_countdown_for_group_subject(): void {
		$this->arrangeOneGroup();
		$this->examDates = array( 'inf_ege' => '2999-06-02 10:00' );

		$countdown = $this->service->build( 9001 )->toArray()['exam_countdown'];

		self::assertCount( 1, $countdown );
		self::assertSame( 'inf_ege', $countdown[0]['subject_key'] );
		self::assertFalse( $countdown[0]['urgent'] );
	}

	public function test_dashboard_has_no_countdown_without_date_and_no_highlights_for_regular_accounts(): void {
		$this->arrangeOneGroup();

		$data = $this->service->build( 9001 )->toArray();

		self::assertSame( array(), $data['exam_countdown'] );
		self::assertNull( $data['highlights'] );
	}

	/** Дополнительные плитки — пилот: видны только смотрящему из списка (тестовый аккаунт). */
	public function test_highlights_are_built_for_the_pilot_account(): void {
		$this->arrangeOneGroup();
		$GLOBALS['_fs_test_user_id']  = 117;
		$viewer                       = new \WP_User();
		$viewer->ID                   = 117;
		$viewer->user_login           = 'belova2024';
		$GLOBALS['_fs_test_userdata'] = array( 117 => $viewer );
		$this->examCards = array( array( 'title' => 'Пробник', 'result' => array( 'primary' => 18, 'primary_max' => 29, 'secondary' => 72, 'grade' => null ), 'approved_at' => '2027-04-01 10:00:00' ) );

		try {
			$data = $this->service->build( 9001 )->toArray();
		} finally {
			unset( $GLOBALS['_fs_test_user_id'], $GLOBALS['_fs_test_userdata'] );
		}

		self::assertSame( 0, $data['highlights']['streak'] );
		self::assertSame( 0, $data['highlights']['to_fix'] );
		self::assertSame( '72', $data['highlights']['last_result']['value'] );
	}

	public function test_default_tile_payload_covers_all_subjects_and_to_fix_uses_full_deadline_list(): void {
		$context = $this->createStub( \Inc\Services\Profile\Learner\LearnerContextBuilder::class );
		$groups = array(
			array( 'subject_key' => 'inf_ege', 'subject' => 'Информатика ЕГЭ' ),
			array( 'subject_key' => 'python', 'subject' => 'Python', 'access_mode' => 'open' ),
			array( 'subject_key' => 'inf_oge', 'subject' => 'Информатика ОГЭ' ),
			array( 'subject_key' => 'python', 'subject' => 'Python' ),
		);
		$lessons = array(
			array( 'group_id' => 0, 'date' => '2026-10-31', 'scheduled_at' => '2026-10-31 10:00:00' ),
			array( 'group_id' => 1, 'date' => '2026-10-31', 'scheduled_at' => '2026-10-31 18:00:00' ),
			array( 'group_id' => 2, 'date' => '2026-11-01', 'scheduled_at' => '2026-11-01 10:00:00' ),
		);
		$context->method( 'build' )->willReturn( new \Inc\DTO\Profile\LearnerContextDTO( $groups, array(), $lessons, array(), array(), '2026-10-31 12:00:00' ) );
		$schedule = $this->createMock( \Inc\Services\Profile\Learner\LearnerScheduleSection::class );
		$schedule->expects( self::once() )->method( 'workOverview' )->with( self::anything(), 9001, 5 )->willReturn( array( 'homework' => array( 'status' => 'empty' ), 'works' => array() ) );
		$schedule->method( 'deadlines' )->willReturn( array_fill( 0, 8, array( 'remaining' => 2 ) ) );
		$performance = $this->createStub( \Inc\Services\Profile\Learner\LearnerPerformanceSection::class );
		$performance->method( 'attendance' )->willReturn( array( 'rows' => array() ) );
		$service = new LearnerService(
			$context, $schedule, $performance,
			$this->createStub( \Inc\Services\Profile\Learner\LearnerCoursesSection::class ),
			$this->examsService,
			$this->createStub( \Inc\Services\Profile\Learner\ExamCountdownSection::class ),
			new \Inc\Services\Profile\Learner\LearnerHighlightsSection(),
			$this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ),
		);
		$data = $service->build( 9001 )->toArray();
		self::assertCount( 6, $data['deadlines'] );
		self::assertSame( 16, $data['to_fix'] );
		self::assertSame( array( 'inf_ege', 'python', 'inf_oge' ), array_column( $data['home_subjects'], 'key' ) );
		self::assertSame( array( true, false, true ), array_column( $data['home_subjects'], 'exam' ) );
	}


	public function test_context_consumes_batch_facts_without_per_lesson_fallback(): void {
		$row = $this->row( 10, '2026-05-10 09:00:00', null, 7 );
		$this->records->method( 'findActiveByStudent' )->willReturn( array( (object) array( 'groupId' => 1 ) ) );
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $row ) );
		$this->progress->expects( $this->once() )->method( 'completedLessons' )->with( 9001, array( $row ) )->willReturn( array( 10 => false ) );
		$this->progress->expects( $this->never() )->method( 'isLessonCompleted' );
		$this->gate->expects( $this->once() )->method( 'resolveLessons' )->with( 9001, array( $row ) )->willReturn( array( 10 => \Inc\Enums\Course\GateState::Available ) );
		$this->gate->expects( $this->never() )->method( 'resolveLesson' );
		$this->effectiveTeacher->expects( $this->once() )->method( 'forLessons' )->with( array( $row ) )->willReturn( array( 10 => null ) );
		$this->effectiveTeacher->expects( $this->never() )->method( 'forLesson' );
		self::assertIsArray( $this->service->build( 9001 )->toArray() );
	}

	public function test_multiple_groups_share_one_progress_gate_and_submission_batch_without_other_students_individual_rows(): void {
		$first = $this->row( 10, '2026-05-10 09:00:00', null, 7 );
		$second = GroupLessonDTO::fromArray( array( 'id' => 20, 'group_id' => 2, 'lesson_id' => 8, 'position' => 0, 'scheduled_at' => '2026-05-11 09:00:00', 'visibility' => 'open' ) );
		$own = GroupLessonDTO::fromArray( array( 'id' => 21, 'group_id' => 2, 'lesson_id' => 8, 'position' => 1, 'kind' => 'individual', 'student_person_id' => 9001, 'scheduled_at' => '2026-05-12 09:00:00', 'visibility' => 'open' ) );
		$other = GroupLessonDTO::fromArray( array( 'id' => 22, 'group_id' => 2, 'lesson_id' => 8, 'position' => 2, 'kind' => 'individual', 'student_person_id' => 9002, 'scheduled_at' => '2026-05-12 09:00:00', 'visibility' => 'open' ) );
		$this->records->method( 'findActiveByStudent' )->willReturn( array( (object) array( 'groupId' => 1 ), (object) array( 'groupId' => 2 ) ) );
		$this->groups->method( 'findById' )->willReturnCallback( static fn( int $id ): object => (object) array( 'id' => $id, 'name' => 'Группа ' . $id, 'subject_key' => 'inf' ) );
		$this->groupLessons->method( 'listByGroup' )->willReturnMap( array( array( 1, false, array( $first ) ), array( 2, false, array( $second, $own, $other ) ) ) );
		$visible = array( $first, $second, $own );
		$this->progress->expects( self::once() )->method( 'completedLessons' )->with( 9001, $visible )->willReturn( array( 10 => true, 20 => false, 21 => false ) );
		$this->gate->expects( self::once() )->method( 'resolveLessons' )->with( 9001, $visible )->willReturn( array_fill_keys( array( 10, 20, 21 ), \Inc\Enums\Course\GateState::Available ) );
		$this->effectiveTeacher->expects( self::once() )->method( 'forLessons' )->with( $visible )->willReturn( array_fill_keys( array( 10, 20, 21 ), null ) );
		$this->progress->expects( self::never() )->method( 'isLessonCompleted' );
		$this->gate->expects( self::never() )->method( 'resolveLesson' );
		$this->submissions->expects( self::once() )->method( 'listByGroupLessons' )->with( array( 10, 20, 21 ), 9001 )->willReturn( array() );
		$data = $this->service->build( 9001 )->toArray();
		self::assertSame( array( 21, 20, 10 ), array_column( $data['lessons'], 'group_lesson_id' ) );
		self::assertSame( array( 'available', 'available', 'done' ), array_column( $data['lessons'], 'status' ) );
	}

	public function test_service_membership_keeps_course_context_but_never_replaces_primary_widgets_or_schedule(): void {
		$groups = array(
			1 => array( 'id' => 1, 'subject_key' => 'inf_ege', 'subject' => 'Информатика', 'access_mode' => 'scheduled' ),
			2 => array( 'id' => 2, 'subject_key' => 'python', 'subject' => 'Курс', 'access_mode' => 'open', 'self_paced_course_id' => 77 ),
			3 => array( 'id' => 3, 'subject_key' => 'shared', 'subject' => 'Общая', 'access_mode' => 'scheduled', 'is_shared' => true ),
		);
		$lessons = array( array( 'group_id' => 1, 'scheduled_at' => '2026-11-06 12:00:00' ), array( 'group_id' => 2, 'scheduled_at' => '2026-11-06 12:00:00' ), array( 'group_id' => 3, 'scheduled_at' => '2026-11-06 12:00:00' ) );
		$context = $this->createStub( \Inc\Services\Profile\Learner\LearnerContextBuilder::class );
		$context->method( 'build' )->willReturn( new \Inc\DTO\Profile\LearnerContextDTO( $groups, array(), $lessons, array(), array(), '2026-11-05 12:00:00' ) );
		$countdown = $this->createMock( \Inc\Services\Profile\Learner\ExamCountdownSection::class );
		$countdown->expects( self::once() )->method( 'forGroups' )->with( array( 1 => $groups[1] ), '2026-11-05 12:00:00' )->willReturn( array() );
		$ranking = $this->createMock( \Inc\Services\Profile\Learner\LearnerRankingSection::class );
		$ranking->expects( self::once() )->method( 'forGroups' )->with( 9001, array( 1 => $groups[1] ), '2026-11-05 12:00:00' )->willReturn( array() );
		$courses = $this->createMock( \Inc\Services\Profile\Learner\LearnerCoursesSection::class );
		$courses->expects( self::once() )->method( 'buildCourses' )->with( $groups, array(), array(), array(), 9001, false )->willReturn( array() );
		$schedule = new \Inc\Services\Profile\Learner\LearnerScheduleSection( $this->submissions, $this->worksResolver, new \Inc\Services\Course\LessonWorkLink( $this->lessons ), new \Inc\Services\Course\HomeworkDeadlineService( $this->worksResolver, $this->createStub( \Inc\Services\Course\LessonVisibilityService::class ), $this->groupLessons ), $this->createStub( \Inc\Services\Course\SubmissionService::class ) );
		$performance = $this->createStub( \Inc\Services\Profile\Learner\LearnerPerformanceSection::class );
		$performance->method( 'attendance' )->willReturn( array( 'rows' => array() ) );
		$service = new LearnerService( $context, $schedule, $performance, $courses, $this->examsService, $countdown, new \Inc\Services\Profile\Learner\LearnerHighlightsSection(), $ranking );
		$data = $service->build( 9001 )->toArray();
		self::assertSame( array( 1 ), array_column( $data['groups'], 'id' ) );
		self::assertSame( array( 'inf_ege' ), array_column( $data['home_subjects'], 'key' ) );
		self::assertSame( array( 1, 3 ), array_column( $data['lessons'], 'group_id' ) );
		self::assertSame( array( 1, 3 ), array_column( $data['upcoming'], 'group_id' ) );
	}

	public function test_service_attendance_does_not_change_learner_attendance_totals(): void {
		$this->records->method( 'findActiveByStudent' )->willReturn( array( (object) array( 'groupId' => 1 ), (object) array( 'groupId' => 2 ) ) );
		$this->groups->method( 'findById' )->willReturnCallback( static fn( int $id ): object => (object) array( 'id' => $id, 'name' => 'Группа', 'subject_key' => 'inf', 'self_paced_course_id' => 2 === $id ? 77 : null ) );
		$this->groupLessons->method( 'listByGroup' )->willReturnCallback( static fn( int $id ): array => array( GroupLessonDTO::fromArray( array( 'id' => $id, 'group_id' => $id, 'position' => 1, 'scheduled_at' => '2026-05-10 12:00:00' ) ) ) );
		$this->attendance->method( 'listByStudent' )->willReturn( array( $this->att( 1, true ), $this->att( 2, false ) ) );
		$data = $this->service->build( 9001 )->toArray();
		self::assertSame( 1, $data['attendance']['total'] );
		self::assertSame( 100, $data['attendance']['percent'] );
		self::assertCount( 1, $data['attendance']['rows'] );
	}
}
