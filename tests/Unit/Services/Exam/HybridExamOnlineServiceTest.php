<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\DTO\Assessment\AttemptAnswerDTO;
use Inc\DTO\Assessment\AttemptDTO;
use Inc\Repositories\WPDBRepositories\AssessmentAnswerRepository;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Services\Exam\PaperMathExamConfig;
use Inc\Services\Exam\HybridExamGradeService;
use Inc\Services\Exam\HybridExamOnlineService;
use PHPUnit\Framework\TestCase;

class HybridExamOnlineServiceTest extends TestCase {
	private function snapshot(): array {
		$tasks = array();
		foreach ( ( new PaperMathExamConfig() )->unitMaxScores() as $number => $max ) {
			$tasks[$number] = array( 'task_id' => $number + 100, 'online' => $number <= 12, 'max' => $max, 'answer' => '0.5', 'criteria' => array(), 'condition_html' => 'Условие', 'review_solution' => array( 'html' => 'Секрет' ) );
		}
		return array( 'paper_tasks' => $tasks, 'unit_count' => 19, 'primary_max' => 32 );
	}

	public function test_mixed_positions_and_weights_come_from_the_snapshot(): void {
		$tasks = array( 1 => $this->snapshot()['paper_tasks'][13], 2 => $this->snapshot()['paper_tasks'][1] );
		$tasks[2]['max'] = 3;
		$grading = new HybridExamGradeService();
		$service = new HybridExamOnlineService( $this->createStub( AssessmentAnswerRepository::class ), $this->createStub( AssessmentAttemptRepository::class ), $grading );
		$snapshot = array( 'paper_tasks' => $tasks, 'unit_count' => 2, 'primary_max' => 5 );
		$rows = $service->studentTasks( $snapshot );
		self::assertFalse( $rows[1]['online'] );
		self::assertTrue( $rows[2]['online'] );
		$result = $grading->evaluate( $tasks, array( 2 => array( 'answer' => '0,5' ) ), true );
		self::assertSame( 3, $result['tasks'][2]['score'] );
		self::assertNull( $result['tasks'][1]['score'] );
		unset( $snapshot['paper_tasks'][2] );
		$this->expectException( \InvalidArgumentException::class );
		$service->studentTasks( $snapshot );
	}

	private function attempt( string $status = 'in_progress' ): AttemptDTO {
		return AttemptDTO::fromArray( array(
			'id' => 1, 'assessment_id' => 2, 'student_person_id' => 3, 'attempt_number' => 1,
			'started_at' => '2026-12-10 10:00:00', 'deadline_at' => '2026-12-10 13:55:00',
			'status' => $status, 'exam_participation_id' => 4,
		) );
	}

	public function test_student_projection_never_contains_grading_data(): void {
		$service = new HybridExamOnlineService( $this->createMock( AssessmentAnswerRepository::class ), $this->createMock( AssessmentAttemptRepository::class ), new HybridExamGradeService() );
		$rows = $service->studentTasks( $this->snapshot() );
		self::assertCount( 19, $rows );
		self::assertTrue( $rows[12]['online'] );
		self::assertFalse( $rows[13]['online'] );
		foreach ( $rows as $row ) {
			self::assertArrayNotHasKey( 'answer', $row );
			self::assertArrayNotHasKey( 'answer_mode', $row );
			self::assertArrayNotHasKey( 'criteria', $row );
			self::assertArrayNotHasKey( 'review_solution', $row );
		}
	}

	public function test_second_part_cannot_be_written_by_student(): void {
		$answers = $this->createMock( AssessmentAnswerRepository::class );
		$answers->expects( self::never() )->method( 'saveAnswer' );
		$service = new HybridExamOnlineService( $answers, $this->createMock( AssessmentAttemptRepository::class ), new HybridExamGradeService() );
		$this->expectException( \InvalidArgumentException::class );
		$service->save( $this->attempt(), $this->snapshot(), 113, '1', '2026-12-10 10:05:00' );
	}

	public function test_first_part_preserves_raw_numeric_answer(): void {
		$answers = $this->createMock( AssessmentAnswerRepository::class );
		$answers->expects( self::once() )->method( 'saveAnswer' )->with( 1, 101, '0,500', '2026-12-10 10:05:00' )->willReturn( true );
		$service = new HybridExamOnlineService( $answers, $this->createMock( AssessmentAttemptRepository::class ), new HybridExamGradeService() );
		$service->save( $this->attempt(), $this->snapshot(), 101, '0,500', '2026-12-10 10:05:00' );
	}

	public function test_wrong_text_is_saved_even_for_numeric_reference(): void {
		$answers = $this->createMock( AssessmentAnswerRepository::class );
		$answers->expects( self::once() )->method( 'saveAnswer' )->with( 1, 101, 'не знаю', '2026-12-10 10:05:00' )->willReturn( true );
		$service = new HybridExamOnlineService( $answers, $this->createStub( AssessmentAttemptRepository::class ), new HybridExamGradeService() );
		$service->save( $this->attempt(), $this->snapshot(), 101, 'не знаю', '2026-12-10 10:05:00' );
	}

	public function test_online_only_text_exam_is_graded_without_paper(): void {
		$answers = $this->createMock( AssessmentAnswerRepository::class );
		$attempts = $this->createMock( AssessmentAttemptRepository::class );
		$answers->method( 'listByAttempt' )->willReturn( array( new AttemptAnswerDTO( 1, 1, 101, 'Слово', null, null, null, null, null ) ) );
		$answers->expects( self::once() )->method( 'saveAnswer' )->with( 1, 101, 'Слово', '2026-12-10 10:05:00' )->willReturn( true );
		$answers->expects( self::once() )->method( 'upsert' )->with( 1, 101, array( 'max_score' => 2, 'score' => 2, 'is_correct' => 1 ) )->willReturn( true );
		$attempts->expects( self::once() )->method( 'update' )->with( 1, array(
			'status' => 'graded', 'submitted_at' => '2026-12-10 11:00:00', 'total_score' => 2, 'max_score' => 2,
		) )->willReturn( true );
		$attempts->method( 'find' )->willReturn( $this->attempt( 'graded' ) );
		$service = new HybridExamOnlineService( $answers, $attempts, new HybridExamGradeService() );
		$snapshot = array( 'paper_tasks' => array( 1 => array( 'task_id' => 101, 'max' => 2, 'online' => true, 'answer_mode' => 'text', 'answer' => 'слово' ) ), 'unit_count' => 1, 'primary_max' => 2 );
		$service->save( $this->attempt(), $snapshot, 101, 'Слово', '2026-12-10 10:05:00' );
		$service->submit( $this->attempt(), $snapshot, '2026-12-10 11:00:00' );
	}

	public function test_submission_grades_online_part_but_leaves_paper_pending(): void {
		$answers = $this->createMock( AssessmentAnswerRepository::class );
		$attempts = $this->createMock( AssessmentAttemptRepository::class );
		$answers->method( 'listByAttempt' )->willReturn( array(
			new AttemptAnswerDTO( 1, 1, 101, '0,500', null, null, null, null, null ),
			new AttemptAnswerDTO( 2, 1, 102, '0', null, null, null, null, null ),
		) );
		$written = array();
		$answers->expects( self::exactly( 19 ) )->method( 'upsert' )->willReturnCallback(
			static function ( int $attemptId, int $taskId, array $data ) use ( &$written ): bool {
				$written[$taskId] = $data;
				return true;
			}
		);
		$attempts->expects( self::once() )->method( 'update' )->with( 1, array(
			'status' => 'submitted', 'submitted_at' => '2026-12-10 11:00:00', 'total_score' => null, 'max_score' => 32,
		) )->willReturn( true );
		$attempts->method( 'find' )->willReturn( $this->attempt( 'submitted' ) );
		$service = new HybridExamOnlineService( $answers, $attempts, new HybridExamGradeService() );
		$service->submit( $this->attempt(), $this->snapshot(), '2026-12-10 11:00:00' );
		self::assertSame( 1, $written[101]['score'] );
		self::assertSame( 0, $written[102]['score'] );
		self::assertSame( 0, $written[112]['score'] );
		foreach ( range( 113, 119 ) as $id ) {
			self::assertNull( $written[$id]['score'] );
			self::assertNull( $written[$id]['is_correct'] );
		}
	}
}
