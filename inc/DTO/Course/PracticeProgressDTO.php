<?php

declare( strict_types=1 );

namespace Inc\DTO\Course;

use Inc\Enums\Course\SubmissionStatus;

/** Итог практики по всем назначенным заданиям, а не только по отправленным ответам. */
readonly class PracticeProgressDTO {

	private function __construct(
		public array $verdicts,
		public int $total,
		public int $completed,
		public int $pending,
		public int $remaining,
		public float $score,
		public float $maxScore,
		public SubmissionStatus $status,
	) {}

	/**
	 * @param array<int, array>         $snapshot Последние сохранённые вердикты.
	 * @param array<int, SubmissionDTO> $taskRows Строки ответов, индексированные по task_id.
	 */
	public static function fromWork( WorkDTO $work, array $snapshot, array $taskRows = array() ): self {
		$verdicts  = array();
		$completed = 0;
		$pending   = 0;
		$score     = 0.0;
		$maxScore  = 0.0;

		foreach ( array_unique( array_map( 'intval', $work->itemIds ) ) as $taskId ) {
			$row      = $taskRows[ $taskId ] ?? null;
			$verdict  = $snapshot[ $taskId ] ?? array();
			$maximum  = $row?->maxScore ?? $verdict['maxScore'] ?? $work->pointsForTask( $taskId );
			$earned   = (float) ( $row?->score ?? $verdict['score'] ?? 0.0 );
			$kind     = $verdict['verdict'] ?? 'unanswered';
			$accepted = (bool) ( $verdict['accepted'] ?? false );

			if ( null !== $row ) {
				$accepted = SubmissionStatus::Graded === $row->status && null !== $row->gradedByUserId;
				$kind     = match ( $row->status ) {
					SubmissionStatus::Returned => 'returned',
					SubmissionStatus::PendingReview, SubmissionStatus::Submitted => 'pending',
					SubmissionStatus::Assigned => 'unanswered',
					SubmissionStatus::Graded => 'correct' === $kind || ( $maximum > 0 && $earned >= $maximum ) ? 'correct' : 'incorrect',
				};
			}

			if ( in_array( $kind, array( 'pending', 'returned', 'unanswered' ), true ) ) {
				$accepted = false;
				$earned   = 0.0;
			}
			if ( 'correct' === $kind || $accepted ) {
				++$completed;
			} elseif ( 'pending' === $kind ) {
				++$pending;
			}
			$score              += $earned;
			$maxScore           += $maximum;
			// The chosen answer may live in a previous occurrence of this work.
			if ( null !== $row && $row->id > 0 ) {
				$verdict['submission_id'] = $row->id;
			}
			$verdicts[ $taskId ] = array_replace(
				$verdict,
				array(
					'verdict'  => $kind,
					'accepted' => $accepted,
					'score'    => $earned,
					'maxScore' => (float) $maximum,
				)
			);
		}

		$total  = count( $verdicts );
		$status = match ( true ) {
			$total > 0 && $completed === $total => SubmissionStatus::Graded,
			$pending > 0 => SubmissionStatus::PendingReview,
			default => SubmissionStatus::Assigned,
		};

		return new self( $verdicts, $total, $completed, $pending, $total - $completed - $pending, $score, $maxScore, $status );
	}
}
