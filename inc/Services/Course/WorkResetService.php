<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\SubmissionDTO;
use Inc\Enums\Course\WorkType;
use Inc\Repositories\WPDBRepositories\StudentProgressLock;
use Inc\Enums\Profile\LearnerScreen;
use Inc\Repositories\WPDBRepositories\AssessmentAnswerRepository;
use Inc\Enums\Course\AttemptSource;
use Inc\Enums\Course\WorkSourceType;
use Inc\Enums\Profile\NotificationType;
use Inc\Enums\Wp\PageRoutes;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Course\WorkManager;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;
use Inc\Repositories\WPDBRepositories\WorkTaskCheckRepository;
use Inc\Services\Profile\NotificationService;
use Inc\Shared\PluginLogger;

/**
 * Class WorkResetService
 *
 * Сброс попыток ученика преподавателем (задача 11): по `source_type` из
 * GradebookEntryDTO удаляет все сдачи/попытки ученика по конкретной работе/экзамену
 * (с результатами), чтобы ученик мог пройти заново.
 *  - `attempt`    — все попытки экзамена ученика по assessment_id + их ответы.
 *  - `submission` — все сдачи ученика по работе занятия (агрегат + per-task строки).
 *
 * Проверка доступа (canWriteJournal) — в колбэке; сервис только резолвит группу и удаляет.
 *
 * @package Inc\Services\Course
 */
class WorkResetService {

	public function __construct(
		private readonly SubmissionRepository        $submissions,
		private readonly AssessmentAttemptRepository $attempts,
		private readonly AssessmentAnswerRepository  $answers,
		private readonly GroupLessonRepository       $groupLessons,
		private readonly TaskAttemptRepository       $taskAttempts,
		private readonly WorkTaskCheckRepository     $workTaskChecks,
		private readonly NotificationService         $notifications,
		private readonly AssessmentManager           $assessments,
		private readonly WorkManager                 $works,
		private readonly ?WorkProgressService        $workProgress = null,
		private readonly StudentProgressLock $studentLock = new StudentProgressLock(),
	) {}

	/**
	 * Группа работы/экзамена по источнику — для проверки доступа перед сбросом.
	 * null, если источник не найден / тип неизвестен.
	 */
	public function groupIdFor( string $sourceType, int $sourceId ): ?int {
		return match ( WorkSourceType::fromValueOrNull( $sourceType ) ) {
			WorkSourceType::Attempt    => $this->attempts->find( $sourceId )?->groupId,
			WorkSourceType::Submission => $this->groupIdOfSubmission( $sourceId ),
			default      => null,
		};
	}

	/**
	 * Удаляет все попытки/сдачи ученика по этой работе/экзамену. Возвращает число
	 * удалённых строк (>= 0); -1 — источник не найден / тип неизвестен.
	 */
	public function reset( string $sourceType, int $sourceId ): int {
		return match ( WorkSourceType::fromValueOrNull( $sourceType ) ) {
			WorkSourceType::Attempt    => $this->resetAttempt( $sourceId ),
			WorkSourceType::Submission => $this->resetSubmission( $sourceId ),
			default      => -1,
		};
	}

	private function resetAttempt( int $attemptId ): int {
		$attempt = $this->attempts->find( $attemptId );
		if ( null === $attempt ) {
			return -1;
		}

		// Экзаменные попытки не удалять — их управление отдельное (этап 6)
		if ( $attempt->isExam() ) {
			return 0;
		}

		$deleted = 0;
		foreach ( $this->attempts->listByStudentAndAssessment( $attempt->studentPersonId, $attempt->assessmentId ) as $a ) {
			// Дополнительная страховка: listByStudentAndAssessment в 6.7 фильтрует экзамены
			if ( $a->isExam() ) {
				continue;
			}
			$this->answers->deleteByAttempt( $a->id );
			if ( $this->attempts->delete( $a->id ) ) {
				++$deleted;
			}
		}

		PluginLogger::warning(
			'WorkReset',
			'Сброс попыток экзамена преподавателем',
			array(
				'assessment_id'     => $attempt->assessmentId,
				'student_person_id' => $attempt->studentPersonId,
				'attempts_deleted'  => $deleted,
			)
		);

		$this->notifyReset( $attempt->studentPersonId, $attempt->groupId, $this->assessments->get( $attempt->assessmentId )?->title ?? '' );

		return $deleted;
	}

	/**
	 * Уведомление ученику: попытки/сдачи сброшены, можно проходить заново.
	 *
	 * @param int    $studentPersonId
	 * @param ?int   $groupId
	 * @param string $topic Название работы/экзамена (пусто — не резолвилось)
	 */
	private function notifyReset( int $studentPersonId, ?int $groupId, string $topic ): void {
		$userId = $this->notifications->studentUserId( $studentPersonId );
		if ( null === $userId ) {
			return;
		}

		$this->notifications->push(
			array( $userId ),
			NotificationType::AttemptReset,
			'reset:' . $studentPersonId . ':' . $topic . ':' . current_time( 'mysql' ),
			array( 'topic' => $topic ),
			(string) add_query_arg( array( 'screen' => LearnerScreen::Grades->key() ), PageRoutes::UserProfile->url() ),
			$groupId
		);
	}

	private function resetSubmission( int $submissionId ): int {
		$sub = $this->submissions->find( $submissionId );
		if ( null === $sub ) {
			return -1;
		}

		if ( WorkType::Practice !== $sub->workType ) {
			return $this->resetSubmissionLocked( $sub );
		}
		return $this->studentLock->run( $sub->studentPersonId, function () use ( $sub ): int {
			if ( $this->submissions->find( $sub->id ) != $sub ) {
				return -1;
			}
			$this->workProgress?->invalidate( $sub->studentPersonId, $sub->workId );
			try {
				return $this->resetSubmissionLocked( $sub );
			} finally {
				$this->workProgress?->invalidate( $sub->studentPersonId, $sub->workId );
			}
		} );
	}

	private function resetSubmissionLocked( SubmissionDTO $sub ): int {
		$row = $this->workProgress ? $this->groupLessons->find( $sub->groupLessonId ) : null;
		$ids = ( $row ? $this->workProgress->lessonIds( $row, $sub->studentPersonId, $sub->workId ) : null ) ?? array( $sub->groupLessonId );
		$strict = WorkType::Practice === $sub->workType;
		$delete = function () use ( $sub, $ids, $strict ): int {
			$deleted = 0;
			foreach ( array_unique( array_merge( $ids, array( $sub->groupLessonId ) ) ) as $id ) {
				$deleted += $this->submissions->deleteAllByStudentWorkLesson( $sub->studentPersonId, $id, $sub->workId, $strict );
				$this->taskAttempts->deleteByStudentStep( $sub->studentPersonId, $id, AttemptSource::workStepKey( $sub->workId ), $strict );
				$this->workTaskChecks->deleteByStudentWork( $sub->studentPersonId, $id, $sub->workId, $strict );
			}
			return $deleted;
		};
		$deleted = $strict ? $this->submissions->withPracticeTransaction( $delete ) : $delete();
		$this->workProgress?->invalidate( $sub->studentPersonId, $sub->workId );

		PluginLogger::warning(
			'WorkReset',
			'Сброс сдач работы преподавателем',
			array(
				'work_id'           => $sub->workId,
				'group_lesson_id'   => $sub->groupLessonId,
				'student_person_id' => $sub->studentPersonId,
				'rows_deleted'      => $deleted,
			)
		);

		$groupId = $this->groupLessons->find( $sub->groupLessonId )?->groupId;
		$this->notifyReset( $sub->studentPersonId, $groupId, $this->works->get( $sub->workId )?->title ?? '' );

		return $deleted;
	}

	private function groupIdOfSubmission( int $submissionId ): ?int {
		$sub = $this->submissions->find( $submissionId );
		if ( null === $sub ) {
			return null;
		}
		return $this->groupLessons->find( $sub->groupLessonId )?->groupId;
	}
}
