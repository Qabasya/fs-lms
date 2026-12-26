<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Course;

use Inc\DTO\Course\SubmissionDTO;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;
use Inc\Services\Course\EffectiveWorksResolver;
use Inc\Services\Course\LessonVisibilityService;
use Inc\Services\Course\WorkProgressService;
use PHPUnit\Framework\TestCase;

class WorkProgressPracticeTest extends TestCase {

	public function test_canonical_snapshot_keeps_returned_answer_instead_of_reviving_old_grade(): void {
		$base = array( 'student_person_id' => 10, 'work_id' => 3, 'work_type' => 'practice' );
		$old = SubmissionDTO::fromArray( $base + array(
			'id' => 20, 'group_lesson_id' => 7, 'task_id' => 42, 'status' => 'graded',
			'graded_by_user_id' => 5, 'score' => 2, 'max_score' => 2, 'submitted_at' => '2026-12-25 12:00:00',
		) );
		$current = SubmissionDTO::fromArray( $base + array(
			'id' => 30, 'group_lesson_id' => 5, 'task_id' => 42, 'status' => 'returned',
			'score' => 0, 'max_score' => 2, 'submitted_at' => '2026-12-24 12:00:00',
		) );
		$verdict = array( 'verdict' => 'returned', 'accepted' => false, 'score' => 0, 'submission_id' => 30 );
		$canonical = SubmissionDTO::fromArray( $base + array(
			'id' => 31, 'group_lesson_id' => 5, 'status' => 'assigned',
			'answer_text' => wp_json_encode( array( 42 => $verdict ) ), 'submitted_at' => '2026-12-24 12:00:00',
		) );
		$oldSummary = SubmissionDTO::fromArray( $base + array(
			'id' => 21, 'group_lesson_id' => 7, 'status' => 'graded',
			'answer_text' => wp_json_encode( array( 42 => array( 'verdict' => 'correct' ) ) ), 'submitted_at' => '2026-12-25 12:00:00',
		) );
		$submissions = $this->createStub( SubmissionRepository::class );
		$submissions->method( 'listByGroupLessons' )->willReturn( array( 5 => array( $canonical, $current ), 7 => array( $oldSummary, $old ) ) );
		$service = new WorkProgressService(
			$this->createStub( GroupLessonRepository::class ),
			$this->createStub( EffectiveWorksResolver::class ),
			$this->createStub( LessonVisibilityService::class ),
			$submissions,
			$this->createStub( TaskAttemptRepository::class ),
		);
		$facts = $service->facts( array( 5, 7 ), 10, 3 );
		self::assertSame( $canonical, $facts['latest'] );
		self::assertSame( $current, $facts['tasks'][42] );
		self::assertSame( $verdict, $facts['verdicts'][42] );
	}
}
