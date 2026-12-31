<?php

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Assessment\AttemptDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Assessment\AttemptStatus;
use Inc\Enums\Exam\ExamLogAction;
use Inc\Enums\Log\ErrorCode;
use Inc\Repositories\WPDBRepositories\AssessmentAnswerRepository;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipationRepository;
use Inc\Shared\CodedException;
use Inc\Shared\Traits\TransactionRunner;

class HybridExamReviewService {

	use TransactionRunner;

	public function __construct(
		private readonly ExamParticipationRepository $participations,
		private readonly ExamEventRepository $events,
		private readonly AssessmentAnswerRepository $answers,
		private readonly AssessmentAttemptRepository $attempts,
		private readonly HybridExamGradeService $grading,
		private readonly ExamTime $time,
		private readonly ExamAccessGuard $guard,
		private readonly ?\Inc\Repositories\WPDBRepositories\ExamRegistrationRepository $registrations = null,
		private readonly ?\Inc\Repositories\WPDBRepositories\ExamSessionRepository $sessions = null,
	) {}

	public function snapshot( AttemptDTO $attempt ): ?array {
		if ( null === $attempt->examParticipationId ) {
			return null;
		}
		$participation = $this->participations->find( $attempt->examParticipationId );
		$snapshot = null !== $participation ? $this->events->find( $participation->eventId )?->snapshotFor( $attempt->assessmentId ) : null;
		return AssessmentKind::fromSnapshot( $snapshot )?->isHybridExam() ? $snapshot : null;
	}

	/** Номер выданного варианта остаётся привязан к сеансу попытки. */
	public function variantLabel( AttemptDTO $attempt, array $snapshot ): string {
		$registration = null !== $attempt->examRegistrationId ? $this->registrations?->find( $attempt->examRegistrationId ) : null;
		$session = null !== $registration ? $this->sessions?->find( $registration->sessionId ) : null;
		$index = null !== $session ? array_search( $attempt->assessmentId, $session->assessmentIds(), true ) : false;
		return false !== $index ? 'Вариант ' . ( $index + 1 ) : '';
	}

	public function grade( AttemptDTO $attempt, int $taskId, array $entry, string $feedback, int $actor, int $version, bool $teacherView = false ): AttemptDTO {
		$updated = $this->inTransactionWithRetry( function () use ( $attempt, $taskId, $entry, $feedback, $actor, $version, $teacherView ): AttemptDTO {
			$participation = $this->participations->findForUpdate( (int) $attempt->examParticipationId );
			$current = $this->attempts->find( $attempt->id );
			if ( null === $participation || null === $current || $current->examParticipationId !== $participation->id || $participation->currentAttemptId !== $current->id
				|| $current->isApproved() || ! in_array( $current->status, array( AttemptStatus::Submitted, AttemptStatus::Graded ), true ) ) {
				throw new CodedException( ErrorCode::ExamState, 'Работа недоступна для оценки.' );
			}
			$event = $this->events->find( $participation->eventId );
			if ( null === $event || ! $this->guard->canConductAttempt( $actor, $current, $participation, $event, true, $teacherView ) ) {
				throw new CodedException( ErrorCode::ExamAccess, 'Работа недоступна для оценки.' );
			}
			$snapshot = $this->snapshot( $current );
			$row = $this->manualGrade( $current, $snapshot ?? array(), $taskId, $entry );
			if ( ! $this->attempts->bumpResultVersion( $current->id, $version ) ) {
				throw new CodedException( ErrorCode::ExamStale, 'Работу уже изменил другой проверяющий. Обновите страницу.' );
			}
			if ( ! $this->answers->upsert( $current->id, $taskId, array(
				...$row,
				'grader_note' => $feedback,
				'graded_by_user_id' => $actor,
				'graded_at' => $this->time->nowLocal(),
			) ) ) {
				throw new \RuntimeException( 'Не удалось сохранить оценку.' );
			}
			return $this->finalize( $current, $snapshot );
		} );
		ExamLogAction::AttemptGraded->record( array( 'attempt_id' => $attempt->id, 'actor' => $actor, 'context' => array( 'task_id' => $taskId ) ) );
		return $updated;
	}

	/** Валидирует ручную оценку по снимку. Используется при оценке и исправлении. */
	public function manualGrade( AttemptDTO $attempt, array $snapshot, int $taskId, array $entry ): array {
		$tasks = $snapshot['paper_tasks'] ?? array();
		$number = array_search( $taskId, array_map( static fn ( array $task ): int => (int) $task['task_id'], $tasks ), true );
		if ( false === $number || $tasks[ $number ]['online'] || null === $this->answers->findByAttemptAndTask( $attempt->id, $taskId ) ) {
			throw new CodedException( ErrorCode::ExamInput, 'Задание не подлежит ручной проверке.' );
		}
		$result = $this->grading->evaluate( $tasks, array( $number => $entry ), false );
		$row = $result['tasks'][ $number ];
		if ( isset( $result['errors'][ $number ] ) || null === $row['score'] ) {
			throw new CodedException( ErrorCode::ExamInput, $result['errors'][ $number ] ?? 'Заполните все критерии или отметьте пропуск.' );
		}
		return array(
			'score' => $row['score'],
			'max_score' => $row['max'],
			'is_correct' => (int) ( $row['score'] === $row['max'] ),
			'criteria_scores' => null === $row['criteria_scores'] ? null : wp_json_encode( $row['criteria_scores'] ),
			'not_started' => (int) ( 'not_started' === $row['state'] ),
		);
	}

	/** Полный итог существует только при точном совпадении состава и завершённой проверке. */
	public function gradedTotal( AttemptDTO $attempt, array $snapshot ): ?float {
		$tasks = $snapshot['paper_tasks'] ?? array();
		$rows = array();
		foreach ( $this->answers->listByAttempt( $attempt->id ) as $answer ) {
			$rows[ $answer->taskId ] = $answer;
		}
		if ( ! $tasks || count( $rows ) !== count( $tasks ) || count( $tasks ) !== ( $snapshot['unit_count'] ?? null )
			|| array_sum( array_column( $tasks, 'max' ) ) !== ( $snapshot['primary_max'] ?? null ) ) {
			return null;
		}
		$total = 0.0;
		foreach ( $tasks as $task ) {
			$answer = $rows[ $task['task_id'] ] ?? null;
			if ( null === $answer?->score || null === $answer->isCorrect || $answer->score < 0 || $answer->score > $task['max']
				|| $answer->maxScore !== (float) $task['max'] || floor( $answer->score ) !== $answer->score
				|| ( $answer->notStarted && 0.0 !== $answer->score ) ) {
				return null;
			}
			if ( ! $task['online'] ) {
				if ( null === $answer->gradedByUserId ) {
					return null;
				}
				// Проверяем сохранённую схему, в том числе неполный набор независимых критериев.
				$entries = $this->grading->evaluate( array( 1 => $task ), array( 1 => array(
					'state' => $answer->notStarted ? 'not_started' : 'graded',
					'level' => (int) $answer->score,
					'scores' => array_map( static fn ( $value ) => is_numeric( $value ) && (float) (int) $value === (float) $value ? (int) $value : $value, $answer->criteriaScores ?? array() ),
				) ), false );
				if ( ! $entries['ready'] || (float) $entries['primary'] !== $answer->score ) {
					return null;
				}
			}
			$total += $answer->score;
		}
		return $total;
	}

	/** Вычисляем только из выданного состава, без текущего каталога. */
	public function finalize( AttemptDTO $attempt, array $snapshot ): AttemptDTO {
		$total = $this->gradedTotal( $attempt, $snapshot );
		if ( ! $this->attempts->update( $attempt->id, array(
			'status' => null !== $total ? AttemptStatus::Graded->value : AttemptStatus::Submitted->value,
			'total_score' => $total,
			'max_score' => $snapshot['primary_max'],
		) ) ) {
			throw new \RuntimeException( 'Не удалось пересчитать результат.' );
		}
		return $this->attempts->find( $attempt->id ) ?? throw new \RuntimeException( 'Попытка не найдена.' );
	}

	public function taskRows( AttemptDTO $attempt, array $snapshot ): array {
		$answers = array();
		foreach ( $this->answers->listByAttempt( $attempt->id ) as $answer ) {
			$answers[ $answer->taskId ] = $answer;
		}
		$tasks = $snapshot['paper_tasks'] ?? array();
		ksort( $tasks, SORT_NUMERIC );
		$rows = array();
		foreach ( $tasks as $number => $task ) {
			$id = (int) $task['task_id'];
			$answer = $answers[ $id ] ?? null;
			$manual = ! $task['online'];
			$score = $answer?->score;
			$omitted = $manual ? $answer?->notStarted : ( 0.0 === $score && '' === trim( $answer?->answerText ?? '' ) );
			$verdict = null === $score ? 'pending' : ( $omitted ? 'unanswered' : ( $score >= $task['max'] ? 'correct' : ( $score > 0 ? 'partial' : 'incorrect' ) ) );
			$criteria = array();
			foreach ( $task['criteria'] ?? array() as $index => $criterion ) {
				$criteria[] = array( 'label' => $criterion['label'], 'max_points' => $criterion['max'], 'awarded' => $answer?->criteriaScores[ $index ] ?? null );
			}
			$rows[] = array(
				'n' => $number, 'number' => (string) $number, 'task_id' => $id,
				'unit_key' => 'n:' . $number, 'anchor' => 'u-' . md5( 'n:' . $number . ':' . $id ),
				'condition' => $task['condition_html'] ?? '', 'task_files' => $task['files'] ?? array(),
				'answer' => $manual ? '' : ( $answer?->answerText ?? '' ), 'files' => array(),
				'correct' => $task['answer'] ?? null, 'solution' => ! empty( $task['review_solution']['html'] ) || ! empty( $task['review_solution']['code'] ) ? $task['review_solution'] : null,
				'verdict' => $verdict, 'score' => $score, 'max_score' => $task['max'],
				'manual' => $manual, 'hybrid' => true, 'paper_answer' => $manual, 'not_started' => (bool) $omitted,
				'manually_graded' => null !== $answer?->gradedByUserId,
				'feedback' => $answer?->graderNote, 'criteria' => $criteria,
				'levels' => $task['levels'] ?? array(),
			);
		}
		return $rows;
	}
}
