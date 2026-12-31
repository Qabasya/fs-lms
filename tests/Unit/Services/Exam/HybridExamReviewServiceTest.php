<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\DTO\Assessment\AttemptAnswerDTO;
use Inc\DTO\Assessment\AttemptDTO;
use Inc\DTO\Exam\ExamParticipationDTO;
use Inc\Repositories\WPDBRepositories\AssessmentAnswerRepository;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipationRepository;
use Inc\Services\Exam\ExamTime;
use Inc\Services\Exam\HybridExamGradeService;
use Inc\Services\Exam\HybridExamReviewService;
use Inc\Services\Exam\ExamResultStatusService;
use Inc\Shared\CodedException;
use PHPUnit\Framework\TestCase;
use Tests\Support\ExamFixtures;

class HybridExamReviewServiceTest extends TestCase {
	use ExamFixtures;

	private function snapshot(): array {
		return array( 'kind' => 'ege_math_paper', 'requires_pdf' => true, 'requires_approval' => true, 'unit_count' => 2, 'primary_max' => 3, 'paper_tasks' => array(
			1 => array( 'task_id' => 201, 'max' => 1, 'online' => true, 'answer' => '0', 'condition_html' => 'Старое условие' ),
			2 => array( 'task_id' => 202, 'max' => 2, 'online' => false, 'criteria_mode' => 'levels', 'levels' => array( 'Ноль', 'Часть', 'Полностью' ), 'review_solution' => array( 'html' => 'Решение', 'code' => '' ) ),
		) );
	}

	private function attempt(): AttemptDTO {
		return AttemptDTO::fromArray( array( 'id' => 1, 'assessment_id' => 500, 'attempt_number' => 1, 'status' => 'graded', 'total_score' => 1, 'exam_participation_id' => 7, 'result_version' => 2, 'started_at' => '2026-12-10 10:00:00', 'deadline_at' => '2026-12-10 13:55:00' ) );
	}

	private function service( AssessmentAnswerRepository $answers, ?AssessmentAttemptRepository $attempts = null, ?\Inc\Services\Exam\ExamAccessGuard $guard = null ): HybridExamReviewService {
		$participations = $this->createStub( ExamParticipationRepository::class );
		$participant = new ExamParticipationDTO( 7, 3, 4, 'guest', 10, 1, null, null, false, null, null, null, null, 1, '', '' );
		$participations->method( 'find' )->willReturn( $participant );
		$participations->method( 'findForUpdate' )->willReturn( $participant );
		$events = $this->createStub( ExamEventRepository::class );
		$events->method( 'find' )->willReturn( $this->examEvent( array( 'variant_snapshot' => json_encode( array( 500 => $this->snapshot(), 999 => array() ) ) ) ) );
		$time = $this->createStub( ExamTime::class );
		$time->method( 'nowLocal' )->willReturn( '2026-12-10 15:00:00' );
		if ( null === $guard ) {
			$guard = $this->createStub( \Inc\Services\Exam\ExamAccessGuard::class );
			$guard->method( 'canConductAttempt' )->willReturn( true );
		}
		return new HybridExamReviewService( $participations, $events, $answers, $attempts ?? $this->createStub( AssessmentAttemptRepository::class ), new HybridExamGradeService(), $time, $guard );
	}

	public function test_snapshot_rows_distinguish_zero_from_omission(): void {
		$answers = $this->createStub( AssessmentAnswerRepository::class );
		$answers->method( 'listByAttempt' )->willReturn( array(
			new AttemptAnswerDTO( 1, 1, 201, '0', true, 1.0, 1.0, null, null ),
			new AttemptAnswerDTO( 2, 1, 202, null, false, 0.0, 2.0, 8, '2026-12-10' ),
		) );
		$service = $this->service( $answers );
		$snapshot = $service->snapshot( $this->attempt() );
		$rows = $service->taskRows( $this->attempt(), $snapshot );
		self::assertSame( 'Старое условие', $rows[0]['condition'] );
		self::assertSame( '0', $rows[0]['answer'] );
		self::assertSame( 'incorrect', $rows[1]['verdict'] );
		self::assertFalse( $rows[1]['not_started'] );
		self::assertSame( 'Решение', $rows[1]['solution']['html'] );
		self::assertSame( 1.0, $service->gradedTotal( $this->attempt(), $snapshot ) );
		self::assertSame( 'Требуется скан экзаменационной работы (PDF).', ( new ExamResultStatusService( $answers, $service ) )->readinessReason( $this->attempt() ) );
		$scans = $this->createStub( \Inc\Repositories\WPDBRepositories\ExamScanRepository::class );
		$scans->method( 'exists' )->willReturn( true );
		self::assertNull( ( new ExamResultStatusService( $answers, $service, $scans ) )->readinessReason( $this->attempt() ) );
	}

	public function test_missing_answer_blocks_total_even_if_existing_answers_graded(): void {
		$answers = $this->createStub( AssessmentAnswerRepository::class );
		$answers->method( 'listByAttempt' )->willReturn( array( new AttemptAnswerDTO( 1, 1, 201, '0', true, 1.0, 1.0, null, null ) ) );
		$service = $this->service( $answers );
		self::assertNull( $service->gradedTotal( $this->attempt(), $this->snapshot() ) );
		self::assertSame( 'pending', $service->taskRows( $this->attempt(), $this->snapshot() )[1]['verdict'] );
	}

	public function test_manual_grade_validates_level_and_preserves_omission(): void {
		$answers = $this->createStub( AssessmentAnswerRepository::class );
		$answers->method( 'findByAttemptAndTask' )->willReturn( new AttemptAnswerDTO( 2, 1, 202, null, null, null, 2.0, null, null ) );
		$service = $this->service( $answers );
		self::assertSame( 0, $service->manualGrade( $this->attempt(), $this->snapshot(), 202, array( 'state' => 'graded', 'level' => '0' ) )['not_started'] );
		self::assertSame( 1, $service->manualGrade( $this->attempt(), $this->snapshot(), 202, array( 'state' => 'not_started' ) )['not_started'] );
		$this->expectException( CodedException::class );
		$service->manualGrade( $this->attempt(), $this->snapshot(), 202, array( 'state' => 'graded', 'level' => '' ) );
	}

	public function test_complete_manual_sum_and_missing_criterion(): void {
		$answers = $this->createStub( AssessmentAnswerRepository::class );
		$answers->method( 'findByAttemptAndTask' )->willReturn( new AttemptAnswerDTO( 2, 1, 202, null, null, null, 2.0, null, null ) );
		$service = $this->service( $answers );
		$snapshot = $this->snapshot();
		$snapshot['paper_tasks'][2]['criteria_mode'] = 'sum';
		$snapshot['paper_tasks'][2]['criteria'] = array( array( 'label' => 'К1', 'max' => 1 ), array( 'label' => 'К2', 'max' => 1 ) );
		$row = $service->manualGrade( $this->attempt(), $snapshot, 202, array( 'state' => 'graded', 'scores' => array( 1, 0 ) ) );
		self::assertSame( 1, $row['score'] );
		self::assertSame( array( 1, 0 ), json_decode( $row['criteria_scores'], true ) );
		$this->expectException( CodedException::class );
		$service->manualGrade( $this->attempt(), $snapshot, 202, array( 'state' => 'graded', 'scores' => array( 1 ) ) );
	}

	public function test_successful_manual_grade_updates_version_answer_and_totals(): void {
		$answers = $this->createMock( AssessmentAnswerRepository::class );
		$pending = new AttemptAnswerDTO( 2, 1, 202, null, null, null, 2.0, null, null );
		$answers->method( 'findByAttemptAndTask' )->willReturn( $pending );
		$answers->expects( self::once() )->method( 'upsert' )->with( 1, 202, array(
			'score' => 0, 'max_score' => 2, 'is_correct' => 0, 'criteria_scores' => null, 'not_started' => 1,
			'grader_note' => '', 'graded_by_user_id' => 8, 'graded_at' => '2026-12-10 15:00:00',
		) )->willReturn( true );
		$answers->method( 'listByAttempt' )->willReturn( array(
			new AttemptAnswerDTO( 1, 1, 201, '0', true, 1.0, 1.0, null, null ),
			new AttemptAnswerDTO( 2, 1, 202, null, false, 0.0, 2.0, 8, '2026-12-10', notStarted: true ),
		) );
		$attempts = $this->createMock( AssessmentAttemptRepository::class );
		$attempts->method( 'find' )->willReturn( $this->attempt() );
		$attempts->expects( self::once() )->method( 'bumpResultVersion' )->with( 1, 2 )->willReturn( true );
		$attempts->expects( self::once() )->method( 'update' )->with( 1, array( 'status' => 'graded', 'total_score' => 1.0, 'max_score' => 3 ) )->willReturn( true );
		$result = $this->service( $answers, $attempts )->grade( $this->attempt(), 202, array( 'state' => 'not_started' ), '', 8, 2 );
		self::assertSame( 1.0, $result->totalScore );
	}

	public function test_teacher_view_rechecks_assignment_inside_transaction_before_grade(): void {
		$answers = $this->createMock( AssessmentAnswerRepository::class );
		$answers->expects( self::never() )->method( 'upsert' );
		$attempts = $this->createMock( AssessmentAttemptRepository::class );
		$attempt = $this->attempt();
		$attempts->method( 'find' )->willReturn( $attempt );
		$attempts->expects( self::never() )->method( 'bumpResultVersion' );
		$guard = $this->createMock( \Inc\Services\Exam\ExamAccessGuard::class );
		$guard->expects( self::once() )->method( 'canConductAttempt' )->with( 8, $attempt, self::anything(), self::anything(), true, true )->willReturn( false );
		$this->expectException( CodedException::class );
		$this->service( $answers, $attempts, $guard )->grade( $attempt, 202, array( 'state' => 'graded', 'level' => '2' ), '', 8, 2, true );
	}
	public function test_stale_version_cannot_write_grade(): void {
		$answers = $this->createMock( AssessmentAnswerRepository::class );
		$answers->method( 'findByAttemptAndTask' )->willReturn( new AttemptAnswerDTO( 2, 1, 202, null, null, null, 2.0, null, null ) );
		$answers->expects( self::never() )->method( 'upsert' );
		$attempts = $this->createMock( AssessmentAttemptRepository::class );
		$attempts->method( 'find' )->willReturn( $this->attempt() );
		$attempts->expects( self::once() )->method( 'bumpResultVersion' )->with( 1, 1 )->willReturn( false );
		$this->expectException( CodedException::class );
		$this->service( $answers, $attempts )->grade( $this->attempt(), 202, array( 'state' => 'graded', 'level' => '2' ), '', 8, 1 );
	}
}
