<?php
/**
 * Единое вычисление состояния работы для доски, проверки и результатов.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Assessment\AttemptDTO;
use Inc\Enums\Assessment\AttemptStatus;
use Inc\Enums\Exam\ExamAudience;
use Inc\Enums\Exam\ExamResultStatus;
use Inc\Repositories\WPDBRepositories\AssessmentAnswerRepository;

/** Единое вычисление состояния работы для доски, проверки и результатов. */
class ExamResultStatusService {

	/** Получает проверку незавершённых ответов без загрузки полного разбора. */
	public function __construct(
		private readonly AssessmentAnswerRepository $answers,
		private readonly ?HybridExamReviewService $hybridReview = null,
		private readonly ?\Inc\Repositories\WPDBRepositories\ExamScanRepository $scans = null,
	) {}

	public function requiresApproval( AttemptDTO $attempt ): bool {
		return ! empty( $this->hybridReview?->snapshot( $attempt )['requires_approval'] );
	}

	public function readinessReason( AttemptDTO $attempt ): ?string {
		$snapshot = $this->hybridReview?->snapshot( $attempt );
		if ( null === $snapshot ) {
			return $this->isAwaitingReview( $attempt ) ? 'Проверка работы не завершена.' : null;
		}
		if ( $this->isAwaitingReview( $attempt ) || AttemptStatus::Graded !== $attempt->status
			|| $this->hybridReview->gradedTotal( $attempt, $snapshot ) !== $attempt->totalScore ) {
			return 'Проверка работы не завершена.';
		}
		if ( ! empty( $snapshot['requires_pdf'] ) && ! $this->scans?->exists( $attempt->id ) ) {
			return 'Требуется скан экзаменационной работы (PDF).';
		}
		return null;
	}

	public function isAwaitingReview( AttemptDTO $attempt ): bool {
		return null === $attempt->totalScore || $this->answers->hasPendingAnswers( $attempt->id );
	}

	/**
	 * Состояние результата строки.
	 *
	 * Гостю утверждение не требуется: готовая работа для него равнозначна утверждённой («Результат сформирован», после отметки передачи ссылки — «Результат отправлен»).
	 */
	public function status( ?AttemptDTO $attempt, ExamAudience $audience ): ExamResultStatus {
		if ( null === $attempt || AttemptStatus::InProgress === $attempt->status ) {
			return ExamResultStatus::None;
		}
		if ( null !== $this->readinessReason( $attempt ) ) {
			return ExamResultStatus::PendingReview;
		}
		if ( $attempt->isApproved() || ( ExamAudience::Guest === $audience && ! $this->requiresApproval( $attempt ) ) ) {
			return ExamResultStatus::Approved;
		}

		return ExamResultStatus::Ready;
	}
}
