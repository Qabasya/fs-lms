<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Repositories\WPDBRepositories\StudentProgressLock;
use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\DTO\Course\BatchCheckResultDTO;
use Inc\DTO\Course\GradeDTO;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\PracticeProgressDTO;
use Inc\DTO\Course\SubmissionDTO;
use Inc\DTO\Course\SubmissionInputDTO;
use Inc\DTO\Course\WorkDTO;
use Inc\DTO\Course\WorkTimingDTO;
use Inc\DTO\Log\Events\LearningEvent;
use Inc\Enums\Course\AttemptSource;
use Inc\Enums\Course\SubmissionStatus;
use Inc\Enums\Course\WorkType;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Log\LogEvent;
use Inc\Managers\Wp\MediaManager;
use Inc\Managers\Course\WorkManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;
use Inc\Repositories\WPDBRepositories\WorkTaskCheckRepository;
use Inc\Services\Assessment\ExamLockService;
use Inc\Shared\CodedException;

class SubmissionService {

	public function __construct(
		private readonly SubmissionRepository        $submissions,
		private readonly GroupLessonRepository       $groupLessons,
		private readonly EffectiveWorksResolver      $worksResolver,
		private readonly WorkManager                 $workManager,
		private readonly MediaManager                $mediaManager,
		private readonly LessonAccessPolicy          $accessPolicy,
		private readonly BatchCheckService           $batchChecker,
		private readonly LogEventDispatcherInterface $dispatcher,
		private readonly ClockInterface              $clock,
		private readonly TaskAttemptRepository       $attempts,
		private readonly PersonRepository            $persons,
		private readonly HomeworkDeadlineService     $deadlines,
		private readonly WorkTaskCheckRepository     $workTaskChecks,
		private readonly ExamLockService             $examLock,
		private readonly ?WorkProgressService        $workProgress = null,
		private readonly StudentProgressLock $studentLock = new StudentProgressLock(),
	) {}

	/** В ленту пишется WP-пользователь, а не персона (actor_user_id резолвится через get_userdata()). */
	private function actorUserId( int $studentPersonId ): int {
		return $this->persons->find( $studentPersonId )?->wpUserId ?? 0;
	}


	/** Преподаватель оценивает сдачу. */
	public function grade( int $submissionId, GradeDTO $grade, int $teacherUserId, ?string $reviewRevision = null ): void {
		$sub = $this->submissions->find( $submissionId );
		if ( ! $sub ) {
			throw new \InvalidArgumentException( 'Сдача не найдена.' );
		}

		if ( null !== $sub->taskId ) {
			$this->withPracticeReviewLock( $sub, fn() => $this->gradeBatchTaskLocked( $sub, $grade->score, $grade->feedback ?? '', $teacherUserId ), $reviewRevision );
			$this->dispatchGraded( $sub->groupLessonId, $submissionId, $teacherUserId );
			return;
		}
		$this->withPracticeReviewLock( $sub, fn() => $this->gradeWholeLocked( $sub, $grade, $teacherUserId ) );
	}

	private function gradeWholeLocked( SubmissionDTO $sub, GradeDTO $grade, int $teacherUserId ): void {
		$submissionId = $sub->id;

		$this->rejectWholeTaskwiseReview( $sub, 'Оцените задания практики отдельно.' );
		// A submitted work owns its grading scale. Legacy unstructured answers have no snapshot.
		$maximum = $sub->maxScore ?? $grade->maxScore;
		$this->assertScore( $grade->score, $maximum );
		$this->submissions->update(
			$submissionId,
			array(
			'status'            => $grade->status,
			'score'             => $grade->score,
				'max_score'         => $maximum,
			'feedback'          => $grade->feedback,
			'graded_by_user_id' => $teacherUserId,
			'graded_at'         => $this->clock->now(),
			)
		);

		$this->dispatchGraded( $sub->groupLessonId, $submissionId, $teacherUserId );
	}

	/**
	 * «Засчитать» работу целиком ученику без сдачи (занятие прошло, работу решали вне платформы):
	 * каждое задание получает настроенный максимальный балл, агрегат закрывается как проверенный.
	 * Сдача ученика приоритетнее: если она уже есть, ничего не меняется.
	 *
	 * @return bool true — зачёт выставлен; false — у ученика уже есть сдача этой работы.
	 *
	 * @throws \InvalidArgumentException Занятия нет, работа не входит в его набор или в ней нет заданий.
	 */
	public function creditWork( int $studentPersonId, int $groupLessonId, int $workId, int $teacherUserId ): bool {
		$operation = fn(): bool => $this->creditWorkLocked( $studentPersonId, $groupLessonId, $workId, $teacherUserId );
		if ( WorkType::Practice !== $this->workManager->get( $workId )?->workType ) {
			return $operation();
		}
		return $this->studentLock->run( $studentPersonId, function () use ( $studentPersonId, $workId, $operation ): bool {
			$this->workProgress?->invalidate( $studentPersonId, $workId );
			try {
				return $operation();
			} finally {
				$this->workProgress?->invalidate( $studentPersonId, $workId );
			}
		} );
	}

	private function creditWorkLocked( int $studentPersonId, int $groupLessonId, int $workId, int $teacherUserId ): bool {
		$row = $this->groupLessons->find( $groupLessonId );
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Занятие не найдено.' );
		}

		$work = null;
		foreach ( $this->worksResolver->resolve( $row ) as $candidate ) {
			if ( $candidate->id === $workId ) {
				$work = $candidate;
			}
		}
		if ( null === $work || array() === $work->itemIds ) {
			throw new \InvalidArgumentException( 'Работа не входит в набор занятия или в ней нет заданий.' );
		}

		$progressIds = $this->workProgress?->lessonIds( $row, $studentPersonId, $workId ) ?? array( $row->progressId() );
		$groupLessonId = $progressIds[0];
		if ( count( $progressIds ) > 1 && $this->workProgress->facts( $progressIds, $studentPersonId, $workId )['latest'] ) {
			return false;
		}
		if ( null !== $this->submissions->findAggregate( $studentPersonId, $groupLessonId, $workId ) ) {
			return false;
		}

		$now     = $this->clock->now();
		$dueAt   = $this->deadlines->deadlineForRow( $row, $work );
		$verdict = array();

		$totalPoints = 0.0;
		foreach ( $work->itemIds as $taskId ) {
			$taskId = (int) $taskId;
			$points       = $work->pointsForTask( $taskId );
			$totalPoints += $points;
			$this->submissions->create(
				new SubmissionInputDTO(
				studentPersonId : $studentPersonId,
				groupLessonId   : $groupLessonId,
				workId          : $workId,
				workType        : $work->workType->value,
				taskId          : $taskId,
				dueAt           : $dueAt,
				status          : SubmissionStatus::Graded->value,
				submittedAt     : $now,
				gradedAt        : $now,
					score           : $points,
					maxScore        : $points,
				)
			);
			$verdict[ $taskId ] = array(
				'verdict'  => 'correct',
				'score'    => $points,
				'maxScore' => $points,
			);
		}

		$count       = $totalPoints;
		$aggregateId = $this->submissions->create(
			new SubmissionInputDTO(
			studentPersonId : $studentPersonId,
			groupLessonId   : $groupLessonId,
			workId          : $workId,
			workType        : $work->workType->value,
			answerText      : wp_json_encode( $verdict ),
			dueAt           : $dueAt,
			status          : SubmissionStatus::Graded->value,
			submittedAt     : $now,
			gradedAt        : $now,
			score           : (float) $count,
			maxScore        : (float) $count,
			)
		);

		// Отметка преподавателя делает балл авторитетным (как у «Засчитать задание»); попыток ученик не делал.
		foreach ( $this->submissions->listPerTaskByStudentWorkLesson( $studentPersonId, $groupLessonId, $workId ) as $taskRow ) {
			$this->submissions->update( $taskRow->id, array( 'graded_by_user_id' => $teacherUserId ) );
		}
		$this->submissions->update(
			$aggregateId,
			array(
				'graded_by_user_id' => $teacherUserId,
				'attempt_count'     => 0,
			)
		);

		// Событие «проверена» не шлём: оно рассылает ученику уведомление, а работу он не сдавал.

		return true;
	}

	/**
	 * «Отменить зачёт»: убирает работу, засчитанную вручную ({@see creditWork()}), — ученик снова
	 * числится несдавшим. Настоящую сдачу ученика (есть попытки) не трогает.
	 *
	 * @return bool true — зачёт снят; false — у ученика нет засчитанной вручную работы.
	 */
	public function revokeWorkCredit( int $studentPersonId, int $groupLessonId, int $workId ): bool {
		$operation = fn(): bool => $this->revokeWorkCreditLocked( $studentPersonId, $groupLessonId, $workId );
		if ( WorkType::Practice !== $this->workManager->get( $workId )?->workType ) {
			return $operation();
		}
		return $this->studentLock->run( $studentPersonId, function () use ( $studentPersonId, $workId, $operation ): bool {
			$this->workProgress?->invalidate( $studentPersonId, $workId );
			try {
				return $operation();
			} finally {
				$this->workProgress?->invalidate( $studentPersonId, $workId );
			}
		} );
	}

	private function revokeWorkCreditLocked( int $studentPersonId, int $groupLessonId, int $workId ): bool {
		$facts = $this->continuedWorkFacts( $studentPersonId, $groupLessonId, $workId );
		$groupLessonId = $facts['latest']->groupLessonId ?? $groupLessonId;
		$aggregate = $this->submissions->findAggregate( $studentPersonId, $groupLessonId, $workId );
		if ( null === $aggregate || ! $aggregate->isCredited() ) {
			return false;
		}

		$this->submissions->deleteAllByStudentWorkLesson( $studentPersonId, $groupLessonId, $workId );

		return true;
	}

	/** Событие «работа проверена» — общее для всех путей закрытия проверки. */
	private function dispatchGraded( int $groupLessonId, int $submissionId, int $teacherUserId ): void {
		$row = $this->groupLessons->find( $groupLessonId );
		$this->dispatcher->dispatch(
			LogEvent::SubmissionGraded,
			new LearningEvent(
				event      : LogEvent::SubmissionGraded,
				actorUserId: $teacherUserId,
				groupId    : $row?->groupId,
				entityType : 'submission',
				entityId   : (string) $submissionId,
				isPublic   : true,
			)
		);
	}

	/** @return \Inc\DTO\Course\SubmissionDTO[] Сдачи ученика по уроку (для его кабинета). */
	public function getSubmissionsForView( int $studentPersonId, int $groupLessonId ): array {
		return $this->submissions->listByStudentAndGroupLesson( $studentPersonId, $this->progressKey( $groupLessonId ) );
	}

	public function continuedWorkFacts( int $studentPersonId, int $groupLessonId, int $workId ): ?array {
		$row = $this->workProgress && $studentPersonId > 0 ? $this->groupLessons->find( $groupLessonId ) : null;
		$ids = $row ? $this->workProgress->lessonIds( $row, $studentPersonId, $workId ) : array();
		return count( $ids ) > 1 ? $this->workProgress->facts( $ids, $studentPersonId, $workId ) + array( 'source_id' => $ids[0] ) : null;
	}

	/** При повторной выдаче оставляем одну сдачу на новом занятии, если прежний лимит исчерпан. */
	public function continuationAttemptLimit( int $studentPersonId, GroupLessonDTO $row, WorkDTO $work ): ?int {
		if ( 0 === $work->maxAttempts ) {
			return null;
		}
		$facts = $this->continuedWorkFacts( $studentPersonId, $row->id, $work->id );
		return $facts ? $this->attemptLimit( $row, $work, $facts, $facts['attempts'] ) : null;
	}

	private function attemptLimit( GroupLessonDTO $row, WorkDTO $work, ?array $facts, int $attempts ): int {
		if ( null === $facts || 0 === $work->maxAttempts ) {
			return $work->maxAttempts;
		}
		$start = $row->scheduledAt ?? $row->openedAt;
		$canContinue = $row->progressId() !== $facts['source_id'] && null !== $start && isset( $facts['submitted_at'] ) && $facts['submitted_at'] < $start;
		return max( $work->maxAttempts, $attempts + (int) $canContinue );
	}

	/** @return list<array{url:string, name:string, mime:string}> */
	public function answerFiles( SubmissionDTO $submission ): array {
		if ( null === $submission->attachmentId || null === $submission->taskId ) {
			return array();
		}

		$file = $this->mediaManager->describe( $submission->attachmentId );

		return null === $file ? array() : array( $file );
	}

	/**
	 * Строка, в которой хранится прогресс занятия: у продолжения темы это исходная строка
	 * ({@see GroupLessonDTO::progressId()}). Идемпотентно — исходная строка отдаёт саму себя.
	 */
	private function progressKey( int $groupLessonId ): int {
		return $this->groupLessons->find( $groupLessonId )?->progressId() ?? $groupLessonId;
	}

	/**
	 * Ученик сдаёт работу пакетом (все ответы одной кнопкой).
	 *
	 * ### Пересдача (.docs/Tasks.md, п. 1)
	 *
	 * Засчитанные задания ({@see self::lockedTaskIds()}) не перепроверяются: их строки,
	 * вердикты и оценки преподавателя остаются как есть, а ответы на них из запроса
	 * игнорируются. Проверяются только незачтённые — итог работы собирается из
	 * прежних вердиктов закрытых заданий и новых по остальным.
	 *
	 * @param  array<int, mixed> $answers task_id => ответ (строка или массив для сложных типов)
	 * @param  array<int, float>  $taskPoints Deprecated client weights; persisted work/snapshot prices are authoritative
	 * @param  WorkTimingDTO|null $timing  Замер времени от плеера (затраченное время раунда, моменты ответов)
	 * @return SubmissionDTO Агрегатная строка (task_id=null).
	 * @throws CodedException При нарушении правил доступа, сроков и лимита попыток.
	 */
	public function submitBatch(
		int   $studentPersonId,
		int   $groupLessonId,
		int   $workId,
		array $answers,
		array $taskPoints = array(),
		?WorkTimingDTO $timing = null,
		bool $withUploads = false,
	): SubmissionDTO {
		return $this->studentLock->run( $studentPersonId, fn(): SubmissionDTO =>
			$this->submitBatchLocked( $studentPersonId, $groupLessonId, $workId, $answers, $timing, $withUploads )
		);
	}

	/** Save one practice answer. Kept separate from the batch endpoint and its round limit. */
	public function submitPracticeTask( int $studentPersonId, int $groupLessonId, int $workId, int $taskId, mixed $answer, bool $manual ): SubmissionDTO {
		return $this->studentLock->run( $studentPersonId, fn(): SubmissionDTO =>
			$this->submitBatchLocked( $studentPersonId, $groupLessonId, $workId, array( $taskId => $answer ), null, true, $manual )
		);
	}

	/** Supplement an already correct automatic answer without recording another attempt. */
	public function savePracticeCode( int $person, int $lesson, int $workId, int $taskId, string $code, string $revision ): array {
		$code = str_replace( array( "\r\n", "\r" ), "\n", $code );
		$code = preg_replace( '/[^\P{C}\n\t]+/u', '', $code );
		if ( null === $code || strlen( $code ) > 65536 ) {
			throw new CodedException( ErrorCode::WorkFormat, 'Код слишком длинный или содержит недопустимые символы.' );
		}
		return $this->studentLock->run( $person, function () use ( $person, $lesson, $workId, $taskId, $code, $revision ): array {
			[ $row, $work ] = $this->submissionContext( $person, $lesson, $workId );
			if ( WorkType::Practice !== $work->workType || ! in_array( $taskId, $work->itemIds, true ) ) {
				throw new CodedException( ErrorCode::WorkNotInLesson, 'Задание не входит в практику.' );
			}
			$template = $this->batchChecker->practiceTemplate( $taskId );
			if ( ! $template || ! $template->hasCodeField() || $template->needsManualReview() ) {
				throw new CodedException( ErrorCode::WorkCheckKind, 'Дополнение кода недоступно для этого задания.' );
			}
			$ids = $this->workProgress?->lessonIds( $row, $person, $workId ) ?? array( $row->progressId() );
			$operation = function () use ( $person, $work, $workId, $taskId, $ids, $code, $revision ): array {
				$this->workProgress?->invalidate( $person, $workId );
				try {
					$state = $this->practiceState( $person, $ids, $workId );
					$aggregate = $state['aggregate'] ?? $state['facts']['latest'] ?? null;
					$task = $state['tasks'][ $taskId ] ?? null;
					$verdict = PracticeProgressDTO::fromWork( $work, $state['snapshot'], $state['tasks'] )->verdicts[ $taskId ] ?? array();
					if ( $this->legacyWholeDecision( $aggregate, $state['tasks'] ) || $this->legacyWholeDecision( $state['facts']['latest'] ?? null, $state['tasks'] ) || ! $task || ! $this->canSupplementPracticeCode( $task, $verdict ) ) {
						throw new CodedException( ErrorCode::WorkCheckKind, 'Дополнить код можно только после верного ответа.' );
					}
					$parsed = json_decode( $task->answerText, true );
					$text = is_array( $parsed ) && is_string( $parsed['text'] ?? null ) ? $parsed['text'] : $task->answerText;
					if ( $code === ( is_array( $parsed ) ? ( $parsed['code'] ?? '' ) : '' ) ) {
						return array( 'answer' => $task->answerText, 'code_revision' => $task->reviewRevision() );
					}
					if ( ! hash_equals( $task->reviewRevision(), $revision ) ) {
						throw new CodedException( ErrorCode::WorkFormat, 'Код или результат изменились в другой вкладке. Обновите страницу.' );
					}
					return $this->submissions->withPracticeTransaction( function () use ( $task, $text, $code ): array {
						$answer = json_encode( array( 'text' => $text, 'code' => $code ), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
						if ( ! $this->submissions->update( $task->id, array( 'answer_text' => $answer ) ) ) {
							throw new \RuntimeException( 'Cannot save practice code.' );
						}
						$fresh = $this->submissions->find( $task->id );
						if ( ! $fresh ) {
							throw new \RuntimeException( 'Practice answer disappeared.' );
						}
						return array( 'answer' => $fresh->answerText, 'code_revision' => $fresh->reviewRevision() );
					} );
				} finally {
					$this->workProgress?->invalidate( $person, $workId );
				}
			};
			return count( $ids ) > 1 ? $this->submissions->withWorkLock( $row->groupId, $person, $workId, $operation ) : $operation();
		} );
	}

	private function canSupplementPracticeCode( SubmissionDTO $task, array $verdict ): bool {
		return SubmissionStatus::Graded === $task->status && null === $task->gradedByUserId
			&& null !== $task->answerText && '' !== $task->answerText
			&& 'correct' === ( $verdict['verdict'] ?? '' ) && ! ( $verdict['accepted'] ?? false );
	}

	private function submitBatchLocked(
		int   $studentPersonId,
		int   $groupLessonId,
		int   $workId,
		array $answers,
		?WorkTimingDTO $timing = null,
		bool $withUploads = false,
		?bool $practiceManual = null,
	): SubmissionDTO {
		$timing ??= new WorkTimingDTO();

		[ $row, $work ] = $this->submissionContext( $studentPersonId, $groupLessonId, $workId );

		if ( null !== $practiceManual && WorkType::Practice !== $work->workType ) {
			throw new CodedException( ErrorCode::WorkCheckKind, 'Поштучная сдача доступна только в практике.' );
		}

		foreach ( array_keys( $answers ) as $taskId ) {
			if ( (int) $taskId <= 0 || (string) (int) $taskId !== (string) $taskId ) {
				throw new CodedException( ErrorCode::WorkFormat, 'Неверный идентификатор задания.' );
			}
		}
		if ( array_diff( array_map( 'intval', array_keys( $answers ) ), $work->itemIds ) ) {
			throw new CodedException( ErrorCode::WorkNotInLesson, 'Задание не входит в состав работы.' );
		}

		$ids = $this->workProgress?->lessonIds( $row, $studentPersonId, $workId ) ?? array( $row->progressId() );
		$operation = function () use ( $row, $work, $studentPersonId, $ids, $answers, $timing, $withUploads, $practiceManual ): SubmissionDTO {
			$this->workProgress?->invalidate( $studentPersonId, $work->id );
			try {
				if ( null !== $practiceManual ) {
					$taskId = (int) array_key_first( $answers );
					return $this->savePracticeAnswer( $row, $work, $studentPersonId, $ids, $taskId, $answers[ $taskId ], $practiceManual );
				}
				return $this->submitWork( $row, $work, $studentPersonId, $ids, $answers, $timing, $withUploads );
			} finally {
				$this->workProgress?->invalidate( $studentPersonId, $work->id );
			}
		};
		return count( $ids ) > 1 ? $this->submissions->withWorkLock( $row->groupId, $studentPersonId, $workId, $operation ) : $operation();
	}

	/** The same access, exam and effective-work checks for submission and importing old checks. */
	private function submissionContext( int $studentPersonId, int $groupLessonId, int $workId, bool $readOnly = false ): array {
		if ( ! ( $readOnly ? $this->accessPolicy->canRead( $studentPersonId, $groupLessonId ) : $this->accessPolicy->canSubmit( $studentPersonId, $groupLessonId ) ) ) {
			throw new CodedException( ErrorCode::WorkAccess, 'Сдача недоступна для данного ученика и урока.' );
		}

		// Запирающий экзамен блокирует сдачу и проверку из вкладки, открытой до его начала.
		// Здесь, а не в LessonAccessPolicy: через canRead() идёт AssessmentAccessPolicy,
		// и экзамен заблокировал бы сам себя.
		if ( $this->examLock->isLocked( $studentPersonId ) ) {
			throw new CodedException( ErrorCode::WorkAccess, 'Сдача недоступна: идёт экзамен.' );
		}

		$row = $this->groupLessons->find( $groupLessonId );
		if ( ! $row ) {
			throw new CodedException( ErrorCode::WorkNoLesson, 'Строка программы не найдена.' );
		}

		$effectiveWorks = $this->worksResolver->resolve( $row );
		$workIds        = array_map( fn( $w ) => $w->id, $effectiveWorks );
		if ( ! in_array( $workId, $workIds, true ) ) {
			throw new CodedException( ErrorCode::WorkNotInLesson, 'Работа не входит в эффективный набор урока.' );
		}

		$work = $this->workManager->get( $workId );
		if ( ! $work ) {
			throw new CodedException( ErrorCode::WorkNotFound, 'Работа не найдена.' );
		}

		return array( $row, $work );
	}

	/** Explicit, lazy preparation for the new player. No writes on ordinary legacy page reads. */
	public function preparePractice( int $person, int $lesson, int $workId ): ?SubmissionDTO {
		return $this->studentLock->run( $person, function () use ( $person, $lesson, $workId ): ?SubmissionDTO {
			[ $row, $work ] = $this->submissionContext( $person, $lesson, $workId );
			if ( WorkType::Practice !== $work->workType ) {
				throw new CodedException( ErrorCode::WorkCheckKind, 'Поштучная сдача доступна только в практике.' );
			}
			$ids = $this->workProgress?->lessonIds( $row, $person, $workId ) ?? array( $row->progressId() );
			$operation = function () use ( $row, $work, $person, $ids ): ?SubmissionDTO {
				$this->workProgress?->invalidate( $person, $work->id );
				try {
					$state = $this->practiceState( $person, $ids, $work->id );
					$state = $this->promoteLegacyPracticeChecks( $row, $work, $person, $ids, $state );
					return $state['aggregate'] ?? $state['facts']['latest'] ?? null;
				} finally {
					$this->workProgress?->invalidate( $person, $work->id );
				}
			};
			return count( $ids ) > 1 ? $this->submissions->withWorkLock( $row->groupId, $person, $workId, $operation ) : $operation();
		} );
	}

	/** Archived enrollment can read its work but must not import or submit answers. */
	public function preparePracticePlayerState( int $person, int $lesson, int $workId ): array {
		if ( $this->accessPolicy->canSubmit( $person, $lesson ) ) {
			$this->preparePractice( $person, $lesson, $workId );
		}
		return $this->practicePlayerState( $person, $lesson, $workId );
	}

	/** Authoritative player projection, including old whole-work decisions and unsent tasks. */
	public function practicePlayerState( int $person, int $lesson, int $workId ): array {
		return $this->studentLock->run( $person, function () use ( $person, $lesson, $workId ): array {
			[ $row, $work ] = $this->submissionContext( $person, $lesson, $workId, true );
			if ( WorkType::Practice !== $work->workType ) {
				throw new CodedException( ErrorCode::WorkCheckKind, 'Поштучная сдача доступна только в практике.' );
			}
			$this->workProgress?->invalidate( $person, $workId );
			$ids = $this->workProgress?->lessonIds( $row, $person, $workId ) ?? array( $row->progressId() );
			$state = $this->practiceState( $person, $ids, $workId );
			$aggregate = $state['aggregate'] ?? $state['facts']['latest'] ?? null;
			$whole = $this->legacyWholeDecision( $aggregate, $state['tasks'] );
			$progress = PracticeProgressDTO::fromWork( $work, $state['snapshot'], $state['tasks'] );
			$results = array();
			$verdicts = array();
			foreach ( $progress->verdicts as $taskId => $verdict ) {
				// Do not expose choice answer keys or per-position correct answers to a retrying student.
				$verdicts[ $taskId ] = array_intersect_key( $verdict, array_flip( array( 'verdict', 'accepted', 'score', 'maxScore', 'corrected' ) ) );
				$task = $state['tasks'][ $taskId ] ?? null;
				if ( null !== $task ) {
					$results[ $taskId ] = array(
						'answer' => $task->answerText,
						'code_revision' => ! $whole && $this->canSupplementPracticeCode( $task, $verdict ) ? $task->reviewRevision() : null,
						'files' => $this->answerFiles( $task ),
						'feedback' => null !== $task->feedback ? \Inc\Shared\SafeHtml::post( $task->feedback ) : null,
					);
				}
			}
			return array(
				'per_task' => (object) $verdicts,
				'task_results' => (object) $results,
				'whole_decision' => $whole,
				'read_only' => ! $this->accessPolicy->canSubmit( $person, $lesson ),
				'completed' => $progress->completed,
				'pending' => $progress->pending,
				'remaining' => $progress->remaining,
				'total' => $progress->total,
				'score' => $whole ? $aggregate->score : $progress->score,
				'max_score' => $whole ? $aggregate->maxScore : $progress->maxScore,
				'step_status' => $whole
					? ( SubmissionStatus::Graded === $aggregate->status ? 'completed' : 'available' )
					: ( $progress->total > 0 && 0 === $progress->remaining ? ( 0 === $progress->pending ? 'completed' : 'awaiting_review' ) : 'available' ),
			);
		} );
	}

	private function practiceState( int $person, array $ids, int $workId ): array {
		$aggregate = $this->submissions->findAggregate( $person, $ids[0], $workId );
		$facts = count( $ids ) > 1 ? $this->workProgress->facts( $ids, $person, $workId ) : null;
		return array(
			'aggregate' => $aggregate,
			'facts' => $facts,
			'snapshot' => $facts['verdicts'] ?? $this->snapshotVerdicts( $aggregate ),
			'tasks' => $facts['tasks'] ?? array_column( $this->submissions->listPerTaskByStudentWorkLesson( $person, $ids[0], $workId ), null, 'taskId' ),
		);
	}

	/** The old per-task recalculation also stamps graded_by_user_id on the aggregate. */
	private function legacyWholeDecision( ?SubmissionDTO $aggregate, array $tasks ): bool {
		return null !== $aggregate?->gradedByUserId
			&& ( $aggregate->isCredited() || SubmissionStatus::Returned === $aggregate->status || array() === $tasks || array() === $this->snapshotVerdicts( $aggregate ) );
	}

	/**
	 * Convert only actually correct preliminary checks from the unsent round.
	 * The old checker already made the decision; never re-check against today's key.
	 * The aggregate marker is committed with the copied attempts and answers.
	 */
	private function promoteLegacyPracticeChecks( GroupLessonDTO $row, WorkDTO $work, int $person, array $ids, array $state ): array {
		$aggregate = $state['aggregate'];
		$facts = $state['facts'];
		$latest = $facts['latest'] ?? $aggregate;
		if ( null !== $aggregate?->taskwisePracticeVerdicts() || null !== $latest?->taskwisePracticeVerdicts() || $this->legacyWholeDecision( $aggregate, $state['tasks'] ) || $this->legacyWholeDecision( $latest, $state['tasks'] ) ) {
			return $state;
		}
		$storeId = $ids[0];
		$workId = $work->id;
		$tasks = $state['tasks'];
		$before = PracticeProgressDTO::fromWork( $work, $state['snapshot'], $tasks );
		$round = max( $facts['attempts'] ?? 0, $this->attemptsUsedFrom( $aggregate, $person, $storeId, $workId ) );
		$checks = array();
		foreach ( $ids as $id ) {
			array_push( $checks, ...$this->workTaskChecks->listByRound( $person, $id, $workId, $round + 1 ) );
		}
		usort( $checks, static fn( $a, $b ): int => $a->id <=> $b->id );
		$history = array();
		$correct = array();
		foreach ( $checks as $check ) {
			$taskId = $check->taskId;
			$prior = $before->verdicts[ $taskId ] ?? null;
			// A stored teacher decision or pending answer takes precedence.
			if ( ! $prior || $prior['accepted'] || in_array( $prior['verdict'], array( 'correct', 'pending', 'returned' ), true ) || isset( $correct[ $taskId ] ) || null === $check->createdAt ) {
				continue;
			}
			$history[ $taskId ][] = $check;
			if ( $check->isCorrect ) {
				$correct[ $taskId ] = $check;
			}
		}
		if ( ! $correct ) {
			return $state; // A draft or wrong-only round is not an implicit submission.
		}

		$dueAt = $this->deadlines->deadlineForRow( $row, $work );
		$legacyCount = max( 1, $round );
		$state = $this->submissions->withPracticeTransaction( function () use ( $state, $aggregate, $latest, $storeId, $work, $workId, $person, $tasks, $before, $history, $correct, $round, $dueAt, $legacyCount ): array {
			$snapshot = $before->verdicts;
			$last = $latest?->submittedAt;
			foreach ( $correct as $taskId => $check ) {
				$maximum = $snapshot[ $taskId ]['maxScore'];
				$at = get_date_from_gmt( $check->createdAt );
				$last = max( $last ?? $at, $at );
				foreach ( $history[ $taskId ] as $attempt ) {
					if ( $this->attempts->create(
						$person, $storeId, AttemptSource::workStepKey( $workId ), $taskId, ++$round, $attempt->answer,
						$attempt->isCorrect, $attempt->isCorrect ? $maximum : 0.0, $maximum,
						array( 'legacy_check_id' => $attempt->id ), answeredAt: get_date_from_gmt( $attempt->createdAt ), createdAt: $attempt->createdAt
					) <= 0 ) {
						throw new \RuntimeException( 'Не удалось перенести историю проверки.' );
					}
				}
				$existing = $tasks[ $taskId ] ?? null;
				$answer = is_array( $check->answer ) ? wp_json_encode( $check->answer ) : (string) $check->answer;
				$task = new SubmissionInputDTO( $person, $storeId, $workId, WorkType::Practice->value, $taskId, $answer, dueAt: $dueAt, status: SubmissionStatus::Graded->value, submittedAt: $at, gradedAt: $at, score: $maximum, maxScore: $maximum );
				$taskData = $task->toArray() + array( 'feedback' => null, 'graded_by_user_id' => null );
				$local = $existing && $existing->groupLessonId === $storeId;
				$id = $local ? $existing->id : $this->submissions->create( $task );
				if ( $id <= 0 || ( $local && ! $this->submissions->update( $id, $taskData ) ) ) {
					throw new \RuntimeException( 'Не удалось перенести правильный ответ.' );
				}
				$tasks[ $taskId ] = SubmissionDTO::fromArray( $taskData + array( 'id' => $id ) );
				$snapshot[ $taskId ] = array(
					'verdict' => 'correct',
					'accepted' => false,
					'score' => $maximum,
					'maxScore' => $maximum,
					'corrected' => count( $history[ $taskId ] ) > 1 || 'incorrect' === $before->verdicts[ $taskId ]['verdict'],
				);
			}
			$progress = PracticeProgressDTO::fromWork( $work, $snapshot, $tasks );
			$summary = new SubmissionInputDTO( $person, $storeId, $workId, WorkType::Practice->value, answerText: wp_json_encode( $progress->verdicts ), dueAt: $dueAt, status: $progress->status->value, submittedAt: $last, gradedAt: SubmissionStatus::Graded === $progress->status ? $last : null, score: $progress->score, maxScore: $progress->maxScore );
			$id = $aggregate?->id ?? $this->submissions->create( $summary );
			if ( $id <= 0 || ! $this->submissions->update( $id, $summary->toArray() + array( 'attempt_count' => $legacyCount, 'graded_by_user_id' => null ) ) ) {
				throw new \RuntimeException( 'Не удалось перенести итог практики.' );
			}
			$state['aggregate'] = $this->submissions->find( $id ) ?? throw new \RuntimeException( 'Итог практики не найден.' );
			$state['snapshot'] = $progress->verdicts;
			$state['tasks'] = $tasks;
			return $state;
		} );
		return $state;
	}

	/** Persist one task and its derived work summary under the existing student/progress lock. */
	private function savePracticeAnswer( GroupLessonDTO $row, WorkDTO $work, int $person, array $ids, int $taskId, mixed $answer, bool $manual ): SubmissionDTO {
		$storeId = $ids[0];
		$workId = $work->id;
		$template = $this->batchChecker->practiceTemplate( $taskId );
		if ( null === $template || $manual !== $template->needsManualReview() ) {
			throw new CodedException( ErrorCode::WorkCheckKind, 'Этот способ отправки не подходит для задания.' );
		}
		$state = $this->promoteLegacyPracticeChecks( $row, $work, $person, $ids, $this->practiceState( $person, $ids, $workId ) );
		$aggregate = $state['aggregate'];
		$facts = $state['facts'];
		$snapshot = $state['snapshot'];
		$tasks = $state['tasks'];
		if ( $this->legacyWholeDecision( $aggregate, $tasks ) || $this->legacyWholeDecision( $facts['latest'] ?? null, $tasks ) ) {
			throw new CodedException( ErrorCode::WorkNothing, 'Работа уже оценена преподавателем.' );
		}

		$existing = $tasks[ $taskId ] ?? null;
		$before = PracticeProgressDTO::fromWork( $work, $snapshot, $tasks );
		$prior = $before->verdicts[ $taskId ];
		if ( 'correct' === $prior['verdict'] || $prior['accepted'] || 'pending' === $prior['verdict'] ) {
			return $aggregate ?? $facts['latest'] ?? throw new CodedException( ErrorCode::WorkNothing, 'Задание уже отправлено.' );
		}

		$fileId = null;
		$uploaded = false;
		$fileOnly = $template->isFileOnlyAnswer();
		if ( $fileOnly ) {
			$key = 'answer_file_' . $taskId;
			if ( $this->mediaManager->hasUpload( $key ) ) {
				$fileId = $this->mediaManager->uploadFromRequest( $key );
				$uploaded = true;
			} else {
				// Reuse only the saved attachment of this exact answer, and only
				// while it still exists. Never trust a client-supplied media ID.
				$fileId = $existing?->attachmentId;
				if ( $fileId && null === $this->mediaManager->describe( $fileId ) ) {
					$fileId = null;
				}
			}
			if ( ! $fileId ) {
				throw new CodedException( ErrorCode::WorkFormat, 'Прикрепите файл с ответом.' );
			}
			$answer = array( 'files' => array( $fileId ) );
		} elseif ( ! $this->batchChecker->hasPracticeAnswer( $template, $answer ) ) {
			throw new CodedException( ErrorCode::WorkFormat, 'Введите ответ.' );
		}

		$stored = $fileOnly ? '' : ( is_array( $answer ) ? wp_json_encode( $answer ) : (string) $answer );
		if ( ! $manual && $existing && $existing->answerText === $stored && 'incorrect' === $prior['verdict'] && null !== $aggregate ) {
			return $aggregate; // Identical retry after a lost response: no extra attempt.
		}

		try {
			$result = $this->batchChecker->check( array( $taskId => $answer ), array( $taskId => $prior['maxScore'] ) )->perTask[ $taskId ] ?? null;
			if ( null === $result || $manual !== ( 'pending' === $result['verdict'] ) ) {
				throw new CodedException( ErrorCode::WorkCheckKind, 'Не удалось определить способ проверки задания.' );
			}
			if ( 'correct' === $result['verdict'] && 'incorrect' === $prior['verdict'] ) {
				$result['corrected'] = true;
			}
			$now = $this->clock->now();
			$dueAt = $this->deadlines->deadlineForRow( $row, $work );
			$taskStatus = $manual ? SubmissionStatus::PendingReview : SubmissionStatus::Graded;
			$taskGradedAt = $manual ? null : $now;
			// Use a monotone work-wide history sequence (old batch rounds may have gaps per task).
			$round = max( $aggregate?->attemptCount ?? 0, $facts['attempts'] ?? 0, $this->attempts->maxAttemptNumberByStep( $person, $storeId, AttemptSource::workStepKey( $workId ) ) ) + 1;
			$updated = $this->submissions->withPracticeTransaction( function () use ( $person, $storeId, $workId, $taskId, $answer, $result, $round, $now, $dueAt, $existing, $taskStatus, $taskGradedAt, $stored, $fileId, $work, $before, $aggregate, $tasks ): SubmissionDTO {
				if ( $this->recordWorkAttempt( $person, $storeId, $workId, $taskId, $answer, $result, $round, null, $now, null, null, true, $fileId ) <= 0 ) {
					throw new \RuntimeException( 'Не удалось сохранить попытку.' );
				}
				$task = new SubmissionInputDTO( $person, $storeId, $workId, $work->workType->value, $taskId, $stored, $fileId, $dueAt, $taskStatus->value, $now, $taskGradedAt, (float) $result['score'], (float) $result['maxScore'] );
				$taskData = $task->toArray() + array( 'feedback' => null, 'graded_by_user_id' => null );
				$local = $existing && $existing->groupLessonId === $storeId;
				$taskRowId = $local ? $existing->id : $this->submissions->create( $task );
				if ( $taskRowId <= 0 || ( $local && ! $this->submissions->update( $taskRowId, $taskData ) ) ) {
					throw new \RuntimeException( 'Не удалось сохранить ответ.' );
				}
				$tasks[ $taskId ] = SubmissionDTO::fromArray( $taskData + array( 'id' => $taskRowId ) );
				$progress = PracticeProgressDTO::fromWork( $work, array_replace( $before->verdicts, array( $taskId => $result ) ), $tasks );
				$summary = new SubmissionInputDTO( $person, $storeId, $workId, $work->workType->value, answerText: wp_json_encode( $progress->verdicts ), dueAt: $dueAt, status: $progress->status->value, submittedAt: $now, gradedAt: SubmissionStatus::Graded === $progress->status ? $now : null, score: $progress->score, maxScore: $progress->maxScore );
				$id = $aggregate?->id ?? $this->submissions->create( $summary );
				// One started practice is not N batch submissions. Retain the old count for legacy work.
				if ( $id <= 0 || ! $this->submissions->update( $id, $summary->toArray() + array( 'attempt_count' => max( 1, $aggregate?->attemptCount ?? 0 ), 'graded_by_user_id' => null ) ) ) {
					throw new \RuntimeException( 'Не удалось сохранить итог практики.' );
				}
				return $this->submissions->find( $id ) ?? throw new \RuntimeException( 'Итог практики не найден.' );
			} );
		} catch ( \Throwable $error ) {
			if ( $uploaded ) {
				$this->mediaManager->delete( $fileId );
			}
			throw $error;
		}

		// Notify on entry into the review queue, not on each subsequent manual task.
		if ( $manual && 0 === $before->pending ) {
			$this->dispatcher->dispatch( LogEvent::SubmissionMade, new LearningEvent( event: LogEvent::SubmissionMade, actorUserId: $this->actorUserId( $person ), groupId: $row->groupId, entityType: 'submission', entityId: (string) $updated->id, isPublic: true ) );
		}
		return $updated;
	}

	private function submitWork( GroupLessonDTO $row, WorkDTO $work, int $studentPersonId, array $ids, array $answers, WorkTimingDTO $timing, bool $withUploads ): SubmissionDTO {
		$storeId = $ids[0];
		$workId  = $work->id;
		$facts   = count( $ids ) > 1 ? $this->workProgress->facts( $ids, $studentPersonId, $workId ) + array( 'source_id' => $storeId ) : null;
		// Срок сдачи не запрещает: после него работу всё так же принимаем, а снапшот
		// срока в сдаче даёт ей постоянную метку «Просрочено» (T12.2, D13). Срок —
		// per-work дедлайн, иначе legacy homeworkDueAt, у ДЗ — начало следующего занятия.
		$dueAt = $this->deadlines->deadlineForRow( $row, $work );

		$aggregate    = $this->submissions->findAggregate( $studentPersonId, $storeId, $workId );
		if ( null !== $aggregate?->taskwisePracticeVerdicts() || null !== ( $facts['latest'] ?? null )?->taskwisePracticeVerdicts() ) {
			throw new CodedException( ErrorCode::WorkCheckKind, 'Практика уже работает в новом формате. Обновите страницу.' );
		}

		$attemptsUsed = max( $facts['attempts'] ?? 0, $this->attemptsUsedFrom( $aggregate, $studentPersonId, $storeId, $workId ) );
		$maxAttempts  = $this->attemptLimit( $row, $work, $facts, $attemptsUsed );

		// Лимит — настройка работы (0 = без ограничений). Проверяем ДО записи попыток —
		// иначе лимит превышался бы ровно на одну сдачу.
		if ( $maxAttempts > 0 && $attemptsUsed >= $maxAttempts ) {
			throw new CodedException(
				ErrorCode::WorkLimit,
				sprintf( 'Исчерпан лимит попыток сдачи (%d). Обратитесь к преподавателю.', $maxAttempts )
			);
		}

		$previousVerdicts = $facts['verdicts'] ?? $this->snapshotVerdicts( $aggregate );
		$locked           = null !== $aggregate || null !== $facts
			? $this->lockedFrom( $previousVerdicts, $studentPersonId, $storeId, $workId, $facts['tasks'] ?? null )
			: array();

		// Ответы на засчитанные задания не принимаем: их итог уже зафиксирован.
		$toCheck = array_diff_key( $answers, array_flip( $locked ) );
		if ( ( null !== $aggregate || ! empty( $facts['latest'] ) ) && array() === $toCheck ) {
			throw new CodedException( ErrorCode::WorkNothing, 'Все задания уже засчитаны — пересдавать нечего.' );
		}

		// The client-supplied taskPoints argument is retained for compatibility only.
		// A submitted task retains its original maximum even if the author later changes its price.
		$serverPoints  = array();
		$existingTasks = array();
		foreach ( array_keys( $toCheck ) as $taskId ) {
			$taskId                   = (int) $taskId;
			$existingTasks[ $taskId ] = $this->submissions->findForWork( $studentPersonId, $storeId, $workId, $taskId );
			$serverPoints[ $taskId ]  = $existingTasks[ $taskId ]?->maxScore
				?? $previousVerdicts[ $taskId ]['maxScore']
				?? $work->pointsForTask( $taskId );
		}
		// Вложения принадлежат этой сдаче: принимаем новый файл из запроса
		// или сохраняем прежний из строки ответа ученика при пересдаче.
		$uploads     = array();
		$attachments = array();
		try {
			foreach ( array_keys( $toCheck ) as $taskId ) {
				if ( ! $this->batchChecker->isFileOnlyTask( (int) $taskId ) ) {
					continue;
				}
				$key = 'answer_file_' . $taskId;
				$fileId = $existingTasks[ $taskId ]?->attachmentId ?? $facts['tasks'][ $taskId ]->attachmentId ?? null;
				if ( $withUploads && $this->mediaManager->hasUpload( $key ) ) {
					$uploads[] = $fileId = $this->mediaManager->uploadFromRequest( $key );
				}
				$attachments[ $taskId ] = $fileId;
				$toCheck[ $taskId ] = null === $fileId ? '' : array( 'files' => array( $fileId ) );
			}
		} catch ( \RuntimeException $e ) {
			foreach ( $uploads as $fileId ) {
				$this->mediaManager->delete( $fileId );
			}
			throw new CodedException( ErrorCode::WorkFormat, $e->getMessage() );
		}
		$result = $this->batchChecker->check( $toCheck, $serverPoints );
		$now    = $this->clock->now();

		foreach ( $toCheck as $taskId => $answer ) {
			$taskId     = (int) $taskId;
			$taskResult = $result->perTask[ $taskId ] ?? array(
				'verdict'  => 'pending',
				'score'    => 0.0,
				'maxScore' => $serverPoints[ $taskId ],
			);
			$taskStatus = 'pending' === $taskResult['verdict']
				? SubmissionStatus::PendingReview->value
				: SubmissionStatus::Graded->value;

			$answerStored = array_key_exists( $taskId, $attachments ) ? '' : ( is_array( $answer ) ? wp_json_encode( $answer ) : (string) $answer );

			// История пересдач: строка submissions ниже перезапишется, поэтому
			// каждая попытка отдельно копится в task_attempts (D-хвост Tasks.md).
			$this->recordWorkAttempt(
				$studentPersonId,
				$storeId,
				$workId,
				$taskId,
				$answer,
				$taskResult,
				$attemptsUsed + 1,
				$timing->elapsedSec,
				$timing->answeredAt( $taskId, $now ),
				$timing->firstAnswerSec( $taskId ),
				$timing->lastAnswerSec( $taskId ),
			);

			// Автопроверенное задание закрыто прямо сейчас; ручное ждёт учителя —
			// прошлая отметка о проверке (пересдача уже проверенной работы) снимается.
			$taskGradedAt = SubmissionStatus::Graded->value === $taskStatus ? $now : null;

			$existing = $existingTasks[ $taskId ];
			if ( $existing ) {
				$taskUpdate = array(
					'answer_text'       => $answerStored,
					'score'             => $taskResult['score'],
					'max_score'         => $taskResult['maxScore'],
					'status'            => $taskStatus,
					'submitted_at'      => $now,
					'graded_at'         => $taskGradedAt,
					// Новый ответ — прежняя оценка и отзыв преподавателя к нему не относятся.
					'graded_by_user_id' => null,
				) + $this->dueUpdate( $row, $storeId, $dueAt );
				if ( array_key_exists( $taskId, $attachments ) ) {
					$taskUpdate['attachment_id'] = $attachments[ $taskId ];
				}
				$this->submissions->update( $existing->id, $taskUpdate );
			} else {
				$this->submissions->create(
					new SubmissionInputDTO(
					studentPersonId : $studentPersonId,
					groupLessonId   : $storeId,
					workId          : $workId,
					workType        : $work->workType->value,
					taskId          : $taskId,
					answerText      : $answerStored,
					attachmentId    : $attachments[ $taskId ] ?? null,
					dueAt           : $dueAt,
					status          : $taskStatus,
					submittedAt     : $now,
					gradedAt        : $taskGradedAt,
					score           : (float) $taskResult['score'],
					maxScore        : (float) $taskResult['maxScore'],
					)
				);
			}
		}

		// Итог работы: прежние вердикты засчитанных заданий + свежие по остальным.
		$fresh   = $this->markCorrected( $result->perTask, $studentPersonId, $storeId, $workId, $attemptsUsed + 1 );
		$perTask = $facts ? $fresh + $previousVerdicts : array_intersect_key( $previousVerdicts, array_flip( $locked ) ) + $fresh;
		ksort( $perTask );

		$earnedPoints  = (float) array_sum( array_column( $perTask, 'score' ) );
		$maximumPoints = (float) array_sum( array_column( $perTask, 'maxScore' ) );
		$hasPending   = array() !== array_filter( $perTask, static fn( $v ) => 'pending' === ( $v['verdict'] ?? '' ) );

		// Работа без ручных заданий проверена целиком автопроверкой — учителю в
		// ней делать нечего, поэтому сразу `graded`. Раньше такая сдача уходила
		// в `submitted` и застревала: в очереди проверки закрыть её было нечем
		// (кнопки нет), а в журнал/«Сводку по ученику» она не попадала вовсе —
		// те берут только оценённые строки (Tasks.md, п. 3 и 6).
		$status   = $hasPending ? SubmissionStatus::PendingReview->value : SubmissionStatus::Graded->value;
		$gradedAt = SubmissionStatus::Graded->value === $status ? $now : null;
		$verdicts = wp_json_encode( $perTask );

		if ( $aggregate ) {
			$aggregateUpdate = array(
				'answer_text'   => $verdicts,
				'score'         => $earnedPoints,
				'max_score'     => $maximumPoints,
				'status'        => $status,
				'submitted_at'  => $now,
				'graded_at'     => $gradedAt,
				'attempt_count' => $attemptsUsed + 1,
				// Суммарное время по всем попыткам: замер раунда — только его часть
				// (по раундам оно лежит в task_attempts.duration_sec).
				'duration_sec'  => null === $timing->elapsedSec
					? $aggregate->durationSec
					: ( $aggregate->durationSec ?? 0 ) + $timing->elapsedSec,
			) + $this->dueUpdate( $row, $storeId, $dueAt );
			$this->submissions->update( $aggregate->id, $aggregateUpdate );
			$aggregateId = $aggregate->id;
		} else {
			$aggregateId = $this->submissions->create(
				new SubmissionInputDTO(
				studentPersonId : $studentPersonId,
				groupLessonId   : $storeId,
				workId          : $workId,
				workType        : $work->workType->value,
				taskId          : null,
				answerText      : $verdicts,
				dueAt           : $dueAt,
				status          : $status,
				submittedAt     : $now,
				gradedAt        : $gradedAt,
				)
			);
			$this->submissions->update(
				$aggregateId,
				array(
					'score'         => $earnedPoints,
					'max_score'     => $maximumPoints,
				'attempt_count' => $attemptsUsed + 1,
				'duration_sec'  => $timing->elapsedSec,
				)
			);
		}

		// entityId — id самой (агрегатной) сдачи, как и в single-пути submit(): значение
		// должно однозначно резолвиться через SubmissionRepository::find() независимо от
		// пути сдачи (нужно NotificationSubscriber::handleSubmissionMade() для фильтра
		// «ручная часть — нужна проверка»).
		$this->dispatcher->dispatch(
			LogEvent::SubmissionMade,
			new LearningEvent(
				event      : LogEvent::SubmissionMade,
				actorUserId: $this->actorUserId( $studentPersonId ),
				groupId    : $row->groupId,
				entityType : 'submission',
				entityId   : (string) $aggregateId,
				isPublic   : true,
			)
		);

		$updated = $this->submissions->findAggregate( $studentPersonId, $storeId, $workId );
		assert( $updated !== null );
		return $updated;
	}

	/**
	 * Срок сдачи при пересдаче на продолжении темы — срок строки продолжения, а не исходной:
	 * иначе сдача в новую дату помечалась бы просроченной по старому сроку.
	 *
	 * @return array<string, string>
	 */
	private function dueUpdate( GroupLessonDTO $row, int $storeId, ?string $dueAt ): array {
		return $row->id !== $storeId && null !== $dueAt ? array( 'due_at' => $dueAt ) : array();
	}

	/**
	 * Помечает `corrected` задания, верные в итоге, но проверенные кнопкой с
	 * ошибкой раньше в этом же раунде сдачи — отметка «верно с исправлением».
	 * Вердикт остаётся `correct`: засчитывание, блокировка и счётчики его не различают.
	 *
	 * @param array<int|string, array<string, mixed>> $verdicts Свежие вердикты батч-проверки
	 *
	 * @return array<int|string, array<string, mixed>>
	 */
	private function markCorrected( array $verdicts, int $studentPersonId, int $groupLessonId, int $workId, int $round ): array {
		$wrong = array();
		foreach ( $this->workTaskChecks->listByRound( $studentPersonId, $groupLessonId, $workId, $round ) as $check ) {
			if ( ! $check->isCorrect ) {
				$wrong[ $check->taskId ] = true;
			}
		}

		foreach ( $verdicts as $taskId => $verdict ) {
			if ( isset( $wrong[ $taskId ] ) && 'correct' === ( $verdict['verdict'] ?? '' ) ) {
				$verdicts[ $taskId ]['corrected'] = true;
			}
		}

		return $verdicts;
	}

	/**
	 * Сколько раз ученик уже сдавал эту работу. Плеер читает это же число, чтобы
	 * предупредить о предпоследней и последней попытке.
	 */
	/**
	 * Вышел ли срок сдачи работы на этом занятии (плеер по этому признаку скрывает «Исправить и сдать заново»).
	 * Сам срок сдачу не запрещает — он даёт метку «Просрочено»; нет срока — не просрочено.
	 */
	public function isPastDue( GroupLessonDTO $row, WorkDTO $work ): bool {
		$due = $this->deadlines->deadlineForRow( $row, $work );

		return null !== $due && $due < $this->clock->now();
	}

	/** @param SubmissionDTO[]|null $submissionFacts Уже прочитанные строки одного ученика и progressId(); null — читать из репозитория. */
	public function workAttemptsUsed( int $studentPersonId, int $groupLessonId, int $workId, ?array $submissionFacts = null ): int {
		$continued = $this->continuedWorkFacts( $studentPersonId, $groupLessonId, $workId );
		if ( null !== $continued ) {
			return $continued['attempts'];
		}
		$groupLessonId = $this->progressKey( $groupLessonId );
		$aggregate = null;
		if ( null === $submissionFacts ) {
			$aggregate = $this->submissions->findAggregate( $studentPersonId, $groupLessonId, $workId );
		} else {
			foreach ( $submissionFacts as $sub ) {
				if ( $sub->workId === $workId && null === $sub->taskId ) {
					$aggregate = $sub;
					break;
				}
			}
		}
		return $this->attemptsUsedFrom( $aggregate, $studentPersonId, $groupLessonId, $workId );
	}

	/** Не разрешаем старой вкладке записывать предварительные проверки поверх нового формата. */
	public function hasTaskwisePractice( int $person, int $lesson, int $work ): bool {
		$facts = $this->continuedWorkFacts( $person, $lesson, $work );
		$aggregate = $this->submissions->findAggregate( $person, $facts['source_id'] ?? $this->progressKey( $lesson ), $work );
		return null !== $aggregate?->taskwisePracticeVerdicts() || null !== ( $facts['latest'] ?? null )?->taskwisePracticeVerdicts();
	}

	/**
	 * Задания работы, закрытые для пересдачи:
	 *
	 * - засчитанные (вердикт «верно» — автопроверкой или преподавателем);
	 * - оценённые преподавателем (ручное задание проверено, автозадание пересчитано вручную):
	 *   иначе пересдача сбросила бы его оценку.
	 *
	 * @param SubmissionDTO[]|null $submissionFacts Уже прочитанные строки одного ученика и progressId().
	 * @return int[] task_id
	 */
	public function lockedTaskIds( int $studentPersonId, int $groupLessonId, int $workId, ?array $submissionFacts = null ): array {
		$continued = $this->continuedWorkFacts( $studentPersonId, $groupLessonId, $workId );
		if ( null !== $continued ) {
			return $this->lockedFrom( $continued['verdicts'], $studentPersonId, $groupLessonId, $workId, $continued['tasks'] );
		}
		$groupLessonId = $this->progressKey( $groupLessonId );
		$aggregate = null;
		$tasks = null;
		if ( null === $submissionFacts ) {
			$aggregate = $this->submissions->findAggregate( $studentPersonId, $groupLessonId, $workId );
		} else {
			$tasks = array();
			foreach ( $submissionFacts as $sub ) {
				if ( $sub->workId !== $workId ) {
					continue;
				}
				if ( null === $sub->taskId ) {
					$aggregate = $sub;
				} else {
					$tasks[] = $sub;
				}
			}
		}
		if ( null === $aggregate ) {
			return array();
		}

		return $this->lockedFrom( $this->snapshotVerdicts( $aggregate ), $studentPersonId, $groupLessonId, $workId, $tasks );
	}

	/**
	 * @param array<int, array<string, mixed>> $verdicts Снимок вердиктов агрегата
	 *
	 * @return int[]
	 */
	private function lockedFrom( array $verdicts, int $studentPersonId, int $groupLessonId, int $workId, ?array $taskRows = null ): array {
		$locked = array();

		foreach ( $verdicts as $taskId => $verdict ) {
			if ( 'correct' === ( $verdict['verdict'] ?? '' ) ) {
				$locked[] = (int) $taskId;
			}
		}

		foreach ( $taskRows ?? $this->submissions->listPerTaskByStudentWorkLesson( $studentPersonId, $groupLessonId, $workId ) as $taskRow ) {
			if ( null !== $taskRow->taskId && SubmissionStatus::Graded === $taskRow->status && null !== $taskRow->gradedByUserId ) {
				$locked[] = $taskRow->taskId;
			}
		}

		return array_values( array_unique( $locked ) );
	}

	/**
	 * Счётчик сдач агрегата; у сдач до появления счётчика — номер последней попытки
	 * по истории заданий.
	 */
	private function attemptsUsedFrom( ?SubmissionDTO $aggregate, int $studentPersonId, int $groupLessonId, int $workId ): int {
		return max(
			$aggregate?->attemptCount ?? 0,
			$this->attempts->maxAttemptNumberByStep( $studentPersonId, $groupLessonId, AttemptSource::workStepKey( $workId ) )
		);
	}

	/**
	 * @return array<int, array<string, mixed>> task_id => вердикт из JSON-снимка агрегата
	 */
	private function snapshotVerdicts( ?SubmissionDTO $aggregate ): array {
		$decoded = null !== $aggregate ? json_decode( (string) $aggregate->answerText, true ) : null;

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Пишет попытку по задаче работы в общую историю попыток.
	 *
	 * Номер попытки — номер сдачи работы (раунд), общий для всех заданий сдачи:
	 * при пересдаче перепроверяются только незачтённые задания, и у закрытого
	 * задания в поздних раундах записи нет — история преподавателя
	 * ({@see WorkDetailService::attemptHistory()}) подставляет его прежнюю попытку.
	 *
	 * @param int                                                    $round      Номер сдачи работы
	 * @param array{verdict: string, score: float, maxScore: float} $taskResult Итог проверки задачи
	 */
	private function recordWorkAttempt(
		int   $studentPersonId,
		int   $groupLessonId,
		int   $workId,
		int   $taskId,
		mixed $answer,
		array $taskResult,
		int   $round,
		?int    $durationSec,
		?string $answeredAt,
		?int    $firstAnswerSec,
		?int    $lastAnswerSec,
		bool $taskwise = false,
		?int $practiceFileId = null,
	): int {
		return $this->attempts->create(
			studentPersonId: $studentPersonId,
			groupLessonId  : $groupLessonId,
			stepKey        : AttemptSource::workStepKey( $workId ),
			taskId         : $taskId,
			attemptNumber  : $round,
			answer         : $answer,
			isCorrect      : $taskwise && 'pending' === $taskResult['verdict'] ? null : 'correct' === $taskResult['verdict'],
			score          : $taskwise && 'pending' === $taskResult['verdict'] ? null : (float) $taskResult['score'],
			maxScore       : (float) $taskResult['maxScore'],
			itemFeedback   : null === $practiceFileId ? array() : array( 'practice_file_id' => $practiceFileId ),
			durationSec    : $durationSec,
			answeredAt     : $answeredAt,
			firstAnswerSec : $firstAnswerSec,
			lastAnswerSec  : $lastAnswerSec,
		);
	}

	/**
	 * Преподаватель выставляет балл за конкретный ответ в пакетной сдаче.
	 * После оценки синхронизирует снимок вердиктов и пересчитывает агрегат.
	 *
	 * Работает для ЛЮБОГО задания сдачи, не только для ручного шаблона: учитель
	 * должен уметь засчитать автопроверенную задачу, если ошибка была в условии
	 * (Tasks.md, п. 6) — не возвращая всю работу на доработку.
	 *
	 * @throws \InvalidArgumentException Если сдача не найдена или не является per-task строкой.
	 */
	public function gradeBatchTask( int $submissionId, float $score, string $feedback, int $teacherUserId, ?string $reviewRevision = null ): void {
		$sub = $this->submissions->find( $submissionId );
		if ( ! $sub || null === $sub->taskId ) {
			throw new \InvalidArgumentException( 'Per-task сдача не найдена.' );
		}

		$this->withPracticeReviewLock( $sub, fn() => $this->gradeBatchTaskLocked( $sub, $score, $feedback, $teacherUserId ), $reviewRevision );
	}

	private function gradeBatchTaskLocked( SubmissionDTO $sub, float $score, string $feedback, int $teacherUserId ): void {
		$submissionId = $sub->id;

		$maxScore = $sub->maxScore ?? $this->workManager->get( $sub->workId )?->pointsForTask( $sub->taskId ) ?? 1.0;
		$this->assertScore( $score, $maxScore );

		$changes = array(
			'score'             => $score,
			'max_score'         => $maxScore,
			'feedback'          => $feedback,
			'status'            => SubmissionStatus::Graded->value,
			'graded_by_user_id' => $teacherUserId,
			'graded_at'         => $this->clock->now(),
		);
		if ( $this->updateTaskwisePracticeReview( $sub, $changes, $score >= $maxScore ? 'correct' : 'incorrect' ) ) {
			return;
		}
		$this->submissions->update( $submissionId, $changes );

		$this->syncAggregateSnapshot( $sub, $score, $maxScore );
		$this->recalculateAggregate( $sub->studentPersonId, $sub->groupLessonId, $sub->workId, $teacherUserId );
	}

	/**
	 * «Отменить зачёт»: задание сдачи возвращается к автоматической проверке — по сохранённому ответу ученика, как при сдаче.
	 * Снимается и отметка преподавателя (`graded_by_user_id`), снимок вердиктов и итог работы пересчитываются.
	 *
	 * @throws \InvalidArgumentException Сдача не найдена, зачёт не выставлен либо задание ручное (автоматического результата нет).
	 */
	public function revokeBatchCredit( int $submissionId, int $teacherUserId, ?string $reviewRevision = null ): void {
		$sub = $this->submissions->find( $submissionId );
		if ( ! $sub || null === $sub->taskId ) {
			throw new \InvalidArgumentException( 'Per-task сдача не найдена.' );
		}
		$this->withPracticeReviewLock( $sub, fn() => $this->revokeBatchCreditLocked( $sub, $teacherUserId ), $reviewRevision );
	}

	private function revokeBatchCreditLocked( SubmissionDTO $sub, int $teacherUserId ): void {
		$submissionId = $sub->id;

		if ( null === $sub->gradedByUserId ) {
			throw new \InvalidArgumentException( 'Зачёт по этому заданию не выставлен.' );
		}
		if ( $this->batchChecker->isFileOnlyTask( $sub->taskId ) ) {
			throw new \InvalidArgumentException( 'Задание проверяется вручную: зачёт отменить нельзя.' );
		}

		$raw     = (string) $sub->answerText;
		$decoded = json_decode( $raw, true );
		$answer  = is_array( $decoded ) ? $decoded : $raw;

		$maximum = $sub->maxScore ?? $this->workManager->get( $sub->workId )?->pointsForTask( $sub->taskId ) ?? 1.0;
		$result  = $this->batchChecker->check( array( $sub->taskId => $answer ), array( $sub->taskId => $maximum ) );
		$auto    = $result->perTask[ $sub->taskId ] ?? array(
			'verdict'  => 'pending',
			'score'    => 0.0,
			'maxScore' => 1.0,
		);
		if ( 'pending' === $auto['verdict'] ) {
			throw new \InvalidArgumentException( 'Задание проверяется вручную: зачёт отменить нельзя.' );
		}

		$maxScore = $sub->maxScore ?? (float) $auto['maxScore'];
		$score    = 'correct' === $auto['verdict'] ? $maxScore : min( (float) $auto['score'], $maxScore );

		$changes = array(
			'score'             => $score,
			'max_score'         => $maxScore,
			'feedback'          => null,
			'status'            => SubmissionStatus::Graded->value,
			'graded_by_user_id' => null,
			'graded_at'         => $this->clock->now(),
		);
		if ( $this->updateTaskwisePracticeReview( $sub, $changes, $auto['verdict'] ) ) {
			return;
		}
		$this->submissions->update( $submissionId, $changes );

		$this->syncAggregateSnapshot( $sub, $score, $maxScore );
		$this->recalculateAggregate( $sub->studentPersonId, $sub->groupLessonId, $sub->workId, $teacherUserId );
	}

	/** Serialize legacy and taskwise reviews with submissions and lazy conversion. */
	private function withPracticeReviewLock( SubmissionDTO $sub, callable $operation, ?string $reviewRevision = null ): void {
		if ( WorkType::Practice !== $sub->workType ) {
			$operation();
			return;
		}
		$this->studentLock->run( $sub->studentPersonId, function () use ( $sub, $operation, $reviewRevision ): void {
			// A teacher may have read the record before the student lock was acquired.
			$fresh = $this->submissions->find( $sub->id );
			if ( null === $fresh || $fresh != $sub ) {
				throw new \InvalidArgumentException( 'Результат изменился. Обновите страницу проверки.' );
			}
			$this->workProgress?->invalidate( $sub->studentPersonId, $sub->workId );
			try {
				// null is reserved for internal service calls; AJAX supplies a string, even from an old tab.
				if ( null !== $reviewRevision && null !== $sub->taskId ) {
					if ( '' !== $reviewRevision ? ! hash_equals( $sub->reviewRevision(), $reviewRevision ) : $this->hasTaskwisePractice( $sub->studentPersonId, $sub->groupLessonId, $sub->workId ) ) {
						throw new \InvalidArgumentException( 'Результат изменился. Обновите страницу проверки.' );
					}
				}
				$operation();
			} finally {
				$this->workProgress?->invalidate( $sub->studentPersonId, $sub->workId );
			}
		} );
	}

	private function rejectWholeTaskwiseReview( SubmissionDTO $sub, string $message ): void {
		if ( null !== $sub->taskwisePracticeVerdicts() || ( WorkType::Practice === $sub->workType && $this->hasTaskwisePractice( $sub->studentPersonId, $sub->groupLessonId, $sub->workId ) ) ) {
			throw new \InvalidArgumentException( $message );
		}
	}

	/** Same student lock and transaction as a practice answer: a review cannot overwrite another task's result. */
	private function updateTaskwisePracticeReview( SubmissionDTO $sub, array $changes, string $verdict ): bool {
		if ( WorkType::Practice !== $sub->workType || null === $sub->taskId ) {
			return false;
		}
		$person = $sub->studentPersonId;
		$workId = $sub->workId;
		$row = $this->groupLessons->find( $sub->groupLessonId );
		$ids = ( $row ? $this->workProgress?->lessonIds( $row, $person, $workId ) : null ) ?? array( $sub->groupLessonId );
		$storeId = $ids[0];
		if ( null === $this->submissions->findAggregate( $person, $storeId, $workId )?->taskwisePracticeVerdicts() ) {
			if ( $this->hasTaskwisePractice( $person, $sub->groupLessonId, $workId ) ) {
				throw new \InvalidArgumentException( 'Результат изменился. Обновите страницу проверки.' );
			}
			return false;
		}
		$this->submissions->withPracticeTransaction( function () use ( $sub, $changes, $verdict, $person, $workId, $ids, $storeId ): void {
			$aggregate = $this->submissions->findAggregate( $person, $storeId, $workId );
			$work = $this->workManager->get( $workId );
			$fresh = $this->submissions->find( $sub->id );
			if ( null === $aggregate?->taskwisePracticeVerdicts() || ! $work || ! $fresh || $fresh->answerText !== $sub->answerText || $fresh->submittedAt !== $sub->submittedAt || $fresh->status !== $sub->status || $fresh->updatedAt !== $sub->updatedAt ) {
				throw new \InvalidArgumentException( 'Результат изменился. Обновите страницу проверки.' );
			}
			$facts = count( $ids ) > 1 ? $this->workProgress->facts( $ids, $person, $workId ) : null;
			$tasks = $facts['tasks'] ?? array_column( $this->submissions->listPerTaskByStudentWorkLesson( $person, $storeId, $workId ), null, 'taskId' );
			if ( ( $tasks[ $sub->taskId ]->id ?? null ) !== $sub->id ) {
				throw new \InvalidArgumentException( 'Это не последний ответ задания.' );
			}
			if ( ! $this->submissions->update( $sub->id, $changes ) ) {
				throw new \RuntimeException( 'Не удалось сохранить оценку задания.' );
			}
			$tasks[ $sub->taskId ] = $this->submissions->find( $sub->id ) ?? throw new \RuntimeException( 'Ответ не найден.' );
			$snapshot = $aggregate->taskwisePracticeVerdicts();
			$snapshot[ $sub->taskId ]['verdict'] = $verdict;
			$progress = PracticeProgressDTO::fromWork( $work, $snapshot, $tasks );
			if ( ! $this->submissions->update( $aggregate->id, array(
				'answer_text' => wp_json_encode( $progress->verdicts ),
				'score' => $progress->score,
				'max_score' => $progress->maxScore,
				'status' => $progress->status->value,
				'graded_at' => SubmissionStatus::Graded === $progress->status ? $this->clock->now() : null,
			) ) ) {
				throw new \RuntimeException( 'Не удалось сохранить итог практики.' );
			}
		} );
		return true;
	}

	/**
	 * Переписывает вердикт одной задачи в JSON-снимке агрегатной строки.
	 *
	 * Снимок — то, что видит УЧЕНИК на экране результатов работы
	 * ({@see \Inc\Services\Course\LessonPlayerService::currentSubmission()} →
	 * `step-work.js::renderResults()`), и он остаётся авто-проверкой на момент
	 * сдачи. Без этой синхронизации засчитанная преподавателем задача
	 * пересчитывалась бы в журнале, но у ученика так и висела бы «Неверно».
	 *
	 * `correctOptionIds` и прочие ключи записи не трогаем — подсветка вариантов
	 * choice-задачи от вердикта не зависит.
	 */
	private function syncAggregateSnapshot( SubmissionDTO $sub, float $score, float $maxScore ): void {
		$aggregate = $this->submissions->findAggregate( $sub->studentPersonId, $sub->groupLessonId, $sub->workId );
		if ( ! $aggregate ) {
			return;
		}

		$perTask = json_decode( (string) $aggregate->answerText, true );
		if ( ! is_array( $perTask ) || ! isset( $perTask[ $sub->taskId ] ) || ! is_array( $perTask[ $sub->taskId ] ) ) {
			return;
		}

		$perTask[ $sub->taskId ]['verdict']  = ( $score >= $maxScore && $maxScore > 0 ) ? 'correct' : 'incorrect';
		$perTask[ $sub->taskId ]['score']    = $score;
		$perTask[ $sub->taskId ]['maxScore'] = $maxScore;

		$this->submissions->update( $aggregate->id, array( 'answer_text' => wp_json_encode( $perTask ) ) );
	}

	/**
	 * Преподаватель закрывает проверку работы целиком (Tasks.md, п. 6): сдача
	 * уезжает из «На проверке» в «Проверенные».
	 *
	 * Нужна там, где закрыть работу больше нечем: у сдачи с разбором по заданиям
	 * единой формы «Сохранить оценку» нет (оценивание поштучное, D4), а
	 * автопроверенная работа старых сдач так и осталась в `submitted`.
	 * Задания, которые преподаватель не оценил, фиксируются с текущим баллом
	 * (по умолчанию 0) — итог работы пересчитывается по ним же.
	 *
	 * @throws \InvalidArgumentException Если сдача не найдена или это per-task строка.
	 */
	public function completeReview( int $submissionId, int $teacherUserId ): void {
		$sub = $this->submissions->find( $submissionId );
		if ( ! $sub || null !== $sub->taskId ) {
			throw new \InvalidArgumentException( 'Сдача не найдена.' );
		}

		$this->withPracticeReviewLock( $sub, fn() => $this->completeReviewLocked( $sub, $teacherUserId ) );
	}

	private function completeReviewLocked( SubmissionDTO $sub, int $teacherUserId ): void {
		$submissionId = $sub->id;

		$this->rejectWholeTaskwiseReview( $sub, 'Проверка практики завершается автоматически после оценки каждого задания.' );

		$now         = $this->clock->now();
		$perTaskRows = $this->submissions->listPerTaskByStudentWorkLesson(
			$sub->studentPersonId,
			$sub->groupLessonId,
			$sub->workId
		);

		foreach ( $perTaskRows as $row ) {
			if ( SubmissionStatus::Graded === $row->status ) {
				continue;
			}
			$this->submissions->update(
				$row->id,
				array(
				'score'             => $row->score ?? 0.0,
					'max_score'         => $row->maxScore ?? $this->workManager->get( $row->workId )?->pointsForTask( $row->taskId ?? 0 ) ?? 1.0,
				'status'            => SubmissionStatus::Graded->value,
				'graded_by_user_id' => $teacherUserId,
				'graded_at'         => $now,
				)
			);
		}

		if ( ! empty( $perTaskRows ) ) {
			$this->recalculateAggregate( $sub->studentPersonId, $sub->groupLessonId, $sub->workId, $teacherUserId );
			$this->dispatchGraded( $sub->groupLessonId, $submissionId, $teacherUserId );
			return;
		}

		// Свободный ответ без разбора на задачи — закрываем агрегат как есть.
		$this->submissions->update(
			$submissionId,
			array(
			'status'            => SubmissionStatus::Graded->value,
			'graded_by_user_id' => $teacherUserId,
			'graded_at'         => $now,
			)
		);
		$this->dispatchGraded( $sub->groupLessonId, $submissionId, $teacherUserId );
	}

	/** Пересчитывает агрегат после оценки одной или нескольких per-task строк. */
	private function recalculateAggregate( int $studentPersonId, int $groupLessonId, int $workId, int $teacherUserId ): void {
		$aggregate = $this->submissions->findAggregate( $studentPersonId, $groupLessonId, $workId );
		if ( ! $aggregate ) {
			return;
		}

		$perTaskRows = $this->submissions->listPerTaskByStudentWorkLesson( $studentPersonId, $groupLessonId, $workId );
		if ( empty( $perTaskRows ) ) {
			return;
		}

		$totalScore   = 0.0;
		$totalMax     = 0.0;
		$hasPending   = false;

		foreach ( $perTaskRows as $row ) {
			$totalMax += $row->maxScore ?? 1.0;
			if ( $row->status === SubmissionStatus::PendingReview ) {
				$hasPending = true;
				continue;
			}
			$earned = $row->score ?? 0.0;
			$totalScore += $earned;
		}

		$newStatus = $hasPending
			? SubmissionStatus::PendingReview->value
			: SubmissionStatus::Graded->value;

		$this->submissions->update(
			$aggregate->id,
			array(
				'score'             => $totalScore,
				'max_score'         => $totalMax,
			'status'            => $newStatus,
			'graded_by_user_id' => $teacherUserId,
			'graded_at'         => $this->clock->now(),
			)
		);
	}

	/** Rejects impossible manual marks without accepting a client-defined maximum. */
	private function assertScore( float $score, float $maximum ): void {
		if ( ! is_finite( $score ) || ! is_finite( $maximum ) || $maximum <= 0 || $score < 0 || $score > $maximum ) {
			throw new \InvalidArgumentException( 'Балл должен быть от 0 до максимума задания.' );
		}
	}

	/** Преподаватель возвращает на доработку. */
	public function returnForRework( int $submissionId, string $feedback, int $teacherUserId, ?string $reviewRevision = null ): void {
		$sub = $this->submissions->find( $submissionId );
		if ( ! $sub ) {
			throw new \InvalidArgumentException( 'Сдача не найдена.' );
		}

		$this->withPracticeReviewLock( $sub, fn() => $this->returnForReworkLocked( $sub, $feedback, $teacherUserId ), $reviewRevision );
	}

	private function returnForReworkLocked( SubmissionDTO $sub, string $feedback, int $teacherUserId ): void {
		$submissionId = $sub->id;

		if ( null === $sub->taskId ) {
			$this->rejectWholeTaskwiseReview( $sub, 'Верните на доработку отдельное задание практики.' );
		}
		$changes = array(
			'status'            => 'returned',
			'feedback'          => $feedback,
			'graded_by_user_id' => $teacherUserId,
			'graded_at'         => $this->clock->now(),
		);
		if ( ! $this->updateTaskwisePracticeReview( $sub, $changes, 'returned' ) ) {
			$this->submissions->update( $submissionId, $changes );
		}

		$row = $this->groupLessons->find( $sub->groupLessonId );
		$this->dispatcher->dispatch(
			LogEvent::SubmissionReturned,
			new LearningEvent(
				event      : LogEvent::SubmissionReturned,
				actorUserId: $teacherUserId,
				groupId    : $row?->groupId,
				entityType : 'submission',
				entityId   : (string) $submissionId,
				isPublic   : true,
			)
		);
	}
}
