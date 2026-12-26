<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\SubmissionDTO;
use Inc\Enums\Course\AttemptSource;
use Inc\Enums\Course\LessonStatus;
use Inc\Enums\Course\LessonVisibility;
use Inc\Enums\Course\SubmissionStatus;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;

/** Одна работа в программе группы может продолжаться в разных уроках. */
class WorkProgressService {

	private array $assignments = array();
	private array $facts = array();

	public function __construct(
		private readonly GroupLessonRepository $lessons,
		private readonly EffectiveWorksResolver $works,
		private readonly LessonVisibilityService $visibility,
		private readonly SubmissionRepository $submissions,
		private readonly TaskAttemptRepository $attempts,
	) {}

	/** @return list<int> Ключ записи и ключи прежних сдач этой работы. */
	public function lessonIds( GroupLessonDTO $row, int $personId, int $workId ): array {
		$assignments = $this->assignments[ $row->groupId ] ??= $this->groupAssignments( $row->groupId );
		$occurrences = array( $row->id => $row );
		foreach ( $assignments[ $workId ] ?? array() as $candidate ) {
			if ( $candidate->kind->isIndividual() && $candidate->studentPersonId !== $personId ) {
				continue;
			}
			$occurrences[ $candidate->id ] ??= $candidate;
		}
		usort( $occurrences, static fn( GroupLessonDTO $a, GroupLessonDTO $b ): int =>
			array( $a->openedAt ?? $a->scheduledAt ?? '', $a->position, $a->id )
			<=> array( $b->openedAt ?? $b->scheduledAt ?? '', $b->position, $b->id )
		);
		return array_values( array_unique( array_map( static fn( GroupLessonDTO $part ): int => $part->progressId(), $occurrences ) ) );
	}

	/** @return array<int, list<GroupLessonDTO>> */
	private function groupAssignments( int $groupId ): array {
		$assignments = array();
		foreach ( $this->lessons->listByGroup( $groupId ) as $candidate ) {
			if ( LessonStatus::fromValueOrDefault( $candidate->status )->freesSlot()
				|| LessonVisibility::Hidden->value === $this->visibility->effectiveVisibility( $candidate )
			) {
				continue;
			}
			foreach ( $this->works->ids( $candidate ) as $workId ) {
				$assignments[ $workId ][] = $candidate;
			}
		}
		return $assignments;
	}

	/**
	 * Прежние независимые сдачи остаются в истории. Для плеера выбираем один результат
	 * на задачу: ручную оценку, зачтённый ответ, затем наиболее свежий ответ.
	 *
	 * @param list<int> $lessonIds
	 * @return array{tasks:array<int,SubmissionDTO>, verdicts:array, attempts:int, submitted_at:?string, latest:?SubmissionDTO}
	 */
	public function facts( array $lessonIds, int $personId, int $workId ): array {
		$key = implode( ',', $lessonIds );
		if ( isset( $this->facts[ $personId ][ $workId ][ $key ] ) ) {
			return $this->facts[ $personId ][ $workId ][ $key ];
		}
		$aggregates = array();
		$tasks = array();
		$verdicts = array();
		$priorities = array();
		$taskRowsById = array();
		$attempts = 0;
		$submittedAt = null;
		$latest = null;
		foreach ( $this->submissions->listByGroupLessons( $lessonIds, $personId, workId: $workId ) as $rows ) {
			foreach ( $rows as $submission ) {
				if ( $workId !== $submission->workId ) {
					continue;
				}
				if ( null === $submission->taskId ) {
					$aggregates[ $submission->groupLessonId ] ??= $submission;
					$attempts = max( $attempts, $submission->attemptCount );
					if ( null === $latest || array( $submission->submittedAt ?? $submission->createdAt, $submission->id ) > array( $latest->submittedAt ?? $latest->createdAt, $latest->id ) ) {
						$latest = $submission;
					}
					if ( null !== $submission->submittedAt && ( null === $submittedAt || $submission->submittedAt > $submittedAt ) ) {
						$submittedAt = $submission->submittedAt;
					}
					continue;
				}
				$taskId = $submission->taskId;
				$taskRowsById[ $submission->id ] = $submission;
				$priority = array(
					null !== $submission->gradedByUserId && SubmissionStatus::Graded === $submission->status,
					SubmissionStatus::Graded === $submission->status && ( $submission->maxScore ?? 0 ) > 0 && $submission->score >= $submission->maxScore,
					$submission->submittedAt ?? $submission->createdAt,
					$submission->id,
				);
				if ( ! isset( $priorities[ $taskId ] ) || $priority > $priorities[ $taskId ] ) {
					$tasks[ $taskId ] = $submission;
					$priorities[ $taskId ] = $priority;
				}
			}
		}

		foreach ( array_reverse( $lessonIds ) as $id ) {
			$attempts = max( $attempts, $this->attempts->maxAttemptNumberByStep( $personId, $id, AttemptSource::workStepKey( $workId ) ) );
			$decoded = json_decode( (string) ( $aggregates[ $id ]->answerText ?? '' ), true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}
			foreach ( $decoded as $taskId => $verdict ) {
				if ( isset( $tasks[ $taskId ] )
					? $tasks[ $taskId ]->groupLessonId === $id
					: 'correct' !== ( $verdicts[ $taskId ]['verdict'] ?? '' ) || 'correct' === ( $verdict['verdict'] ?? '' )
				) {
					$verdicts[ $taskId ] = $verdict;
				}
			}
		}
		foreach ( $tasks as $taskId => $task ) {
			$verdicts[ $taskId ] ??= array(
				'verdict' => SubmissionStatus::Graded !== $task->status ? 'pending' : ( $priorities[ $taskId ][1] ? 'correct' : 'incorrect' ),
				'score' => $task->score ?? 0.0,
				'maxScore' => $task->maxScore ?? 0.0,
			);
		}

		// Once practice is taskwise, the canonical snapshot names the current
		// answer. An older accepted row must not revive after return/revocation.
		$canonical = $aggregates[ $lessonIds[0] ?? 0 ] ?? null;
		$practice = $canonical?->taskwisePracticeVerdicts();
		if ( null !== $practice ) {
			$latest = $canonical;
			foreach ( $practice as $taskId => $verdict ) {
				$verdicts[ $taskId ] = $verdict;
				$selected = $taskRowsById[ (int) ( $verdict['submission_id'] ?? 0 ) ] ?? null;
				if ( $selected && $selected->taskId === (int) $taskId ) {
					$tasks[ $taskId ] = $selected;
				}
			}
		}

		return $this->facts[ $personId ][ $workId ][ $key ] = array(
			'tasks' => $tasks,
			'verdicts' => $verdicts,
			'attempts' => $attempts,
			'submitted_at' => $submittedAt,
			'latest' => $latest,
		);
	}

	public function invalidate( int $personId, int $workId ): void {
		unset( $this->facts[ $personId ][ $workId ] );
	}
}
