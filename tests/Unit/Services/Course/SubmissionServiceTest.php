<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\DTO\Course\BatchCheckResultDTO;
use Inc\DTO\Course\GradeDTO;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\SubmissionDTO;
use Inc\DTO\Course\SubmissionInputDTO;
use Inc\DTO\Course\WorkDTO;
use Inc\DTO\Course\WorkTimingDTO;
use Inc\DTO\Log\Events\LearningEvent;
use Inc\DTO\Person\PersonDTO;
use Inc\Enums\Log\LogEvent;
use Inc\Enums\Course\AttemptSource;
use Inc\Enums\Course\SubmissionStatus;
use Inc\Enums\Course\WorkType;
use Inc\Managers\Wp\MediaManager;
use Inc\Managers\Course\WorkManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;
use Inc\Services\Course\BatchCheckService;
use Inc\Services\Course\EffectiveWorksResolver;
use Inc\Services\Course\LessonAccessPolicy;
use Inc\Services\Course\SubmissionService;
use Inc\Services\Course\WorkProgressService;
use PHPUnit\Framework\TestCase;

class SubmissionServiceTest extends TestCase {

	private SubmissionRepository&\PHPUnit\Framework\MockObject\MockObject $submissions;
	private GroupLessonRepository&\PHPUnit\Framework\MockObject\MockObject $groupLessons;
	private EffectiveWorksResolver&\PHPUnit\Framework\MockObject\MockObject $resolver;
	private WorkManager&\PHPUnit\Framework\MockObject\MockObject $workManager;
	private MediaManager&\PHPUnit\Framework\MockObject\MockObject $mediaManager;
	private LessonAccessPolicy&\PHPUnit\Framework\MockObject\MockObject $policy;
	private LogEventDispatcherInterface&\PHPUnit\Framework\MockObject\MockObject $dispatcher;
	private BatchCheckService&\PHPUnit\Framework\MockObject\MockObject $batchChecker;
	private ClockInterface&\PHPUnit\Framework\MockObject\MockObject $clock;
	private TaskAttemptRepository&\PHPUnit\Framework\MockObject\MockObject $taskAttempts;
	private PersonRepository&\PHPUnit\Framework\MockObject\MockObject $persons;
	private \Inc\Repositories\WPDBRepositories\WorkTaskCheckRepository&\PHPUnit\Framework\MockObject\MockObject $workTaskChecks;
	private \Inc\Services\Assessment\ExamLockService&\PHPUnit\Framework\MockObject\MockObject $examLock;
	private SubmissionService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->submissions  = $this->createMock( SubmissionRepository::class );
		$this->groupLessons = $this->createMock( GroupLessonRepository::class );
		$this->resolver     = $this->createMock( EffectiveWorksResolver::class );
		$this->workManager  = $this->createMock( WorkManager::class );
		$this->mediaManager = $this->createMock( MediaManager::class );
		$this->policy       = $this->createMock( LessonAccessPolicy::class );
		$this->batchChecker = $this->createMock( BatchCheckService::class );
		$this->dispatcher   = $this->createMock( LogEventDispatcherInterface::class );
		$this->clock        = $this->createMock( ClockInterface::class );
		$this->clock->method( 'now' )->willReturn( '2024-06-01 12:00:00' );
		$this->taskAttempts = $this->createMock( TaskAttemptRepository::class );
		$this->persons      = $this->createMock( PersonRepository::class );
		$this->workTaskChecks = $this->createMock( \Inc\Repositories\WPDBRepositories\WorkTaskCheckRepository::class );
		$this->examLock       = $this->createMock( \Inc\Services\Assessment\ExamLockService::class );

		$this->service = new SubmissionService(
			$this->submissions,
			$this->groupLessons,
			$this->resolver,
			$this->workManager,
			$this->mediaManager,
			$this->policy,
			$this->batchChecker,
			$this->dispatcher,
			$this->clock,
			$this->taskAttempts,
			$this->persons,
			new \Inc\Services\Course\HomeworkDeadlineService(
				$this->resolver,
				$this->createStub( \Inc\Services\Course\LessonVisibilityService::class ),
				$this->groupLessons,
			),
			$this->workTaskChecks,
			$this->examLock,
			new WorkProgressService(
				$this->groupLessons,
				$this->resolver,
				$this->createStub( \Inc\Services\Course\LessonVisibilityService::class ),
				$this->submissions,
				$this->taskAttempts,
			),
		);
	}

	private function makeRow( int $workId = 3, bool $allowLate = true, ?string $dueAt = null, array $workDeadlines = [], ?string $scheduledAt = null, int $id = 5 ): GroupLessonDTO {
		return new GroupLessonDTO(
			id              : $id,
			groupId         : 1,
			lessonId        : 10,
			position        : 0,
			workIdsSnapshot : null,
			extraWorkIds    : [],
			scheduledAt     : $scheduledAt,
			endsAt          : null,
			isPinned        : false,
			teacherUserId   : null,
			visibility      : 'open',
			openedAt        : '2024-01-01 00:00:00',
			homeworkDueAt   : $dueAt,
			allowLate       : $allowLate,
			recordingUrl    : null,
			createdByUserId : null,
			updatedByUserId : null,
			workDeadlines   : $workDeadlines,
		);
	}

	private function makeWork( int $id, WorkType $type = WorkType::Practice, array $itemIds = [ 1 ] ): WorkDTO {
		return new WorkDTO(
			id         : $id,
			subjectKey : 'inf',
			title      : "Work #$id",
			workType   : $type,
			itemIds    : $itemIds,
			instructions: '',
			authorId   : 1,
			status     : 'publish',
		);
	}

	private function makeSubmission( int $id, SubmissionStatus $status ): SubmissionDTO {
		return new SubmissionDTO(
			id               : $id,
			studentPersonId  : 10,
			groupLessonId    : 5,
			workId           : 3,
			workType         : WorkType::Practice,
			taskId           : null,
			answerText       : 'old answer',
			attachmentId     : null,
			dueAt            : null,
			status           : $status,
			score            : null,
			maxScore         : null,
			feedback         : null,
			gradedByUserId   : null,
			submittedAt      : '2024-01-01 10:00:00',
			gradedAt         : null,
			createdAt        : '2024-01-01 00:00:00',
			updatedAt        : '2024-01-01 00:00:00',
		);
	}

	public function test_submit_batch_throws_when_canSubmit_false(): void {
		$this->policy->method( 'canSubmit' )->willReturn( false );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->submitBatch( 10, 5, 3, [ 1 => 'a' ] );
	}

	/** Запирающий экзамен: сдача из вкладки, открытой до экзамена, отклоняется. */
	public function test_submit_batch_refused_during_locking_exam(): void {
		$this->policy->method( 'canSubmit' )->willReturn( true );
		$this->examLock->method( 'isLocked' )->with( 10 )->willReturn( true );
		$this->submissions->expects( $this->never() )->method( 'create' );

		try {
			$this->service->submitBatch( 10, 5, 3, [ 1 => 'a' ] );
			self::fail( 'Ожидалось CodedException' );
		} catch ( \Inc\Shared\CodedException $e ) {
			self::assertSame( \Inc\Enums\Log\ErrorCode::WorkAccess, $e->errorCode );
		}
	}

	public function test_submit_batch_throws_when_work_not_in_effective_set(): void {
		$this->policy->method( 'canSubmit' )->willReturn( true );
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );
		$this->resolver->method( 'resolve' )->willReturn( [ $this->makeWork( 99 ) ] );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->submitBatch( 10, 5, 3, [ 1 => 'a' ] );
	}

	/** Срок сдачи не запрещает: работу после него принимаем (даже с allow_late = false), срок уходит в снапшот. */
	public function test_submit_batch_accepts_late_work_and_snapshots_deadline(): void {
		$dueAt = $this->captureDueAt();
		$this->arrangeBatch( $this->makeRow( 3, false, '2000-01-01 00:00:00' ) );

		self::assertInstanceOf( SubmissionDTO::class, $this->service->submitBatch( 10, 5, 3, [ 1 => 'a' ] ) );
		self::assertSame( '2000-01-01 00:00:00', $dueAt->value );
	}

	/** D13: per-work дедлайн важнее legacy homework_due_at занятия. */
	public function test_submit_batch_uses_per_work_deadline_over_legacy_due_at(): void {
		$dueAt = $this->captureDueAt();
		$this->arrangeBatch( $this->makeRow( 3, false, '2030-01-01 00:00:00', [ 3 => '2000-01-01 00:00:00' ] ) );

		$this->service->submitBatch( 10, 5, 3, [ 1 => 'a' ] );

		self::assertSame( '2000-01-01 00:00:00', $dueAt->value );
	}

	/** ДЗ без дедлайна: срок — начало следующего занятия группы (метка «Просрочено» — от него). */
	public function test_homework_without_deadline_snapshots_next_lesson_start(): void {
		$dueAt = $this->captureDueAt();
		$row   = $this->makeRow( 3, true, null, [], '2024-05-01 10:00:00' );
		$this->groupLessons->method( 'listByGroup' )->willReturn( [
			$row,
			$this->makeRow( 3, true, null, [], '2024-05-08 10:00:00', 6 ),
		] );
		$this->arrangeBatch( $row, WorkType::Homework );

		$this->service->submitBatch( 10, 5, 3, [ 1 => 'a' ] );

		self::assertSame( '2024-05-08 10:00:00', $dueAt->value );
	}

	/** Срок, записанный в per-task строку сдачи (заполняется при create). */
	private function captureDueAt(): \stdClass {
		$box = new \stdClass();
		$box->value = 'not-set';
		$this->submissions->method( 'create' )->willReturnCallback( static function ( $dto ) use ( $box ): int {
			$box->value = $dto->dueAt;
			return 1;
		} );
		return $box;
	}

	public function test_submit_batch_per_work_deadline_in_future_bypasses_expired_legacy_block(): void {
		// Legacy-дедлайн занятия истёк, но у работы свой — в будущем.
		$this->arrangeBatch( $this->makeRow( 3, false, '2000-01-01 00:00:00', [ 3 => '2100-01-01 00:00:00' ] ) );

		self::assertInstanceOf( SubmissionDTO::class, $this->service->submitBatch( 10, 5, 3, [ 1 => 'a' ] ) );
	}

	/**
	 * История пересдач: строка submissions перезаписывается, поэтому каждая
	 * сдача дополнительно уходит в task_attempts с ключом `work:{id}`.
	 */
	public function test_submit_batch_records_attempt_history(): void {
		$this->arrangeBatch( $this->makeRow() );
		// Одна сдача уже была — эта вторая: номер попытки = номер сдачи работы.
		$this->taskAttempts->method( 'maxAttemptNumberByStep' )->willReturn( 1 );
		$this->taskAttempts->expects( $this->once() )
			->method( 'create' )
			->with(
				10,
				5,
				AttemptSource::workStepKey( 3 ),
				1,
				2,               // предыдущая сдача была одна → эта вторая
				'a',
				true,
				1.0,
				1.0,
				array()
			);

		$this->service->submitBatch( 10, 5, 3, array( 1 => 'a' ) );
	}

	/** В ленту «Активность» уходит WP-пользователь ученика, а не ID его персоны. */
	public function test_submit_batch_event_actor_is_wp_user_not_person(): void {
		$this->arrangeBatch( $this->makeRow() );
		$this->persons->method( 'find' )->with( 10 )->willReturn(
			new PersonDTO( 10, 77, 'Иванов', 'Иван', null, null, true, null, null, null, '', '' )
		);
		$this->dispatcher->expects( $this->once() )->method( 'dispatch' )
			->with(
				LogEvent::SubmissionMade,
				$this->callback( fn( LearningEvent $e ) => 77 === $e->actorUserId )
			);

		$this->service->submitBatch( 10, 5, 3, array( 1 => 'a' ) );
	}

	/** Верно после неверной проверки кнопкой в этом раунде — вердикт помечается `corrected`. */
	public function test_submit_batch_marks_corrected_after_wrong_check(): void {
		$this->arrangeBatch( $this->makeRow() );
		$this->workTaskChecks->expects( $this->once() )->method( 'listByRound' )
			->with( 10, 5, 3, 1 )
			->willReturn( array( new \Inc\DTO\Course\WorkTaskCheckDTO( 1, 1, 1, 'b', false ) ) );

		$verdicts = null;
		$this->submissions->method( 'create' )->willReturnCallback(
			function ( $input ) use ( &$verdicts ): int {
				if ( null === $input->taskId ) {
					$verdicts = json_decode( (string) $input->answerText, true );
				}
				return 1;
			}
		);

		$this->service->submitBatch( 10, 5, 3, array( 1 => 'a' ) );

		self::assertSame( 'correct', $verdicts[1]['verdict'] );
		self::assertTrue( $verdicts[1]['corrected'] );
	}

	/** Верная проверка без ошибок до неё — обычная зелёная отметка. */
	public function test_submit_batch_without_wrong_check_is_not_corrected(): void {
		$this->arrangeBatch( $this->makeRow() );
		$this->workTaskChecks->method( 'listByRound' )->willReturn(
			array( new \Inc\DTO\Course\WorkTaskCheckDTO( 1, 1, 1, 'a', true ) )
		);

		$verdicts = null;
		$this->submissions->method( 'create' )->willReturnCallback(
			function ( $input ) use ( &$verdicts ): int {
				if ( null === $input->taskId ) {
					$verdicts = json_decode( (string) $input->answerText, true );
				}
				return 1;
			}
		);

		$this->service->submitBatch( 10, 5, 3, array( 1 => 'a' ) );

		self::assertArrayNotHasKey( 'corrected', $verdicts[1] );
	}

	/** Общая обвязка успешного пути submitBatch: доступ, работа, пустой вердикт. */
	/** Замер плеера: длительность раунда — в агрегат и в историю, момент ответа — в историю. */
	public function test_submit_batch_records_timing(): void {
		$this->arrangeBatch( $this->makeRow() );

		$this->taskAttempts->expects( $this->once() )->method( 'create' )->with(
			$this->anything(), $this->anything(), $this->anything(), 1, 1, 'a', true, 1.0, 1.0, array(),
			600,
			'2024-06-01 11:58:00',
		);
		$this->submissions->expects( $this->once() )->method( 'update' )->with(
			1,
			$this->callback( static fn( array $data ): bool => 600 === $data['duration_sec'] )
		);

		$this->service->submitBatch( 10, 5, 3, [ 1 => 'a' ], timing: new WorkTimingDTO( 600, [ 1 => 120 ] ) );
	}

	/** Без замера (старый плеер) колонки остаются пустыми. */
	public function test_submit_batch_without_timing_stores_nulls(): void {
		$this->arrangeBatch( $this->makeRow() );

		$this->taskAttempts->expects( $this->once() )->method( 'create' )->with(
			$this->anything(), $this->anything(), $this->anything(), 1, 1, 'a', true, 1.0, 1.0, array(), null, null,
		);

		$this->service->submitBatch( 10, 5, 3, [ 1 => 'a' ] );
	}

	public function test_oge_13_saves_uploaded_file_in_the_submission_without_text(): void {
		$this->arrangeBatch( $this->makeRow(), stubCreate: false );
		$this->batchChecker->method( 'isFileOnlyTask' )->with( 1 )->willReturn( true );
		$this->batchChecker->expects( $this->once() )->method( 'check' )->with( [ 1 => [ 'files' => [ 71 ] ] ] );
		$this->mediaManager->expects( $this->once() )->method( 'hasUpload' )->with( 'answer_file_1' )->willReturn( true );
		$this->mediaManager->expects( $this->once() )->method( 'uploadFromRequest' )->with( 'answer_file_1' )->willReturn( 71 );
		$created = [];
		$this->submissions->expects( $this->exactly( 2 ) )->method( 'create' )->willReturnCallback(
			static function ( $dto ) use ( &$created ): int {
				$created[] = $dto;
				return count( $created );
			}
		);

		$this->service->submitBatch( 10, 5, 3, [ 1 => [ 'text' => 'Подмена', 'files' => [ 17 ] ] ], withUploads: true );

		self::assertSame( 1, $created[0]->taskId );
		self::assertSame( 71, $created[0]->attachmentId );
		self::assertSame( '', $created[0]->answerText );
	}

	private function arrangeBatch( GroupLessonDTO $row, WorkType $type = WorkType::Practice, bool $stubCreate = true ): void {
		$this->policy->method( 'canSubmit' )->willReturn( true );
		$this->groupLessons->method( 'find' )->willReturn( $row );
		$this->resolver->method( 'resolve' )->willReturn( [ $this->makeWork( 3, $type ) ] );
		$this->workManager->method( 'get' )->willReturn( $this->makeWork( 3, $type ) );
		$this->batchChecker->method( 'check' )->willReturn(
			new BatchCheckResultDTO(
				perTask         : [ 1 => [ 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 ] ],
				correctCount    : 1,
				totalCount      : 1,
				weightedScore   : 1.0,
				maxWeightedScore: 1.0,
				hasManual       : false,
			)
		);
		$this->submissions->method( 'findForWork' )->willReturn( null );
		// Первый вызов — до вставки (агрегата ещё нет), второй — после (сервис
		// возвращает свежую строку).
		$this->submissions->method( 'findAggregate' )->willReturnOnConsecutiveCalls(
			null,
			$this->makeSubmission( 1, SubmissionStatus::Submitted )
		);
		if ( $stubCreate ) {
			$this->submissions->method( 'create' )->willReturn( 1 );
		}
		$this->submissions->method( 'find' )->willReturn( $this->makeSubmission( 1, SubmissionStatus::Submitted ) );
	}

	public function test_grade_updates_status_and_dispatches_event(): void {
		$sub = $this->makeSubmission( 7, SubmissionStatus::Submitted );
		$this->submissions->method( 'find' )->willReturn( $sub );
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );
		$this->submissions->expects( $this->once() )->method( 'update' )
			->with( 7, $this->callback( fn( $d ) => $d['status'] === 'graded' && $d['score'] === 85.0 ) );
		$this->dispatcher->expects( $this->once() )->method( 'dispatch' )
			->with( LogEvent::SubmissionGraded );

		$this->service->grade( 7, new GradeDTO( 85.0, 100.0, 'Well done' ), 99 );
	}

	public function test_grade_throws_when_submission_not_found(): void {
		$this->submissions->method( 'find' )->willReturn( null );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->grade( 999, new GradeDTO( 50, 100, null ), 1 );
	}

	/**
	 * Tasks.md, п. 6: ручной зачёт задания должен доехать и до снимка вердиктов
	 * агрегата — его читает экран результатов УЧЕНИКА. Без синхронизации балл
	 * менялся в журнале, а ученик по-прежнему видел «Неверно».
	 */
	public function test_gradeBatchTask_syncs_aggregate_snapshot(): void {
		$perTaskRow = $this->makePerTaskSubmission( 21, 7 );
		$aggregate  = $this->makeAggregateWithVerdicts( 1, [ 7 => [ 'verdict' => 'incorrect', 'score' => 0.0, 'maxScore' => 1.0 ] ] );

		$this->submissions->method( 'find' )->willReturn( $perTaskRow );
		$this->submissions->method( 'findAggregate' )->willReturn( $aggregate );
		$this->submissions->method( 'listPerTaskByStudentWorkLesson' )->willReturn( [ $perTaskRow ] );

		$updates = [];
		$this->submissions->method( 'update' )->willReturnCallback(
			function ( int $id, array $data ) use ( &$updates ): bool {
				$updates[] = [ $id, $data ];

				return true;
			}
		);

		$this->service->gradeBatchTask( 21, 1.0, '', 99 );

		$snapshot = null;
		foreach ( $updates as [ $id, $data ] ) {
			if ( 1 === $id && isset( $data['answer_text'] ) ) {
				$snapshot = json_decode( (string) $data['answer_text'], true );
			}
		}

		self::assertNotNull( $snapshot, 'Снимок вердиктов агрегата не переписан' );
		self::assertSame( 'correct', $snapshot[7]['verdict'] );
		self::assertEquals( 1.0, $snapshot[7]['score'] );
	}

	public function test_gradeBatchTask_marks_snapshot_incorrect_on_partial_score(): void {
		$perTaskRow = $this->makePerTaskSubmission( 21, 7, 2.0 );
		$aggregate  = $this->makeAggregateWithVerdicts( 1, [ 7 => [ 'verdict' => 'incorrect', 'score' => 0.0, 'maxScore' => 2.0 ] ] );

		$this->submissions->method( 'find' )->willReturn( $perTaskRow );
		$this->submissions->method( 'findAggregate' )->willReturn( $aggregate );
		$this->submissions->method( 'listPerTaskByStudentWorkLesson' )->willReturn( [ $perTaskRow ] );

		$snapshot = null;
		$this->submissions->method( 'update' )->willReturnCallback(
			function ( int $id, array $data ) use ( &$snapshot ): bool {
				if ( 1 === $id && isset( $data['answer_text'] ) ) {
					$snapshot = json_decode( (string) $data['answer_text'], true );
				}

				return true;
			}
		);

		$this->service->gradeBatchTask( 21, 1.0, '', 99 );

		self::assertSame( 'incorrect', $snapshot[7]['verdict'] );
	}

	/** «Отменить зачёт»: задание снова оценивается автопроверкой, отметка преподавателя снимается, снимок возвращается. */
	public function test_revokeBatchCredit_restores_auto_result_and_clears_teacher_mark(): void {
		$credited  = new SubmissionDTO(
			id: 21, studentPersonId: 10, groupLessonId: 5, workId: 3, workType: WorkType::Practice, taskId: 7,
			answerText: '41', attachmentId: null, dueAt: null, status: SubmissionStatus::Graded, score: 1.0, maxScore: 1.0,
			feedback: null, gradedByUserId: 99, submittedAt: '2024-01-01 10:00:00', gradedAt: '2024-01-02 10:00:00',
			createdAt: '2024-01-01 00:00:00', updatedAt: '2024-01-01 00:00:00',
		);
		$aggregate = $this->makeAggregateWithVerdicts( 1, [ 7 => [ 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 ] ] );

		$this->submissions->method( 'find' )->willReturn( $credited );
		$this->submissions->method( 'findAggregate' )->willReturn( $aggregate );
		$this->submissions->method( 'listPerTaskByStudentWorkLesson' )->willReturn( [ $credited ] );
		$this->batchChecker->method( 'check' )->willReturn(
			new BatchCheckResultDTO( [ 7 => [ 'verdict' => 'incorrect', 'score' => 0.0, 'maxScore' => 1.0 ] ], 0, 1, 0.0, 1.0, false )
		);

		$updates = array();
		$this->submissions->method( 'update' )->willReturnCallback(
			function ( int $id, array $data ) use ( &$updates ): bool {
				$updates[ $id ][] = $data;

				return true;
			}
		);

		$this->service->revokeBatchCredit( 21, 99 );

		self::assertSame( 0.0, $updates[21][0]['score'] );
		self::assertNull( $updates[21][0]['graded_by_user_id'], 'Отметка преподавателя снята.' );
		self::assertSame( 'incorrect', json_decode( (string) $updates[1][0]['answer_text'], true )[7]['verdict'], 'Снимок ученика вернулся к автопроверке.' );
	}

	public function test_revokeBatchCredit_refuses_when_no_credit_set(): void {
		$this->submissions->method( 'find' )->willReturn( $this->makePerTaskSubmission( 21, 7 ) ); // gradedByUserId = null

		$this->expectException( \InvalidArgumentException::class );
		$this->service->revokeBatchCredit( 21, 99 );
	}

	public function test_gradeBatchTask_throws_on_aggregate_row(): void {
		$this->submissions->method( 'find' )->willReturn( $this->makeSubmission( 1, SubmissionStatus::Submitted ) );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->gradeBatchTask( 1, 1.0, '', 99 );
	}

	private function makePerTaskSubmission( int $id, int $taskId, float $maxScore = 1.0 ): SubmissionDTO {
		return new SubmissionDTO(
			id               : $id,
			studentPersonId  : 10,
			groupLessonId    : 5,
			workId           : 3,
			workType         : WorkType::Practice,
			taskId           : $taskId,
			answerText       : 'ответ ученика',
			attachmentId     : null,
			dueAt            : null,
			status           : SubmissionStatus::Graded,
			score            : 0.0,
			maxScore         : $maxScore,
			feedback         : null,
			gradedByUserId   : null,
			submittedAt      : '2024-01-01 10:00:00',
			gradedAt         : '2024-01-01 10:00:00',
			createdAt        : '2024-01-01 00:00:00',
			updatedAt        : '2024-01-01 00:00:00',
		);
	}

	/** @param array<int, array<string, mixed>> $verdicts Снимок батч-проверки */
	private function makeAggregateWithVerdicts( int $id, array $verdicts ): SubmissionDTO {
		return new SubmissionDTO(
			id               : $id,
			studentPersonId  : 10,
			groupLessonId    : 5,
			workId           : 3,
			workType         : WorkType::Practice,
			taskId           : null,
			answerText       : json_encode( $verdicts ),
			attachmentId     : null,
			dueAt            : null,
			status           : SubmissionStatus::Submitted,
			score            : 0.0,
			maxScore         : 1.0,
			feedback         : null,
			gradedByUserId   : null,
			submittedAt      : '2024-01-01 10:00:00',
			gradedAt         : null,
			createdAt        : '2024-01-01 00:00:00',
			updatedAt        : '2024-01-01 00:00:00',
		);
	}

	public function test_returnForRework_sets_returned_status_and_dispatches(): void {
		$sub = $this->makeSubmission( 7, SubmissionStatus::Submitted );
		$this->submissions->method( 'find' )->willReturn( $sub );
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );
		$this->submissions->expects( $this->once() )->method( 'update' )
			->with( 7, $this->callback( fn( $d ) => $d['status'] === 'returned' ) );
		$this->dispatcher->expects( $this->once() )->method( 'dispatch' )
			->with( LogEvent::SubmissionReturned );

		$this->service->returnForRework( 7, 'Needs revision', 99 );
	}

	// ===== Пересдача (.docs/Tasks.md, п. 1) и лимит сдач работы =====

	/** Общая обвязка пересдачи: доступ, работа с лимитом, агрегат прошлой сдачи. */
	private function arrangeResubmit( SubmissionDTO $aggregate, int $maxAttempts = 0, array $perTaskRows = array() ): void {
		$this->policy->method( 'canSubmit' )->willReturn( true );
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );
		$this->resolver->method( 'resolve' )->willReturn( [ $this->makeWork( 3 ) ] );
		$this->workManager->method( 'get' )->willReturn( new WorkDTO(
			id          : 3,
			subjectKey  : 'inf',
			title       : 'Work #3',
			workType    : WorkType::Practice,
			itemIds     : [ 1, 2 ],
			instructions: '',
			authorId    : 1,
			status      : 'publish',
			maxAttempts : $maxAttempts,
		) );
		$this->submissions->method( 'findAggregate' )->willReturn( $aggregate );
		$this->submissions->method( 'listPerTaskByStudentWorkLesson' )->willReturn( $perTaskRows );
		$this->submissions->method( 'findForWork' )->willReturn( null );
	}

	private function aggregateAfter( int $attempts, array $verdicts, ?int $durationSec = null ): SubmissionDTO {
		$base = $this->makeAggregateWithVerdicts( 1, $verdicts );

		return SubmissionDTO::fromArray( array(
			'id'                => $base->id,
			'student_person_id' => 10,
			'group_lesson_id'   => 5,
			'work_id'           => 3,
			'work_type'         => 'practice',
			'task_id'           => null,
			'answer_text'       => $base->answerText,
			'status'            => 'graded',
			'created_at'        => '2024-01-01 00:00:00',
			'updated_at'        => '2024-01-01 00:00:00',
			'attempt_count'     => $attempts,
			'duration_sec'      => $durationSec,
		) );
	}

	public function test_resubmit_rechecks_only_not_credited_tasks(): void {
		$this->arrangeResubmit( $this->aggregateAfter( 1, array(
			1 => array( 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 ),
			2 => array( 'verdict' => 'incorrect', 'score' => 0.0, 'maxScore' => 1.0 ),
		) ) );

		$this->batchChecker->expects( $this->once() )->method( 'check' )
			->with( array( 2 => 'исправлено' ) )
			->willReturn( new BatchCheckResultDTO(
				perTask         : [ 2 => [ 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 ] ],
				correctCount    : 1,
				totalCount      : 1,
				weightedScore   : 1.0,
				maxWeightedScore: 1.0,
				hasManual       : false,
			) );

		$aggregateUpdate = null;
		$this->submissions->method( 'update' )->willReturnCallback(
			function ( int $id, array $data ) use ( &$aggregateUpdate ): bool {
				if ( array_key_exists( 'attempt_count', $data ) ) {
					$aggregateUpdate = $data;
				}
				return true;
			}
		);

		// Ответ на засчитанное задание 1 из запроса игнорируется.
		$this->service->submitBatch( 10, 5, 3, array( 1 => 'подмена', 2 => 'исправлено' ) );

		self::assertSame( 2, $aggregateUpdate['attempt_count'] );
		self::assertSame( 2.0, $aggregateUpdate['score'] );
		self::assertSame( 2.0, $aggregateUpdate['max_score'] );
		self::assertSame( 'graded', $aggregateUpdate['status'] );
	}

	public function test_repeated_work_continues_four_of_nine_in_another_lesson(): void {
		$first = $this->makeRow( scheduledAt: '2024-05-01 10:00:00', id: 5 );
		$second = $this->makeRow( scheduledAt: '2024-06-01 10:00:00', id: 7 );
		$work = new WorkDTO( 3, 'inf', 'Практика', WorkType::Practice, range( 1, 9 ), '', 1, 'publish', 1 );
		$this->groupLessons->method( 'find' )->willReturn( $second );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $second, $first ) );
		$this->resolver->method( 'ids' )->willReturn( array( 3 ) );
		$this->resolver->method( 'resolve' )->willReturn( array( $work ) );
		$this->workManager->method( 'get' )->with( 3 )->willReturn( $work );
		$this->policy->method( 'canSubmit' )->with( 10, 7 )->willReturn( true );

		$verdict = array( 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 );
		$firstResult = array_fill( 1, 4, $verdict );
		$row = array(
			'id' => 100, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3,
			'status' => 'graded', 'submitted_at' => '2024-01-01 02:00:00', 'attempt_count' => 1,
			'score' => 4, 'max_score' => 4, 'answer_text' => json_encode( $firstResult ),
		);
		$initial = SubmissionDTO::fromArray( $row );
		$this->submissions->method( 'listByGroupLessons' )->with( array( 5, 7 ), 10, false, 3 )->willReturn( array( 5 => array( $initial ) ) );
		$this->submissions->expects( self::once() )->method( 'withWorkLock' )->with( 1, 10, 3 )
			->willReturnCallback( static fn( int $g, int $s, int $w, callable $submit ): SubmissionDTO => $submit() );
		$this->submissions->method( 'findAggregate' )->with( 10, 5, 3 )->willReturnCallback( static function () use ( &$row ): SubmissionDTO {
			return SubmissionDTO::fromArray( $row );
		} );
		$this->submissions->method( 'update' )->willReturnCallback( static function ( int $id, array $update ) use ( &$row ): bool {
			self::assertSame( 100, $id );
			$row = array_replace( $row, $update );
			return true;
		} );
		$remaining = array_fill( 5, 5, 'верно' );
		$this->batchChecker->expects( self::once() )->method( 'check' )->with( $remaining )
			->willReturn( new BatchCheckResultDTO( array_fill( 5, 5, $verdict ), 5, 5, 5.0, 5.0, false ) );

		self::assertSame( array( 1, 2, 3, 4 ), $this->service->lockedTaskIds( 10, 7, 3 ) );
		self::assertSame( 2, $this->service->continuationAttemptLimit( 10, $second, $work ) );
		$result = $this->service->submitBatch( 10, 7, 3, array( 1 => 'не заменять' ) + $remaining );

		self::assertSame( 5, $result->groupLessonId );
		self::assertSame( 9.0, $result->score );
		self::assertSame( 9.0, $result->maxScore );
		self::assertSame( 2, $result->attemptCount );
	}

	public function test_independently_saved_legacy_answers_are_visible_together(): void {
		$first = $this->makeRow( scheduledAt: '2024-05-01 10:00:00', id: 5 );
		$second = $this->makeRow( scheduledAt: '2024-06-01 10:00:00', id: 7 );
		$this->groupLessons->method( 'find' )->with( 7 )->willReturn( $second );
		$this->groupLessons->method( 'listByGroup' )->willReturn( array( $first, $second ) );
		$this->resolver->method( 'ids' )->willReturn( array( 3 ) );
		$base = array( 'student_person_id' => 10, 'work_id' => 3, 'status' => 'graded', 'max_score' => 1 );
		$this->submissions->method( 'listByGroupLessons' )->willReturn( array(
			5 => array( SubmissionDTO::fromArray( $base + array( 'id' => 18, 'group_lesson_id' => 5, 'task_id' => 1, 'score' => 1, 'answer_text' => 'старый верный' ) ) ),
			7 => array(
				SubmissionDTO::fromArray( $base + array( 'id' => 19, 'group_lesson_id' => 7, 'task_id' => 1, 'score' => 0 ) ),
				SubmissionDTO::fromArray( $base + array( 'id' => 20, 'group_lesson_id' => 7, 'task_id' => 2, 'score' => 1 ) ),
			),
		) );
		$facts = $this->service->continuedWorkFacts( 10, 7, 3 );

		self::assertSame( array( 1, 2 ), array_keys( $facts['tasks'] ) );
		self::assertSame( 'старый верный', $facts['tasks'][1]->answerText );
		self::assertSame( array( 1, 2 ), $this->service->lockedTaskIds( 10, 7, 3 ) );
	}

	/** Время работы в агрегате — сумма по всем попыткам, а не замер последней. */
	public function test_resubmit_accumulates_duration_across_attempts(): void {
		$this->arrangeResubmit( $this->aggregateAfter( 1, array(
			1 => array( 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 ),
			2 => array( 'verdict' => 'incorrect', 'score' => 0.0, 'maxScore' => 1.0 ),
		), 300 ) );

		$this->batchChecker->method( 'check' )->willReturn( new BatchCheckResultDTO(
			perTask         : [ 2 => [ 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 ] ],
			correctCount    : 1,
			totalCount      : 1,
			weightedScore   : 1.0,
			maxWeightedScore: 1.0,
			hasManual       : false,
		) );

		$aggregateUpdate = null;
		$this->submissions->method( 'update' )->willReturnCallback(
			function ( int $id, array $data ) use ( &$aggregateUpdate ): bool {
				if ( array_key_exists( 'attempt_count', $data ) ) {
					$aggregateUpdate = $data;
				}
				return true;
			}
		);

		$this->service->submitBatch( 10, 5, 3, array( 2 => 'x' ), timing: new WorkTimingDTO( 120, array() ) );

		self::assertSame( 420, $aggregateUpdate['duration_sec'] );
	}

	public function test_task_graded_by_teacher_is_locked(): void {
		$graded = SubmissionDTO::fromArray( array(
			'id'                => 20,
			'student_person_id' => 10,
			'group_lesson_id'   => 5,
			'work_id'           => 3,
			'work_type'         => 'practice',
			'task_id'           => 2,
			'status'            => 'graded',
			'score'             => 0.5,
			'max_score'         => 1.0,
			'graded_by_user_id' => 99,
			'created_at'        => '2024-01-01 00:00:00',
			'updated_at'        => '2024-01-01 00:00:00',
		) );
		$this->arrangeResubmit(
			$this->aggregateAfter( 1, array(
				1 => array( 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 ),
				2 => array( 'verdict' => 'incorrect', 'score' => 0.5, 'maxScore' => 1.0 ),
			) ),
			0,
			array( $graded )
		);

		self::assertSame( array( 1, 2 ), $this->service->lockedTaskIds( 10, 5, 3 ) );
	}

	public function test_resubmit_with_everything_credited_is_rejected(): void {
		$this->arrangeResubmit( $this->aggregateAfter( 1, array(
			1 => array( 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 ),
		) ) );
		$this->batchChecker->expects( $this->never() )->method( 'check' );

		try {
			$this->service->submitBatch( 10, 5, 3, array( 1 => 'a' ) );
			self::fail( 'Ожидался отказ' );
		} catch ( \Inc\Shared\CodedException $e ) {
			self::assertSame( \Inc\Enums\Log\ErrorCode::WorkNothing, $e->errorCode );
		}
	}

	public function test_work_attempt_limit_blocks_submission(): void {
		$this->arrangeResubmit(
			$this->aggregateAfter( 2, array( 1 => array( 'verdict' => 'incorrect', 'score' => 0.0, 'maxScore' => 1.0 ) ) ),
			2
		);
		$this->batchChecker->expects( $this->never() )->method( 'check' );

		try {
			$this->service->submitBatch( 10, 5, 3, array( 1 => 'a' ) );
			self::fail( 'Ожидался отказ' );
		} catch ( \Inc\Shared\CodedException $e ) {
			self::assertSame( \Inc\Enums\Log\ErrorCode::WorkLimit, $e->errorCode );
		}
	}

	public function test_zero_limit_means_unlimited(): void {
		$this->arrangeResubmit(
			$this->aggregateAfter( 50, array( 1 => array( 'verdict' => 'incorrect', 'score' => 0.0, 'maxScore' => 1.0 ) ) ),
			0
		);
		$this->batchChecker->method( 'check' )->willReturn( new BatchCheckResultDTO(
			perTask         : [ 1 => [ 'verdict' => 'incorrect', 'score' => 0.0, 'maxScore' => 1.0 ] ],
			correctCount    : 0,
			totalCount      : 1,
			weightedScore   : 0.0,
			maxWeightedScore: 1.0,
			hasManual       : false,
		) );

		self::assertInstanceOf( SubmissionDTO::class, $this->service->submitBatch( 10, 5, 3, array( 1 => 'a' ) ) );
	}

	// ── creditWork: «Засчитать» работу несдавшему ───────────────────────────

	private function creditWorkOf( array $itemIds ): WorkDTO {
		return new WorkDTO( 3, 'inf', 'Практика', WorkType::Practice, $itemIds, '', 1, 'publish' );
	}

	public function test_credit_work_gives_full_score_for_every_task_without_notifying(): void {
		$work = $this->creditWorkOf( array( 101, 102 ) );
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );
		$this->resolver->method( 'resolve' )->willReturn( array( $work ) );
		$this->submissions->method( 'findAggregate' )->willReturn( null );
		$this->submissions->method( 'listPerTaskByStudentWorkLesson' )->willReturn( array() );
		$this->submissions->method( 'create' )->willReturn( 77 );

		$created = array();
		$this->submissions->method( 'create' )->willReturnCallback( function ( SubmissionInputDTO $dto ) use ( &$created ): int {
			$created[] = $dto;
			return 77;
		} );
		$this->dispatcher->expects( $this->never() )->method( 'dispatch' );

		self::assertTrue( $this->service->creditWork( 10, 5, 3, 99 ) );

		self::assertCount( 3, $created, 'по строке на задание и агрегат' );
		self::assertSame( 101, $created[0]->taskId );
		self::assertSame( 1.0, $created[0]->score );
		self::assertSame( 'graded', $created[0]->status );
		self::assertNull( $created[2]->taskId );
		self::assertSame( 2.0, $created[2]->score );
		self::assertSame( 2.0, $created[2]->maxScore );
		self::assertSame( 'correct', json_decode( (string) $created[2]->answerText, true )[102]['verdict'] );
	}

	public function test_credit_work_keeps_existing_submission(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );
		$this->resolver->method( 'resolve' )->willReturn( array( $this->creditWorkOf( array( 101 ) ) ) );
		$this->submissions->method( 'findAggregate' )->willReturn( $this->makeSubmission( 8, SubmissionStatus::Graded ) );
		$this->submissions->expects( $this->never() )->method( 'create' );

		self::assertFalse( $this->service->creditWork( 10, 5, 3, 99 ) );
	}

	public function test_credit_work_rejects_work_outside_lesson(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );
		$this->resolver->method( 'resolve' )->willReturn( array() );

		$this->expectException( \InvalidArgumentException::class );
		$this->service->creditWork( 10, 5, 3, 99 );
	}

	public function test_revoke_work_credit_deletes_only_manually_credited_submission(): void {
		$credited = new SubmissionDTO( 8, 10, 5, 3, WorkType::Practice, null, '{}', null, null, SubmissionStatus::Graded, 2.0, 2.0, null, 99, '2024-01-01 10:00:00', null, '', '', 0 );
		$this->submissions->method( 'findAggregate' )->willReturn( $credited );
		$this->submissions->expects( $this->once() )->method( 'deleteAllByStudentWorkLesson' )->with( 10, 5, 3 );

		self::assertTrue( $this->service->revokeWorkCredit( 10, 5, 3 ) );
	}

	public function test_revoke_work_credit_keeps_real_student_submission(): void {
		$real = new SubmissionDTO( 8, 10, 5, 3, WorkType::Practice, null, '{}', null, null, SubmissionStatus::Graded, 2.0, 2.0, null, 99, '2024-01-01 10:00:00', null, '', '', 1 );
		$this->submissions->method( 'findAggregate' )->willReturn( $real );
		$this->submissions->expects( $this->never() )->method( 'deleteAllByStudentWorkLesson' );

		self::assertFalse( $this->service->revokeWorkCredit( 10, 5, 3 ) );
	}

	/** Продолжение темы (строка 7 → исходная 5) со своим сроком работы. */
	private function makeContinuation(): GroupLessonDTO {
		return new GroupLessonDTO(
			id              : 7,
			groupId         : 1,
			lessonId        : 10,
			position        : 1,
			workIdsSnapshot : null,
			extraWorkIds    : [],
			scheduledAt     : null,
			endsAt          : null,
			isPinned        : true,
			teacherUserId   : null,
			visibility      : 'open',
			openedAt        : '2024-01-01 00:00:00',
			homeworkDueAt   : null,
			allowLate       : true,
			recordingUrl    : null,
			createdByUserId : null,
			updatedByUserId : null,
			workDeadlines   : [ 3 => '2100-02-02 10:00:00' ],
			continuedFromId : 5,
		);
	}

	/** Сдача на продолжении темы пишется под исходной строкой, а срок берётся у продолжения. */
	public function test_submit_batch_on_continuation_stores_under_origin_with_own_deadline(): void {
		$this->arrangeBatch( $this->makeContinuation() );

		$this->taskAttempts->expects( $this->once() )
			->method( 'create' )
			->with( 10, 5 );

		$created = null;
		$this->submissions->method( 'create' )->willReturnCallback( static function ( $dto ) use ( &$created ): int {
			$created = $dto;
			return 1;
		} );

		$this->service->submitBatch( 10, 7, 3, [ 1 => 'a' ] );

		self::assertNotNull( $created );
		self::assertSame( 5, $created->groupLessonId );
		self::assertSame( '2100-02-02 10:00:00', $created->dueAt );
	}

	/** Пересдача на продолжении обновляет срок сдачи на срок продолжения. */
	public function test_resubmit_on_continuation_refreshes_due_at(): void {
		$this->policy->method( 'canSubmit' )->willReturn( true );
		$this->groupLessons->method( 'find' )->willReturn( $this->makeContinuation() );
		$this->resolver->method( 'resolve' )->willReturn( [ $this->makeWork( 3, WorkType::Practice, [ 1, 2 ] ) ] );
		$this->workManager->method( 'get' )->willReturn( $this->makeWork( 3, WorkType::Practice, [ 1, 2 ] ) );
		$this->batchChecker->method( 'check' )->willReturn( new BatchCheckResultDTO(
			perTask         : [ 2 => [ 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 ] ],
			correctCount    : 1,
			totalCount      : 1,
			weightedScore   : 1.0,
			maxWeightedScore: 1.0,
			hasManual       : false,
		) );
		$this->submissions->method( 'findAggregate' )->willReturn( $this->aggregateAfter( 1, array(
			1 => array( 'verdict' => 'correct', 'score' => 1.0, 'maxScore' => 1.0 ),
			2 => array( 'verdict' => 'incorrect', 'score' => 0.0, 'maxScore' => 1.0 ),
		) ) );
		$this->submissions->method( 'listPerTaskByStudentWorkLesson' )->willReturn( [] );
		$this->submissions->method( 'findForWork' )->willReturn( null );
		$this->submissions->method( 'create' )->willReturn( 2 );

		$aggregateUpdate = null;
		$this->submissions->method( 'update' )->willReturnCallback(
			function ( int $id, array $data ) use ( &$aggregateUpdate ): bool {
				if ( array_key_exists( 'attempt_count', $data ) ) {
					$aggregateUpdate = $data;
				}
				return true;
			}
		);

		$this->service->submitBatch( 10, 7, 3, array( 2 => 'исправлено' ) );

		self::assertSame( '2100-02-02 10:00:00', $aggregateUpdate['due_at'] );
	}

	/** Плеер продолжения читает число попыток и закрытые задания исходной строки. */
	public function test_attempts_and_locked_tasks_of_continuation_read_origin_row(): void {
		$this->groupLessons->method( 'find' )->willReturn( $this->makeContinuation() );
		$this->submissions->expects( $this->exactly( 2 ) )
			->method( 'findAggregate' )
			->with( 10, 5, 3 )
			->willReturn( null );

		self::assertSame( 0, $this->service->workAttemptsUsed( 10, 7, 3 ) );
		self::assertSame( [], $this->service->lockedTaskIds( 10, 7, 3 ) );
	}

	/** Срок работы вышел (сейчас 2024-06-01 12:00) — пересдача закрыта плеером; нет срока — не просрочено. */
	public function test_is_past_due_compares_work_deadline_with_now(): void {
		$work = $this->makeWork( 3 );

		self::assertTrue( $this->service->isPastDue( $this->makeRow( 3, true, null, [ 3 => '2024-06-01 11:59:59' ] ), $work ) );
		self::assertFalse( $this->service->isPastDue( $this->makeRow( 3, true, null, [ 3 => '2024-06-01 12:00:01' ] ), $work ) );
		self::assertFalse( $this->service->isPastDue( $this->makeRow( 3 ), $work ), 'без срока просрочки нет' );
	}
	private function weightedWork( array $points = [ 1 => 2, 2 => 3 ] ): WorkDTO {
		return new WorkDTO( 3, 'inf', 'Weighted work', WorkType::Homework, [1,2], '', 1, 'publish', taskPoints: $points );
	}

	private function arrangeWeightedWork( ?SubmissionDTO $aggregate = null, array $points = [1=>2,2=>3] ): void {
		$this->policy->method('canSubmit')->willReturn(true);
		$this->groupLessons->method('find')->willReturn($this->makeRow());
		$this->resolver->method('resolve')->willReturn([$this->weightedWork($points)]);
		$this->workManager->method('get')->willReturn($this->weightedWork($points));
		$this->submissions->method('findAggregate')->willReturnOnConsecutiveCalls($aggregate, $aggregate ?? $this->makeSubmission(1,SubmissionStatus::Graded));
		$this->submissions->method('create')->willReturn(20);
	}

	public function test_persisted_task_prices_ignore_client_weights_and_snapshot_each_history_row(): void {
		$this->arrangeWeightedWork();
		$this->batchChecker->expects(self::once())->method('check')->with([1=>'a',2=>'b'],[1=>2.0,2=>3.0])->willReturn(
			new BatchCheckResultDTO([1=>['verdict'=>'correct','score'=>2.0,'maxScore'=>2.0],2=>['verdict'=>'correct','score'=>3.0,'maxScore'=>3.0]],2,2,5.0,5.0,false)
		);
		$created=[];
		$this->submissions->method('create')->willReturnCallback(static function(SubmissionInputDTO $input)use(&$created):int{$created[]=$input;return 20;});
		$histories=[];
		$this->taskAttempts->method('create')->willReturnCallback(static function(...$args)use(&$histories):int{$histories[]=$args;return 1;});
		$updates=[];
		$this->submissions->method('update')->willReturnCallback(static function(int $id,array $data)use(&$updates):bool{$updates[]=$data;return true;});
		$this->service->submitBatch(10,5,3,[1=>'a',2=>'b'],[1=>900,2=>900]);
		self::assertSame([2.0,3.0],array_map(static fn(SubmissionInputDTO $row):float=>$row->maxScore,array_slice($created,0,2)));
		self::assertSame([2.0,3.0],array_column($histories,8));
		self::assertSame([2.0,3.0],array_column($histories,7));
		self::assertSame(5.0,$updates[0]['score']);
		self::assertSame(5.0,$updates[0]['max_score']);
	}

	public function test_retry_keeps_locked_and_unlocked_original_prices_after_author_changes_work(): void {
		$aggregate=$this->aggregateAfter(1,[1=>['verdict'=>'correct','score'=>2.0,'maxScore'=>2.0],2=>['verdict'=>'incorrect','score'=>0.0,'maxScore'=>3.0]]);
		$this->arrangeWeightedWork($aggregate,[1=>9,2=>10]);
		$this->submissions->method('findForWork')->willReturn($this->makePerTaskSubmission(22,2,3.0));
		$this->batchChecker->expects(self::once())->method('check')->with([2=>'b'],[2=>3.0])->willReturn(new BatchCheckResultDTO([2=>['verdict'=>'correct','score'=>3.0,'maxScore'=>3.0]],1,1,3.0,3.0,false));
		$updates=[];
		$this->submissions->method('update')->willReturnCallback(static function(int $id,array $data)use(&$updates):bool{$updates[$id][]=$data;return true;});
		$this->service->submitBatch(10,5,3,[1=>'tamper locked',2=>'b'],[2=>800]);
		$summary=$updates[1][0];
		self::assertSame(5.0,$summary['score']);
		self::assertSame(5.0,$summary['max_score']);
		self::assertSame(3.0,$updates[22][0]['max_score']);
		$verdicts=json_decode($summary['answer_text'],true);
		self::assertSame(2.0,(float)$verdicts[1]['maxScore']);
	}

	public function test_arbitrary_bank_task_cannot_be_added_to_work_submission(): void {
		$this->arrangeWeightedWork();
		$this->batchChecker->expects(self::never())->method('check');
		$this->taskAttempts->expects(self::never())->method('create');
		$this->expectException(\Inc\Shared\CodedException::class);
		$this->service->submitBatch(10,5,3,[999=>'answer'],[999=>500]);
	}

	public function test_teacher_credit_uses_each_configured_price_and_summed_maximum(): void {
		$this->groupLessons->method('find')->willReturn($this->makeRow());
		$this->resolver->method('resolve')->willReturn([$this->weightedWork()]);
		$created=[];
		$this->submissions->method('create')->willReturnCallback(static function(SubmissionInputDTO $row)use(&$created):int{$created[]=$row;return 20;});
		self::assertTrue($this->service->creditWork(10,5,3,99));
		self::assertSame([2.0,3.0,5.0],array_map(static fn(SubmissionInputDTO $row):float=>$row->score,$created));
		self::assertSame([2.0,3.0,5.0],array_map(static fn(SubmissionInputDTO $row):float=>$row->maxScore,$created));
	}

	public function test_manual_mark_cannot_exceed_snapshotted_price(): void {
		$this->submissions->method('find')->willReturn($this->makePerTaskSubmission(22,2,3.0));
		$this->submissions->expects(self::never())->method('update');
		$this->expectException(\InvalidArgumentException::class);
		$this->service->gradeBatchTask(22,4.0,'',99);
	}

	public function test_noncanonical_answer_keys_cannot_duplicate_ranking_history(): void {
		$this->arrangeWeightedWork();
		$this->taskAttempts->expects(self::never())->method('create');
		foreach ([['1'=>'a','01'=>'a'],['1foo'=>'a']] as $answers) {
			try {
				$this->service->submitBatch(10,5,3,$answers);
				self::fail('Noncanonical task key accepted');
			} catch (\Inc\Shared\CodedException $exception) {
				self::assertSame(\Inc\Enums\Log\ErrorCode::WorkFormat,$exception->errorCode);
			}
		}
	}

	public function test_manual_partial_mark_preserves_snapshot_maximum_and_aggregate_points(): void {
		$task=$this->makePerTaskSubmission(22,2,3.0);
		$this->submissions->method('find')->willReturn($task);
		$this->submissions->method('findAggregate')->willReturn($this->makeAggregateWithVerdicts(1,[2=>['verdict'=>'pending','score'=>0.0,'maxScore'=>3.0]]));
		$marked=new SubmissionDTO(id:22,studentPersonId:10,groupLessonId:5,workId:3,workType:WorkType::Homework,taskId:2,answerText:'answer',attachmentId:null,dueAt:null,status:SubmissionStatus::Graded,score:2.5,maxScore:3.0,feedback:null,gradedByUserId:99,submittedAt:'2024-01-01 10:00:00',gradedAt:'2024-01-01 10:00:00',createdAt:'2024-01-01 10:00:00',updatedAt:'2024-01-01 10:00:00');
		$this->submissions->method('listPerTaskByStudentWorkLesson')->willReturn([$marked]);
		$updates=[];
		$this->submissions->method('update')->willReturnCallback(static function(int $id,array $data)use(&$updates):bool{$updates[$id][]=$data;return true;});
		$this->service->gradeBatchTask(22,2.5,'manual',99);
		self::assertSame(3.0,$updates[22][0]['max_score']);
		self::assertSame(2.5,$updates[1][1]['score']);
		self::assertSame(3.0,$updates[1][1]['max_score']);
	}

	private function arrangePractice( ?SubmissionDTO $aggregate = null, array $tasks = array(), WorkType $type = WorkType::Practice ): void {
		$work = new WorkDTO( 3, 'inf', 'Practice', $type, array( 1, 2 ), '', 1, 'publish', maxAttempts: 1, taskPoints: array( 1 => 2, 2 => 3 ) );
		$this->policy->method( 'canSubmit' )->willReturn( true );
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );
		$this->resolver->method( 'resolve' )->willReturn( array( $work ) );
		$this->workManager->method( 'get' )->willReturn( $work );
		$this->submissions->method( 'findAggregate' )->willReturn( $aggregate );
		$this->submissions->method( 'listPerTaskByStudentWorkLesson' )->willReturn( $tasks );
	}

	public function test_practice_code_save_updates_only_answer_text_without_new_attempt(): void {
		$aggregate = $this->aggregateAfter( 1, array( 1 => array( 'verdict' => 'correct', 'accepted' => false, 'score' => 2, 'maxScore' => 2 ) ) );
		$base = array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 1, 'status' => 'graded', 'score' => 2, 'max_score' => 2 );
		$task = SubmissionDTO::fromArray( $base + array( 'answer_text' => '042' ) );
		$answer = '{"text":"042","code":"  print(42)"}';
		$fresh = SubmissionDTO::fromArray( $base + array( 'answer_text' => $answer ) );
		$this->arrangePractice( $aggregate, array( $task ) );
		$this->batchChecker->method( 'practiceTemplate' )->willReturn( \Inc\Enums\Subject\TaskTemplate::Code );
		$this->batchChecker->expects( self::never() )->method( 'check' );
		$this->taskAttempts->expects( self::never() )->method( 'create' );
		$this->submissions->expects( self::never() )->method( 'create' );
		$this->submissions->expects( self::once() )->method( 'withPracticeTransaction' )->willReturnCallback( static fn( $operation ) => $operation() );
		$this->submissions->expects( self::once() )->method( 'update' )->with( 12, array( 'answer_text' => $answer ) )->willReturn( true );
		$this->submissions->method( 'find' )->with( 12 )->willReturn( $fresh );
		$this->dispatcher->expects( self::never() )->method( 'dispatch' );
		self::assertSame( array( 'answer' => $answer, 'code_revision' => $fresh->reviewRevision() ), $this->service->savePracticeCode( 10, 5, 3, 1, '  print(42)', $task->reviewRevision() ) );
	}

	public function test_practice_code_save_rejects_stale_revision(): void {
		$aggregate = $this->aggregateAfter( 1, array( 1 => array( 'verdict' => 'correct', 'accepted' => false, 'score' => 2, 'maxScore' => 2 ) ) );
		$task = SubmissionDTO::fromArray( array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 1, 'answer_text' => '42', 'status' => 'graded', 'score' => 2, 'max_score' => 2 ) );
		$this->arrangePractice( $aggregate, array( $task ) );
		$this->batchChecker->method( 'practiceTemplate' )->willReturn( \Inc\Enums\Subject\TaskTemplate::Code );
		$this->submissions->expects( self::never() )->method( 'update' );
		$this->expectExceptionMessage( 'Код или результат изменились' );
		$this->service->savePracticeCode( 10, 5, 3, 1, 'print(42)', 'stale' );
	}

	public function test_practice_player_state_returns_all_tasks_without_answer_keys(): void {
		$aggregate = $this->aggregateAfter( 1, array(
			1 => array( 'verdict' => 'correct', 'accepted' => false, 'score' => 2, 'maxScore' => 2, 'correctOptionIds' => array( 'secret' ) ),
			2 => array( 'verdict' => 'pending', 'accepted' => false, 'score' => 0, 'maxScore' => 3 ),
		) );
		$this->arrangePractice( $aggregate );
		$this->policy->method( 'canRead' )->willReturn( true );
		$result = $this->service->practicePlayerState( 10, 5, 3 );
		self::assertSame( 1, $result['completed'] );
		self::assertSame( 1, $result['pending'] );
		self::assertSame( 0, $result['remaining'] );
		self::assertSame( 2.0, $result['score'] );
		self::assertSame( 5.0, $result['max_score'] );
		self::assertSame( 'awaiting_review', $result['step_status'] );
		self::assertArrayNotHasKey( 'correctOptionIds', ( (array) $result['per_task'] )[1] );
		self::assertFalse( $result['read_only'] );
	}

	public function test_prepare_practice_imports_old_correct_checks_once_without_rechecking(): void {
		$work = new WorkDTO( 3, 'inf', 'Practice', WorkType::Practice, array( 1, 2 ), '', 1, 'publish', taskPoints: array( 1 => 2, 2 => 3 ) );
		$this->policy->method( 'canSubmit' )->willReturn( true );
		$this->groupLessons->method( 'find' )->willReturn( $this->makeRow() );
		$this->resolver->method( 'resolve' )->willReturn( array( $work ) );
		$this->workManager->method( 'get' )->willReturn( $work );
		$saved = null;
		$rows = array();
		$this->submissions->method( 'findAggregate' )->willReturnCallback( static function () use ( &$saved ) { return $saved; } );
		$this->submissions->method( 'listPerTaskByStudentWorkLesson' )->willReturnCallback( static function () use ( &$rows ) { return $rows; } );
		$check = static fn( int $id, int $task, string $answer, bool $correct, string $date ) => new \Inc\DTO\Course\WorkTaskCheckDTO( $id, $task, 1, $answer, $correct, $date );
		$this->workTaskChecks->expects( self::once() )->method( 'listByRound' )->with( 10, 5, 3, 1 )->willReturn( array(
			$check( 30, 1, 'wrong', false, '2024-05-01 10:00:00' ),
			$check( 31, 1, 'stored correct', true, '2024-05-01 10:01:00' ),
			$check( 32, 2, 'still wrong', false, '2024-05-01 10:02:00' ),
			$check( 33, 99, 'deleted task', true, '2024-05-01 10:03:00' ),
		) );
		$this->batchChecker->expects( self::never() )->method( 'check' );
		$this->batchChecker->method( 'practiceTemplate' )->willReturn( \Inc\Enums\Subject\TaskTemplate::Standard );
		$this->dispatcher->expects( self::never() )->method( 'dispatch' );
		$recorded = array();
		$this->taskAttempts->expects( self::exactly( 2 ) )->method( 'create' )->willReturnCallback( static function ( ...$args ) use ( &$recorded ) {
			$recorded[] = $args;
			return count( $recorded );
		} );
		$this->submissions->expects( self::once() )->method( 'withPracticeTransaction' )->willReturnCallback( static fn( $operation ) => $operation() );
		$this->submissions->expects( self::exactly( 2 ) )->method( 'create' )->willReturnCallback( static function ( SubmissionInputDTO $dto ) use ( &$rows ) {
			if ( null === $dto->taskId ) {
				return 13;
			}
			$rows[] = SubmissionDTO::fromArray( $dto->toArray() + array( 'id' => 12 ) );
			return 12;
		} );
		$this->submissions->expects( self::once() )->method( 'update' )->with( 13, self::callback( static function ( $data ) use ( &$saved ) {
			$saved = SubmissionDTO::fromArray( $data + array( 'id' => 13 ) );
			return 'assigned' === $data['status'] && 2.0 === $data['score'] && 5.0 === $data['max_score'];
		} ) )->willReturn( true );
		$this->submissions->method( 'find' )->willReturnCallback( static function () use ( &$saved ) { return $saved; } );

		$previousTimezone = $GLOBALS['_fs_test_timezone'] ?? 'UTC';
		$GLOBALS['_fs_test_timezone'] = 'Europe/Kaliningrad';
		try {
			$result = $this->service->preparePractice( 10, 5, 3 );
			self::assertSame( 'stored correct', $rows[0]->answerText );
			self::assertSame( '2024-05-01 12:01:00', $rows[0]->submittedAt );
			self::assertSame( '2024-05-01 12:01:00', $result->submittedAt );
			self::assertSame( 'correct', $result->taskwisePracticeVerdicts()[1]['verdict'] );
			self::assertTrue( $result->taskwisePracticeVerdicts()[1]['corrected'] );
			self::assertSame( 'unanswered', $result->taskwisePracticeVerdicts()[2]['verdict'] );
			self::assertSame( '2024-05-01 10:00:00', $recorded[0][14] );
			self::assertSame( '2024-05-01 10:01:00', $recorded[1][14] );
			self::assertFalse( $recorded[0][6] );
			self::assertTrue( $recorded[1][6] );
			self::assertSame( array( 'legacy_check_id' => 31 ), $recorded[1][9] );
			self::assertSame( $result, $this->service->preparePractice( 10, 5, 3 ) );
			self::assertSame( $result, $this->service->submitPracticeTask( 10, 5, 3, 1, 'other answer', false ) );
		} finally {
			$GLOBALS['_fs_test_timezone'] = $previousTimezone;
		}
	}

	public function test_prepare_practice_does_not_change_old_grade_or_pending_answer_without_new_correct_check(): void {
		$aggregate = $this->aggregateAfter( 2, array( 1 => array( 'verdict' => 'correct', 'score' => 2, 'maxScore' => 2 ), 2 => array( 'verdict' => 'pending', 'score' => 0, 'maxScore' => 3 ) ) );
		$pending = SubmissionDTO::fromArray( array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 2, 'answer_text' => 'manual answer', 'status' => 'pending_review', 'score' => 0, 'max_score' => 3 ) );
		$this->arrangePractice( $aggregate, array( $pending ) );
		$this->workTaskChecks->expects( self::once() )->method( 'listByRound' )->with( 10, 5, 3, 3 )->willReturn( array(
			new \Inc\DTO\Course\WorkTaskCheckDTO( 30, 1, 3, 'old correct', true, '2024-05-01 10:00:00' ),
			new \Inc\DTO\Course\WorkTaskCheckDTO( 31, 2, 3, 'must not overwrite pending', true, '2024-05-01 10:01:00' ),
		) );
		$this->submissions->expects( self::never() )->method( 'withPracticeTransaction' );
		$this->submissions->expects( self::never() )->method( 'update' );
		$this->taskAttempts->expects( self::never() )->method( 'create' );
		self::assertSame( $aggregate, $this->service->preparePractice( 10, 5, 3 ) );
	}

	public function test_prepare_practice_does_not_submit_wrong_only_checks(): void {
		$this->arrangePractice();
		$this->workTaskChecks->method( 'listByRound' )->willReturn( array(
			new \Inc\DTO\Course\WorkTaskCheckDTO( 30, 1, 1, 'wrong', false, '2024-05-01 10:00:00' ),
		) );
		$this->submissions->expects( self::never() )->method( 'withPracticeTransaction' );
		$this->submissions->expects( self::never() )->method( 'create' );
		self::assertNull( $this->service->preparePractice( 10, 5, 3 ) );
	}

	public function test_prepare_practice_preserves_partial_teacher_grade_while_promoting_another_task(): void {
		$aggregate = $this->aggregateAfter( 1, array( 1 => array( 'verdict' => 'incorrect', 'score' => 1, 'maxScore' => 2 ), 2 => array( 'verdict' => 'incorrect', 'score' => 0, 'maxScore' => 3 ) ) );
		// Old per-task review also stamped the aggregate with the teacher's ID.
		$aggregate = SubmissionDTO::fromArray( array( 'id' => $aggregate->id, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'answer_text' => $aggregate->answerText, 'status' => 'graded', 'attempt_count' => 1, 'graded_by_user_id' => 99, 'score' => 1, 'max_score' => 5 ) );
		$graded = SubmissionDTO::fromArray( array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 1, 'answer_text' => 'manual answer', 'status' => 'graded', 'score' => 1, 'max_score' => 2, 'graded_by_user_id' => 99, 'feedback' => 'teacher feedback' ) );
		$this->arrangePractice( $aggregate, array( $graded ) );
		$this->workTaskChecks->method( 'listByRound' )->willReturn( array(
			new \Inc\DTO\Course\WorkTaskCheckDTO( 30, 1, 2, 'must not replace grade', true, '2024-05-01 10:00:00' ),
			new \Inc\DTO\Course\WorkTaskCheckDTO( 31, 2, 2, 'correct', true, '2024-05-01 10:01:00' ),
		) );
		$this->taskAttempts->expects( self::once() )->method( 'create' )->with( 10, 5, AttemptSource::workStepKey( 3 ), 2, 2, 'correct', true, 3.0, 3.0 )->willReturn( 21 );
		$this->submissions->method( 'withPracticeTransaction' )->willReturnCallback( static fn( $operation ) => $operation() );
		$this->submissions->expects( self::once() )->method( 'create' )->with( self::callback( static fn( SubmissionInputDTO $dto ) => 2 === $dto->taskId ) )->willReturn( 22 );
		$saved = null;
		$this->submissions->expects( self::once() )->method( 'update' )->with( $aggregate->id, self::callback( static function ( $data ) use ( &$saved, $aggregate ) {
			$saved = SubmissionDTO::fromArray( $data + array( 'id' => $aggregate->id ) );
			return 'graded' === $data['status'] && 4.0 === $data['score'] && 5.0 === $data['max_score'];
		} ) )->willReturn( true );
		$this->submissions->method( 'find' )->willReturnCallback( static function () use ( &$saved ) { return $saved; } );
		$result = $this->service->preparePractice( 10, 5, 3 );
		self::assertTrue( $result->taskwisePracticeVerdicts()[1]['accepted'] );
		self::assertSame( 'incorrect', $result->taskwisePracticeVerdicts()[1]['verdict'] );
		self::assertSame( 'correct', $result->taskwisePracticeVerdicts()[2]['verdict'] );
		self::assertSame( 4.0, $result->score );
	}

	public function test_legacy_practice_review_rejects_answer_changed_while_waiting_for_lock(): void {
		$row = array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 1, 'answer_text' => 'original', 'status' => 'pending_review' );
		$original = SubmissionDTO::fromArray( $row );
		$fresh = SubmissionDTO::fromArray( array_replace( $row, array( 'answer_text' => 'new answer' ) ) );
		$this->submissions->method( 'find' )->willReturnOnConsecutiveCalls( $original, $fresh );
		$this->submissions->expects( self::never() )->method( 'update' );
		$this->submissions->expects( self::never() )->method( 'withPracticeTransaction' );
		$this->expectExceptionMessage( 'Результат изменился' );
		$this->service->gradeBatchTask( 12, 1.0, '', 99 );
	}

	public function test_practice_review_rejects_revision_from_old_teacher_tab(): void {
		$row = array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 1, 'answer_text' => 'original', 'status' => 'pending_review' );
		$old = SubmissionDTO::fromArray( $row );
		$fresh = SubmissionDTO::fromArray( array_replace( $row, array( 'answer_text' => 'new answer' ) ) );
		$this->submissions->method( 'find' )->willReturn( $fresh );
		$this->submissions->expects( self::never() )->method( 'update' );
		$this->submissions->expects( self::never() )->method( 'withPracticeTransaction' );
		$this->expectExceptionMessage( 'Результат изменился' );
		$this->service->gradeBatchTask( 12, 1.0, '', 99, $old->reviewRevision() );
	}

	public function test_taskwise_practice_review_rejects_legacy_ajax_without_revision(): void {
		$aggregate = $this->aggregateAfter( 1, array(
			1 => array( 'verdict' => 'pending', 'accepted' => false, 'score' => 0, 'maxScore' => 2 ),
			2 => array( 'verdict' => 'unanswered', 'accepted' => false, 'score' => 0, 'maxScore' => 3 ),
		) );
		$task = SubmissionDTO::fromArray( array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 1, 'answer_text' => 'manual', 'status' => 'pending_review' ) );
		$this->arrangePractice( $aggregate, array( $task ) );
		$this->submissions->method( 'find' )->willReturn( $task );
		$this->submissions->expects( self::never() )->method( 'update' );
		$this->expectExceptionMessage( 'Результат изменился' );
		$this->service->gradeBatchTask( 12, 1.0, '', 99, '' );
	}

	public function test_prepare_practice_import_failure_never_marks_work_as_migrated(): void {
		$this->arrangePractice();
		$this->workTaskChecks->method( 'listByRound' )->willReturn( array(
			new \Inc\DTO\Course\WorkTaskCheckDTO( 30, 1, 1, 'correct', true, '2024-05-01 10:00:00' ),
		) );
		$this->taskAttempts->expects( self::once() )->method( 'create' )->willReturn( 0 );
		$this->submissions->method( 'withPracticeTransaction' )->willReturnCallback( static fn( $operation ) => $operation() );
		$this->submissions->expects( self::never() )->method( 'create' );
		$this->submissions->expects( self::never() )->method( 'update' );
		$this->expectExceptionMessage( 'Не удалось перенести историю проверки.' );
		$this->service->preparePractice( 10, 5, 3 );
	}

	public function test_stale_batch_submission_cannot_overwrite_taskwise_practice(): void {
		$aggregate = $this->aggregateAfter( 1, array(
			1 => array( 'verdict' => 'correct', 'accepted' => false, 'score' => 2, 'maxScore' => 2 ),
			2 => array( 'verdict' => 'unanswered', 'accepted' => false, 'score' => 0, 'maxScore' => 3 ),
		) );
		$this->arrangePractice( $aggregate );
		$this->submissions->expects( self::never() )->method( 'update' );
		$this->taskAttempts->expects( self::never() )->method( 'create' );
		$this->expectExceptionMessage( 'Обновите страницу' );
		$this->service->submitBatch( 10, 5, 3, array( 2 => 'stale answer' ) );
	}

	public function test_practice_check_saves_result_and_full_denominator_without_batch_limit(): void {
		$this->arrangePractice();
		$this->batchChecker->method( 'practiceTemplate' )->willReturn( \Inc\Enums\Subject\TaskTemplate::Standard );
		$this->batchChecker->method( 'hasPracticeAnswer' )->willReturn( true );
		$this->batchChecker->expects( self::once() )->method( 'check' )->with( array( 1 => '42' ), array( 1 => 2.0 ) )->willReturn( new BatchCheckResultDTO( array( 1 => array( 'verdict' => 'correct', 'score' => 2.0, 'maxScore' => 2.0 ) ), 1, 1, 2.0, 2.0, false ) );
		$this->taskAttempts->method( 'maxAttemptNumberByStep' )->willReturn( 12 );
		$this->taskAttempts->expects( self::once() )->method( 'create' )->with( 10, 5, AttemptSource::workStepKey( 3 ), 1, 13, '42', true, 2.0, 2.0 )->willReturn( 11 );
		$this->submissions->expects( self::once() )->method( 'withPracticeTransaction' )->willReturnCallback( static fn( $operation ) => $operation() );
		$this->submissions->expects( self::exactly( 2 ) )->method( 'create' )->willReturnOnConsecutiveCalls( 12, 13 );
		$saved = null;
		$this->submissions->expects( self::once() )->method( 'update' )->with( 13, $this->callback( static function ( $data ) use ( &$saved ) {
			$saved = SubmissionDTO::fromArray( $data + array( 'id' => 13 ) );
			return 'assigned' === $data['status'] && 2.0 === $data['score'] && 5.0 === $data['max_score'] && 1 === $data['attempt_count'];
		} ) )->willReturn( true );
		$this->submissions->method( 'find' )->willReturnCallback( static function () use ( &$saved ) { return $saved; } );
		$this->dispatcher->expects( self::never() )->method( 'dispatch' );
		$result = $this->service->submitPracticeTask( 10, 5, 3, 1, '42', false );
		self::assertSame( SubmissionStatus::Assigned, $result->status );
		self::assertSame( 5.0, $result->maxScore );
		self::assertSame( 'unanswered', json_decode( $result->answerText, true )[2]['verdict'] );
		self::assertSame( 12, json_decode( $result->answerText, true )[1]['submission_id'] );
	}

	public function test_practice_repeated_wrong_answer_does_not_create_attempt(): void {
		$aggregate = $this->aggregateAfter( 1, array( 1 => array( 'verdict' => 'incorrect', 'score' => 0, 'maxScore' => 2 ) ) );
		$task = SubmissionDTO::fromArray( array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 1, 'answer_text' => 'wrong', 'status' => 'graded', 'score' => 0, 'max_score' => 2 ) );
		$this->arrangePractice( $aggregate, array( $task ) );
		$this->batchChecker->method( 'practiceTemplate' )->willReturn( \Inc\Enums\Subject\TaskTemplate::Standard );
		$this->batchChecker->method( 'hasPracticeAnswer' )->willReturn( true );
		$this->batchChecker->expects( self::never() )->method( 'check' );
		$this->taskAttempts->expects( self::never() )->method( 'create' );
		$this->submissions->expects( self::never() )->method( 'withPracticeTransaction' );
		self::assertSame( $aggregate, $this->service->submitPracticeTask( 10, 5, 3, 1, 'wrong', false ) );
	}

	public function test_practice_task_endpoint_rejects_nonpractice_work(): void {
		$this->arrangePractice( type: WorkType::Homework );
		$this->submissions->expects( self::never() )->method( 'create' );
		$this->expectExceptionMessage( 'Поштучная сдача доступна только в практике' );
		$this->service->submitPracticeTask( 10, 5, 3, 1, '42', false );
	}

	public function test_practice_manual_submission_preserves_other_task_and_enters_review_queue(): void {
		$aggregate = $this->aggregateAfter( 1, array( 1 => array( 'verdict' => 'correct', 'score' => 2, 'maxScore' => 2 ) ) );
		$task = SubmissionDTO::fromArray( array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 1, 'answer_text' => '42', 'status' => 'graded', 'score' => 2, 'max_score' => 2 ) );
		$this->arrangePractice( $aggregate, array( $task ) );
		$this->batchChecker->method( 'practiceTemplate' )->willReturn( \Inc\Enums\Subject\TaskTemplate::FileAnswer );
		$this->batchChecker->method( 'hasPracticeAnswer' )->willReturn( true );
		$this->batchChecker->method( 'check' )->with( array( 2 => 'solution' ), array( 2 => 3.0 ) )->willReturn( new BatchCheckResultDTO( array( 2 => array( 'verdict' => 'pending', 'score' => 0.0, 'maxScore' => 3.0 ) ), 0, 1, 0.0, 3.0, true ) );
		$this->taskAttempts->expects( self::once() )->method( 'create' )->with( 10, 5, AttemptSource::workStepKey( 3 ), 2, 2, 'solution', null, null, 3.0 )->willReturn( 21 );
		$this->submissions->method( 'withPracticeTransaction' )->willReturnCallback( static fn( $operation ) => $operation() );
		$this->submissions->expects( self::once() )->method( 'create' )->with( self::callback( static fn( SubmissionInputDTO $dto ) => 2 === $dto->taskId && 'pending_review' === $dto->status ) )->willReturn( 22 );
		$saved = null;
		$this->submissions->expects( self::once() )->method( 'update' )->with( $aggregate->id, $this->callback( static function ( $data ) use ( &$saved, $aggregate ) {
			$saved = SubmissionDTO::fromArray( $data + array( 'id' => $aggregate->id ) );
			return 'pending_review' === $data['status'] && 2.0 === $data['score'] && 5.0 === $data['max_score'];
		} ) )->willReturn( true );
		$this->submissions->method( 'find' )->willReturnCallback( static function () use ( &$saved ) { return $saved; } );
		$this->dispatcher->expects( self::once() )->method( 'dispatch' )->with( LogEvent::SubmissionMade );
		$result = $this->service->submitPracticeTask( 10, 5, 3, 2, 'solution', true );
		self::assertSame( SubmissionStatus::PendingReview, $result->status );
		self::assertSame( 'correct', json_decode( $result->answerText, true )[1]['verdict'] );
		self::assertSame( 'pending', json_decode( $result->answerText, true )[2]['verdict'] );
	}

	private function arrangeReturnedFilePractice(): SubmissionDTO {
		$aggregate = $this->aggregateAfter( 1, array(
			1 => array( 'verdict' => 'correct', 'accepted' => false, 'score' => 2, 'maxScore' => 2 ),
			2 => array( 'verdict' => 'returned', 'accepted' => false, 'score' => 0, 'maxScore' => 3 ),
		) );
		$task = SubmissionDTO::fromArray( array(
			'id' => 22, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice',
			'task_id' => 2, 'attachment_id' => 71, 'status' => 'returned', 'score' => 0, 'max_score' => 3,
			'graded_by_user_id' => 99, 'feedback' => 'Fix the file',
		) );
		$this->arrangePractice( $aggregate, array( $task ) );
		$this->batchChecker->method( 'practiceTemplate' )->willReturn( \Inc\Enums\Subject\TaskTemplate::AlternativeConditions );
		return $aggregate;
	}

	public function test_practice_replaces_returned_file_without_deleting_historical_attachment(): void {
		$aggregate = $this->arrangeReturnedFilePractice();
		$this->mediaManager->expects( self::once() )->method( 'hasUpload' )->with( 'answer_file_2' )->willReturn( true );
		$this->mediaManager->expects( self::once() )->method( 'uploadFromRequest' )->with( 'answer_file_2' )->willReturn( 72 );
		$this->mediaManager->expects( self::never() )->method( 'delete' );
		$this->batchChecker->expects( self::once() )->method( 'check' )->with( array( 2 => array( 'files' => array( 72 ) ) ), array( 2 => 3.0 ) )->willReturn( new BatchCheckResultDTO( array( 2 => array( 'verdict' => 'pending', 'score' => 0.0, 'maxScore' => 3.0 ) ), 0, 1, 0.0, 3.0, true ) );
		$this->taskAttempts->expects( self::once() )->method( 'create' )->with( 10, 5, AttemptSource::workStepKey( 3 ), 2, 2, array( 'files' => array( 72 ) ), null, null, 3.0, array( 'practice_file_id' => 72 ) )->willReturn( 25 );
		$this->submissions->method( 'withPracticeTransaction' )->willReturnCallback( static fn( $operation ) => $operation() );
		$saved = null;
		$this->submissions->expects( self::exactly( 2 ) )->method( 'update' )->willReturnCallback( static function ( $id, $data ) use ( &$saved, $aggregate ) {
			if ( 22 === $id ) {
				self::assertSame( 72, $data['attachment_id'] );
				self::assertSame( '', $data['answer_text'] );
				self::assertNull( $data['feedback'] );
				self::assertNull( $data['graded_by_user_id'] );
			} else {
				self::assertSame( $aggregate->id, $id );
				$saved = SubmissionDTO::fromArray( $data + array( 'id' => $id ) );
			}
			return true;
		} );
		$this->submissions->method( 'find' )->willReturnCallback( static function () use ( &$saved ) { return $saved; } );
		$result = $this->service->submitPracticeTask( 10, 5, 3, 2, array( 'files' => array( 999 ) ), true );
		self::assertSame( SubmissionStatus::PendingReview, $result->status );
		self::assertSame( 2.0, $result->score );
		self::assertSame( 22, $result->taskwisePracticeVerdicts()[2]['submission_id'] );
	}

	public function test_practice_can_resend_own_saved_file_but_not_use_supplied_id(): void {
		$this->arrangeReturnedFilePractice();
		$this->mediaManager->expects( self::once() )->method( 'hasUpload' )->willReturn( false );
		$this->mediaManager->expects( self::never() )->method( 'uploadFromRequest' );
		$this->mediaManager->expects( self::once() )->method( 'describe' )->with( 71 )->willReturn( array( 'url' => 'https://example.test/answer.pdf', 'name' => 'answer.pdf', 'mime' => 'application/pdf' ) );
		$this->batchChecker->expects( self::once() )->method( 'check' )->with( array( 2 => array( 'files' => array( 71 ) ) ), array( 2 => 3.0 ) )->willThrowException( new \RuntimeException( 'checker failure' ) );
		$this->mediaManager->expects( self::never() )->method( 'delete' );
		$this->submissions->expects( self::never() )->method( 'withPracticeTransaction' );
		$this->expectExceptionMessage( 'checker failure' );
		$this->service->submitPracticeTask( 10, 5, 3, 2, array( 'files' => array( 999 ) ), true );
	}

	public function test_practice_rejects_missing_saved_attachment_and_client_file_id(): void {
		$this->arrangeReturnedFilePractice();
		$this->mediaManager->method( 'hasUpload' )->willReturn( false );
		$this->mediaManager->expects( self::once() )->method( 'describe' )->with( 71 )->willReturn( null );
		$this->batchChecker->expects( self::never() )->method( 'check' );
		$this->taskAttempts->expects( self::never() )->method( 'create' );
		$this->expectExceptionMessage( 'Прикрепите файл с ответом.' );
		$this->service->submitPracticeTask( 10, 5, 3, 2, array( 'files' => array( 999 ) ), true );
	}

	public function test_practice_deletes_only_new_attachment_when_transaction_fails(): void {
		$this->arrangeReturnedFilePractice();
		$this->mediaManager->method( 'hasUpload' )->willReturn( true );
		$this->mediaManager->method( 'uploadFromRequest' )->willReturn( 72 );
		$this->batchChecker->method( 'check' )->willReturn( new BatchCheckResultDTO( array( 2 => array( 'verdict' => 'pending', 'score' => 0.0, 'maxScore' => 3.0 ) ), 0, 1, 0.0, 3.0, true ) );
		$this->submissions->expects( self::once() )->method( 'withPracticeTransaction' )->willThrowException( new \RuntimeException( 'write failed' ) );
		$this->mediaManager->expects( self::once() )->method( 'delete' )->with( 72 )->willReturn( true );
		$this->dispatcher->expects( self::never() )->method( 'dispatch' );
		$this->expectExceptionMessage( 'write failed' );
		$this->service->submitPracticeTask( 10, 5, 3, 2, '', true );
	}

	public function test_practice_duplicate_pending_file_request_does_not_upload_again(): void {
		$aggregate = $this->aggregateAfter( 1, array( 2 => array( 'verdict' => 'pending', 'accepted' => false ) ) );
		$this->arrangePractice( $aggregate, array( SubmissionDTO::fromArray( array(
			'id' => 22, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3,
			'work_type' => 'practice', 'task_id' => 2, 'attachment_id' => 71, 'status' => 'pending_review',
		) ) ) );
		$this->batchChecker->method( 'practiceTemplate' )->willReturn( \Inc\Enums\Subject\TaskTemplate::AlternativeConditions );
		$this->mediaManager->expects( self::never() )->method( 'hasUpload' );
		$this->mediaManager->expects( self::never() )->method( 'uploadFromRequest' );
		$this->submissions->expects( self::never() )->method( 'withPracticeTransaction' );
		self::assertSame( $aggregate, $this->service->submitPracticeTask( 10, 5, 3, 2, '', true ) );
	}

	public function test_practice_partial_teacher_grade_keeps_other_unanswered_task_open(): void {
		$aggregate = $this->aggregateAfter( 1, array( 1 => array( 'verdict' => 'pending', 'accepted' => false, 'score' => 0, 'maxScore' => 2 ), 2 => array( 'verdict' => 'unanswered', 'accepted' => false, 'score' => 0, 'maxScore' => 3 ) ) );
		$data = array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 1, 'answer_text' => 'solution', 'status' => 'pending_review', 'score' => 0, 'max_score' => 2 );
		$task = SubmissionDTO::fromArray( $data );
		$this->arrangePractice( $aggregate, array( $task ) );
		$this->submissions->method( 'find' )->willReturnCallback( static function () use ( &$data ) { return SubmissionDTO::fromArray( $data ); } );
		$this->submissions->expects( self::once() )->method( 'withPracticeTransaction' )->willReturnCallback( static fn( $operation ) => $operation() );
		$summary = null;
		$this->submissions->expects( self::exactly( 2 ) )->method( 'update' )->willReturnCallback( static function ( $id, $changes ) use ( &$data, &$summary ) {
			if ( 12 === $id ) { $data = array_replace( $data, $changes ); } else { $summary = $changes; }
			return true;
		} );
		$this->service->gradeBatchTask( 12, 1, 'Accepted', 99, $task->reviewRevision() );
		self::assertSame( 'assigned', $summary['status'] );
		self::assertSame( 1.0, $summary['score'] );
		self::assertSame( 5.0, $summary['max_score'] );
		self::assertTrue( json_decode( $summary['answer_text'], true )[1]['accepted'] );
	}

	public function test_practice_return_does_not_finish_or_erase_other_tasks(): void {
		$aggregate = $this->aggregateAfter( 1, array( 1 => array( 'verdict' => 'pending', 'accepted' => false, 'score' => 0, 'maxScore' => 2 ), 2 => array( 'verdict' => 'correct', 'accepted' => false, 'score' => 3, 'maxScore' => 3 ) ) );
		$data = array( 'id' => 12, 'student_person_id' => 10, 'group_lesson_id' => 5, 'work_id' => 3, 'work_type' => 'practice', 'task_id' => 1, 'answer_text' => 'solution', 'status' => 'pending_review', 'score' => 0, 'max_score' => 2 );
		$this->arrangePractice( $aggregate, array( SubmissionDTO::fromArray( $data ) ) );
		$this->submissions->method( 'find' )->willReturnCallback( static function () use ( &$data ) { return SubmissionDTO::fromArray( $data ); } );
		$this->submissions->method( 'withPracticeTransaction' )->willReturnCallback( static fn( $operation ) => $operation() );
		$summary = null;
		$this->submissions->method( 'update' )->willReturnCallback( static function ( $id, $changes ) use ( &$data, &$summary ) {
			if ( 12 === $id ) { $data = array_replace( $data, $changes ); } else { $summary = $changes; }
			return true;
		} );
		$this->service->returnForRework( 12, 'Revise', 99 );
		self::assertSame( 'assigned', $summary['status'] );
		self::assertSame( 3.0, $summary['score'] );
		self::assertSame( 'returned', json_decode( $summary['answer_text'], true )[1]['verdict'] );
	}

}
