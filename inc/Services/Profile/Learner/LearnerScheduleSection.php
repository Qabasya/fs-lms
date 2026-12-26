<?php

declare( strict_types=1 );

namespace Inc\Services\Profile\Learner;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\SubmissionDTO;
use Inc\DTO\Course\PracticeProgressDTO;
use Inc\DTO\Course\WorkDTO;
use Inc\DTO\Profile\LearnerContextDTO;
use Inc\Enums\Course\WorkType;
use Inc\Enums\Course\LessonStatus;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Services\Course\EffectiveWorksResolver;
use Inc\Services\Course\HomeworkDeadlineService;
use Inc\Services\Course\LessonWorkLink;
use Inc\Services\Course\SubmissionService;

/**
 * Class LearnerScheduleSection
 *
 * Секция кабинета ученика: ближайшие занятия и дедлайны работ.
 *
 * Выделена из LearnerService (Т14.3). Дип-линк `?step=` собирает {@see LessonWorkLink}.
 *
 * @package Inc\Services\Profile\Learner
 */
class LearnerScheduleSection {

	public function __construct(
		private readonly SubmissionRepository    $submissions,
		private readonly EffectiveWorksResolver  $worksResolver,
		private readonly LessonWorkLink          $workLink,
		private readonly HomeworkDeadlineService $homeworkDeadlines,
		private readonly SubmissionService $submissionService,
	) {}

	/**
	 * Ближайшие занятия по возрастанию даты.
	 *
	 * @param LearnerContextDTO $ctx Контекст сборки
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function upcoming( LearnerContextDTO $ctx ): array {
		$upcoming = array();
		foreach ( $ctx->allLessons as $lesson ) {
			if ( ! empty( $ctx->groups[ $lesson['group_id'] ?? 0 ]['self_paced_course_id'] ) ) {
				continue;
			}
			// Идущее сейчас занятие остаётся в списке: с него ученик подключается к трансляции.
			if ( $lesson['scheduled_at'] && ( $lesson['scheduled_at'] >= $ctx->now || ! empty( $lesson['live'] ) ) ) {
				$upcoming[] = $lesson;
			}
		}

		usort( $upcoming, static fn( $a, $b ) => strcmp( (string) $a['scheduled_at'], (string) $b['scheduled_at'] ) );

		return $upcoming;
	}

	/**
	 * Дедлайны работ (T12.2, D13): per-work дедлайн, иначе legacy `homeworkDueAt` занятия.
	 *
	 * Прошедшие НЕ скрываем — помечаем `overdue` (решать всё равно можно, hard cutoff нет).
	 * Уже сданные работы не напоминаем.
	 *
	 * @param LearnerContextDTO $ctx      Контекст сборки
	 * @param int               $personId Физлицо ученика
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function deadlines( LearnerContextDTO $ctx, int $personId ): array {
		$deadlines   = array();
		$next        = $this->homeworkDeadlines->nextLessonStarts( $ctx->rawRows );
		$ids = array_values( array_unique( array_map( static fn( GroupLessonDTO $row ): int => $row->progressId(), $ctx->rawRows ) ) );
		$submissions = array() === $ids ? array() : $this->submissions->listByGroupLessons( $ids, $personId );

		foreach ( $ctx->rawRows as $glid => $row ) {
			if ( null !== $row->scheduledAt && $row->scheduledAt > $ctx->now ) {
				continue;
			}
			$submittedWorkIds = array();
			$aggregates       = array();
			foreach ( $submissions[ $row->progressId() ] ?? array() as $sub ) {
				$submittedWorkIds[ $sub->workId ] = true;
				if ( null === $sub->taskId ) {
					$aggregates[ $sub->workId ] = $sub;
				}
			}

			// Базовый URL плеера уже посчитан в lessonMap (для уроков с контентом).
			$baseUrl = (string) ( $ctx->lessonMap[ $glid ]['player_url'] ?? '' );

			foreach ( $this->worksResolver->resolve( $row ) as $work ) {
				// ДЗ без явного дедлайна — к началу следующего занятия.
				$due = $this->homeworkDeadlines->deadlineFor( $row, $work, $next[ $glid ] ?? null );
				if ( null === $due ) {
					continue;
				}

				// Сданная работа остаётся в дедлайнах, пока в ней есть нерешённые задания, есть попытки и срок не вышел.
				$unsolved = null;
				if ( isset( $submittedWorkIds[ $work->id ] ) ) {
					$unsolved = $this->unsolvedOf( $work, $aggregates[ $work->id ] ?? null );
					if ( null === $unsolved || $due < $ctx->now ) {
						continue;
					}
				}

				// Bug 2: ссылка «сразу к нужной работе» — плеер урока + ?step=<ключ шага>.
				$workUrl = $this->workLink->forRow( $row, $work->id, $baseUrl );
				if ( null !== $unsolved && '' !== $workUrl ) {
					// Плеер откроет работу на первом нерешённом задании.
					$workUrl = (string) add_query_arg( array( 'task' => $unsolved['first_task_id'] ), $workUrl );
				}

				$deadlines[] = array(
					'due_at'     => $due,
					'topic'      => $work->title,
					'group_name' => $ctx->lessonMap[ $glid ]['group_name'],
					'overdue'    => $due < $ctx->now,
					'player_url' => $workUrl,
				) + ( null !== $unsolved ? array(
					'remaining'     => $unsolved['remaining'],
					'total'         => $unsolved['total'],
					'first_task_id' => $unsolved['first_task_id'],
				) : array() );
			}
		}

		// Сначала предстоящие (ближайший сверху), за ними просроченные (свежий сверху):
		// иначе давние несданные ДЗ — особенно у пришедшего в середине курса —
		// вытеснили бы из топа то, что ещё можно успеть.
		usort(
			$deadlines,
			static fn( $a, $b ) => ( $a['overdue'] <=> $b['overdue'] )
				?: ( $a['overdue'] ? strcmp( $b['due_at'], $a['due_at'] ) : strcmp( $a['due_at'], $b['due_at'] ) )
		);

		return $deadlines;
	}

	/** Последнее доступное ДЗ, ограниченный список работ и число доступных для решения заданий во всех работах. */
	public function workOverview( LearnerContextDTO $ctx, int $personId, int $limit = 4 ): array {
		$rows = array_filter( $ctx->rawRows, static function ( GroupLessonDTO $row ) use ( $ctx ): bool {
			$card = $ctx->lessonMap[ $row->id ] ?? array();
			// Тот же запасной час, что в GroupLessonDTO::isOver(), но факт/запись не выдают ДЗ раньше расписания.
			$end = $row->endsAt ?? ( $row->scheduledAt ? ( new \DateTimeImmutable( $row->scheduledAt ) )->modify( '+60 minutes' )->format( 'Y-m-d H:i:s' ) : null );
			return null !== $row->scheduledAt && $row->scheduledAt <= $ctx->now && null !== $end && $end <= $ctx->now
				&& ! LessonStatus::fromValueOrDefault( $row->status )->freesSlot()
				&& ( $card['accessible'] ?? false )
				&& ! empty( $card['player_url'] );
		} );
		if ( array() === $rows ) {
			return array( 'homework' => array( 'status' => 'empty' ), 'works' => array(), 'remaining' => 0 );
		}
		usort( $rows, static fn( GroupLessonDTO $a, GroupLessonDTO $b ): int => strcmp( $b->scheduledAt, $a->scheduledAt ) ?: ( $b->id <=> $a->id ) );
		$ids = array_values( array_unique( array_map( static fn( GroupLessonDTO $row ): int => $row->progressId(), $rows ) ) );
		$submissions = $this->submissions->listByGroupLessons( $ids, $personId );
		$seen = array();
		$result = array( 'status' => 'empty' );
		$homeworks = array();
		$practices = array();
		$remaining = 0;
		foreach ( $rows as $row ) {
			$aggregates = array();
			$taskRows = array();
			foreach ( $submissions[ $row->progressId() ] ?? array() as $sub ) {
				if ( null === $sub->taskId ) {
					$aggregates[ $sub->workId ] = $sub;
				} else {
					$taskRows[ $sub->workId ][ $sub->taskId ] = $sub;
				}
			}
			foreach ( $this->worksResolver->resolve( $row ) as $work ) {
				if ( ! in_array( $work->workType, array( WorkType::Homework, WorkType::Practice ), true ) || $work->isEmpty() || isset( $seen[ $row->progressId() ][ $work->id ] ) ) {
					continue;
				}
				$url = $this->workLink->forRow( $row, $work->id, $ctx->lessonMap[ $row->id ]['player_url'], true );
				if ( '' === $url ) {
					continue;
				}
				$seen[ $row->progressId() ][ $work->id ] = true;
				$aggregate = $aggregates[ $work->id ] ?? null;
				$practiceSnapshot = $aggregate?->taskwisePracticeVerdicts();
				if ( null !== $practiceSnapshot ) {
					$progress = PracticeProgressDTO::fromWork( $work, $practiceSnapshot, $taskRows[ $work->id ] ?? array() );
					$completedCount = $progress->completed;
					$pending = $progress->pending > 0;
					$correct = $progress->completed === $progress->total;
					$remainingIds = array_keys( array_filter( $progress->verdicts, static fn( array $v ): bool => ! $v['accepted'] && ! in_array( $v['verdict'], array( 'correct', 'pending' ), true ) ) );
					$unsolved = array() === $remainingIds ? null : array(
						'remaining' => $progress->remaining, 'total' => $progress->total, 'first_task_id' => $remainingIds[0],
					);
				} else {
					$decoded = json_decode( (string) ( $aggregate?->answerText ?? '' ), true );
					$verdicts = is_array( $decoded ) ? $decoded : array();
					$pending = false;
					$correct = true;
					$completedCount = 0;
					foreach ( $work->itemIds as $taskId ) {
						$verdict = $verdicts[ $taskId ]['verdict'] ?? '';
						$pending = $pending || 'pending' === $verdict;
						$correct = $correct && 'correct' === $verdict;
						if ( 'correct' === $verdict ) {
							++$completedCount;
						}
					}
					$correct = $correct || ( $aggregate?->isCredited() ?? false );
					$unsolved = $correct ? null : ( $aggregate ? $this->unsolvedOf( $work, $aggregate ) : array(
						'remaining' => count( $work->itemIds ), 'total' => count( $work->itemIds ), 'first_task_id' => $work->itemIds[0],
					) );
					if ( null !== $unsolved ) {
						$facts = $submissions[ $row->progressId() ] ?? array();
						$locked = $this->submissionService->lockedTaskIds( $personId, $row->id, $work->id, $facts );
						$remainingIds = array_values( array_filter( $work->itemIds, static fn( int $id ): bool => ! in_array( $id, $locked, true ) && 'pending' !== ( $verdicts[ $id ]['verdict'] ?? '' ) ) );
						$attemptsUsed = WorkType::Practice !== $work->workType && $work->maxAttempts > 0 ? $this->submissionService->workAttemptsUsed( $personId, $row->id, $work->id, $facts ) : 0;
						if ( array() === $remainingIds || ( WorkType::Practice !== $work->workType && $work->maxAttempts > 0 && $attemptsUsed >= $work->maxAttempts ) ) {
							$unsolved = null;
						} else {
							$unsolved['remaining'] = count( $remainingIds );
							$unsolved['first_task_id'] = $remainingIds[0];
						}
					}
				}
				if ( null !== $unsolved ) {
					$remaining += $unsolved['remaining'];
					$item = array(
						'status' => 'active',
						'title' => $work->title,
						'kind' => $work->workType->label(),
						'topic' => ( $ctx->lessonMap[ $row->id ]['topic'] ?? '' ) ?: $work->title,
						'subject' => $ctx->groups[ $row->groupId ]['subject'] ?? '',
						'completed' => $completedCount,
						'player_url' => (string) add_query_arg( array( 'task' => $unsolved['first_task_id'] ), $url ),
					) + $unsolved;
					if ( WorkType::Homework === $work->workType ) {
						if ( count( $homeworks ) < $limit ) {
							$homeworks[] = $item;
						}
					} elseif ( count( $practices ) < $limit ) {
						$practices[] = $item;
					}
					continue;
				}
				if ( WorkType::Practice === $work->workType ) {
					continue;
				}
				$status = $correct ? 'completed' : ( $pending ? 'pending' : 'exhausted' );
				// Действия ученика важнее ожидания проверки; успех — только если верны ВСЕ работы.
				$priority = array( 'empty' => 0, 'completed' => 1, 'exhausted' => 2, 'pending' => 3 );
				if ( $priority[ $status ] > $priority[ $result['status'] ] ) {
					$result = array( 'status' => $status );
				}
			}
		}
		return array( 'homework' => $homeworks[0] ?? $result, 'works' => array_slice( array_merge( $homeworks, $practices ), 0, $limit ), 'remaining' => $remaining );
	}

	/**
	 * Нерешённые задания сданной работы: неверный ответ или ответа нет; верные и ждущие ручной проверки — решённые.
	 * `null` — исправлять нечего (всё решено) или попытки закончились, либо сдачи нет.
	 *
	 * @return array{remaining: int, total: int, first_task_id: int}|null
	 */
	private function unsolvedOf( WorkDTO $work, ?SubmissionDTO $aggregate ): ?array {
		if ( null === $aggregate || ( WorkType::Practice !== $work->workType && $work->maxAttempts > 0 && $aggregate->attemptCount >= $work->maxAttempts ) || array() === $work->itemIds ) {
			return null;
		}

		$decoded  = json_decode( (string) $aggregate->answerText, true );
		$verdicts = is_array( $decoded ) ? $decoded : array();
		$unsolved = array_values( array_filter(
			array_map( 'intval', $work->itemIds ),
			static fn( int $taskId ): bool => ! in_array( $verdicts[ $taskId ]['verdict'] ?? '', array( 'correct', 'pending' ), true )
		) );

		return array() === $unsolved ? null : array(
			'remaining'     => count( $unsolved ),
			'total'         => count( $work->itemIds ),
			'first_task_id' => $unsolved[0],
		);
	}
}
