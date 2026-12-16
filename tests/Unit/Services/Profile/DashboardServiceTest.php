<?php

declare( strict_types=1 );

namespace Unit\Services\Profile;

use Inc\Contracts\ClockInterface;
use Inc\Enums\Access\Capability;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Services\Exam\ExamAccessGuard;
use Inc\Services\Exam\ExamTime;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\LessonDTO;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Repositories\WPDBRepositories\SubstitutionRepository;
use Inc\Services\Profile\DashboardService;
use PHPUnit\Framework\TestCase;

class DashboardServiceTest extends TestCase {

	private $groups;
	private $groupLessons;
	private $lessons;
	private $records;
	private $submissions;
	private $substitutions;
	private $persons;
	private $rooms;
	private $clock;
	private $examSessions;
	private $examGuard;
	private $calendar;
	private DashboardService $service;

	public function test_schedule_groups_preserve_shared_and_filter_service_group_even_for_office(): void {
		$this->groups->method( 'findAll' )->willReturn( array(
			(object) array( 'id' => 1, 'is_shared' => 1, 'self_paced_course_id' => null ),
			(object) array( 'id' => 2, 'self_paced_course_id' => 100 ),
		) );
		$method = new \ReflectionMethod( DashboardService::class, 'collectGroups' );
		[$groups] = $method->invoke( $this->service, 99, true, '2026-05-01' );
		self::assertSame( array( 1 ), array_keys( $groups ) );
	}

	public function test_service_substitution_does_not_reintroduce_hidden_group_or_covering_card(): void {
		$this->groups->method( 'findByTeacherId' )->willReturn( array() );
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 7, 'self_paced_course_id' => 100 ) );
		$this->substitutions->method( 'findUpcomingOrActiveBySubstitute' )->willReturn( array(
			new \Inc\DTO\Course\SubstitutionDTO( 1, 7, 42, 99, '2026-05-01', '2026-05-31', null, 3, '2026-05-01 00:00:00' ),
		) );
		$method = new \ReflectionMethod( DashboardService::class, 'collectGroups' );
		self::assertSame( array( array(), array() ), $method->invoke( $this->service, 99, false, '2026-05-10' ) );
	}

	protected function setUp(): void {
		parent::setUp();
		$this->groups        = $this->createMock( GroupsRepository::class );
		$this->groupLessons  = $this->createMock( GroupLessonRepository::class );
		$this->lessons       = $this->createMock( LessonManager::class );
		$this->records       = $this->createMock( StudentRecordRepository::class );
		$this->submissions   = $this->createMock( SubmissionRepository::class );
		$this->substitutions = $this->createMock( SubstitutionRepository::class );
		$this->persons       = $this->createMock( PersonRepository::class );
		$this->rooms         = $this->createMock( RoomRepository::class );
		$this->rooms->method( 'findAll' )->willReturn( array() );
		$this->clock         = $this->createMock( ClockInterface::class );
		$this->examSessions  = $this->createMock( ExamSessionRepository::class );
		$this->calendar      = $this->createMock( \Inc\Services\Group\SessionCalendarService::class );
		$this->examGuard     = $this->createMock( ExamAccessGuard::class );
		$GLOBALS['_fs_test_timezone'] = 'Europe/Moscow';
		$GLOBALS['_test_user_can']     = array();
		$this->service       = new DashboardService(
			$this->groups, $this->groupLessons, $this->lessons,
			$this->records, $this->submissions, $this->substitutions, $this->rooms, $this->clock,
			$this->createMock( SubjectRepository::class ),
			$this->persons,
			$this->createMock( \Inc\Services\Profile\AdminAlertService::class ),
			$this->examSessions,
			$this->examGuard,
			new ExamTime( $this->clock ),
			$this->calendar,
		);
		$this->clock->method( 'now' )->willReturn( '2026-05-20 10:00:00' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_timezone'], $GLOBALS['_test_user_can'] );
		parent::tearDown();
	}

	public function test_aggregates_schedule_worklist_and_stats(): void {
		$this->groups->method( 'findByTeacherId' )->with( 99 )
			->willReturn( array( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf', 'teacher_id' => 99 ) ) );
		$this->substitutions->method( 'findUpcomingOrActiveBySubstitute' )->willReturn( array() );
		$this->substitutions->method( 'findActiveForGroup' )->willReturn( null );
		$this->records->method( 'countActiveByGroup' )->willReturn( 6 );
		$this->lessons->method( 'get' )->willReturn( $this->lesson() );
		$this->submissions->method( 'queueCountsByGroups' )->willReturn( array( 1 => 1 ) ); // 1 на проверку
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->row( 10, '2026-05-20 09:00:00', '2026-05-20 09:45:00' ), // сегодня, прошло → done + to_fill
			$this->row( 11, '2026-05-10 09:00:00', '2026-05-10 09:45:00' ), // прошлое → to_fill
			$this->row( 12, '2026-05-25 09:00:00', '2026-05-25 09:45:00' ), // будущее (в неделе)
			$this->row( 13, '2026-05-10 09:00:00', '2026-05-10 09:45:00', sessionHeadId: 11 ), // вторая тема незаполненного занятия
			$this->row( 14, '2026-05-10 11:00:00', '2026-05-10 12:00:00' ),
			$this->row( 15, '2026-05-10 11:00:00', '2026-05-10 12:15:00', true, sessionHeadId: 14 ), // отметка только на второй теме
		) );

		$d = $this->service->build( 99, false );

		self::assertSame( 1, $d['stats']['lessons_today'] );
		self::assertSame( 1, $d['stats']['to_review'] );
		self::assertSame( 2, $d['stats']['to_fill'] );     // 2 прошедших без отметок
		self::assertSame( array( 10, 11 ), array_column( $d['worklist']['to_fill'], 'group_lesson_id' ) );
		self::assertSame( 1, $d['stats']['groups'] );
		self::assertCount( 1, $d['today'] );
		self::assertSame( 'done', $d['today'][0]['state'] );
		self::assertCount( 6, $d['week'] );                 // НБ-11: week = всё расписание (окно недели режет клиент)
		self::assertSame( 1, $d['worklist']['to_review'][0]['count'] );
	}

	public function test_missing_topics_uses_next_hour_and_excludes_assigned_and_cancelled_slots(): void {
		$this->groups->method( 'findByTeacherId' )->willReturn( array(
			(object) array( 'id' => 1, 'name' => 'Г1', 'teacher_id' => 99 ),
			(object) array( 'id' => 2, 'name' => 'Открытая', 'teacher_id' => 99, 'access_mode' => 'open' ),
		) );
		$this->lessons->method( 'get' )->willReturn( $this->lesson() );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->row( 10, '2026-05-20 10:15:00', '2026-05-20 10:45:00' ),
			$this->row( 11, '2026-05-20 10:30:00', '2026-05-20 11:00:00', status: 'cancelled' ),
		) );
		$this->calendar->method( 'generate' )->willReturn( array_map(
			static fn( $time ) => array( 'scheduled_at' => '2026-05-20 ' . $time . ':00', 'ends_at' => '', 'room' => 0 ),
			array( '10:00', '10:01', '10:15', '10:30', '11:00', '11:01' )
		) );
		$items = $this->service->missingTopics( 99, false );
		self::assertSame( array( '10:01', '11:00' ), array_column( $items, 'start' ) );
		self::assertSame( array( 99, 99 ), array_column( $items, 'teacher_id' ) );
	}

	public function test_regular_slots_complete_partial_program_without_creating_lessons(): void {
		$this->groups->method( 'findByTeacherId' )->willReturn( array(
			(object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf', 'teacher_id' => 99, 'room_id' => 3 ),
		) );
		$this->lessons->method( 'get' )->willReturn( $this->lesson() );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->row( 10, '2026-05-20 09:00:00', '2026-05-20 09:45:00' ),
			$this->row( 11, '2026-05-20 09:00:00', '2026-05-20 09:45:00', sessionHeadId: 10 ),
			$this->row( 12, '2026-05-27 09:00:00', '2026-05-27 09:45:00', status: 'cancelled' ),
			$this->row( 13, '2026-05-20 11:00:00', '2026-05-20 12:00:00', individual: true ),
		) );
		$this->substitutions->method( 'listByGroup' )->willReturn( array(
			new \Inc\DTO\Course\SubstitutionDTO( 1, 1, 99, 55, '2026-06-01', '2026-06-30', null, 3, '2026-05-01 00:00:00' ),
		) );
		$this->calendar->expects( self::once() )->method( 'generate' )->with( 1 )->willReturn( array(
			array( 'scheduled_at' => '2026-05-20 09:00:00', 'ends_at' => '2026-05-20 09:45:00', 'room' => 2 ),
			array( 'scheduled_at' => '2026-05-20 11:00:00', 'ends_at' => '2026-05-20 12:00:00', 'room' => 2 ),
			array( 'scheduled_at' => '2026-05-27 09:00:00', 'ends_at' => '2026-05-27 09:45:00', 'room' => 2 ),
			array( 'scheduled_at' => '2026-06-03 09:00:00', 'ends_at' => '2026-06-03 09:45:00', 'room' => 0 ),
		) );
		$this->calendar->expects( self::never() )->method( 'reflow' );
		$this->groupLessons->expects( self::never() )->method( 'applySlots' );

		$d = $this->service->build( 99, false );
		$planned = array_values( array_filter( $d['week'], static fn( $item ) => null === $item['group_lesson_id'] ) );
		self::assertCount( 2, $planned );
		self::assertSame( '11:00', $planned[0]['start'] );
		self::assertTrue( $planned[0]['no_topic'] );
		self::assertSame( 'inf', $planned[0]['subject_key'] );
		self::assertSame( 2, $planned[0]['room_id'] );
		self::assertSame( 55, $planned[1]['teacher_id'] );
		self::assertSame( 3, $planned[1]['room_id'] );
		self::assertSame( '', $planned[0]['player_url'] );
		self::assertContains( $planned[0], $d['today'] );
	}

	public function test_empty_program_is_visible_only_during_substitution_for_other_teacher(): void {
		$this->groups->method( 'findByTeacherId' )->willReturn( array() );
		$this->groups->method( 'findById' )->with( 1 )->willReturn(
			(object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf', 'teacher_id' => 55 )
		);
		$sub = new \Inc\DTO\Course\SubstitutionDTO( 1, 1, 55, 99, '2026-05-20', '2026-05-27', null, 3, '2026-05-01 00:00:00' );
		$this->substitutions->method( 'findUpcomingOrActiveBySubstitute' )->willReturn( array( $sub ) );
		$this->substitutions->method( 'listByGroup' )->willReturn( array( $sub ) );
		$this->calendar->method( 'generate' )->willReturn( array(
			array( 'scheduled_at' => '2026-05-13 09:00:00', 'ends_at' => '2026-05-13 10:00:00', 'room' => 0 ),
			array( 'scheduled_at' => '2026-05-20 09:00:00', 'ends_at' => '2026-05-20 10:00:00', 'room' => 0 ),
			array( 'scheduled_at' => '2026-06-03 09:00:00', 'ends_at' => '2026-06-03 10:00:00', 'room' => 0 ),
		) );
		$d = $this->service->build( 99, false );
		self::assertCount( 1, $d['week'] );
		self::assertSame( 99, $d['week'][0]['teacher_id'] );
		self::assertTrue( $d['week'][0]['is_substitute'] );
		self::assertSame( 1, $d['stats']['lessons_today'] );
		self::assertSame( 1, $d['stats']['groups'] );
		self::assertSame( array(), $d['worklist']['to_fill'] );
		self::assertNull( $d['current_group_id'] );
	}

	/** Преподаватель занятия в расписании — «Фамилия И.О.»; в дни замены — заместитель. */
	public function test_schedule_items_carry_effective_teacher_short_name(): void {
		$this->groups->method( 'findByTeacherId' )
			->willReturn( array( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf', 'teacher_id' => 99 ) ) );
		$this->substitutions->method( 'findUpcomingOrActiveBySubstitute' )->willReturn( array() );
		$this->substitutions->method( 'listByGroup' )->willReturn( array(
			new \Inc\DTO\Course\SubstitutionDTO( 1, 1, 99, 55, '2026-05-25', '2026-05-31', null, 3, '2026-05-01 00:00:00' ),
		) );
		$this->submissions->method( 'queueCountsByGroups' )->willReturn( array() );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array(
			$this->row( 10, '2026-05-20 09:00:00', '2026-05-20 09:45:00' ),
			$this->row( 12, '2026-05-26 09:00:00', '2026-05-26 09:45:00' ),
		) );
		$this->persons->method( 'findByWpUserId' )->willReturnCallback( fn( int $id ) => \Inc\DTO\Person\PersonDTO::fromArray( array(
			'id' => $id, 'wp_user_id' => $id, 'last_name' => 99 === $id ? 'Иванова' : 'Петров',
			'first_name' => 99 === $id ? 'Анна' : 'Олег', 'middle_name' => 99 === $id ? 'Сергеевна' : null,
			'created_at' => '', 'updated_at' => '',
		) ) );

		$d = $this->service->build( 99, false );

		self::assertSame( 'Иванова А.С.', $d['week'][0]['teacher'] );
		self::assertSame( 'Петров О.', $d['week'][1]['teacher'] );
	}

	public function test_marks_group_covered_by_substitute(): void {
		$this->groups->method( 'findByTeacherId' )
			->willReturn( array( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf', 'teacher_id' => 99 ) ) );
		$this->substitutions->method( 'findUpcomingOrActiveBySubstitute' )->willReturn( array() );
		$this->substitutions->method( 'findActiveForGroup' )->with( 1, '2026-05-20' )->willReturn(
			new \Inc\DTO\Course\SubstitutionDTO( 1, 1, 99, 55, '2026-05-01', '2026-05-31', null, 3, '2026-05-01 00:00:00' )
		);
		$this->records->method( 'countActiveByGroup' )->willReturn( 6 );
		$this->submissions->method( 'queueCountsByGroups' )->willReturn( array() );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );

		$d = $this->service->build( 99, false );

		self::assertSame( '2026-05-31', $d['groups'][0]['covered_until'] );
	}

	public function test_includes_group_with_future_substitution_and_valid_from_marker(): void {
		$this->groups->method( 'findByTeacherId' )->with( 55 )->willReturn( array() );
		// Замена утверждена «с понедельника», valid_from ещё не наступил (T1.A).
		$this->substitutions->method( 'findUpcomingOrActiveBySubstitute' )->with( 55, '2026-05-20' )->willReturn(
			array( new \Inc\DTO\Course\SubstitutionDTO( 1, 1, 99, 55, '2026-05-25', '2026-05-31', null, 3, '2026-05-01 00:00:00' ) )
		);
		$this->groups->method( 'findById' )->with( 1 )
			->willReturn( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf', 'teacher_id' => 99 ) );
		$this->substitutions->method( 'findActiveForGroup' )->willReturn( null );
		$this->records->method( 'countActiveByGroup' )->willReturn( 6 );
		$this->submissions->method( 'queueCountsByGroups' )->willReturn( array() );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array() );

		$d = $this->service->build( 55, false );

		self::assertCount( 1, $d['groups'] );
		self::assertSame( '2026-05-25', $d['groups'][0]['covering_from'] );
		self::assertSame( '2026-05-31', $d['groups'][0]['covering_until'] );
		self::assertSame( '2026-05-25', $d['covering'][0]['valid_from'] );
	}

	private function lesson(): LessonDTO {
		return new LessonDTO( id: 10, subjectKey: 'inf', topic: 'Тема', steps: array(), authorId: 1, status: 'publish' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'currentJournalCases' )]
	public function test_journal_current_group_uses_schedule_and_actual_teacher( string $start, ?string $end, string $status, int $teacher, ?int $expected, ?int $override = null ): void {
		$this->groups->method( 'findAll' )->willReturn( array( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf', 'teacher_id' => $teacher ) ) );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( GroupLessonDTO::fromArray( array(
			'id' => 10, 'group_id' => 1, 'position' => 0, 'scheduled_at' => $start, 'ends_at' => $end, 'status' => $status, 'teacher_user_id' => $override,
		) ) ) );
		self::assertSame( $expected, $this->service->build( 99, true )['current_group_id'] );
	}

	public static function currentJournalCases(): array {
		return array(
			'current teacher' => array( '2026-05-20 09:30:00', '2026-05-20 10:30:00', 'scheduled', 99, 1 ),
			'admin without own lesson' => array( '2026-05-20 09:30:00', '2026-05-20 10:30:00', 'scheduled', 55, null ),
			'ended at boundary' => array( '2026-05-20 09:00:00', '2026-05-20 10:00:00', 'held', 99, null ),
			'future' => array( '2026-05-20 10:30:00', '2026-05-20 11:30:00', 'scheduled', 99, null ),
			'cancelled' => array( '2026-05-20 09:30:00', '2026-05-20 10:30:00', 'cancelled', 99, null ),
			'moved' => array( '2026-05-20 09:30:00', '2026-05-20 10:30:00', 'moved', 99, null ),
			'fallback hour' => array( '2026-05-20 09:30:00', null, 'scheduled', 99, 1 ),
			'lesson assigned to another teacher' => array( '2026-05-20 09:30:00', '2026-05-20 10:30:00', 'scheduled', 99, null, 55 ),
			'lesson assigned to current user' => array( '2026-05-20 09:30:00', '2026-05-20 10:30:00', 'scheduled', 55, 1, 99 ),
			'fallback expired' => array( '2026-05-20 08:30:00', null, 'scheduled', 99, null ),
		);
	}

	private function row( int $id, string $start, string $end, bool $marked = false, ?int $sessionHeadId = null, string $status = 'scheduled', bool $individual = false ): GroupLessonDTO {
		return new GroupLessonDTO(
			id: $id, groupId: 1, lessonId: 10, position: 0, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: $start, endsAt: $end, isPinned: false, teacherUserId: null, visibility: 'open',
			openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, hasAttendance: $marked, sessionHeadId: $sessionHeadId,
			kind: $individual ? \Inc\Enums\Course\LessonKind::Individual : \Inc\Enums\Course\LessonKind::Group, status: $status,
		);
	}
	// ---- сеансы экзаменов (4.7) -----------------------------------------------------------------------------------------------

	/** Строка сеанса из `ExamSessionRepository::listForTeacherBetween()`: время — UTC (МСК = UTC+3). */
	private function examRow( array $override = array() ): array {
		return array_merge( array(
			'id' => '71', 'event_id' => '3', 'event_title' => 'Пробный ЕГЭ', 'scheduled_at' => '2026-05-20 07:00:00', 'planned_end_at' => '2026-05-20 10:55:00',
			'room_id' => '2', 'capacity' => '12', 'occupied_count' => '5',
		), $override );
	}

	private function arrangeNoGroups(): void {
		$this->groups->method( 'findByTeacherId' )->willReturn( array() );
		$this->substitutions->method( 'findUpcomingOrActiveBySubstitute' )->willReturn( array() );
	}

	public function test_exam_sessions_listed_for_responsible_teacher(): void {
		$this->arrangeNoGroups();
		$GLOBALS['_test_user_can'][99][ Capability::ManageExams->value ] = true;
		$this->examGuard->method( 'isGlobal' )->willReturn( false );
		$this->examSessions->expects( $this->once() )->method( 'listForTeacherBetween' )->with( 99, false, $this->anything(), $this->anything() )->willReturn( array( $this->examRow() ) );

		$d = $this->service->build( 99, false );

		self::assertCount( 1, $d['exams'] );
		self::assertSame( 'exam', $d['exams'][0]['kind'] );
		self::assertSame( 71, $d['exams'][0]['session_id'] );
		self::assertSame( 3, $d['exams'][0]['event_id'] );
		self::assertSame( 'Пробный ЕГЭ', $d['exams'][0]['title'] );
		self::assertSame( 5, $d['exams'][0]['occupied'] );
		self::assertSame( 12, $d['exams'][0]['capacity'] );
	}

	public function test_global_access_asks_for_all_sessions(): void {
		$this->arrangeNoGroups();
		$GLOBALS['_test_user_can'][99][ Capability::ManageExams->value ] = true;
		$this->examGuard->method( 'isGlobal' )->willReturn( true );
		$this->examSessions->expects( $this->once() )->method( 'listForTeacherBetween' )->with( 99, true, $this->anything(), $this->anything() )->willReturn( array() );

		$this->service->build( 99, true );
	}

	public function test_exam_sessions_hidden_without_manage_exams(): void {
		$this->arrangeNoGroups();
		$this->examSessions->expects( $this->never() )->method( 'listForTeacherBetween' );

		self::assertSame( array(), $this->service->build( 99, true )['exams'], 'Офис без права экзамены на «Главной» не видит.' );
	}

	public function test_exam_times_are_local(): void {
		$this->arrangeNoGroups();
		$GLOBALS['_test_user_can'][99][ Capability::ManageExams->value ] = true;
		$this->examSessions->method( 'listForTeacherBetween' )->willReturn( array( $this->examRow() ) );

		$exam = $this->service->build( 99, false )['exams'][0];

		self::assertSame( '2026-05-20', $exam['date'] );
		self::assertSame( '10:00', $exam['time_start'], '07:00 UTC = 10:00 МСК.' );
		self::assertSame( '13:55', $exam['time_end'] );
		self::assertSame( 'now', $exam['state'], 'Сейчас 10:00 местного — сеанс идёт.' );
	}

	public function test_exam_state_follows_the_same_rule_as_lessons(): void {
		$this->arrangeNoGroups();
		$GLOBALS['_test_user_can'][99][ Capability::ManageExams->value ] = true;
		$this->examSessions->method( 'listForTeacherBetween' )->willReturn( array(
			$this->examRow( array( 'scheduled_at' => '2026-05-20 11:00:00', 'planned_end_at' => '2026-05-20 14:55:00' ) ),
			$this->examRow( array( 'scheduled_at' => '2026-05-19 07:00:00', 'planned_end_at' => '2026-05-19 10:55:00' ) ),
		) );

		$exams = $this->service->build( 99, false )['exams'];

		self::assertSame( 'soon', $exams[0]['state'] );
		self::assertSame( 'done', $exams[1]['state'] );
	}

	public function test_lesson_counters_unchanged_by_exams(): void {
		$GLOBALS['_test_user_can'][99][ Capability::ManageExams->value ] = true;
		$this->groups->method( 'findByTeacherId' )->willReturn( array( (object) array( 'id' => 1, 'name' => 'Г1', 'subject_key' => 'inf', 'teacher_id' => 99 ) ) );
		$this->substitutions->method( 'findUpcomingOrActiveBySubstitute' )->willReturn( array() );
		$this->substitutions->method( 'findActiveForGroup' )->willReturn( null );
		$this->lessons->method( 'get' )->willReturn( $this->lesson() );
		$this->submissions->method( 'queueCountsByGroups' )->willReturn( array() );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $this->row( 10, '2026-05-20 09:00:00', '2026-05-20 09:45:00' ) ) );
		$this->examSessions->method( 'listForTeacherBetween' )->willReturn( array( $this->examRow(), $this->examRow( array( 'id' => '72' ) ) ) );

		$d = $this->service->build( 99, false );

		self::assertSame( 1, $d['stats']['lessons_today'] );
		self::assertCount( 1, $d['today'] );
		self::assertCount( 1, $d['week'] );
		self::assertCount( 2, $d['exams'] );
		self::assertNotContains( 'exam', array_column( $d['today'], 'kind' ) );
	}
}
