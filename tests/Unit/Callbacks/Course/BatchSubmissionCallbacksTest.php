<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Course;

use Inc\Callbacks\Course\BatchSubmissionCallbacks;
use Inc\DTO\Course\SubmissionDTO;
use Inc\DTO\Person\PersonDTO;
use Inc\Enums\Course\SubmissionStatus;
use Inc\Enums\Course\WorkType;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\SubmissionService;
use PHPUnit\Framework\TestCase;

/**
 * Тесты пакетной сдачи работы. Фокус — T14.11: ответ SubmitBatchWork несёт
 * per-task вердикты (из answer_text агрегатной строки) для экрана результатов плеера.
 * D4 (.docs/Tasks.md): ajaxGradeBatchTask() — поштучное оценивание submission-работы,
 * та же проверка доступа (canWriteJournal), что у GradingCallbacks::ajaxSaveGrade().
 */
class BatchSubmissionCallbacksTest extends TestCase {

	use \Tests\Support\GroupLessonFixtures;

	private SubmissionService        $service;
	private PersonRepository         $persons;
	private SubmissionRepository     $submissionRepo;
	private GroupLessonRepository    $groupLessons;
	private GroupAccessGuard         $guard;
	private BatchSubmissionCallbacks $cb;
	private \Inc\Services\Course\WorkTaskCheckService $taskChecks;

	/** Ученик ли отправитель: сдавать работу может только член группы занятия. */
	private bool $isMember = true;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$GLOBALS['_fs_test_user_id'] = 7;

		$this->service        = $this->createMock( SubmissionService::class );
		$this->persons        = $this->createMock( PersonRepository::class );
		$this->submissionRepo = $this->createMock( SubmissionRepository::class );
		$this->groupLessons   = $this->createMock( GroupLessonRepository::class );
		$this->guard          = $this->createMock( GroupAccessGuard::class );
		$this->taskChecks     = $this->createMock( \Inc\Services\Course\WorkTaskCheckService::class );
		$this->isMember       = true;

		$this->guard->method( 'isMemberEver' )->willReturnCallback( fn(): bool => $this->isMember );

		$this->cb = new BatchSubmissionCallbacks(
			$this->service, $this->persons, $this->submissionRepo, $this->groupLessons, $this->guard,
			$this->createStub( \Inc\Managers\Course\WorkManager::class ),
			$this->taskChecks,
			new \Inc\Services\Course\WorkSolutionReveal( new \Inc\Services\Task\TaskSolutionService( $this->createStub( \Inc\Services\Task\CorrectAnswerResolver::class ) ), new \Inc\Managers\Wp\PostManager() ),
			$this->createStub( \Inc\Services\Course\ContinuationWorkProgressService::class ),
		);
	}

	private function aggregate( string $verdictsJson, float $score, float $maxScore ): SubmissionDTO {
		return new SubmissionDTO(
			id             : 10,
			studentPersonId: 99,
			groupLessonId  : 5,
			workId         : 55,
			workType       : WorkType::Practice,
			taskId         : null,
			answerText     : $verdictsJson,
			attachmentId   : null,
			dueAt          : null,
			status         : SubmissionStatus::PendingReview,
			score          : $score,
			maxScore       : $maxScore,
			feedback       : null,
			gradedByUserId : null,
			submittedAt    : '2026-07-03 12:00:00',
			gradedAt       : null,
			createdAt      : '2026-07-03 12:00:00',
			updatedAt      : '2026-07-03 12:00:00',
		);
	}

	public function test_practice_task_submits_only_one_answer_and_returns_server_state(): void {
		$this->persons->method( 'findByWpUserId' )->willReturn( PersonDTO::fromArray( array( 'id' => 99, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00' ) ) );
		$this->groupLessons->method( 'find' )->with( 5 )->willReturn( $this->makeRow( 5 ) );
		$this->service->expects( self::once() )->method( 'submitPracticeTask' )->with( 99, 5, 55, 71, '42', false )->willReturn( $this->aggregate( '{}', 1, 2 ) );
		$this->service->expects( self::never() )->method( 'submitBatch' );
		$this->service->method( 'practicePlayerState' )->willReturn( array( 'completed' => 1, 'remaining' => 1 ) );
		$_POST = array( 'group_lesson_id' => '5', 'work_id' => '55', 'task_id' => '71', 'answer' => '"42"', 'manual' => '0' );
		$r = fs_test_capture_json( fn() => $this->cb->ajaxSubmitPracticeTask() );
		self::assertTrue( $r->success );
		self::assertSame( 1, $r->payload['completed'] );
	}

	public function test_practice_code_save_uses_separate_endpoint(): void {
		$this->persons->method( 'findByWpUserId' )->willReturn( PersonDTO::fromArray( array( 'id' => 99, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00' ) ) );
		$this->groupLessons->method( 'find' )->with( 5 )->willReturn( $this->makeRow( 5 ) );
		$result = array( 'answer' => '{"text":"42","code":"  print(42)"}', 'code_revision' => 'r2' );
		$this->service->expects( self::once() )->method( 'savePracticeCode' )->with( 99, 5, 55, 71, '  print(42)', 'r1' )->willReturn( $result );
		$this->service->expects( self::never() )->method( 'submitPracticeTask' );
		$_POST = array( 'group_lesson_id' => '5', 'work_id' => '55', 'task_id' => '71', 'code' => '"  print(42)"', 'revision' => 'r1' );
		$r = fs_test_capture_json( fn() => $this->cb->ajaxSavePracticeCode() );
		self::assertTrue( $r->success );
		self::assertSame( $result, $r->payload );
	}

	public function test_practice_prepare_denies_non_member_before_service(): void {
		$this->isMember = false;
		$this->persons->method( 'findByWpUserId' )->willReturn( PersonDTO::fromArray( array( 'id' => 99, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00' ) ) );
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow( 5 ) );
		$this->service->expects( self::never() )->method( 'preparePracticePlayerState' );
		$_POST = array( 'group_lesson_id' => '5', 'work_id' => '55' );
		$r = fs_test_capture_json( fn() => $this->cb->ajaxPreparePractice() );
		self::assertFalse( $r->success );
		self::assertSame( 'W-NOT-MEMBER', $r->payload['code'] );
	}

	public function test_submit_batch_returns_per_task_verdicts(): void {
		$this->persons->method( 'findByWpUserId' )->with( 7 )
			->willReturn( PersonDTO::fromArray( array( 'id' => 99, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00' ) ) );

		$this->groupLessons->method( 'find' )->with( 5 )->willReturn( $this->makeRow( 5 ) );

		$verdicts = '{"71":{"verdict":"correct","score":1,"maxScore":1},"72":{"verdict":"pending","score":0,"maxScore":1}}';
		$this->service->method( 'submitBatch' )
			->with( 99, 5, 55, array( '71' => array( 'o2' ), '72' => 'текст' ) )
			->willReturn( $this->aggregate( $verdicts, 1.0, 2.0 ) );

		$_POST = array(
			'group_lesson_id' => '5',
			'work_id'         => '55',
			'answers'         => '{"71":["o2"],"72":"текст"}',
		);

		$r = fs_test_capture_json( fn() => $this->cb->ajaxSubmitBatchWork() );

		self::assertTrue( $r->success );
		self::assertSame( 'pending_review', $r->payload['status'] );
		self::assertSame( 1, $r->payload['correct'] );
		self::assertSame( 2, $r->payload['total'] );
		self::assertSame( 'correct', $r->payload['per_task']['71']['verdict'] );
		self::assertSame( 'pending', $r->payload['per_task']['72']['verdict'] );
		self::assertSame( '2026-07-03 12:00:00', $r->payload['submitted_at'] );
	}

	public function test_submit_batch_with_non_json_aggregate_returns_empty_per_task(): void {
		$this->persons->method( 'findByWpUserId' )->willReturn(
			PersonDTO::fromArray( array( 'id' => 99, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00' ) )
		);
		$this->groupLessons->method( 'find' )->with( 5 )->willReturn( $this->makeRow( 5 ) );
		$this->service->method( 'submitBatch' )->willReturn( $this->aggregate( 'не json', 0.0, 2.0 ) );

		$_POST = array( 'group_lesson_id' => '5', 'work_id' => '55', 'answers' => '{}' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxSubmitBatchWork() );

		self::assertTrue( $r->success );
		self::assertSame( array(), $r->payload['per_task'] );
	}

	/** Преподаватель в teacher-режиме плеера ученической сдачи не создаёт. */
	public function test_submit_batch_rejects_non_member(): void {
		$this->isMember = false;
		$this->groupLessons->method( 'find' )->with( 5 )->willReturn( $this->makeRow( 5 ) );
		$this->persons->method( 'findByWpUserId' )->willReturn(
			PersonDTO::fromArray( array( 'id' => 99, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00' ) )
		);
		$this->service->expects( $this->never() )->method( 'submitBatch' );

		$_POST = array( 'group_lesson_id' => '5', 'work_id' => '55', 'answers' => '{}' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxSubmitBatchWork() );

		self::assertFalse( $r->success );
		// Код и номер инцидента — их ученик видит в тосте, по ним запись ищется в журнале «Ошибки».
		self::assertSame( 'W-NOT-MEMBER', $r->payload['code'] );
		self::assertMatchesRegularExpression( '/^[0-9A-F]{6}$/', $r->payload['ref'] );
	}

	public function test_submit_batch_invalid_answers_errors(): void {
		$this->service->expects( $this->never() )->method( 'submitBatch' );
		$_POST = array( 'group_lesson_id' => '5', 'work_id' => '55', 'answers' => 'мусор' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSubmitBatchWork() )->success );
	}

	public function test_submit_batch_access_violation_errors(): void {
		$this->groupLessons->method( 'find' )->with( 5 )->willReturn( $this->makeRow( 5 ) );
		$this->persons->method( 'findByWpUserId' )->willReturn(
			PersonDTO::fromArray( array( 'id' => 99, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00' ) )
		);
		$this->service->method( 'submitBatch' )
			->willThrowException( new \InvalidArgumentException( 'Сдача недоступна.' ) );

		$_POST = array( 'group_lesson_id' => '5', 'work_id' => '55', 'answers' => '{}' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSubmitBatchWork() )->success );
	}

	// ── ajaxGradeBatchTask (D4) ───────────────────────────────────────────────

	private function perTaskRow( int $id, int $groupLessonId ): SubmissionDTO {
		return new SubmissionDTO(
			id: $id, studentPersonId: 99, groupLessonId: $groupLessonId, workId: 55, workType: WorkType::Practice,
			taskId: 71, answerText: 'ответ', attachmentId: null, dueAt: null,
			status: SubmissionStatus::PendingReview, score: null, maxScore: 1.0, feedback: null,
			gradedByUserId: null, submittedAt: '2026-07-03 12:00:00', gradedAt: null,
			createdAt: '', updatedAt: '',
		);
	}

	public function test_grade_batch_task_not_found_errors(): void {
		$this->submissionRepo->method( 'find' )->willReturn( null );
		$this->service->expects( $this->never() )->method( 'gradeBatchTask' );
		$_POST = array( 'submission_id' => '501', 'score' => '1' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGradeBatchTask() )->success );
	}

	public function test_grade_batch_task_denies_without_group_access(): void {
		$this->submissionRepo->method( 'find' )->willReturn( $this->perTaskRow( 501, 5 ) );
		$this->groupLessons->method( 'find' )->with( 5 )->willReturn(
			\Inc\DTO\Course\GroupLessonDTO::fromArray( array( 'id' => 5, 'group_id' => 7, 'position' => 1 ) )
		);
		$this->guard->method( 'canWriteJournal' )->with( 7, 7 )->willReturn( false );
		$this->service->expects( $this->never() )->method( 'gradeBatchTask' );
		$_POST = array( 'submission_id' => '501', 'score' => '1' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGradeBatchTask() )->success );
	}

	public function test_grade_batch_task_grades_when_access_allowed(): void {
		$this->submissionRepo->method( 'find' )->willReturn( $this->perTaskRow( 501, 5 ) );
		$this->groupLessons->method( 'find' )->with( 5 )->willReturn(
			\Inc\DTO\Course\GroupLessonDTO::fromArray( array( 'id' => 5, 'group_id' => 7, 'position' => 1 ) )
		);
		$this->guard->method( 'canWriteJournal' )->willReturn( true );
		$this->service->expects( $this->once() )
			->method( 'gradeBatchTask' )
			->with( 501, 1.0, 'Хорошо', 7 );
		$_POST = array( 'submission_id' => '501', 'score' => '1', 'feedback' => 'Хорошо' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxGradeBatchTask() );

		self::assertTrue( $r->success );
		self::assertSame( 501, $r->payload['submission_id'] );
	}
	public function test_submit_returns_fractional_points_and_authoritative_manual_task_snapshot(): void {
		$this->persons->method('findByWpUserId')->willReturn(PersonDTO::fromArray(['id'=>99,'created_at'=>'2024-01-01 00:00:00','updated_at'=>'2024-01-01 00:00:00']));
		$this->groupLessons->method('find')->willReturn($this->makeRow(5));
		$this->service->method('submitBatch')->willReturn($this->aggregate('{"72":{"verdict":"incorrect","score":2.5,"maxScore":3}}',2.5,3.0));
		$task=SubmissionDTO::fromArray(['id'=>20,'student_person_id'=>99,'group_lesson_id'=>5,'work_id'=>55,'work_type'=>'homework','task_id'=>72,'status'=>'graded','score'=>2.5,'max_score'=>3,'answer_text'=>'manual answer','feedback'=>'reviewed','created_at'=>'2024-01-01 00:00:00','updated_at'=>'2024-01-01 00:00:00']);
		$this->service->method('getSubmissionsForView')->willReturn([$task]);
		$_POST=['group_lesson_id'=>'5','work_id'=>'55','answers'=>'{"72":"manual answer"}'];
		$reply=fs_test_capture_json(fn()=>$this->cb->ajaxSubmitBatchWork());
		self::assertTrue($reply->success);
		self::assertSame(2.5,$reply->payload['score']);
		self::assertSame(3.0,$reply->payload['max_score']);
		self::assertSame(2.5,$reply->payload['task_results'][72]['score']);
		self::assertSame('graded',$reply->payload['task_results'][72]['status']);
	}

}
