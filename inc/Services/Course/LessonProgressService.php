<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Contracts\ClockInterface;
use Inc\DTO\Course\StepDTO;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\Enums\Assessment\AttemptStatus;
use Inc\Enums\Course\ProgressStatus;
use Inc\Enums\Course\StepType;
use Inc\Enums\Course\SubmissionStatus;
use Inc\Enums\Course\WorkType;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\LessonProgressRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;

/**
 * Class LessonProgressService
 *
 * Прогресс прохождения шагов урока (★). Инлайн-шаги (text/video/task) ученик
 * отмечает явно (плеер → markViewed/markCompleted) — статус хранится в `fs_lms_lesson_progress`.
 * Завершение оцениваемых шагов (work/assessment) **не дублируется**: резолвится на чтение из
 * fact-таблиц (`submissions`/`attempts`). `isLessonCompleted` — все шаги урока пройдены.
 *
 * @package Inc\Services\Course
 */
class LessonProgressService {

	public function __construct(
		private readonly LessonProgressRepository $progress,
		private readonly GroupLessonRepository $groupLessons,
		private readonly LessonManager $lessons,
		private readonly SubmissionRepository $submissions,
		private readonly AssessmentAttemptRepository $attempts,
		private readonly ClockInterface $clock,
		private readonly ?WorkProgressService $workProgress = null,
	) {}

	/**
	 * Время последней активности ученика по каждой группе (D17.1) — для
	 * recency-сортировки «Мои курсы». Делегирует в репозиторий прогресса.
	 *
	 * @return array<int, string> group_id => 'Y-m-d H:i:s'
	 */
	public function latestActivityByStudent( int $studentPersonId ): array {
		return $this->progress->latestActivityByStudent( $studentPersonId );
	}

	/**
	 * Отметить шаг просмотренным (инлайн-контент в плеере).
	 */
	public function markViewed( int $studentPersonId, int $groupLessonId, string $stepKey ): void {
		$this->mark( $studentPersonId, $groupLessonId, $stepKey, ProgressStatus::Viewed, null );
	}

	/**
	 * Отметить шаг пройденным (инлайн / task-самопроверка). Для work/assessment «сделано»
	 * берётся из fact-таблиц и здесь не записывается как источник истины.
	 */
	public function markCompleted( int $studentPersonId, int $groupLessonId, string $stepKey ): void {
		$this->mark( $studentPersonId, $groupLessonId, $stepKey, ProgressStatus::Completed, $this->clock->now() );
	}

	/**
	 * Отметить шаг проваленным — все попытки задания исчерпаны без верного ответа (Этап 6).
	 */
	public function markFailed( int $studentPersonId, int $groupLessonId, string $stepKey ): void {
		$this->mark( $studentPersonId, $groupLessonId, $stepKey, ProgressStatus::Failed, null );
	}

	private function mark( int $studentPersonId, int $groupLessonId, string $stepKey, ProgressStatus $status, ?string $completedAt ): void {
		$row = $this->groupLessons->find( $groupLessonId );
		if ( null === $row ) {
			return;
		}

		if ( ! $row->lessonId ) {
			return;
		}
		// Продолжение темы наследует прогресс исходной строки (GroupLessonDTO::progressId()).
		$this->progress->upsert( $studentPersonId, $row->progressId(), $row->lessonId, $stepKey, $status, $completedAt );
	}

	/**
	 * Карта `stepKey => ProgressStatus` для плеера/дашборда. work/assessment резолвятся из
	 * fact-таблиц; инлайн/task — из таблицы прогресса (отсутствующие/гейтинг — `Available`).
	 *
	 * @return array<string, ProgressStatus>
	 */
	public function getStepStatuses( int $studentPersonId, int $groupLessonId ): array {
		$row = $this->groupLessons->find( $groupLessonId );
		if ( null === $row ) {
			return array();
		}

		$lesson = $row->lessonId ? $this->lessons->get( $row->lessonId ) : null;
		if ( null === $lesson ) {
			return array();
		}

		$progressId = $row->progressId();
		$stored     = array();
		foreach ( $this->progress->listForStudent( $studentPersonId, $progressId ) as $p ) {
			$stored[ $p->stepKey ] = $p->status;
		}

		$completedWorkIds = array();
		$awaitingWorkIds = array();
		foreach ( $this->submissions->listByStudentAndGroupLesson( $studentPersonId, $progressId ) as $sub ) {
			if ( WorkType::Practice === $sub->workType && null !== $sub->taskId ) {
				continue;
			}
			if ( in_array( $sub->status, array( SubmissionStatus::Submitted, SubmissionStatus::Graded ), true ) ) {
				$completedWorkIds[] = $sub->workId;
			} elseif ( $sub->practiceAwaitingReview() ) {
				$awaitingWorkIds[] = $sub->workId;
			}
		}
		foreach ( $lesson->workIds() as $workId ) {
			$ids = $this->workLessonIds( $row, $studentPersonId, $workId );
			if ( count( $ids ) > 1 ) {
				$latest = $this->submissions->findAggregate( $studentPersonId, $ids[0], $workId );
				if ( null !== $latest?->taskwisePracticeVerdicts() ) {
					// The canonical current snapshot supersedes older partial/graded batch rows.
					$completedWorkIds = array_values( array_diff( $completedWorkIds, array( $workId ) ) );
					$awaitingWorkIds = array_values( array_diff( $awaitingWorkIds, array( $workId ) ) );
					if ( SubmissionStatus::Graded === $latest->status ) {
						$completedWorkIds[] = $workId;
					} elseif ( $latest->practiceAwaitingReview() ) {
						$awaitingWorkIds[] = $workId;
					}
				} elseif ( $this->workCompleted( $this->submissions->completedWorksForLessons( $studentPersonId, $ids ), $ids, $workId ) ) {
					$completedWorkIds[] = $workId;
				}
			}
		}

		$result = array();
		foreach ( $lesson->steps as $step ) {
			$result[ $step->key ] = $this->resolveStatus( $step, $studentPersonId, $completedWorkIds, $awaitingWorkIds, $stored[ $step->key ] ?? null );
		}

		return $result;
	}

	/**
	 * Урок пройден, когда все его шаги завершены. Урок без шагов завершённым не считается.
	 */
	public function isLessonCompleted( int $studentPersonId, int $groupLessonId ): bool {
		$statuses = $this->getStepStatuses( $studentPersonId, $groupLessonId );
		if ( empty( $statuses ) ) {
			return false;
		}

		foreach ( $statuses as $status ) {
			if ( ! $status->isComplete() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Резолвит статус шага. Для work/assessment «сделано» — ТОЛЬКО из fact-таблиц
	 * (сохранённый Completed для них игнорируется — не дублируем источник истины).
	 */
	private function resolveStatus( StepDTO $step, int $studentPersonId, array $completedWorkIds, array $awaitingWorkIds, ?ProgressStatus $stored ): ProgressStatus {
		if ( StepType::Work === $step->type ) {
			$workId = (int) ( $step->payload['ref'] ?? 0 );
			return match ( true ) {
				in_array( $workId, $completedWorkIds, true ) => ProgressStatus::Completed,
				in_array( $workId, $awaitingWorkIds, true ) => ProgressStatus::AwaitingReview,
				default => $this->nonComplete( $stored ),
			};
		}

		if ( StepType::Assessment === $step->type ) {
			$assessmentId = (int) ( $step->payload['ref'] ?? 0 );
			return $this->hasPassedAttempt( $studentPersonId, $assessmentId ) ? ProgressStatus::Completed : $this->nonComplete( $stored );
		}

		// text / video / task — статус ставит ученик (плеер).
		return $stored ?? ProgressStatus::Available;
	}

	/** Сохранённый статус без «Completed» (для оцениваемых — completed только из fact-таблиц). */
	private function nonComplete( ?ProgressStatus $stored ): ProgressStatus {
		return ( null === $stored || $stored->isComplete() ) ? ProgressStatus::Available : $stored;
	}

	private function hasPassedAttempt( int $studentPersonId, int $assessmentId ): bool {
		if ( $assessmentId <= 0 ) {
			return false;
		}

		foreach ( $this->attempts->listByStudentAndAssessment( $studentPersonId, $assessmentId ) as $attempt ) {
			if ( AttemptStatus::Submitted === $attempt->status || AttemptStatus::Graded === $attempt->status ) {
				return true;
			}
		}

		return false;
	}
	/** Completion projection from a batch of already loaded program rows. */
	public function completedLessons( int $studentId, array $rows ): array {
		$definitions   = array();
		$assessmentIds = array();
		$progressIds   = array();
		$workSources   = array();
		foreach ( $rows as $row ) {
			$progressIds[] = $row->progressId();
			if ( $row->lessonId && ! array_key_exists( $row->lessonId, $definitions ) ) {
				$definitions[ $row->lessonId ] = $this->lessons->get( $row->lessonId );
				foreach ( $definitions[ $row->lessonId ]?->steps ?? array() as $step ) {
					if ( StepType::Assessment === $step->type ) {
						$id = (int) ( $step->payload['ref'] ?? 0 );
						if ( $id > 0 ) {
							$assessmentIds[] = $id;
						}
					}
				}
			}
			foreach ( ( $definitions[ $row->lessonId ?? 0 ] ?? null )?->workIds() ?? array() as $workId ) {
				$ids = $this->workLessonIds( $row, $studentId, $workId );
				$workSources[ $row->id ][ $workId ] = $ids;
				array_push( $progressIds, ...$ids );
			}
		}
		$stored      = $this->progress->statusesForLessons( $studentId, $progressIds );
		$works       = $this->submissions->completedWorksForLessons( $studentId, $progressIds );
		$assessments = $this->attempts->passedAssessmentIds( $studentId, $assessmentIds );
		$result      = array();
		foreach ( $rows as $row ) {
			$steps    = ( $definitions[ $row->lessonId ?? 0 ] ?? null )?->steps ?? array();
			$complete = array() !== $steps;
			foreach ( $steps as $step ) {
				$id   = (int) ( $step->payload['ref'] ?? 0 );
				$done = match ( $step->type ) {
					StepType::Work => $this->batchWorkCompleted( $works, $workSources[ $row->id ][ $id ] ?? array( $row->progressId() ), $id, $studentId ),
					StepType::Assessment => isset( $assessments[ $id ] ),
					default => ( $stored[ $row->progressId() ][ $step->key ] ?? ProgressStatus::Available )->isComplete(),
				};
				if ( ! $done ) {
					$complete = false;
					break;
				}
			}
			$result[ $row->id ] = $complete;
		}
		return $result;
	}

	private function workLessonIds( GroupLessonDTO $row, int $personId, int $workId ): array {
		return $this->workProgress?->lessonIds( $row, $personId, $workId ) ?? array( $row->progressId() );
	}

	private function batchWorkCompleted( array $works, array $lessonIds, int $workId, int $studentId ): bool {
		$completed = $this->workCompleted( $works, $lessonIds, $workId );
		if ( $completed && count( $lessonIds ) > 1 && $this->workProgress ) {
			$latest = $this->submissions->findAggregate( $studentId, $lessonIds[0], $workId );
			if ( null !== $latest?->taskwisePracticeVerdicts() ) {
				return SubmissionStatus::Graded === $latest->status;
			}
		}
		return $completed;
	}

	private function workCompleted( array $works, array $lessonIds, int $workId ): bool {
		foreach ( $lessonIds as $lessonId ) {
			if ( isset( $works[ $lessonId ][ $workId ] ) ) {
				return true;
			}
		}
		return false;
	}
}
