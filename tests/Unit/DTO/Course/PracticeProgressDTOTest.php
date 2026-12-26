<?php

declare( strict_types=1 );

namespace Unit\DTO\Course;

use Inc\DTO\Course\PracticeProgressDTO;
use Inc\DTO\Course\SubmissionDTO;
use Inc\DTO\Course\WorkDTO;
use Inc\Enums\Course\SubmissionStatus;
use Inc\Enums\Course\WorkType;
use PHPUnit\Framework\TestCase;

class PracticeProgressDTOTest extends TestCase {

	private function work( array $ids = array( 11, 12, 13 ) ): WorkDTO {
		return new WorkDTO( 1, 'inf', 'Практика', WorkType::Practice, $ids, '', 1, 'publish', taskPoints: array( 11 => 2, 12 => 3, 13 => 4 ) );
	}

	public function test_first_correct_answer_does_not_finish_practice_and_denominator_includes_unanswered(): void {
		$progress = PracticeProgressDTO::fromWork( $this->work(), array( 11 => array( 'verdict' => 'correct', 'score' => 2, 'maxScore' => 2 ) ) );
		self::assertSame( SubmissionStatus::Assigned, $progress->status );
		self::assertSame( 1, $progress->completed );
		self::assertSame( 2, $progress->remaining );
		self::assertSame( 2.0, $progress->score );
		self::assertSame( 9.0, $progress->maxScore );
		self::assertSame( 'unanswered', $progress->verdicts[12]['verdict'] );
	}

	public function test_pending_is_separate_from_completed_and_remaining(): void {
		$progress = PracticeProgressDTO::fromWork( $this->work(), array(
			11 => array( 'verdict' => 'correct', 'score' => 2 ),
			12 => array( 'verdict' => 'pending' ),
			13 => array( 'verdict' => 'incorrect' ),
		) );
		self::assertSame( SubmissionStatus::PendingReview, $progress->status );
		self::assertSame( 1, $progress->completed );
		self::assertSame( 1, $progress->pending );
		self::assertSame( 1, $progress->remaining );
	}

	public function test_teacher_accepts_partial_score_and_completes_practice(): void {
		$row = SubmissionDTO::fromArray( array(
			'id' => 1, 'student_person_id' => 1, 'group_lesson_id' => 1, 'work_id' => 1,
			'work_type' => 'practice', 'task_id' => 12, 'status' => 'graded', 'score' => 1,
			'max_score' => 3, 'graded_by_user_id' => 5,
		) );
		$progress = PracticeProgressDTO::fromWork( $this->work( array( 11, 12 ) ), array(
			11 => array( 'verdict' => 'correct', 'score' => 2 ),
			12 => array( 'verdict' => 'pending' ),
		), array( 12 => $row ) );
		self::assertSame( SubmissionStatus::Graded, $progress->status );
		self::assertSame( 2, $progress->completed );
		self::assertSame( 0, $progress->remaining );
		self::assertSame( 3.0, $progress->score );
		self::assertSame( 5.0, $progress->maxScore );
		self::assertTrue( $progress->verdicts[12]['accepted'] );
	}

	public function test_returned_task_is_open_even_with_old_correct_verdict(): void {
		$row = SubmissionDTO::fromArray( array(
			'id' => 1, 'student_person_id' => 1, 'group_lesson_id' => 1, 'work_id' => 1,
			'work_type' => 'practice', 'task_id' => 12, 'status' => 'returned', 'score' => 3,
			'max_score' => 3, 'graded_by_user_id' => 5,
		) );
		$progress = PracticeProgressDTO::fromWork( $this->work( array( 12 ) ), array( 12 => array( 'verdict' => 'correct', 'accepted' => true, 'score' => 3 ) ), array( 12 => $row ) );
		self::assertSame( SubmissionStatus::Assigned, $progress->status );
		self::assertSame( 1, $progress->remaining );
		self::assertSame( 0.0, $progress->score );
		self::assertFalse( $progress->verdicts[12]['accepted'] );
	}

	public function test_preserves_previous_task_maximum_and_ignores_removed_tasks(): void {
		$progress = PracticeProgressDTO::fromWork( $this->work( array( 11, 12 ) ), array(
			11 => array( 'verdict' => 'correct', 'score' => 1, 'maxScore' => 1 ),
			13 => array( 'verdict' => 'correct', 'score' => 4 ),
		) );
		self::assertSame( 4.0, $progress->maxScore );
		self::assertSame( 1.0, $progress->score );
		self::assertArrayNotHasKey( 13, $progress->verdicts );
	}
}
