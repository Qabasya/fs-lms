<?php

declare( strict_types=1 );

namespace Inc\DTO\Course;

use Inc\Enums\Course\SubmissionStatus;
use Inc\Enums\Course\WorkType;

readonly class SubmissionDTO {

	public function __construct(
		public int               $id,
		public int               $studentPersonId,
		public int               $groupLessonId,
		public int               $workId,
		public WorkType          $workType,
		public ?int              $taskId,
		public ?string           $answerText,
		public ?int              $attachmentId,
		public ?string           $dueAt,
		public SubmissionStatus  $status,
		public ?float            $score,
		public ?float            $maxScore,
		public ?string           $feedback,
		public ?int              $gradedByUserId,
		public ?string           $submittedAt,
		public ?string           $gradedAt,
		public string            $createdAt,
		public string            $updatedAt,
		/** Сколько раз работа сдана — только у агрегатной строки (task_id = null). */
		public int               $attemptCount = 0,
		/** Секунд от открытия работы до последней сдачи — только у агрегатной строки. */
		public ?int              $durationSec = null,
	) {}

	/**
	 * Работа засчитана преподавателем вручную («Засчитать»): агрегатная сдача, закрытая отметкой
	 * преподавателя без единой попытки ученика.
	 */
	public function isCredited(): bool {
		return null === $this->taskId && 0 === $this->attemptCount && null !== $this->gradedByUserId;
	}

	/** Opaque revision of the exact answer and grade shown to the teacher. */
	public function reviewRevision(): string {
		return hash( 'sha256', serialize( $this ) );
	}

	/** New practice snapshots explicitly carry the acceptance flag on every task. */
	public function taskwisePracticeVerdicts(): ?array {
		if ( WorkType::Practice !== $this->workType || null !== $this->taskId ) {
			return null;
		}
		$verdicts = json_decode( (string) $this->answerText, true );
		if ( ! is_array( $verdicts ) || array() === $verdicts ) {
			return null;
		}
		foreach ( $verdicts as $verdict ) {
			if ( ! is_array( $verdict ) || ! array_key_exists( 'accepted', $verdict ) ) {
				return null; // Legacy batch snapshot; preserve its original semantics.
			}
		}
		return $verdicts;
	}

	/** All student actions are done but at least one task still needs a teacher. */
	public function practiceAwaitingReview(): bool {
		$verdicts = $this->taskwisePracticeVerdicts();
		if ( SubmissionStatus::PendingReview !== $this->status || null === $verdicts ) {
			return false;
		}
		foreach ( $verdicts as $verdict ) {
			if ( ! ( $verdict['accepted'] ?? false ) && ! in_array( $verdict['verdict'] ?? '', array( 'correct', 'pending' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/** A started taskwise practice is not a submitted work until all student actions are done. */
	public function allAnswersSubmitted(): bool {
		if ( null === $this->taskwisePracticeVerdicts() ) {
			return true; // Keep existing batch semantics.
		}
		return SubmissionStatus::Graded === $this->status || $this->practiceAwaitingReview();
	}

	public function isLate(): bool {
		if ( null === $this->submittedAt || null === $this->dueAt ) {
			return false;
		}
		return $this->submittedAt > $this->dueAt;
	}

	public static function fromArray( array $row ): self {
		return new self(
			id              : (int) $row['id'],
			studentPersonId : (int) $row['student_person_id'],
			groupLessonId   : (int) $row['group_lesson_id'],
			workId          : (int) $row['work_id'],
			workType        : WorkType::fromValueOrDefault( (string) ( $row['work_type'] ?? '' ) ),
			taskId          : isset( $row['task_id'] ) ? (int) $row['task_id'] : null,
			answerText      : $row['answer_text'] ?? null,
			attachmentId    : isset( $row['attachment_id'] ) ? (int) $row['attachment_id'] : null,
			dueAt           : $row['due_at'] ?? null,
			status          : SubmissionStatus::from( (string) ( $row['status'] ?? 'assigned' ) ),
			score           : isset( $row['score'] ) ? (float) $row['score'] : null,
			maxScore        : isset( $row['max_score'] ) ? (float) $row['max_score'] : null,
			feedback        : $row['feedback'] ?? null,
			gradedByUserId  : isset( $row['graded_by_user_id'] ) ? (int) $row['graded_by_user_id'] : null,
			submittedAt     : $row['submitted_at'] ?? null,
			gradedAt        : $row['graded_at'] ?? null,
			createdAt       : (string) ( $row['created_at'] ?? '' ),
			updatedAt       : (string) ( $row['updated_at'] ?? '' ),
			attemptCount    : (int) ( $row['attempt_count'] ?? 0 ),
			durationSec     : isset( $row['duration_sec'] ) ? (int) $row['duration_sec'] : null,
		);
	}
}
