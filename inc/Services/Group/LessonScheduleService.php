<?php

declare( strict_types=1 );

namespace Inc\Services\Group;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\Enums\Course\AccessMode;
use Inc\Enums\Course\LessonStatus;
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
		$scheduledAt = null !== $scheduledAt ? $this->slotTime( $scheduledAt ) : null;

		$save = function () use ( $groupLessonId, $scheduledAt, $teacherUserId ): void {
			$current = $this->requireRow( $groupLessonId );
			$endsAt  = $current->scheduledAt === $scheduledAt ? $current->endsAt : null;
			if ( null !== $scheduledAt && $scheduledAt !== $current->scheduledAt && ! $current->kind->isIndividual() ) {
				$endsAt = $this->resolveEndsAt( $current->groupId, $scheduledAt );
				$this->checkSlot( $this->groupLessons->listByGroup( $current->groupId, true ), $groupLessonId, $scheduledAt, $endsAt, 0 );
			}
			if ( $this->captureRankingAssignments && $this->rankingSnapshots && $this->rankingHistory ) {
				$this->rankingHistory->captureBeforeMutation( $current );
			}
			$this->requireScheduleWrite( $this->groupLessons->updateSchedule( $groupLessonId, $scheduledAt, $teacherUserId, $endsAt ) );
		};
		if ( $this->captureRankingAssignments && $this->rankingSnapshots && $this->rankingHistory ) {
			$this->rankingSnapshots->synchronized( $save );
		} else {
			$save();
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
	 * Заменяет только явно выбранную тему в тот же час. Остальные даты сохраняются.
	 *
	 * @return string[] Предупреждения о периоде и индивидуальных занятиях.
	 */
	public function pinToDate( int $groupLessonId, string $scheduledAt, int $actorUserId, ?string $endsAt = null, int $replaceId = 0, ?string $expectedDate = null, ?int $expectedLessonId = null, ?int $expectedReplaceLessonId = null ): array {
		$row        = $this->requireRow( $groupLessonId );
		$this->assertExpectedSchedule( $row, $expectedDate, $expectedLessonId );
		$individual = $this->isIndividualGroup( $row->groupId );
		if ( $individual && strlen( $scheduledAt ) <= 10 ) {
			throw new \InvalidArgumentException( 'Укажите время занятия.' );
		}
		if ( ! $individual && ( $row->isFact() || $row->hasRecording() || null !== $row->openedAt ) ) {
			throw new \InvalidArgumentException( 'Открытое или проведённое занятие нельзя переносить.' );
		}

		$scheduledAt = $this->slotTime( $scheduledAt );
		if ( $replaceId && null !== $expectedDate && $scheduledAt <= current_time( 'mysql' ) ) {
			throw new \InvalidArgumentException( 'Заменить можно только тему будущего занятия.' );
		}
		$warnings    = $individual ? array() : $this->periodWarnings( $row->groupId, $scheduledAt );
		$endsAt      = $endsAt ? $this->slotTime( $endsAt ) : $this->resolveEndsAt( $row->groupId, $scheduledAt );
		if ( $endsAt <= $scheduledAt ) {
			throw new \InvalidArgumentException( 'Окончание занятия должно быть позже начала.' );
		}

		$overlap = $this->withGroupHistory( $row->groupId, function ( array $rows ) use ( $row, $scheduledAt, $endsAt, $replaceId, $expectedReplaceLessonId, $individual ): bool {
			if ( $this->requireRow( $row->id ) != $row ) {
				throw new \InvalidArgumentException( 'Занятие изменилось. Обновите календарь.' );
			}
			$this->protectSharedSession( $row, $rows );
			$overlap = $this->checkSlot( $rows, $row->id, $scheduledAt, $endsAt, $replaceId, $expectedReplaceLessonId );
			if ( null === $row->scheduledAt && ! $individual ) {
				$this->protectPoolAssignment( $row, $rows );
			}
			if ( $replaceId ) {
				$this->requireScheduleWrite( $this->groupLessons->clearSchedule( $replaceId ) );
			}
			$this->requireScheduleWrite( $this->groupLessons->updateSchedule( $row->id, $scheduledAt, $row->teacherUserId, $endsAt ) );
			$this->requireScheduleWrite( $this->groupLessons->setPinned( $row->id, true ) );
			return $overlap;
		} );

		if ( $overlap ) {
			$warnings[] = 'Время пересекается с индивидуальным занятием группы в этот день.';
		}
		$this->events->lessonChanged( $row->groupId, $groupLessonId, $actorUserId );
		return $warnings;
	}

	/** Сравниваем интервалы в том же формате, в котором их хранит календарь. */
	private function slotTime( string $value ): string {
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', strlen( $value ) === 10 ? $value . ' 00:00:00' : $value );
		if ( ! $time || \DateTimeImmutable::getLastErrors() ) {
			throw new \InvalidArgumentException( 'Укажите корректные дату и время занятия.' );
		}
		return $time->format( 'Y-m-d H:i:s' );
	}

	/**
	 * У старого занятия с несколькими темами посещаемость или запись может быть на другой строке.
	 *
	 * @param GroupLessonDTO[] $rows
	 */
	private function protectSharedSession( GroupLessonDTO $row, array $rows ): void {
		if ( null === $row->scheduledAt || $row->kind->isIndividual() ) {
			return;
		}
		foreach ( $rows as $other ) {
			if ( $other->continuedFromId === $row->id && ( $other->isFact() || $other->hasRecording() || null !== $other->openedAt ) ) {
				throw new \InvalidArgumentException( 'У темы есть открытое или проведённое продолжение. Изменить дату нельзя.' );
			}
			if ( $other->id !== $row->id && $other->scheduledAt === $row->scheduledAt && ! $other->kind->isIndividual()
				&& ! LessonStatus::fromValueOrDefault( $other->status )->freesSlot()
				&& ( $other->isFact() || $other->hasRecording() || null !== $other->openedAt ) ) {
				throw new \InvalidArgumentException( 'Нельзя разделить уже открытое или проведённое занятие.' );
			}
		}
	}

	/** Новая дата может получить только свободную самостоятельную тему, а не дубль или часть старой. */
	private function protectPoolAssignment( GroupLessonDTO $row, array $rows ): void {
		if ( null !== $row->continuedFromId || LessonStatus::Scheduled !== LessonStatus::fromValueOrDefault( $row->status ) ) {
			throw new \InvalidArgumentException( 'Эта тема недоступна для нового назначения.' );
		}
		foreach ( $rows as $other ) {
			if ( $row->id === $other->id || $other->kind->isIndividual() ) {
				continue;
			}
			if ( $other->continuedFromId === $row->id ) {
				throw new \InvalidArgumentException( 'У темы есть продолжение. Сначала снимите его с расписания.' );
			}
			if ( $row->lessonId && $other->lessonId === $row->lessonId && null !== $other->scheduledAt && ! LessonStatus::fromValueOrDefault( $other->status )->freesSlot() ) {
				throw new \InvalidArgumentException( 'Эта тема уже назначена группе. Обновите календарь.' );
			}
		}
	}

	/**
	 * Сверяет интервал с актуальной программой под блокировкой записи.
	 * Для индивидуального занятия достаточно предупредить о пересечении.
	 *
	 * @param GroupLessonDTO[] $rows
	 */
	private function checkSlot( array $rows, int $movingId, string $start, string $end, int $replaceId, ?int $expectedReplaceLessonId = null ): bool {
		$individualOverlap = false;
		$found             = false;
		foreach ( $rows as $other ) {
			if ( $other->id === $movingId || null === $other->scheduledAt || LessonStatus::fromValueOrDefault( $other->status )->freesSlot() ) {
				continue;
			}
			if ( $replaceId && $other->continuedFromId === $replaceId ) {
				throw new \InvalidArgumentException( 'У темы есть продолжение. Сначала снимите его с расписания.' );
			}
			if ( $other->scheduledAt >= $end ) {
				continue;
			}
			$otherEnd = $other->endsAt ?? ( new \DateTimeImmutable( $other->scheduledAt ) )->modify( '+60 minutes' )->format( 'Y-m-d H:i:s' );
			if ( $otherEnd <= $start ) {
				continue;
			}
			if ( $other->kind->isIndividual() ) {
				$individualOverlap = true;
				continue;
			}
			if ( $other->id !== $replaceId || $other->scheduledAt !== $start ) {
				throw new \InvalidArgumentException( 'Время занято другим занятием. Выберите свободное время или замените тему.' );
			}
			if ( null !== $expectedReplaceLessonId && $expectedReplaceLessonId !== ( $other->lessonId ?? 0 ) ) {
				throw new \InvalidArgumentException( 'Расписание изменилось. Обновите календарь.' );
			}
			if ( null !== $other->continuedFromId ) {
				throw new \InvalidArgumentException( 'Нельзя заменить продолжение темы. Сначала снимите его с расписания.' );
			}
			if ( $other->isFact() || $other->hasRecording() || null !== $other->openedAt ) {
				throw new \InvalidArgumentException( 'Открытое или проведённое занятие нельзя заменить.' );
			}
			$found = true;
		}
		if ( $replaceId && ! $found ) {
			throw new \InvalidArgumentException( 'Расписание изменилось. Обновите календарь.' );
		}
		return $individualOverlap;
	}

	/**
	 * Возвращает тему и её непроведённые продолжения в банк без сдвига других занятий.
	 */
	public function returnToPool( int $groupLessonId, int $actorUserId, ?string $expectedDate = null, ?int $expectedLessonId = null ): void {
		$row = $this->requireRow( $groupLessonId );
		$this->assertExpectedSchedule( $row, $expectedDate, $expectedLessonId );

		if ( $row->isFact() || $row->hasRecording() || null !== $row->openedAt ) {
			throw new \InvalidArgumentException( 'Открытое или проведённое занятие нельзя вернуть в пул.' );
		}

		if ( null === $row->scheduledAt ) {
			return;
		}

		$this->withGroupHistory( $row->groupId, function ( array $allRows ) use ( $row, $groupLessonId ): void {
			if ( $this->captureRankingAssignments && $this->requireRow( $groupLessonId ) != $row ) {
				throw new \RuntimeException( 'Занятие изменилось, повторите операцию.' );
			}
			$this->protectSharedSession( $row, $allRows );
			$toClear = array( $groupLessonId );
			foreach ( $allRows as $r ) {
				if ( $r->continuedFromId !== $groupLessonId || null === $r->scheduledAt ) {
					continue;
				}
				if ( $r->isFact() || $r->hasRecording() || null !== $r->openedAt ) {
					throw new \InvalidArgumentException( 'У темы есть открытое или проведённое продолжение. Вернуть её в пул нельзя.' );
				}
				$this->protectSharedSession( $r, $allRows );
				$toClear[] = $r->id;
			}
			foreach ( $toClear as $id ) {
				$this->requireScheduleWrite( $this->groupLessons->clearSchedule( $id ) );
			}
		} );

		$this->events->lessonChanged( $row->groupId, $groupLessonId, $actorUserId );
	}

	/** Не переносим и не снимаем тему, которую успели изменить в другой вкладке. */
	private function assertExpectedSchedule( GroupLessonDTO $row, ?string $expectedDate, ?int $expectedLessonId ): void {
		if ( ( null !== $expectedDate && $expectedDate !== ( $row->scheduledAt ?? '' ) )
			|| ( null !== $expectedLessonId && $expectedLessonId !== ( $row->lessonId ?? 0 ) ) ) {
			throw new \InvalidArgumentException( 'Расписание изменилось. Обновите календарь.' );
		}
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
	private function requireRow( int $groupLessonId ): GroupLessonDTO {
		$row = $this->groupLessons->find( $groupLessonId );
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Строка программы не найдена.' );
		}

		$this->assertOrdinaryGroup( $row->groupId );
		return $row;
	}

	private function withGroupHistory( int $groupId, callable $operation ): mixed {
		if ( ! $this->captureRankingAssignments || ! $this->rankingSnapshots || ! $this->rankingHistory ) {
			return $operation( $this->groupLessons->listByGroup( $groupId, $this->captureRankingAssignments ) );
		}
		$result = null;
		$this->rankingSnapshots->synchronized( function () use ( $groupId, $operation, &$result ): void {
			$rows = $this->groupLessons->listByGroup( $groupId, true );
			foreach ( $rows as $row ) {
				$this->rankingHistory->captureBeforeMutation( $row );
			}
			$result = $operation( $rows );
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
