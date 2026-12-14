<?php

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Assessment\AttemptDTO;
use Inc\Enums\Assessment\AttemptStatus;
use Inc\Repositories\WPDBRepositories\AssessmentAnswerRepository;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;

/** Online part of the hybrid exam. The calling exam service owns the participation lock. */
class HybridExamOnlineService {

	public function __construct(
		private readonly AssessmentAnswerRepository $answers,
		private readonly AssessmentAttemptRepository $attempts,
		private readonly HybridExamGradeService $grading,
	) {}

	/** Reject incomplete snapshots before reading or writing any answers. */
	private function tasks( array $snapshot ): array {
		$tasks = $snapshot['paper_tasks'] ?? array();
		if ( ! is_array( $tasks ) ) {
			throw new \InvalidArgumentException( 'Снимок варианта отсутствует.' );
		}
		ksort( $tasks, SORT_NUMERIC );
		$count = $snapshot['unit_count'] ?? 0;
		if ( ! is_int( $count ) || $count < 1 || count( $tasks ) !== $count || array_keys( $tasks ) !== range( 1, $count ) ) {
			throw new \InvalidArgumentException( 'Снимок варианта неполный.' );
		}
		$ids = array();
		foreach ( $tasks as $task ) {
			$id = $task['task_id'] ?? null;
			if ( ! is_int( $id ) || $id <= 0 || isset( $ids[ $id ] ) || ! is_bool( $task['online'] ?? null )
				|| ! is_int( $task['max'] ?? null ) || $task['max'] <= 0
				|| ( $task['online'] && ! is_string( $task['answer'] ?? null ) ) ) {
				throw new \InvalidArgumentException( 'Некорректное задание в снимке варианта.' );
			}
			$ids[ $id ] = true;
		}
		if ( array_sum( array_column( $tasks, 'max' ) ) !== ( $snapshot['primary_max'] ?? null ) ) {
			throw new \InvalidArgumentException( 'Сумма баллов не соответствует снимку варианта.' );
		}
		return $tasks;
	}

	/** Only online answers may be written by the examinee. */
	public function save( AttemptDTO $attempt, array $snapshot, int $taskId, string $text, string $now ): void {
		$online = array_filter( $this->tasks( $snapshot ), static fn ( array $task ): bool => $task['online'] );
		if ( ! in_array( $taskId, array_column( $online, 'task_id' ), true ) ) {
			throw new \InvalidArgumentException( 'Ответы на это задание оформляются на бумаге.' );
		}
		if ( ! mb_check_encoding( $text, 'UTF-8' ) || mb_strlen( $text ) > 128 ) {
			throw new \InvalidArgumentException( 'Ответ не соответствует формату задания.' );
		}
		if ( ! $this->answers->saveAnswer( $attempt->id, $taskId, $text, $now ) ) {
			throw new \RuntimeException( 'Не удалось сохранить ответ.' );
		}
	}

	/** Student projection explicitly excludes answers, rubrics and solutions. */
	public function studentTasks( array $snapshot, ?AttemptDTO $attempt = null ): array {
		$saved = array();
		if ( null !== $attempt ) {
			foreach ( $this->answers->listByAttempt( $attempt->id ) as $answer ) {
				$saved[$answer->taskId] = $answer->answerText;
			}
		}
		$rows = array();
		foreach ( $this->tasks( $snapshot ) as $number => $task ) {
			$rows[$number] = array(
				'task_id' => $task['task_id'],
				'number' => $number,
				'condition_html' => $task['condition_html'] ?? '',
				'files' => $task['files'] ?? array(),
				'max' => $task['max'],
				'online' => $task['online'],
				'input' => $task['online'] ? ( $saved[$task['task_id']] ?? '' ) : '',
			);
		}
		return $rows;
	}

	/** Online submission is not paper receipt or final grading. Manual rows remain pending. */
	public function submit( AttemptDTO $attempt, array $snapshot, string $submittedAt ): AttemptDTO {
		$tasks = $this->tasks( $snapshot );
		$byId = array();
		foreach ( $this->answers->listByAttempt( $attempt->id ) as $answer ) {
			$byId[$answer->taskId] = $answer->answerText;
		}
		$entries = array();
		foreach ( $tasks as $number => $task ) {
			if ( ! $task['online'] ) {
				continue;
			}
			$entries[$number] = array( 'answer' => $byId[$task['task_id']] ?? '' );
		}
		$result = $this->grading->evaluate( $tasks, $entries, true );
		if ( $result['errors'] ) {
			throw new \InvalidArgumentException( 'В сохранённых ответах есть недопустимые значения.' );
		}
		foreach ( $result['tasks'] as $row ) {
			$score = $row['score'];
			if ( ! $this->answers->upsert( $attempt->id, $row['task_id'], array(
				'max_score' => $row['max'],
				'score' => $score,
				'is_correct' => null === $score ? null : (int) ( $score === $row['max'] ),
			) ) ) {
				throw new \RuntimeException( 'Не удалось сохранить результат задания.' );
			}
		}
		if ( ! $this->attempts->update( $attempt->id, array(
			'status' => $result['ready'] ? AttemptStatus::Graded->value : AttemptStatus::Submitted->value,
			'submitted_at' => $submittedAt,
			'total_score' => $result['primary'],
			'max_score' => $snapshot['primary_max'],
		) ) ) {
			throw new \RuntimeException( 'Не удалось сохранить сдачу первой части.' );
		}
		return $this->attempts->find( $attempt->id ) ?? throw new \RuntimeException( 'Попытка не найдена.' );
	}
}
