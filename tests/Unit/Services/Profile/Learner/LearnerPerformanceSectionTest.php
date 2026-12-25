<?php

declare( strict_types=1 );

namespace Unit\Services\Profile\Learner;

use Inc\DTO\Assessment\AssessmentDTO;
use Inc\DTO\Assessment\AttemptDTO;
use Inc\DTO\Course\GradebookEntryDTO;
use Inc\DTO\Course\SubmissionDTO;
use Inc\DTO\Profile\LearnerContextDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Assessment\ScoringPolicy;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\AttendanceRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Services\Assessment\AttemptRevealPolicy;
use Inc\Services\Course\GradebookService;
use Inc\Services\Course\ContinuationWorkProgressService;
use Inc\Services\Course\HomeworkDeadlineService;
use Inc\Services\Course\WorkMarksService;
use Inc\Services\Profile\Learner\LearnerPerformanceSection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Дневник ученика: экзамен станции, результат которого учитель ещё не утвердил, показывается
 * как «На проверке» — без балла и без крестиков по заданиям.
 */
class LearnerPerformanceSectionTest extends TestCase {

	private GradebookService&MockObject $gradebook;
	private SubmissionRepository&MockObject $submissions;
	private AssessmentAttemptRepository&MockObject $attempts;
	private AssessmentManager&MockObject $assessments;
	private WorkMarksService&MockObject $marks;
	private LearnerPerformanceSection $section;
	private ContinuationWorkProgressService $continuations;

	protected function setUp(): void {
		parent::setUp();

		$this->gradebook   = $this->createMock( GradebookService::class );
		$this->attempts    = $this->createMock( AssessmentAttemptRepository::class );
		$this->assessments = $this->createMock( AssessmentManager::class );
		$this->marks       = $this->createMock( WorkMarksService::class );
		$deadlines         = $this->createMock( HomeworkDeadlineService::class );
		$deadlines->method( 'missed' )->willReturn( array() );

		$this->section = new LearnerPerformanceSection(
			$this->gradebook,
			$this->createMock( AttendanceRepository::class ),
			$this->submissions = $this->createMock( SubmissionRepository::class ),
			$this->attempts,
			new \Inc\Services\Course\LessonWorkLink( $this->createMock( LessonManager::class ) ),
			$deadlines,
			$this->marks,
			$this->assessments,
			new AttemptRevealPolicy( $this->createStub( \Inc\Repositories\WPDBRepositories\ExamParticipationRepository::class ), $this->createStub( \Inc\Repositories\WPDBRepositories\ExamAccessTokenRepository::class ), $this->createStub( \Inc\Services\Exam\ExamResultStatusService::class ) ),
			$this->continuations = $this->createStub( ContinuationWorkProgressService::class ),
		);
	}

	private function entry(): GradebookEntryDTO {
		return new GradebookEntryDTO(
			studentPersonId: 11, groupId: 1, sourceType: 'attempt', sourceId: 5, title: 'Экзамен', category: 'assessment',
			score: 62.0, maxScore: 100.0, gradedAt: '2026-09-29 12:41:00', displayType: 'fraction',
		);
	}

	private function arrange( AssessmentKind $kind, ?string $approvedAt, string $status = 'graded' ): void {
		$this->gradebook->method( 'forStudent' )->willReturn( array( $this->entry() ) );
		$this->marks->method( 'marksFor' )->willReturn( array( 'incorrect', 'incorrect', 'correct' ) );
		$this->attempts->method( 'find' )->willReturn( AttemptDTO::fromArray( array(
			'id' => 5, 'assessment_id' => 9, 'student_person_id' => 11, 'attempt_number' => 1, 'status' => $status,
			'started_at' => '2026-09-29 10:00:00', 'deadline_at' => '2026-09-29 13:00:00', 'approved_at' => $approvedAt,
			'created_at' => '2026-09-29 10:00:00',
		) ) );
		$this->assessments->method( 'get' )->willReturn( new AssessmentDTO(
			id: 9, subjectKey: 'inf', title: 'Экзамен', taskIds: array( 1, 2, 3 ),
			timeLimit: 0, attemptsAllowed: 0, passScore: 0.0, scoringPolicy: ScoringPolicy::Highest,
			status: 'publish', kind: $kind, taskPoints: array(), scoreMap: array(),
		) );
	}

	private function grades(): array {
		return $this->section->grades( new LearnerContextDTO( array(), array(), array(), array(), array(), '2026-10-01 10:00:00' ), 11 );
	}

	public function test_unapproved_ege_exam_is_shown_as_pending_without_marks(): void {
		$this->arrange( AssessmentKind::EgeComputer, null );

		$row = $this->grades()[0];

		self::assertSame( 'pending', $row['display'] );
		self::assertSame( 'На проверке', $row['value'] );
		self::assertSame( array( 'pending', 'pending', 'pending' ), $row['marks'] );
	}

	public function test_approved_ege_exam_shows_real_result(): void {
		$this->arrange( AssessmentKind::EgeComputer, '2026-09-29 18:00:00' );

		$row = $this->grades()[0];

		self::assertSame( 'fraction', $row['display'] );
		self::assertSame( '62/100', $row['value'] );
		self::assertSame( array( 'incorrect', 'incorrect', 'correct' ), $row['marks'] );
	}

	public function test_control_exam_is_never_hidden(): void {
		$this->arrange( AssessmentKind::Control, null );

		$row = $this->grades()[0];

		self::assertSame( 'fraction', $row['display'] );
		self::assertSame( array( 'incorrect', 'incorrect', 'correct' ), $row['marks'] );
	}
	public function test_grades_reuse_current_facts_and_batch_historical_rows_for_the_selected_child(): void {
		$entry = static fn( int $person, int $gl, int $id ) => new GradebookEntryDTO(
			studentPersonId: $person, groupId: 1, sourceType: 'submission', sourceId: $id, title: 'Работа', category: 'homework',
			score: 1.0, maxScore: 2.0, gradedAt: '2026-10-01 09:00:00', displayType: 'fraction', groupLessonId: $gl, groupKey: 'work:5',
		);
		$sub = static fn( int $person, int $gl, int $id ) => SubmissionDTO::fromArray( array(
			'id' => $id, 'student_person_id' => $person, 'group_lesson_id' => $gl, 'work_id' => 5, 'status' => 'graded',
		) );
		$first = $sub( 11, 10, 101 );
		$old = $sub( 11, 20, 102 );
		$otherChild = $sub( 12, 10, 103 );
		$this->gradebook->method( 'forStudent' )->willReturnMap( array(
			array( 11, array( $entry( 11, 10, 101 ), $entry( 11, 20, 102 ) ) ),
			array( 12, array( $entry( 12, 10, 103 ) ) ),
		) );
		$this->submissions->expects( self::once() )->method( 'listByGroupLessons' )->with( array( 20 ), 11 )->willReturn( array( 20 => array( $old ) ) );
		$this->submissions->expects( self::never() )->method( 'find' );
		$this->marks->expects( self::exactly( 3 ) )->method( 'marksForSubmission' )->willReturnCallback( static function ( SubmissionDTO $sub, array $facts ): array {
			self::assertSame( array( $sub ), $facts );
			return 11 === $sub->studentPersonId ? array( 'correct' ) : array( 'incorrect' );
		} );
		$ctx = new LearnerContextDTO( array(), array(), array(), array(), array(), '2026-10-01 10:00:00' );
		self::assertSame( array( array( 'correct' ), array( 'correct' ) ), array_column( $this->section->grades( $ctx, 11, array( 10 => array( $first ) ) ), 'marks' ) );
		self::assertSame( array( array( 'incorrect' ) ), array_column( $this->section->grades( $ctx, 12, array( 10 => array( $otherChild ) ) ), 'marks' ) );
	}

}
