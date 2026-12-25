<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\SubmissionDTO;
use Inc\Enums\Course\SubmissionStatus;
use Inc\Enums\Course\WorkType;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Course\WorkManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Services\Course\SubmissionGradeSource;
use PHPUnit\Framework\TestCase;

class SubmissionGradeSourceTest extends TestCase {

	private SubmissionRepository&\PHPUnit\Framework\MockObject\MockObject $submissions;
	private GroupLessonRepository&\PHPUnit\Framework\MockObject\MockObject $groupLessons;
	private LessonManager&\PHPUnit\Framework\MockObject\MockObject $lessonManager;
	private WorkManager&\PHPUnit\Framework\MockObject\MockObject $works;
	private SubmissionGradeSource $source;

	protected function setUp(): void {
		parent::setUp();
		$this->submissions   = $this->createMock( SubmissionRepository::class );
		$this->groupLessons  = $this->createMock( GroupLessonRepository::class );
		$this->lessonManager = $this->createMock( LessonManager::class );
		$this->works         = $this->createMock( WorkManager::class );
		$this->source = new SubmissionGradeSource( $this->submissions, $this->groupLessons, $this->lessonManager, $this->works );
	}

	private function sub( ?string $submittedAt, ?string $dueAt ): SubmissionDTO {
		return new SubmissionDTO(
			id: 1, studentPersonId: 10, groupLessonId: 5, workId: 3, workType: WorkType::Practice,
			taskId: null, answerText: 'x', attachmentId: null, dueAt: $dueAt,
			status: SubmissionStatus::Graded, score: 5.0, maxScore: 5.0, feedback: null,
			gradedByUserId: null, submittedAt: $submittedAt, gradedAt: null,
			createdAt: '', updatedAt: '',
		);
	}

	private function row(): GroupLessonDTO {
		return new GroupLessonDTO(
			id: 5, groupId: 1, lessonId: null, position: 0, workIdsSnapshot: null, extraWorkIds: [],
			scheduledAt: null, endsAt: null, isPinned: false, teacherUserId: null, visibility: 'open',
			openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null,
		);
	}

	/** T12.2 (D13): постоянная метка «Просрочено» пробрасывается из SubmissionDTO::isLate(). */
	public function test_entries_for_group_propagates_is_late(): void {
		$this->submissions->method( 'listForGradebookByGroup' )->willReturn( array(
			$this->sub( '2026-06-05 10:00:00', '2026-06-01 00:00:00' ), // late
		) );
		$this->groupLessons->method( 'findByIds' )->with( array( 5 ) )->willReturn( array( 5 => $this->row() ) );

		$entries = $this->source->entriesForGroup( 1 );

		self::assertCount( 1, $entries );
		self::assertTrue( $entries[0]->isLate );
	}

	public function test_entries_for_group_not_late_when_submitted_on_time(): void {
		$this->submissions->method( 'listForGradebookByGroup' )->willReturn( array(
			$this->sub( '2026-05-30 10:00:00', '2026-06-01 00:00:00' ), // on time
		) );
		$this->groupLessons->method( 'findByIds' )->with( array( 5 ) )->willReturn( array( 5 => $this->row() ) );

		$entries = $this->source->entriesForGroup( 1 );

		self::assertFalse( $entries[0]->isLate );
	}
	public function test_student_grade_source_batches_delivery_and_work_reads_preserving_missing_titles_and_order(): void {
		$sub = static fn( int $id, int $gl, int $work ) => SubmissionDTO::fromArray( array(
			'id' => $id, 'student_person_id' => 10, 'group_lesson_id' => $gl, 'work_id' => $work, 'work_type' => 'homework',
			'status' => 'graded', 'score' => 1, 'max_score' => 2,
		) );
		$this->submissions->method( 'listForGradebookByStudent' )->with( 10 )->willReturn( array( $sub( 1, 5, 3 ), $sub( 2, 5, 3 ), $sub( 3, 6, 4 ), $sub( 4, 99, 5 ) ) );
		$this->groupLessons->expects( self::once() )->method( 'findByIds' )->with( array( 5, 6, 99 ) )->willReturn( array(
			5 => $this->row(), 6 => GroupLessonDTO::fromArray( array( 'id' => 6, 'group_id' => 2, 'lesson_id' => 7, 'position' => 0 ) ),
		) );
		$this->groupLessons->expects( self::never() )->method( 'find' );
		$this->works->expects( self::once() )->method( 'prime' )->with( array( 3, 4, 5 ) );
		$this->works->expects( self::exactly( 3 ) )->method( 'get' )->willReturnCallback( static fn( int $id ) => 3 === $id ? new \Inc\DTO\Course\WorkDTO( 3, 'inf', 'ДЗ', WorkType::Homework, array(), '', 1, 'publish' ) : null );
		$this->lessonManager->expects( self::once() )->method( 'topicsByIds' )->with( array( 7 ) )->willReturn( array( 7 => 'Тема' ) );
		$this->lessonManager->expects( self::never() )->method( 'get' );
		$entries = $this->source->entriesForStudent( 10 );
		self::assertSame( array( 1, 2, 3, 4 ), array_column( $entries, 'sourceId' ) );
		self::assertSame( array( 'ДЗ', 'ДЗ', 'Тема', 'Работа #5' ), array_column( $entries, 'title' ) );
		self::assertSame( array( 1, 1, 2, 0 ), array_column( $entries, 'groupId' ) );
	}

}
