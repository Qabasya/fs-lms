<?php

declare( strict_types=1 );

namespace Inc\Services\Group;

use Inc\Enums\Course\AccessMode;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\RankingAssignmentSnapshotService;
use Inc\Services\Course\RankingScheduleHistoryService;

/**
 * Class LessonScheduleService
 *
 * Даты КТП: ручная постановка занятия на дату, закрепление и возврат темы в банк.
 *
 * @package Inc\Services\Group
 *
 * Состав программы (какие темы и в каком порядке) — {@see ProgramCompositionService};
 * здесь только «когда».
 */
readonly class LessonScheduleService {

	/**
	 * @param GroupLessonRepository   $groupLessons     Строки программы
	 * @param GroupsRepository        $groups           Группы
	 * @param SessionCalendarService  $calendar         Штатные слоты периода
	 * @param ScheduleEventPublisher  $events           Публикация событий обучения
	 */
	public function __construct(
		private GroupLessonRepository   $groupLessons,
		private GroupsRepository        $groups,
		private SessionCalendarService  $calendar,
		private ScheduleEventPublisher  $events,
		private ?RankingAssignmentSnapshotService $rankingSnapshots = null,
		private ?RankingScheduleHistoryService $rankingHistory = null,
		private bool $captureRankingAssignments = true,
	) {}

	/**
	 * Ставит строку программы на дату (и, опционально, назначает преподавателя).
	 *
	 * @param int         $groupLessonId ID строки программы
	 * @param string|null $scheduledAt   'Y-m-d H:i:s' или null (снять дату)
	 * @param int|null    $teacherUserId Преподаватель занятия
	 * @param int         $actorUserId   Автор изменения
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException Если строка не найдена
	 */
	public function schedule( int $groupLessonId, ?string $scheduledAt, ?int $teacherUserId, int $actorUserId ): void {
		$row = $this->requireRow( $groupLessonId );

		if ( $this->captureRankingAssignments && $this->rankingSnapshots && $this->rankingHistory ) {
			$this->rankingSnapshots->synchronized( function () use ( $groupLessonId, $scheduledAt, $teacherUserId ): void {
				$current = $this->requireRow( $groupLessonId );
				$this->rankingHistory->captureBeforeMutation( $current );
				if ( ! $this->groupLessons->updateSchedule( $groupLessonId, $scheduledAt, $teacherUserId ) ) {
					throw new \RuntimeException( 'Не удалось изменить дату занятия.' );
				}
			} );
		} else {
			$this->groupLessons->updateSchedule( $groupLessonId, $scheduledAt, $teacherUserId );
		}
		$this->events->lessonChanged( $row->groupId, $groupLessonId, $actorUserId );
	}

	/**
	 * Закрепляет/освобождает строку вручную.
	 *
	 * @param int  $groupLessonId ID строки программы
	 * @param bool $pinned        Закрепить или снять закрепление
	 * @param int  $actorUserId   Автор изменения
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException Если строка не найдена
	 */
	public function pin( int $groupLessonId, bool $pinned, int $actorUserId ): void {
		$row = $this->requireRow( $groupLessonId );

		$this->groupLessons->setPinned( $groupLessonId, $pinned );
		$this->events->lessonChanged( $row->groupId, $groupLessonId, $actorUserId );
	}

	/**
	 * Закрепляет тему строго на дату (Этап 3, Tasks.md, решение принято): тема,
	 * которая стояла на этой дате, возвращается в пул «Темы курса» — без даты,
	 * без закрепления. Остальные размещённые темы дат не меняют, никакого
	 * каскадного сдвига. `position` не трогаем: порядок
	 * курса — это порядок тем, а не порядок дат.
	 *
	 * Одна тема на день — правило действует на любом дне, слот там есть или нет
	 * (в т.ч. Этап 4, урок вне расписания).
	 *
	 * @param int         $groupLessonId ID строки программы
	 * @param string      $scheduledAt   Дата/датавремя слота ('Y-m-d' или 'Y-m-d H:i:s')
	 * @param int         $actorUserId   Автор изменения
	 * @param string|null $endsAt        Явный конец занятия (Этап 4: выбран автором в
	 *                                   модалке урока вне расписания) — если не передан,
	 *                                   вычисляется автоматически {@see resolveEndsAt()}
	 * @param bool        $together      true — поставить вместе с занятием, уже стоящим на этой дате (оба
	 *                                   остаются, вытеснения нет); false — заменить его, оно уходит в пул
	 *
	 * @return string[] Предупреждения (дата вне периода, выходной, пересечение с индивидуальным
	 *                  занятием): тема всё равно ставится, решение за автором.
	 *
	 * @throws \InvalidArgumentException Если строка не найдена, либо на дате уже стоит
	 *                                   состоявшееся занятие (`held` или с посещаемостью)
	 */
	public function pinToDate( int $groupLessonId, string $scheduledAt, int $actorUserId, ?string $endsAt = null, bool $together = false ): array {
		$warnings = array();
		$row = $this->requireRow( $groupLessonId );

		// Индивидуальная группа: любой день (выходные и дни вне периода тоже), время — только явное,
		// занятия одного дня не вытесняют друг друга.
		$individual = $this->isIndividualGroup( $row->groupId );
		if ( $individual ) {
			if ( strlen( $scheduledAt ) <= 10 ) {
				throw new \InvalidArgumentException( 'Укажите время занятия.' );
			}
			$together = true;
		} else {
			$warnings = $this->periodWarnings( $row->groupId, $scheduledAt );
		}

		$endsAt = $endsAt && '' !== $endsAt ? $endsAt : $this->resolveEndsAt( $row->groupId, $scheduledAt );

		$day       = substr( $scheduledAt, 0, 10 );
		$dayRows   = $this->groupLessons->listByGroupAndDay( $row->groupId, $day );
		$displaced = array_values( array_filter(
			$dayRows,
			static fn( $r ) => $r->id !== $groupLessonId && ! $r->kind->isIndividual()
		) );

		foreach ( $displaced as $d ) {
			if ( $d->isFact() ) {
				// Состоявшееся занятие — исторический факт журнала, drop отклоняется
				// целиком: перетаскиваемая тема ничего не получает, чтобы не создать
				// видимость успеха при частичном откате.
				throw new \InvalidArgumentException( 'На эту дату уже стоит состоявшееся занятие (проведено или отмечена посещаемость) — заменить его нельзя.' );
			}
		}

		// Индивидуальные занятия того же дня не вытесняются (Этап 3) — но окно времени
		// должно не пересекаться с ними, иначе тема физически накладывается на занятие
		// другого ученика в расписании преподавателя.
		foreach ( $dayRows as $r ) {
			if ( $r->id === $groupLessonId || ! $r->kind->isIndividual() || null === $r->scheduledAt ) {
				continue;
			}
			$rEnd = $r->endsAt ?? $r->scheduledAt;
			if ( $scheduledAt < $rEnd && $endsAt > $r->scheduledAt ) {
				$warnings[] = 'Время пересекается с индивидуальным занятием группы в этот день.';
				break;
			}
		}

		$this->withGroupHistory( $row->groupId, function () use ( $groupLessonId, $scheduledAt, $row, $endsAt, $together, $displaced ): void {
			$this->requireScheduleWrite( $this->groupLessons->updateSchedule( $groupLessonId, $scheduledAt, $row->teacherUserId, $endsAt ) );
			$this->requireScheduleWrite( $this->groupLessons->setPinned( $groupLessonId, true ) );
			$allRows = null;
			// «Вместе»: занятие, стоявшее на дате, остаётся — вытеснять нечего.
			foreach ( $together ? array() : $displaced as $d ) {
				$this->requireScheduleWrite( $this->groupLessons->clearSchedule( $d->id ) );
				$allRows ??= $this->captureRankingAssignments
					? $this->groupLessons->listByGroup( $row->groupId, true )
					: $this->groupLessons->listByGroup( $row->groupId );
				foreach ( $allRows as $r ) {
					if ( $r->continuedFromId === $d->id && null !== $r->scheduledAt && ! $r->isFact() ) {
						$this->requireScheduleWrite( $this->groupLessons->clearSchedule( $r->id ) );
					}
				}
			}
		} );

		$this->events->lessonChanged( $row->groupId, $groupLessonId, $actorUserId );

		return $warnings;
	}

	/**
	 * Возвращает тему и её непроведённые продолжения в банк без сдвига других занятий.
	 */
	public function returnToPool( int $groupLessonId, int $actorUserId ): void {
		$row = $this->requireRow( $groupLessonId );

		if ( $row->isFact() ) {
			throw new \InvalidArgumentException( 'Занятие уже состоялось (проведено или отмечена посещаемость) — вернуть его в пул нельзя, это факт журнала.' );
		}

		if ( null === $row->scheduledAt ) {
			return;
		}

		$this->withGroupHistory( $row->groupId, function () use ( $row, $groupLessonId ): void {
			if ( $this->captureRankingAssignments && $this->requireRow( $groupLessonId ) != $row ) {
				throw new \RuntimeException( 'Занятие изменилось, повторите операцию.' );
			}
			$allRows = $this->captureRankingAssignments
				? $this->groupLessons->listByGroup( $row->groupId, true )
				: $this->groupLessons->listByGroup( $row->groupId );
			$this->requireScheduleWrite( $this->groupLessons->clearSchedule( $groupLessonId ) );
			foreach ( $allRows as $r ) {
				if ( $r->continuedFromId === $groupLessonId && null !== $r->scheduledAt && ! $r->isFact() ) {
					$this->requireScheduleWrite( $this->groupLessons->clearSchedule( $r->id ) );
				}
			}
		} );

		$this->events->lessonChanged( $row->groupId, $groupLessonId, $actorUserId );
	}

	/**
	 * Конец занятия для даты закрепления: слот периода даёт готовый `ends_at`;
	 * день без слота (Этап 4, урок вне расписания) — начало плюс длительность
	 * встречи того же дня недели (при нескольких встречах в день — первая
	 * подходящая), либо первой встречи группы, если день недели не совпал ни
	 * с одной.
	 */
	private function resolveEndsAt( int $groupId, string $scheduledAt ): string {
		foreach ( $this->calendar->generate( $groupId ) as $slot ) {
			if ( $slot['scheduled_at'] === $scheduledAt ) {
				return $slot['ends_at'];
			}
		}

		$meetings = $this->groups->getMeetings( $groupId );
		$duration = 60;
		if ( ! empty( $meetings ) ) {
			$weekday = (int) ( new \DateTimeImmutable( $scheduledAt ) )->format( 'N' );
			$sameDay = array_values( array_filter(
				$meetings,
				static fn( $m ) => (int) ( $m['weekday'] ?? 0 ) === $weekday
			) );
			$duration = (int) ( ( $sameDay[0] ?? $meetings[0] )['duration_min'] ?? 60 );
		}

		return ( new \DateTimeImmutable( $scheduledAt ) )->modify( "+{$duration} minutes" )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Предупреждения о дате закрепления: вне границ учебного периода, выходной день или период
	 * не задан. Не блокируют — автор сам решает, куда поставить тему.
	 *
	 * @return string[]
	 */
	private function periodWarnings( int $groupId, string $scheduledAt ): array {
		$meta   = $this->calendar->periodMeta( $groupId );
		$period = $meta['period'];
		if ( ! $period ) {
			return array( 'У группы не задан учебный период.' );
		}

		$warnings = array();
		$day      = substr( $scheduledAt, 0, 10 );
		if ( $day < $period['start_date'] || $day > $period['end_date'] ) {
			$warnings[] = 'Дата вне границ учебного периода.';
		}
		if ( in_array( $day, $meta['holidays'], true ) ) {
			$warnings[] = 'На этот день назначен выходной.';
		}

		return $warnings;
	}

	/** Индивидуальная группа (`access_mode = 'individual'`): без слотов, дат расставляет преподаватель. */
	private function isIndividualGroup( int $groupId ): bool {
		$group = $this->groups->findById( $groupId );

		return null !== $group && AccessMode::Individual === AccessMode::fromValueOrDefault( (string) ( $group->access_mode ?? '' ) );
	}

	/**
	 * Строка программы или исключение.
	 *
	 * @param int $groupLessonId ID строки
	 *
	 * @throws \InvalidArgumentException Если строка не найдена
	 */
	private function requireRow( int $groupLessonId ): \Inc\DTO\Course\GroupLessonDTO {
		$row = $this->groupLessons->find( $groupLessonId );
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Строка программы не найдена.' );
		}

		$this->assertOrdinaryGroup( $row->groupId );
		return $row;
	}

	private function withGroupHistory( int $groupId, callable $operation ): mixed {
		if ( ! $this->captureRankingAssignments || ! $this->rankingSnapshots || ! $this->rankingHistory ) {
			return $operation();
		}
		$result = null;
		$this->rankingSnapshots->synchronized( function () use ( $groupId, $operation, &$result ): void {
			foreach ( $this->groupLessons->listByGroup( $groupId, true ) as $row ) {
				$this->rankingHistory->captureBeforeMutation( $row );
			}
			$result = $operation();
		} );
		return $result;
	}

	private function requireScheduleWrite( bool $result ): void {
		if ( $this->captureRankingAssignments && ! $result ) {
			throw new \RuntimeException( 'Не удалось изменить расписание занятия.' );
		}
	}

	private function assertOrdinaryGroup( int $groupId ): void {
		if ( (int) ( $this->groups->findById( $groupId )->self_paced_course_id ?? 0 ) > 0 ) {
			throw new \InvalidArgumentException( 'Самостоятельный курс не имеет расписания группы.' );
		}
	}
}
