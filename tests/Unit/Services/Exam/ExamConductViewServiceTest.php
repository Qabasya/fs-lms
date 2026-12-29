<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\Managers\Person\UserManager;

use Inc\DTO\Assessment\AttemptDTO;
use Inc\DTO\Enrollment\StudentRecordDTO;
use Inc\DTO\Exam\ExamParticipantDTO;
use Inc\DTO\Exam\ExamParticipationDTO;
use Inc\DTO\Exam\ExamRegistrationDTO;
use Inc\Enums\Exam\ExamAudience;
use Inc\Repositories\WPDBRepositories\AssessmentAnswerRepository;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipantRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipationRepository;
use Inc\Repositories\WPDBRepositories\ExamRegistrationRepository;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Repositories\WPDBRepositories\ExamSourceRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Exam\ExamAccessGuard;
use Inc\Services\Exam\ExamConductViewService;
use Inc\Services\Exam\ExamPlanService;
use Inc\Services\Exam\ExamReviewProjection;
use Inc\Services\Exam\ExamRoomService;
use Inc\Services\Exam\ExamScoreService;
use Inc\Services\Exam\ExamTime;
use Inc\Shared\CodedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\ExamFixtures;

/**
 * Доска сеанса (8.1) и отметка прихода (8.2.2): плитки, состояния строк, результат, действия, права.
 */
#[AllowMockObjectsWithoutExpectations]
class ExamConductViewServiceTest extends TestCase {

	use ExamFixtures;

	private ExamEventRepository&MockObject $events;
	private ExamSessionRepository&MockObject $sessions;
	private ExamRegistrationRepository&MockObject $registrations;
	private ExamParticipationRepository&MockObject $participations;
	private ExamParticipantRepository&MockObject $participants;
	private AssessmentAttemptRepository&MockObject $attempts;
	private AssessmentAnswerRepository&MockObject $answers;
	private StudentRecordRepository&MockObject $records;
	private ExamRoomService&MockObject $roomService;
	private ExamScoreService&MockObject $scores;
	private ExamAccessGuard&MockObject $guard;
	private \Inc\Services\Exam\ExamAccessTokenService&MockObject $tokens;
	private \Inc\Services\Exam\GuestParticipantMaterializer&MockObject $guestData;
	private \Inc\Services\Shared\PluginConfig&MockObject $config;
	private \Inc\Contracts\LogEventDispatcherInterface&MockObject $logEvents;
	private \Inc\Services\Exam\ExamGuestBoardService&MockObject $guestBoard;
	private ExamSourceRepository&MockObject $sources;
	private ExamTime&MockObject $time;
	private \Inc\Services\Exam\ExamParticipantProfileService&\PHPUnit\Framework\MockObject\MockObject $profiles;
	private ExamConductViewService $service;

	public function test_session_options_include_room_names_in_one_lookup(): void {
		$sessions = $this->createStub( ExamSessionRepository::class );
		$sessions->method( 'findByEvent' )->willReturn( array(
			$this->examSession( array( 'id' => '1', 'room_id' => '21' ) ),
			$this->examSession( array( 'id' => '2', 'room_id' => '22' ) ),
		) );
		$rooms = $this->createMock( RoomRepository::class );
		$rooms->expects( self::once() )->method( 'findAll' )->willReturn( array( new \Inc\DTO\Course\RoomDTO( 21, 'Кабинет 21', 12, array(), true ) ) );
		$rooms->expects( self::never() )->method( 'find' );
		$view = new \Inc\Services\Exam\ExamEventViewService( $sessions, $this->sources, $this->registrations, $this->time, $rooms );
		self::assertSame( array( 'Кабинет 21', '' ), array_column( $view->siblings( $this->examEvent() ), 'room_name' ) );
	}

	protected function setUp(): void {
		parent::setUp();

		$this->events         = $this->createMock( ExamEventRepository::class );
		$this->sessions       = $this->createMock( ExamSessionRepository::class );
		$this->registrations  = $this->createMock( ExamRegistrationRepository::class );
		$this->participations = $this->createMock( ExamParticipationRepository::class );
		$this->participants   = $this->createMock( ExamParticipantRepository::class );
		$this->attempts       = $this->createMock( AssessmentAttemptRepository::class );
		$this->answers        = $this->createMock( AssessmentAnswerRepository::class );
		$this->records        = $this->createMock( StudentRecordRepository::class );
		$this->roomService    = $this->createMock( ExamRoomService::class );
		$this->scores         = $this->createMock( ExamScoreService::class );
		$this->guard          = $this->createMock( ExamAccessGuard::class );
		$this->tokens         = $this->createMock( \Inc\Services\Exam\ExamAccessTokenService::class );
		$this->guestData      = $this->createMock( \Inc\Services\Exam\GuestParticipantMaterializer::class );
		$this->config         = $this->createMock( \Inc\Services\Shared\PluginConfig::class );
		$this->logEvents      = $this->createMock( \Inc\Contracts\LogEventDispatcherInterface::class );
		$this->guestBoard     = $this->createMock( \Inc\Services\Exam\ExamGuestBoardService::class );
		$this->guestBoard->method( 'holdsOf' )->willReturn( array() );
		$this->sources        = $this->createMock( ExamSourceRepository::class );
		$this->time           = $this->createMock( ExamTime::class );

		$this->time->method( 'nowUtc' )->willReturn( '2026-03-10 08:00:00' );
		$this->time->method( 'nowLocal' )->willReturn( '2026-03-10 11:00:00' );
		$this->time->method( 'toLocal' )->willReturnCallback( static fn ( string $utc ): string => gmdate( 'Y-m-d H:i:s', strtotime( $utc ) + 3 * 3600 ) );
		$this->time->method( 'toUtc' )->willReturnCallback( static fn ( string $local ): string => gmdate( 'Y-m-d H:i:s', strtotime( $local ) - 3 * 3600 ) );
		$this->time->method( 'secondsUntil' )->willReturnCallback( static fn ( string $from, string $to ): int => strtotime( $to ) - strtotime( $from ) );

		$this->guard->method( 'canConductSession' )->willReturn( true );
		$this->guard->method( 'isExamAdministrator' )->willReturn( true );
		$this->guard->method( 'canConductOwn' )->willReturn( true );
		$this->sessions->method( 'find' )->willReturn( $this->examSession() );
		$this->sessions->method( 'findByEvent' )->willReturn( array( $this->examSession() ) );
		$this->events->method( 'find' )->willReturn( $this->examEvent( array( 'status' => 'published' ) ) );
		$this->scores->method( 'summarize' )->willReturn( array( 'primary' => 10, 'primary_max' => 20, 'secondary' => null, 'grade' => null, 'pending' => false ) );

		$this->profiles = $this->createMock( \Inc\Services\Exam\ExamParticipantProfileService::class );
		$this->service  = new ExamConductViewService(
			$this->events,
			$this->sessions,
			$this->registrations,
			$this->participations,
			$this->participants,
			$this->attempts,
			new \Inc\Services\Exam\ExamResultStatusService( $this->answers ),
			$this->sources,
			new \Inc\Services\Exam\ExamParticipantNameService( $this->records, $this->guestData ),
			$this->createMock( RoomRepository::class ),
			$this->roomService,
			$this->scores,
			$this->guard,
			$this->time,
			$this->createMock( ExamPlanService::class ),
			$this->tokens,
			$this->guestBoard,
			new UserManager(),
			new \Inc\Services\Exam\ExamEventViewService( $this->sessions, $this->sources, $this->registrations, $this->time, $this->createStub( \Inc\Repositories\WPDBRepositories\RoomRepository::class ) ),
			$this->profiles,
		);
	}

	private function registration( int $id, int $participationId, string $status = 'confirmed', ?string $arrivedAt = null ): ExamRegistrationDTO {
		return ExamRegistrationDTO::fromArray( array(
			'id' => $id, 'participation_id' => $participationId, 'session_id' => 7, 'status' => $status,
			'active_slot' => 'confirmed' === $status ? 1 : null, 'arrived_at' => $arrivedAt, 'created_at' => '2026-03-01 00:00:00',
		) );
	}

	private function participation( int $id, ?int $attemptId = null, string $audience = 'student' ): ExamParticipationDTO {
		return ExamParticipationDTO::fromArray( array(
			'id' => $id, 'event_id' => 3, 'participant_id' => $id + 100, 'audience' => $audience, 'current_attempt_id' => $attemptId,
			'transfer_allowed' => 0, 'version' => 1, 'created_at' => '2026-03-01 00:00:00', 'updated_at' => '2026-03-01 00:00:00',
		) );
	}

	private function participant( int $id, ?int $personId ): ExamParticipantDTO {
		return ExamParticipantDTO::fromArray( array( 'id' => $id, 'person_id' => $personId, 'created_at' => '2026-03-01 00:00:00', 'updated_at' => '2026-03-01 00:00:00' ) );
	}

	private function attempt( int $id, int $registrationId, string $status, ?string $approvedAt = null, int $participationId = 1 ): AttemptDTO {
		return AttemptDTO::fromArray( array(
			'total_score' => 0,
			'id' => $id, 'assessment_id' => 500, 'student_person_id' => 1, 'attempt_number' => 1,
			'started_at' => '2026-03-10 10:00:00', 'deadline_at' => '2026-03-10 13:55:00', 'status' => $status,
			'approved_at' => $approvedAt, 'exam_participation_id' => $participationId, 'exam_registration_id' => $registrationId,
		) );
	}

	/**
	 * @param list<ExamRegistrationDTO>         $registrations
	 * @param array<int, ExamParticipationDTO>  $participations по ID участия
	 * @param array<int, AttemptDTO>            $attempts       по ID попытки
	 */
	private function givenBoard( array $registrations, array $participations, array $attempts = array() ): void {
		$this->registrations->method( 'listBySession' )->willReturn( $registrations );
		$this->participations->method( 'find' )->willReturnCallback( static fn ( int $id ): ?ExamParticipationDTO => $participations[ $id ] ?? null );
		$this->participants->method( 'find' )->willReturnCallback( fn ( int $id ): ExamParticipantDTO => $this->participant( $id, $id - 100 ) );
		$this->attempts->method( 'find' )->willReturnCallback( static fn ( int $id ): ?AttemptDTO => $attempts[ $id ] ?? null );
		$this->records->method( 'findActiveByStudentFirst' )->willReturn( StudentRecordDTO::fromArray( array(
			'id' => 1, 'student_person_id' => 1, 'snapshot_last_name' => 'Иванов', 'snapshot_first_name' => 'Пётр', 'status' => 'active',
		) ) );
	}

	public function test_board_tiles_count_registered_started_submitted_missed(): void {
		$this->givenBoard(
			array( $this->registration( 1, 1 ), $this->registration( 2, 2 ), $this->registration( 3, 3 ), $this->registration( 4, 4, 'missed' ), $this->registration( 5, 5, 'cancelled' ) ),
			array( 1 => $this->participation( 1, 11 ), 2 => $this->participation( 2, 12 ), 3 => $this->participation( 3 ), 4 => $this->participation( 4 ), 5 => $this->participation( 5 ) ),
			array( 11 => $this->attempt( 11, 1, 'in_progress' ), 12 => $this->attempt( 12, 2, 'submitted' ) )
		);
		$this->answers->method( 'hasPendingAnswers' )->willReturn( true );

		$tiles = $this->service->sessionBoard( 10, 7 )['tiles'];

		self::assertSame( array( 'registered' => 4, 'started' => 2, 'submitted' => 1, 'missed' => 1, 'pending' => 1 ), $tiles );
	}

	/** Строка несёт группу и школу участника — по ним работают фильтры списка (как в «Результатах»). */
	public function test_row_carries_group_and_school_for_filters(): void {
		$this->profiles->method( 'groupName' )->willReturn( '10А' );
		$this->profiles->method( 'school' )->willReturn( 'Лицей 5' );
		$this->givenBoard( array( $this->registration( 1, 1 ) ), array( 1 => $this->participation( 1 ) ) );

		$row = $this->service->sessionBoard( 10, 7 )['rows'][0];

		self::assertSame( '10А', $row['group'] );
		self::assertSame( 'Лицей 5', $row['school'] );
	}

	public function test_teacher_view_disables_global_board_even_for_administrator(): void {
		$this->givenBoard( array(), array() );
		$board = $this->service->sessionBoard( 10, 7, true, true );
		self::assertFalse( $board['all'] );
		self::assertFalse( $board['can_all'] );
		self::assertFalse( $board['can_manage_event'] );
	}

	public function test_teacher_view_default_session_uses_assigned_query(): void {
		$this->sessions->expects( self::once() )->method( 'listForTeacherBetween' )->with( 10, false )->willReturn( array() );
		self::assertNull( $this->service->defaultSessionId( 10, null, true ) );
	}

	public function test_session_switcher_carries_active_registration_count(): void {
		$this->givenBoard( array(), array() );
		$this->registrations->method( 'countActiveBySession' )->willReturn( 3 );

		$sessions = $this->service->sessionBoard( 10, 7 )['sessions'];

		self::assertSame( 3, $sessions[0]['registered'] );
	}

	public function test_row_progress_for_each_state(): void {
		$this->givenBoard(
			array( $this->registration( 1, 1 ), $this->registration( 2, 2 ), $this->registration( 3, 3 ), $this->registration( 4, 4, 'missed' ) ),
			array( 1 => $this->participation( 1, 11 ), 2 => $this->participation( 2, 12 ), 3 => $this->participation( 3 ), 4 => $this->participation( 4 ) ),
			array( 11 => $this->attempt( 11, 1, 'in_progress' ), 12 => $this->attempt( 12, 2, 'graded' ) )
		);

		$rows = $this->service->sessionBoard( 10, 7 )['rows'];

		self::assertSame( array( 'in_progress', 'submitted', 'not_started', 'missed' ), array_column( $rows, 'progress' ) );
		self::assertSame( 175 * 60, $rows[0]['seconds_left'] );
		self::assertNull( $rows[1]['seconds_left'] );
	}

	public function test_result_status_pending_review_for_manual_tasks(): void {
		$this->answers->method( 'hasPendingAnswers' )->willReturn( true );

		self::assertSame( \Inc\Enums\Exam\ExamResultStatus::PendingReview, ( new \Inc\Services\Exam\ExamResultStatusService( $this->answers ) )->status( $this->attempt( 1, 1, 'submitted' ), ExamAudience::Student ) );
	}

	public function test_result_status_ready_then_approved_and_guest_never_waits(): void {
		$this->answers->method( 'hasPendingAnswers' )->willReturn( false );

		self::assertSame( \Inc\Enums\Exam\ExamResultStatus::None, ( new \Inc\Services\Exam\ExamResultStatusService( $this->answers ) )->status( null, ExamAudience::Student ) );
		self::assertSame( \Inc\Enums\Exam\ExamResultStatus::None, ( new \Inc\Services\Exam\ExamResultStatusService( $this->answers ) )->status( $this->attempt( 1, 1, 'in_progress' ), ExamAudience::Student ) );
		self::assertSame( \Inc\Enums\Exam\ExamResultStatus::Ready, ( new \Inc\Services\Exam\ExamResultStatusService( $this->answers ) )->status( $this->attempt( 1, 1, 'graded' ), ExamAudience::Student ) );
		self::assertSame( \Inc\Enums\Exam\ExamResultStatus::Approved, ( new \Inc\Services\Exam\ExamResultStatusService( $this->answers ) )->status( $this->attempt( 1, 1, 'graded', '2026-03-10 12:00:00' ), ExamAudience::Student ) );
		self::assertSame( \Inc\Enums\Exam\ExamResultStatus::Approved, ( new \Inc\Services\Exam\ExamResultStatusService( $this->answers ) )->status( $this->attempt( 1, 1, 'graded' ), ExamAudience::Guest ) );
	}

	public function test_missed_row_of_this_session_is_listed(): void {
		$this->givenBoard( array( $this->registration( 4, 4, 'missed' ) ), array( 4 => $this->participation( 4 ) ) );

		$rows = $this->service->sessionBoard( 10, 7 )['rows'];

		self::assertCount( 1, $rows );
		self::assertSame( 'missed', $rows[0]['registration_status'] );
		self::assertSame( array(), $rows[0]['actions'] );
	}

	public function test_cancelled_row_is_hidden_when_participation_has_confirmed_one(): void {
		$this->givenBoard(
			array( $this->registration( 1, 1, 'cancelled' ), $this->registration( 2, 1 ) ),
			array( 1 => $this->participation( 1 ) )
		);

		self::assertCount( 1, $this->service->sessionBoard( 10, 7 )['rows'] );
	}

	public function test_late_start_warning_present_when_room_busy_after_end(): void {
		$this->givenBoard(
			array( $this->registration( 1, 1 ) ),
			array( 1 => $this->participation( 1, 11 ) ),
			array( 11 => $this->attempt( 11, 1, 'in_progress' ) )
		);
		$this->roomService->expects( self::once() )->method( 'lateStartConflicts' )
			->willReturn( array( array( 'kind' => 'lesson', 'title' => 'Алгебра', 'start' => '2026-03-10 14:00:00' ) ) );

		$warnings = $this->service->sessionBoard( 10, 7 )['warnings'];

		self::assertSame( array( 'После планового конца в кабинете стоит занятие «Алгебра» в 14:00.' ), $warnings );
	}

	public function test_student_name_is_snapshot_not_decrypted_document(): void {
		$this->givenBoard( array( $this->registration( 1, 1 ) ), array( 1 => $this->participation( 1 ) ) );

		self::assertSame( 'Иванов Пётр', $this->service->sessionBoard( 10, 7 )['rows'][0]['name'] );
	}

	/** Сервис с заданными проведениями и сеансами; остальные зависимости — как в setUp(). */
	private function serviceWith( ExamEventRepository $events, ExamSessionRepository $sessions ): ExamConductViewService {
		return new ExamConductViewService(
			$events,
			$sessions,
			$this->registrations,
			$this->participations,
			$this->participants,
			$this->attempts,
			new \Inc\Services\Exam\ExamResultStatusService( $this->answers ),
			$this->sources,
			new \Inc\Services\Exam\ExamParticipantNameService( $this->records, $this->guestData ),
			$this->createMock( RoomRepository::class ),
			$this->roomService,
			$this->scores,
			$this->guard,
			$this->time,
			$this->createMock( ExamPlanService::class ),
			$this->tokens,
			$this->guestBoard,
			new UserManager(),
			new \Inc\Services\Exam\ExamEventViewService( $sessions, $this->sources, $this->registrations, $this->time, $this->createStub( \Inc\Repositories\WPDBRepositories\RoomRepository::class ) ),
			$this->profiles,
		);
	}

	/** Два проведения предмета: сеансы 10.03 (проведение 3) и 12.03 + отменённый 12.03 (проведение 4) и черновик 4 дня. */
	private function subjectWithTwoEvents(): ExamConductViewService {
		$events = $this->createMock( ExamEventRepository::class );
		$events->method( 'findBySubjectKey' )->with( 'inf_ege' )->willReturn( array(
			$this->examEvent( array( 'id' => '3', 'status' => 'published' ) ),
			$this->examEvent( array( 'id' => '4', 'status' => 'published' ) ),
			$this->examEvent( array( 'id' => '5', 'status' => 'draft' ) ),
		) );
		$sessions = $this->createMock( ExamSessionRepository::class );
		$sessions->method( 'findByEvent' )->willReturnCallback( fn ( int $eventId ): array => match ( $eventId ) {
			3 => array( $this->examSession( array( 'id' => '7', 'event_id' => '3' ) ) ),
			4 => array(
				$this->examSession( array( 'id' => '8', 'event_id' => '4', 'scheduled_at' => '2026-03-12 05:00:00', 'status' => 'cancelled' ) ),
				$this->examSession( array( 'id' => '9', 'event_id' => '4', 'scheduled_at' => '2026-03-12 07:00:00' ) ),
			),
			5 => array( $this->examSession( array( 'id' => '11', 'event_id' => '5', 'scheduled_at' => '2026-03-14 07:00:00' ) ) ),
			default => array(),
		} );

		return $this->serviceWith( $events, $sessions );
	}

	public function test_subject_session_on_date_is_found_among_all_events_of_the_subject(): void {
		$service = $this->subjectWithTwoEvents();

		self::assertSame( 7, $service->subjectSessionOnDate( 10, 'inf_ege', '2026-03-10' ) );
		self::assertSame( 9, $service->subjectSessionOnDate( 10, 'inf_ege', '2026-03-12' ), 'отменённый сеанс того же дня пропускается' );
	}

	public function test_subject_session_on_date_is_null_without_a_session_that_day(): void {
		$service = $this->subjectWithTwoEvents();

		self::assertNull( $service->subjectSessionOnDate( 10, 'inf_ege', '2026-03-20' ) );
		self::assertNull( $service->subjectSessionOnDate( 10, 'inf_ege', '2026-03-14' ), 'черновик проведения не открывается' );
	}

	public function test_date_is_compared_in_site_local_time(): void {
		$events = $this->createMock( ExamEventRepository::class );
		$events->method( 'findBySubjectKey' )->willReturn( array( $this->examEvent( array( 'status' => 'published' ) ) ) );
		$sessions = $this->createMock( ExamSessionRepository::class );
		// 22:30 UTC 10.03 — это уже 01:30 11.03 по местному времени (+3).
		$sessions->method( 'findByEvent' )->willReturn( array( $this->examSession( array( 'scheduled_at' => '2026-03-10 22:30:00' ) ) ) );
		$service = $this->serviceWith( $events, $sessions );

		self::assertSame( 7, $service->subjectSessionOnDate( 10, 'inf_ege', '2026-03-11' ) );
		self::assertNull( $service->subjectSessionOnDate( 10, 'inf_ege', '2026-03-10' ) );
	}

	public function test_board_denied_for_foreign_event(): void {
		$guard = $this->createMock( ExamAccessGuard::class );
		$guard->method( 'canConductSession' )->willReturn( false );
		$service = new ExamConductViewService(
			$this->events,
			$this->sessions,
			$this->registrations,
			$this->participations,
			$this->participants,
			$this->attempts,
			new \Inc\Services\Exam\ExamResultStatusService( $this->answers ),
			$this->createMock( ExamSourceRepository::class ),
			new \Inc\Services\Exam\ExamParticipantNameService( $this->records, $this->guestData ),
			$this->createMock( RoomRepository::class ),
			$this->roomService,
			$this->scores,
			$guard,
			$this->time,
			$this->createMock( ExamPlanService::class ),
			$this->tokens,
			$this->guestBoard,
			new UserManager(),
			new \Inc\Services\Exam\ExamEventViewService( $this->sessions, $this->sources, $this->registrations, $this->time, $this->createStub( \Inc\Repositories\WPDBRepositories\RoomRepository::class ) ),
			$this->createMock( \Inc\Services\Exam\ExamParticipantProfileService::class ),
		);

		$this->expectException( CodedException::class );
		$service->sessionBoard( 99, 7 );
	}

	public function test_row_actions_for_each_state(): void {
		$open = array( $this->examSession( array( 'id' => '8' ) ) );

		self::assertSame( array( 'cancel', 'transfer', 'arrival' ), $this->service->rowActions( $this->registration( 1, 1 ), null, $open ) );
		self::assertSame( array( 'cancel', 'arrival' ), $this->service->rowActions( $this->registration( 1, 1 ), null, array() ) );
		self::assertSame( array( 'extend' ), $this->service->rowActions( $this->registration( 1, 1 ), $this->attempt( 1, 1, 'in_progress' ), $open ) );
		self::assertSame( array( 'open_work' ), $this->service->rowActions( $this->registration( 1, 1 ), $this->attempt( 1, 1, 'submitted' ), $open ) );
		self::assertSame( array(), $this->service->rowActions( $this->registration( 1, 1, 'missed' ), null, $open ) );
		self::assertSame( array( 'delete_registration' ), $this->service->rowActions( $this->registration( 1, 1, 'cancelled' ), null, $open, $this->participation( 1 ) ) );
		self::assertSame( array( 'anonymize', 'delete_guest' ), $this->service->rowActions( $this->registration( 1, 1, 'cancelled' ), null, $open, $this->participation( 1, null, 'guest' ) ) );
	}

	public function test_seat_action_only_for_arrived_active_registration(): void {
		$arrived = $this->registration( 1, 1, 'confirmed', '2026-03-10 07:50:00' );

		self::assertContains( 'seat', $this->service->rowActions( $arrived, null, array() ) );
		self::assertContains( 'seat', $this->service->rowActions( $arrived, $this->attempt( 1, 1, 'in_progress' ), array() ), 'и пока идёт работа' );
		self::assertNotContains( 'seat', $this->service->rowActions( $this->registration( 1, 1 ), null, array() ), 'приход не отмечен' );
		self::assertNotContains( 'seat', $this->service->rowActions( $this->registration( 1, 1, 'cancelled', '2026-03-10 07:50:00' ), null, array() ) );
	}

	public function test_missed_guest_can_be_moved_to_another_session_but_missed_student_cannot(): void {
		$open   = array( $this->examSession( array( 'id' => '8' ) ) );
		$missed = $this->registration( 1, 1, 'missed' );

		self::assertContains( 'transfer', $this->service->rowActions( $missed, null, $open, $this->participation( 1, null, 'guest' ) ) );
		self::assertNotContains( 'transfer', $this->service->rowActions( $missed, null, array(), $this->participation( 1, null, 'guest' ) ), 'свободных сеансов нет' );
		self::assertNotContains( 'transfer', $this->service->rowActions( $missed, null, $open, $this->participation( 1 ) ), 'ученик записывается сам' );
	}

	public function test_confirm_guest_action_only_for_guest_with_active_registration(): void {
		$guest = $this->participation( 1, null, 'guest' );

		self::assertContains( 'confirm_guest', $this->service->rowActions( $this->registration( 1, 1 ), null, array(), $guest ) );
		self::assertNotContains( 'confirm_guest', $this->service->rowActions( $this->registration( 1, 1 ), null, array(), $this->participation( 1 ) ) );
		self::assertNotContains( 'confirm_guest', $this->service->rowActions( $this->registration( 1, 1, 'cancelled' ), null, array(), $guest ) );
		self::assertNotContains( 'confirm_guest', $this->service->rowActions( $this->registration( 1, 1, 'missed' ), null, array(), $guest ) );
	}

	public function test_guest_row_exposes_staff_confirmation_time_only_for_guests(): void {
		$guest = ExamParticipationDTO::fromArray( array(
			'id' => 1, 'event_id' => 3, 'participant_id' => 101, 'audience' => 'guest', 'current_attempt_id' => null,
			'transfer_allowed' => 0, 'staff_confirmed_at' => '2026-03-10 07:00:00', 'staff_confirmed_by_user_id' => 10,
			'version' => 1, 'created_at' => '2026-03-01 00:00:00', 'updated_at' => '2026-03-01 00:00:00',
		) );
		$this->givenBoard(
			array( $this->registration( 1, 1 ), $this->registration( 2, 2 ) ),
			array( 1 => $guest, 2 => $this->participation( 2 ) ),
			array()
		);
		$this->guestBoard->method( 'paymentOf' )->willReturn( array( 'state' => 'paid', 'label' => 'Оплачено' ) );

		$rows = $this->service->sessionBoard( 10, 7 )['rows'];

		self::assertNotNull( $rows[0]['staff_confirmed_at'] );
		self::assertNull( $rows[1]['staff_confirmed_at'] );
	}

	// ── 8.8.2 допуск и 11b.1 ссылка входа ─────────────────────────────────────────────────────────

	// ── 11b.5 ссылка результата ──────────────────────────────────────────────────────────────────

	// ── 8.8.6 «Ссылка передана» ───────────────────────────────────────────────────────────────────

	// ── 8.8.1 гости в таблице сеанса ──────────────────────────────────────────────────────────────

	public function test_guest_row_has_four_independent_states(): void {
		$this->givenBoard(
			array( $this->registration( 1, 1 ) ),
			array( 1 => $this->participation( 1, null, 'guest' ) ),
			array()
		);
		$this->guestBoard->method( 'paymentOf' )->willReturn( array( 'state' => 'paid', 'label' => 'Оплачено' ) );

		$row = $this->service->sessionBoard( 10, 7 )['rows'][0];

		// Оплата, запись, допуск, попытка — отдельные поля, а не одна «галочка».
		self::assertSame( 'paid', $row['payment']['state'] );
		self::assertSame( 'confirmed', $row['registration_status'] );
		self::assertArrayHasKey( 'admitted_at', $row );
		self::assertNull( $row['admitted_at'] );
		self::assertSame( 'not_started', $row['progress'] );
	}

	public function test_guest_result_is_formed_until_the_result_link_is_marked_passed(): void {
		$this->givenBoard(
			array( $this->registration( 1, 1 ) ),
			array( 1 => $this->participation( 1, 1, 'guest' ) ),
			array( 1 => $this->attempt( 1, 1, 'graded' ) )
		);
		$this->guestBoard->method( 'paymentOf' )->willReturn( array( 'state' => 'paid', 'label' => 'Оплачено' ) );

		$row = $this->service->sessionBoard( 10, 7 )['rows'][0];

		self::assertSame( 'Результат сформирован', $row['result_status_label'] );
		self::assertFalse( $row['result_sent'] );
	}

	public function test_guest_result_is_sent_after_the_result_link_is_marked_passed(): void {
		$this->givenBoard(
			array( $this->registration( 1, 1 ) ),
			array( 1 => $this->participation( 1, 1, 'guest' ) ),
			array( 1 => $this->attempt( 1, 1, 'graded' ) )
		);
		$this->guestBoard->method( 'paymentOf' )->willReturn( array( 'state' => 'paid', 'label' => 'Оплачено' ) );
		$this->tokens->method( 'activeToken' )->willReturnCallback( static fn ( \Inc\Enums\Exam\ExamTokenPurpose $purpose ): ?\Inc\DTO\Exam\ExamAccessTokenDTO => \Inc\Enums\Exam\ExamTokenPurpose::Result === $purpose
			? \Inc\DTO\Exam\ExamAccessTokenDTO::fromArray( array(
				'id' => 31, 'purpose' => 'result', 'target_id' => 1, 'token_hash' => str_repeat( 'a', 64 ), 'generation' => 1, 'issuer_user_id' => 10,
				'created_at' => '2026-03-10 06:00:00', 'passed_at' => '2026-03-10 06:30:00', 'passed_by_user_id' => 10,
			) )
			: null );

		$row = $this->service->sessionBoard( 10, 7 )['rows'][0];

		self::assertSame( 'Результат отправлен', $row['result_status_label'] );
		self::assertTrue( $row['result_sent'] );
		self::assertSame( 'approved', $row['result_status'] );
		self::assertStringStartsWith( 'Ссылка на результат передана 10.03 09:30', $row['result_link_passed'], 'время — местное (+3)' );
		self::assertNull( $row['entry_link_passed'] );
	}

	public function test_board_without_guests_has_no_guest_columns(): void {
		$this->givenBoard(
			array( $this->registration( 1, 1 ) ),
			array( 1 => $this->participation( 1 ) ),
			array()
		);
		$this->guestBoard->expects( self::never() )->method( 'paymentOf' );

		$board = $this->service->sessionBoard( 10, 7 );

		self::assertNull( $board['rows'][0]['payment'] );
		self::assertSame( array(), $board['holds'] );
	}

	public function test_board_lists_holds_apart_from_rows(): void {
		$this->givenBoard( array(), array(), array() );
		$hold = array( 'application_id' => 9, 'name' => 'Иванов Пётр', 'hold_until' => '10:20', 'seconds_left' => 900, 'on_site' => true, 'actions' => array( 'copy_pay_link' ) );
		$this->guestBoard = $this->createMock( \Inc\Services\Exam\ExamGuestBoardService::class );
		$this->guestBoard->method( 'holdsOf' )->willReturn( array( $hold ) );
		$service = new ExamConductViewService(
			$this->events,
			$this->sessions,
			$this->registrations,
			$this->participations,
			$this->participants,
			$this->attempts,
			new \Inc\Services\Exam\ExamResultStatusService( $this->answers ),
			$this->sources,
			new \Inc\Services\Exam\ExamParticipantNameService( $this->records, $this->guestData ),
			$this->createMock( RoomRepository::class ),
			$this->roomService,
			$this->scores,
			$this->guard,
			$this->time,
			$this->createMock( ExamPlanService::class ),
			$this->tokens,
			$this->guestBoard,
			new UserManager(),
			new \Inc\Services\Exam\ExamEventViewService( $this->sessions, $this->sources, $this->registrations, $this->time, $this->createStub( \Inc\Repositories\WPDBRepositories\RoomRepository::class ) ),
			$this->createMock( \Inc\Services\Exam\ExamParticipantProfileService::class ),
		);

		$board = $service->sessionBoard( 10, 7 );

		self::assertSame( array(), $board['rows'], 'Бронь без записи — не строка доски: у неё нет записи, попытки и результата.' );
		self::assertSame( array( $hold ), $board['holds'] );
		self::assertSame( 0, $board['tiles']['registered'] );
	}
}
