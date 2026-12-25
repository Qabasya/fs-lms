<?php

declare( strict_types=1 );

namespace Inc\Services\Profile\Learner;

use Inc\DTO\Course\GradebookEntryDTO;
use Inc\DTO\Course\SubmissionDTO;
use Inc\DTO\Profile\LearnerContextDTO;
use Inc\Enums\Course\GradeBadge;
use Inc\Enums\Course\WorkSourceType;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\AttendanceRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Services\Assessment\AttemptRevealPolicy;
use Inc\Services\Course\ContinuationWorkProgressService;
use Inc\Services\Course\GradebookService;
use Inc\Services\Course\HomeworkDeadlineService;
use Inc\Services\Course\LessonWorkLink;
use Inc\Services\Course\WorkMarksService;

/**
 * Class LearnerPerformanceSection
 *
 * Секция кабинета ученика: дневник (сырые баллы, D4), последние оценки
 * и посещаемость (бинарно + %).
 *
 * Выделена из LearnerService (Т14.3).
 *
 * @package Inc\Services\Profile\Learner
 */
class LearnerPerformanceSection {

	public function __construct(
		private readonly GradebookService            $gradebook,
		private readonly AttendanceRepository        $attendance,
		private readonly SubmissionRepository        $submissions,
		private readonly AssessmentAttemptRepository $attempts,
		private readonly LessonWorkLink              $workLink,
		private readonly HomeworkDeadlineService     $deadlines,
		private readonly WorkMarksService            $marks,
		private readonly AssessmentManager           $assessments,
		private readonly AttemptRevealPolicy         $revealPolicy,
		private readonly ContinuationWorkProgressService $continuations,
	) {}

	/**
	 * Дневник ученика (сырые баллы) + ДЗ, не сданные к сроку.
	 *
	 * @param LearnerContextDTO $ctx      Контекст сборки
	 * @param int               $personId Физлицо ученика
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function grades( LearnerContextDTO $ctx, int $personId, ?array $factsByLesson = null ): array {
		$grades    = array();
		$submitted = array();
		$dates     = $this->continuations->lessonDates( $ctx->rawRows );

		$entries = $this->gradebook->forStudent( $personId );
		$factsByLesson ??= array();
		$missing = array();
		foreach ( $entries as $entry ) {
			if ( WorkSourceType::Submission->value === $entry->sourceType && $entry->groupLessonId > 0
				&& ! array_key_exists( $entry->groupLessonId, $factsByLesson ) ) {
				$missing[ $entry->groupLessonId ] = $entry->groupLessonId;
			}
		}
		if ( $missing ) {
			// Historical grades may refer to a group that is no longer in the active program.
			$factsByLesson += $this->submissions->listByGroupLessons( array_values( $missing ), $personId );
		}
		$aggregates = array();
		foreach ( $factsByLesson as $rows ) {
			foreach ( $rows as $sub ) {
				if ( $sub->studentPersonId === $personId && null === $sub->taskId ) {
					$aggregates[ $sub->id ] = $sub;
				}
			}
		}

		foreach ( $entries as $e ) {
			// Ключ сдачи работы — `work:{id}` ({@see \Inc\Services\Course\SubmissionGradeSource}).
			$isWork = WorkSourceType::Submission->value === $e->sourceType && null !== $e->groupLessonId;
			$workId = $isWork ? (int) substr( (string) $e->groupKey, 5 ) : 0;
			$isSubmission = WorkSourceType::Submission->value === $e->sourceType;
			$sub = $isSubmission ? ( $aggregates[ $e->sourceId ] ?? $this->submissions->find( $e->sourceId ) ) : null;
			if ( null !== $sub && $sub->studentPersonId !== $personId ) {
				$sub = null;
			}
			$facts = null !== $sub && isset( $aggregates[ $sub->id ] ) ? ( $factsByLesson[ $sub->groupLessonId ] ?? null ) : null;
			$parts  = $isWork ? ( $dates[ $e->groupLessonId ] ?? array() ) : array();
			$grade = array(
				'title'       => $e->title,
				'category'    => $e->category,
				'type'        => $e->badge?->label() ?? '', // Домашнее задание / Практическая / Контрольная / Экзамен…
				'group_key'   => $e->groupKey ?? ( $e->sourceType . ':' . $e->sourceId ), // группировка попыток одной работы
				'value'       => $e->displayValue(),
				'display'     => $e->displayType,
				'graded_at'   => $e->gradedAt,
				'group_name'  => $ctx->groups[ $e->groupId ]['name'] ?? '',
				// Карточка работы — та же, что у преподавателя (work-card.js).
				'badge'        => $e->badge?->badge() ?? '',
				'submitted_at' => $e->submittedAt,
				'duration_sec' => $e->durationSec,
				'overdue'      => $e->isLate,
			);
			if ( $isWork ) {
				$submitted[ $e->groupLessonId ][ $workId ] = true;
			}
			if ( $parts ) {
				$results = $this->continuations->forWork( $parts, $personId, $e->groupLessonId, $workId, $sub, $facts );
				foreach ( $parts as $id => $at ) {
					$submitted[ $id ][ $workId ] = true;
					$grades[] = $grade + $this->lessonFields( $ctx, $id ) + array(
						'url'           => $this->workStepUrl( $ctx, $id, $workId ),
						'lesson_result' => $results[ $id ] ?? null,
						'marks'         => $results[ $id ]['marks'] ?? ( $sub ? $this->marks->marksForSubmission( $sub, $facts ) : array() ),
						'earlier_part'  => $id !== array_key_last( $parts ),
					);
				}
				continue;
			}
			$grade['url']   = $this->workUrl( $ctx, $e, $sub );
			$grade['marks'] = $isSubmission ? ( $sub ? $this->marks->marksForSubmission( $sub, $facts ) : array() ) : $this->marks->marksFor( $e->sourceType, $e->sourceId );
			// Экзамен станции до утверждения преподавателем: результат ученику ещё не открыт
			// ({@see AttemptRevealPolicy}) — ни балла, ни крестиков по заданиям, только «На проверке».
			if ( $this->isHiddenAttempt( $e ) ) {
				$grade['value']   = GradebookEntryDTO::PENDING_LABEL;
				$grade['display'] = 'pending';
				$grade['marks']   = array_fill( 0, count( $grade['marks'] ), 'pending' );
			}
			$grades[] = $grade + $this->lessonFields( $ctx, $e->groupLessonId );
		}

		foreach ( $this->deadlines->missed( $ctx->rawRows, $submitted, $ctx->now ) as $glid => $missed ) {
			foreach ( $missed as $m ) {
				$grades[] = array(
					'title'      => $m['work']->title,
					'category'   => $m['work']->workType->value,
					'type'       => GradeBadge::Homework->label(),
					'group_key'  => 'missed:' . $glid . ':' . $m['work']->id,
					'value'      => 'Не сдано',
					'display'    => 'missed',
					'graded_at'  => null,
					'due_at'     => $m['due_at'],
					'group_name' => $ctx->lessonMap[ $glid ]['group_name'] ?? '',
					// Сдать можно и после срока (если занятие разрешает) — ведём прямо к работе.
					'url'        => $this->workStepUrl( $ctx, $glid, $m['work']->id ),
				) + $this->lessonFields( $ctx, $glid ) + array(
					'badge'        => GradeBadge::Homework->badge(),
					'marks'        => array_fill( 0, count( $m['work']->itemIds ), 'missed' ),
					'submitted_at' => null,
					'duration_sec' => null,
					'overdue'      => false,
				);
			}
		}

		return $grades;
	}

	/**
	 * Попытка станции, результат которой ученику ещё не открыт (ждёт утверждения).
	 */
	private function isHiddenAttempt( GradebookEntryDTO $e ): bool {
		if ( WorkSourceType::Attempt->value !== $e->sourceType ) {
			return false;
		}

		$attempt    = $this->attempts->find( $e->sourceId );
		$assessment = null !== $attempt ? $this->assessments->get( $attempt->assessmentId ) : null;

		return null !== $assessment && ! $this->revealPolicy->isRevealed( $assessment, $attempt );
	}

	/**
	 * Занятие, к которому относится работа: «Мои оценки» группируют работы по нему,
	 * посещаемость показывает их в строке занятия.
	 *
	 * @return array{group_lesson_id:int, lesson_topic:string, lesson_date:string}
	 */
	private function lessonFields( LearnerContextDTO $ctx, ?int $groupLessonId ): array {
		$lesson = null !== $groupLessonId ? ( $ctx->lessonMap[ $groupLessonId ] ?? null ) : null;

		return array(
			'group_lesson_id' => null !== $lesson ? (int) $groupLessonId : 0,
			'lesson_topic'    => (string) ( $lesson['topic'] ?? '' ),
			'lesson_date'     => (string) ( $lesson['date'] ?? '' ),
		);
	}

	/**
	 * Ссылка на страницу работы/попытки — та же, что использует плеер курса
	 * (Bug: «не нажимается работа» — раньше клик открывал попап-сводку вместо
	 * перехода к реальной странице; теперь везде одна точка входа).
	 *
	 *  - Контрольная (`attempt`)  → permalink CPT `{subject}_assessments` +
	 *    `from_gid`/`from_gl` (см. `step-assessment.php`) — уже завершённая
	 *    попытка страница экзамена сама покажет экран результата.
	 *  - Обычная работа (`submission`) → плеер урока + `?step=<ключ шага>`
	 *    (тот же приём, что {@see LearnerScheduleSection::deadlines()}).
	 */
	private function workUrl( LearnerContextDTO $ctx, GradebookEntryDTO $e, ?SubmissionDTO $sub ): string {
		return match ( WorkSourceType::fromValueOrNull( $e->sourceType ) ) {
			WorkSourceType::Attempt    => $this->attemptUrl( $e ),
			WorkSourceType::Submission => $this->submissionUrl( $ctx, $e, $sub ),
			default                    => '',
		};
	}

	private function attemptUrl( GradebookEntryDTO $e ): string {
		$attempt = $this->attempts->find( $e->sourceId );
		if ( null === $attempt ) {
			return '';
		}

		$url = get_permalink( $attempt->assessmentId );
		if ( ! $url ) {
			return '';
		}

		// Станция показывает результат именно этой попытки, а не последней (`?attempt=`).
		$assessment = $this->assessments->get( $attempt->assessmentId );
		if ( null !== $assessment && $assessment->kind->isStation() ) {
			$url = (string) add_query_arg( array( 'attempt' => $attempt->id ), $url );
		}

		$gid = $e->groupId;
		$gl  = (int) ( $e->groupLessonId ?? $attempt->groupLessonId ?? 0 );
		if ( $gid > 0 && $gl > 0 ) {
			$url = (string) add_query_arg( array( 'from_gid' => $gid, 'from_gl' => $gl ), $url );
		}

		return $url;
	}

	private function submissionUrl( LearnerContextDTO $ctx, GradebookEntryDTO $e, ?SubmissionDTO $sub ): string {
		if ( null === $e->groupLessonId ) {
			return '';
		}

		if ( null === $sub ) {
			return '';
		}

		return $this->workStepUrl( $ctx, $e->groupLessonId, $sub->workId );
	}

	/** Плеер урока + `?step=<ключ шага работы>`; нет шага — просто плеер урока. */
	private function workStepUrl( LearnerContextDTO $ctx, int $groupLessonId, int $workId ): string {
		$baseUrl = (string) ( $ctx->lessonMap[ $groupLessonId ]['player_url'] ?? '' );
		$row     = $ctx->rawRows[ $groupLessonId ] ?? null;

		return null === $row ? $baseUrl : $this->workLink->forRow( $row, $workId, $baseUrl );
	}

	/**
	 * Последние оценённые работы (свежие сверху).
	 *
	 * @param array<int, array<string, mixed>> $grades Дневник
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function recentGrades( array $grades ): array {
		$recent = array_values( array_filter( $grades, static fn( $g ) => ! empty( $g['graded_at'] ) && empty( $g['earlier_part'] ) ) );
		usort( $recent, static fn( $a, $b ) => strcmp( (string) $b['graded_at'], (string) $a['graded_at'] ) );

		return $recent;
	}

	/**
	 * Посещаемость: бинарные отметки + процент. Строка занятия несёт то же, что
	 * карточка занятия у преподавателя: группу, дату, тему и работы (бейдж + результат).
	 *
	 * @param LearnerContextDTO                $ctx      Контекст сборки
	 * @param int                              $personId Физлицо ученика
	 * @param array<int, array<string, mixed>> $grades   Дневник ({@see self::grades()}) — работы занятий
	 *
	 * @return array{rows: array, present: int, total: int, percent: int|null}
	 */
	public function attendance( LearnerContextDTO $ctx, int $personId, array $grades = array() ): array {
		$rows    = array();
		$present = 0;
		$total   = 0;

		$worksByLesson = array();
		foreach ( $grades as $g ) {
			if ( ! empty( $g['group_lesson_id'] ) ) {
				$worksByLesson[ $g['group_lesson_id'] ][] = array_intersect_key(
					$g,
					array_flip( array( 'title', 'badge', 'value', 'display', 'overdue', 'due_at', 'url', 'lesson_result' ) )
				);
			}
		}

		foreach ( $this->attendance->listByStudent( $personId, false ) as $a ) {
			$lesson = $ctx->lessonMap[ $a->groupLessonId ] ?? null;
			$groupId = $ctx->rawRows[ $a->groupLessonId ]->groupId ?? ( $lesson['group_id'] ?? 0 );
			if ( ! empty( $ctx->groups[ $groupId ]['self_paced_course_id'] ) ) {
				continue;
			}
			$rows[] = array(
				'date'       => $lesson ? $lesson['date'] : substr( $a->markedAt, 0, 10 ),
				'topic'      => $lesson ? $lesson['topic'] : '—',
				'course'     => $lesson ? ( $lesson['course'] ?? '' ) : '',
				'group_name' => $lesson ? ( $lesson['group_name'] ?? '' ) : '',
				'present'    => $a->isPresent,
				'works'      => $worksByLesson[ $a->groupLessonId ] ?? array(),
			);
			++$total;
			if ( $a->isPresent ) {
				++$present;
			}
		}

		usort( $rows, static fn( $a, $b ) => strcmp( (string) $b['date'], (string) $a['date'] ) );

		return array(
			'rows'    => $rows,
			'present' => $present,
			'total'   => $total,
			'percent' => $total > 0 ? (int) round( $present / $total * 100 ) : null,
		);
	}
}
