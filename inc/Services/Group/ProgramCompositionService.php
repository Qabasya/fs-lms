<?php

declare( strict_types=1 );

namespace Inc\Services\Group;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\Enums\Course\LessonStatus;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\GroupLessonUsageGuard;
use Inc\Services\Course\RankingTopicSwapService;
use Inc\Shared\Traits\TransactionRunner;

/**
 * Class ProgramCompositionService
 *
 * Состав КТП группы: какие темы в программе, в каком порядке и опубликована ли она.
 *
 * @package Inc\Services\Group
 *
 * ### Границы ответственности
 *
 * - **Здесь** — состав и порядок тем,
 *   нумерация тем с учётом продолжений и публикация (lock) КТП.
 * - Ручное расписание — {@see LessonScheduleService}.
 * - Индивидуальные занятия — {@see IndividualLessonService} (в программу группы
 *   они не входят, D3).
 * - Представление КТП для фронта — {@see GroupCalendarService}.
 */
readonly class ProgramCompositionService {

	use TransactionRunner;

	/**
	 * @param GroupLessonRepository  $groupLessons Строки программы
	 * @param LessonManager          $lessonManager Банк уроков
	 * @param GroupsRepository       $groups       Группы
	 * @param ScheduleEventPublisher $events       Публикация событий обучения
	 * @param LessonScheduleService  $schedule     Даты: возврат темы в банк
	 * @param GroupLessonUsageGuard  $usage        Есть ли по занятию прогресс/сдачи (можно ли убрать строку)
	 */
	public function __construct(
		private GroupLessonRepository  $groupLessons,
		private LessonManager          $lessonManager,
		private GroupsRepository       $groups,
		private ScheduleEventPublisher $events,
		private LessonScheduleService  $schedule,
		private GroupLessonUsageGuard  $usage,
		private ?RankingTopicSwapService $rankingSwap = null,
		private bool $captureRankingAssignments = true,
	) {}

	/**
	 * Убирает неиспользованное продолжение из старой КТП. Строка
	 * исчезает из программы, окно, которое она занимала, освобождается без изменения дат остальных занятий.
	 *
	 * Нельзя, если занятие уже состоялось (проведено или отмечена посещаемость) или по нему
	 * есть прогресс учеников, сдачи, попытки заданий: удаление потеряло бы данные.
	 *
	 * @param int $groupLessonId ID строки-продолжения
	 * @param int $actorUserId   Автор изменения
	 *
	 * @throws \InvalidArgumentException Если строка не найдена, не является продолжением или её нельзя убрать
	 */
	public function removeContinuation( int $groupLessonId, int $actorUserId ): void {
		$row = $this->groupLessons->find( $groupLessonId );
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Занятие не найдено.' );
		}

		$this->assertOrdinaryGroup( $row->groupId );
		if ( null === $row->continuedFromId ) {
			throw new \InvalidArgumentException( 'Это не продолжение темы — убрать можно только вторую дату.' );
		}

		if ( $row->isFact() ) {
			throw new \InvalidArgumentException( 'Занятие уже состоялось (проведено или отмечена посещаемость) — убрать его нельзя, это факт журнала.' );
		}

		if ( ! $this->usage->isSafeToRemove( $groupLessonId ) ) {
			throw new \InvalidArgumentException( 'По этому занятию уже есть прогресс или сдачи учеников — убрать его нельзя.' );
		}

		// Дата освобождается (нет даты — строка просто ждала в пуле).
		$this->schedule->returnToPool( $groupLessonId, $actorUserId );
		$this->groupLessons->remove( $groupLessonId );

		$this->events->lessonRemoved( $row->groupId, $row->lessonId, $this->subjectOf( $row->lessonId ), $actorUserId );
	}

	/**
	 * Убирает дубли тем: в программе группы один урок — одна тема (плюс её продолжение на вторую дату).
	 * Вторая строка того же урока появлялась после смены курса — новый курс дописывал свои уроки, не глядя,
	 * что проведённые занятия старого курса их уже занимают, — и мозолила глаза в «Темах курса».
	 *
	 * Остаётся самая значимая строка: стоящая на дате или проведённая, затем та, за которой есть данные
	 * учеников или запись занятия, затем самая ранняя в порядке программы. Убирается только пустая копия: без даты,
	 * не проведённая, без продолжения, без записи занятия и без посещаемости, прогресса, сдач и попыток.
	 * Копия с данными остаётся — это отчётность.
	 *
	 * @param int $groupId ID группы
	 *
	 * @return int Сколько строк убрано
	 */
	public function removeDuplicateTopics( int $groupId, bool $forUpdate = false ): int {
		$continued = array();
		$byLesson  = array();
		foreach ( $this->groupLessons->listByGroup( $groupId, $forUpdate, $forUpdate ) as $row ) {
			if ( $row->kind->isIndividual() || ! $row->lessonId ) {
				continue;
			}
			if ( null !== $row->continuedFromId ) {
				// Вторая дата темы — не отдельная тема, но её исходная строка убираться не должна.
				$continued[ $row->continuedFromId ] = true;
				continue;
			}
			$byLesson[ $row->lessonId ][] = $row;
		}

		$removed = 0;
		foreach ( $byLesson as $themes ) {
			if ( count( $themes ) < 2 ) {
				continue;
			}

			$weights = array();
			foreach ( $themes as $theme ) {
				$weights[ $theme->id ] = $this->keepWeight( $theme );
			}
			usort(
				$themes,
				static fn( GroupLessonDTO $a, GroupLessonDTO $b ): int => $weights[ $b->id ] <=> $weights[ $a->id ] ?: $a->position <=> $b->position
			);

			// Первая — остаётся, остальные удаляются, если это пустые копии.
			foreach ( array_slice( $themes, 1 ) as $copy ) {
				if ( isset( $continued[ $copy->id ] ) || null !== $copy->scheduledAt || $copy->isFact() || $copy->hasRecording() || ! $this->usage->isSafeToRemove( $copy->id ) ) {
					continue;
				}
				if ( $this->groupLessons->remove( $copy->id ) ) {
					++$removed;
				}
			}
		}

		return $removed;
	}

	/** Насколько строка достойна остаться из дублей: 2 — на дате или проведена, 1 — за ней данные учеников или запись занятия, 0 — пустая. */
	private function keepWeight( GroupLessonDTO $row ): int {
		if ( null !== $row->scheduledAt || $row->isFact() ) {
			return 2;
		}

		return ( $row->hasRecording() || $this->usage->hasEngagement( $row->id ) ) ? 1 : 0;
	}

	/**
	 * Меняет тему проведённого занятия местами с темой из пула («провели не ту тему»).
	 *
	 * Занятие остаётся как есть — дата, посещаемость, запись, кабинет, дополнительные работы;
	 * меняется только урок (тема). Решения и оценки учеников принадлежат теме и едут вместе с ней:
	 * прежняя тема уходит в пул со своими сдачами, прогрессом и попытками, а на занятие переходят
	 * данные новой темы (если по ней что-то уже было). Прежняя тема в пуле скрывается как будущая,
	 * на занятии открывается новая. Снимок работ занятия пересобирается по новому уроку.
	 *
	 * Тема-продолжение (две даты) — нельзя: части темы обязаны оставаться одним уроком.
	 *
	 * @param int $placedId    ID занятия на дате (обычно уже проведённого)
	 * @param int $poolId      ID строки пула (тема без даты), которая заменит тему занятия
	 * @param int $actorUserId Автор изменения
	 *
	 * @return string[] Предупреждения (напр. сколько учеников переехало вместе с темой)
	 *
	 * @throws \InvalidArgumentException Если замена невозможна
	 */
	public function swapTopic( int $placedId, int $poolId, int $actorUserId, ?string $expectedDate = null, ?int $expectedLessonId = null, ?int $expectedPoolLessonId = null ): array {
		$placed = $this->groupLessons->find( $placedId );
		$pool   = $this->groupLessons->find( $poolId );
		if ( ! $placed || ! $pool || $placed->groupId !== $pool->groupId ) {
			throw new \InvalidArgumentException( 'Занятие или тема не найдены в этой группе.' );
		}
		if ( ( null !== $expectedDate && $expectedDate !== $placed->scheduledAt )
			|| ( null !== $expectedLessonId && $expectedLessonId !== $placed->lessonId )
			|| ( null !== $expectedPoolLessonId && $expectedPoolLessonId !== $pool->lessonId ) ) {
			throw new \InvalidArgumentException( 'Расписание изменилось. Обновите календарь.' );
		}
		// В новом КТП замена относится только к плану; прежний служебный способ исправления факта не меняем.
		if ( null !== $expectedDate && ( $expectedDate <= current_time( 'mysql' ) || LessonStatus::Scheduled !== LessonStatus::fromValueOrDefault( $placed->status ) || $placed->isFact() || $placed->hasRecording() || null !== $placed->openedAt ) ) {
			throw new \InvalidArgumentException( 'Открытое или проведённое занятие нельзя заменить.' );
		}
		$this->assertOrdinaryGroup( $placed->groupId );
		if ( null === $placed->scheduledAt || null !== $pool->scheduledAt || $pool->isFact() ) {
			throw new \InvalidArgumentException( 'Заменить можно тему занятия на дате темой из пула без даты.' );
		}
		if ( $placed->kind->isIndividual() || $pool->kind->isIndividual() ) {
			throw new \InvalidArgumentException( 'В индивидуальных занятиях тема меняется в самом занятии.' );
		}
		if ( ! $placed->lessonId || ! $pool->lessonId ) {
			throw new \InvalidArgumentException( 'У занятия или темы нет урока.' );
		}
		foreach ( array( $placed, $pool ) as $row ) {
			if ( null !== $row->continuedFromId || $this->hasContinuation( $row ) ) {
				throw new \InvalidArgumentException( 'Тема разбита на две даты — сначала уберите продолжение.' );
			}
		}

		$warnings    = array();
		$movedOut    = $this->groupLessons->countLearningStudents( $placedId );
		$movedIn     = $this->groupLessons->countLearningStudents( $poolId );
		$oldLessonId = $placed->lessonId;

		if ( $movedOut > 0 ) {
			$warnings[] = sprintf( 'Решения и оценки %d уч. по прежней теме ушли в пул вместе с ней', $movedOut );
		}
		if ( $movedIn > 0 ) {
			$warnings[] = sprintf( 'Решения и оценки %d уч. по новой теме перешли на занятие', $movedIn );
		}

		$swap = function ( array $firstExtras = array(), array $secondExtras = array(), bool $strict = false ) use ( $placedId, $poolId, $placed, $pool, $oldLessonId, $expectedDate ): void {
			if ( $strict && ( $this->groupLessons->find( $placedId ) != $placed || $this->groupLessons->find( $poolId ) != $pool ) ) {
				throw new \RuntimeException( 'Занятия изменились во время переноса; повторите действие.' );
			}
			if ( null !== $expectedDate ) {
				$this->assertFutureTopicReplacement( $placed, $pool, $strict );
			}
			$firstSaved = $this->groupLessons->setLessonId( $placedId, $pool->lessonId );
			$secondSaved = $this->groupLessons->setLessonId( $poolId, $oldLessonId );
			if ( $strict && ( ! $firstSaved || ! $secondSaved ) ) {
				throw new \RuntimeException( 'Не удалось перенести темы.' );
			}
			if ( $strict ) {
				$this->groupLessons->swapLearningDataForTopics( $placedId, $poolId, $firstExtras, $secondExtras );
				if ( ! $this->groupLessons->setExtraWorkIds( $placedId, $firstExtras ) || ! $this->groupLessons->setExtraWorkIds( $poolId, $secondExtras ) ) {
					throw new \RuntimeException( 'Не удалось сохранить дополнительные работы.' );
				}
			} else {
				$this->groupLessons->swapLearningData( $placedId, $poolId );
			}

			// Открытое занятие хранит снимок работ урока: после смены темы он описывает новый урок.
			if ( $placed->isPublished() ) {
				$saved = $this->groupLessons->setWorkIdsSnapshot( $placedId, $this->lessonManager->get( $pool->lessonId )?->workIds() ?? array() );
				if ( $strict && ! $saved ) {
					throw new \RuntimeException( 'Не удалось сохранить работы занятия.' );
				}
			}
			// Прежняя тема снова будущая: в пуле она скрыта, пока не встанет на занятие.
			$saved = $this->groupLessons->setVisibility( $poolId, 'hidden', null );
			if ( $strict && ! $saved ) {
				throw new \RuntimeException( 'Не удалось скрыть тему в пуле.' );
			}
			if ( $pool->isPublished() ) {
				$saved = $this->groupLessons->setWorkIdsSnapshot( $poolId, $this->lessonManager->get( $oldLessonId )?->workIds() ?? array() );
				if ( $strict && ! $saved ) {
					throw new \RuntimeException( 'Не удалось сохранить работы темы.' );
				}
			}
		};
		if ( $this->captureRankingAssignments && ! $this->rankingSwap ) {
			throw new \RuntimeException( 'Перенос истории рейтинга недоступен.' );
		}
		if ( $this->captureRankingAssignments ) {
			$this->rankingSwap->swap( $placed, $pool, $this->lessonManager->get( $oldLessonId )?->workIds() ?? array(), $this->lessonManager->get( $pool->lessonId )?->workIds() ?? array(), static fn( array $a, array $b ) => $swap( $a, $b, true ) );
		} else {
			$this->inTransaction( $swap );
		}

		// Прежняя тема вернулась в пул, где могла уже лежать пустая копия того же урока (след смены курса): двух одинаковых не оставляем.
		// Снимок назначений сам по себе ещё не считается учебной активностью в гарде
		// удаления: до поддержки снимков в гарде нельзя удалять строку с историей.
		if ( ! $this->captureRankingAssignments ) {
			$this->removeDuplicateTopics( $placed->groupId );
		}

		$this->events->lessonChanged( $placed->groupId, $placedId, $actorUserId );

		return $warnings;
	}

	/** Проверяем актуальную программу перед записью (в том числе после ожидания блокировки). */
	private function assertFutureTopicReplacement( GroupLessonDTO $placed, GroupLessonDTO $pool, bool $forUpdate ): void {
		if ( $placed->lessonId === $pool->lessonId || $pool->hasRecording() || null !== $pool->openedAt
			|| LessonStatus::Scheduled !== LessonStatus::fromValueOrDefault( $pool->status ) ) {
			throw new \InvalidArgumentException( 'Эта тема недоступна для нового назначения.' );
		}
		foreach ( $this->groupLessons->listByGroup( $placed->groupId, $forUpdate ) as $other ) {
			if ( $other->id === $placed->id || $other->id === $pool->id || $other->kind->isIndividual() ) {
				continue;
			}
			if ( $other->continuedFromId === $placed->id || $other->continuedFromId === $pool->id ) {
				throw new \InvalidArgumentException( 'Тема разбита на две даты — сначала уберите продолжение.' );
			}
			if ( null === $other->scheduledAt || LessonStatus::fromValueOrDefault( $other->status )->freesSlot() ) {
				continue;
			}
			if ( $other->scheduledAt === $placed->scheduledAt ) {
				throw new \InvalidArgumentException( 'У занятия несколько тем. Сначала снимите лишнюю тему с расписания.' );
			}
			if ( $other->lessonId === $pool->lessonId ) {
				throw new \InvalidArgumentException( 'Эта тема уже назначена группе. Обновите календарь.' );
			}
		}
	}

	/** Есть ли у строки продолжение в программе группы. */
	private function hasContinuation( GroupLessonDTO $row ): bool {
		foreach ( $this->groupLessons->listByGroup( $row->groupId ) as $other ) {
			if ( $other->continuedFromId === $row->id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Строка программы по ID.
	 *
	 * @param int $groupLessonId ID строки
	 */
	public function getProgramRow( int $groupLessonId ): ?GroupLessonDTO {
		return $this->groupLessons->find( $groupLessonId );
	}

	/**
	 * Программа группы: строки + тема и предмет привязанного урока.
	 * Индивидуальные занятия в программу не входят (D3).
	 *
	 * @param int $groupId ID группы
	 *
	 * @return array{row: GroupLessonDTO, topic: string, subject: string}[]
	 */
	public function getProgram( int $groupId ): array {
		$result = array();

		foreach ( $this->groupLessons->listByGroup( $groupId ) as $row ) {
			if ( $row->kind->isIndividual() ) {
				continue;
			}

			$lesson   = $row->lessonId ? $this->lessonManager->get( $row->lessonId ) : null;
			$result[] = array(
				'row'     => $row,
				'topic'   => $lesson?->topic ?? '',
				'subject' => $lesson?->subjectKey ?? '',
			);
		}

		return $result;
	}

	/**
	 * Аннотирует темы номером/частью с учётом продолжений (T12.6, D14): пара
	 * origin+continuation получает ОБЩИЙ `n` и части «1/2 · 2/2» — КТП считает
	 * их одной темой. Порядок исходного списка (по `position`) сохраняется.
	 * Продолжение с отсутствующим (удалённым) оригиналом трактуется как
	 * самостоятельная тема (без падения). Если у темы по ошибке несколько продолжений
	 * (старые данные до защиты от повторов), части нумеруются подряд: «1/3 · 2/3 · 3/3»,
	 * и каждое можно убрать — ни одна строка не пропадает из программы.
	 *
	 * @param array<int,array{row: GroupLessonDTO, topic: string, subject: string}> $entries Строки программы
	 *
	 * @return array<int,array{row: GroupLessonDTO, topic: string, subject: string, n:int, part:int, totalParts:int}>
	 */
	public function numberThemes( array $entries ): array {
		$existingIds = array();
		foreach ( $entries as $entry ) {
			$existingIds[ $entry['row']->id ] = true;
		}

		$continuationsByOriginId = array();
		foreach ( $entries as $entry ) {
			$parentId = $entry['row']->continuedFromId;
			if ( null !== $parentId && isset( $existingIds[ $parentId ] ) ) {
				$continuationsByOriginId[ $parentId ][] = $entry;
			}
		}

		$numbered = array(); // row id => annotated entry
		$n        = 0;
		foreach ( $entries as $entry ) {
			$parentId = $entry['row']->continuedFromId;
			// Продолжение с существующим оригиналом — аннотируется вместе с ним ниже.
			if ( null !== $parentId && isset( $existingIds[ $parentId ] ) ) {
				continue;
			}
			++$n;
			$continuations = $continuationsByOriginId[ $entry['row']->id ] ?? array();
			$total         = 1 + count( $continuations );

			$entry['n']                    = $n;
			$entry['part']                 = 1;
			$entry['totalParts']           = $total;
			$numbered[ $entry['row']->id ] = $entry;

			foreach ( $continuations as $i => $continuation ) {
				$continuation['n']                    = $n;
				$continuation['part']                 = $i + 2;
				$continuation['totalParts']           = $total;
				$numbered[ $continuation['row']->id ] = $continuation;
			}
		}

		$ordered = array();
		foreach ( $entries as $entry ) {
			$ordered[] = $numbered[ $entry['row']->id ];
		}

		return $ordered;
	}

	/**
	 * Опубликована ли (заблокирована) КТП группы (T1.8): после публикации
	 * структура и расписание программы недоступны для правок.
	 *
	 * @param int $groupId ID группы
	 */
	public function isProgramLocked( int $groupId ): bool {
		$group = $this->groups->findById( $groupId );

		// Индивидуальную группу публикацией не блокируем: расписание в ней меняется постоянно.
		return (bool) ( $group && ! empty( $group->program_locked_at ) && ! $this->isIndividualGroup( $groupId ) );
	}

	/**
	 * Индивидуальная группа (`access_mode = 'individual'`): занятия ставятся вручную, публикации КТП нет.
	 *
	 * @param int $groupId ID группы
	 */
	public function isIndividualGroup( int $groupId ): bool {
		$group = $this->groups->findById( $groupId );

		return null !== $group && \Inc\Enums\Course\AccessMode::Individual === \Inc\Enums\Course\AccessMode::fromValueOrDefault( (string) ( $group->access_mode ?? '' ) );
	}

	/**
	 * Дата публикации КТП или null.
	 *
	 * @param int $groupId ID группы
	 */
	public function programLockedAt( int $groupId ): ?string {
		$group = $this->groups->findById( $groupId );

		return $group && ! empty( $group->program_locked_at ) ? (string) $group->program_locked_at : null;
	}

	/**
	 * Публикует КТП: фиксирует дату блокировки и логирует (T1.8).
	 *
	 * @param int $groupId     ID группы
	 * @param int $actorUserId Автор изменения
	 *
	 * @return void
	 */
	public function publishProgram( int $groupId, int $actorUserId ): void {
		$this->assertOrdinaryGroup( $groupId );
		if ( $this->isIndividualGroup( $groupId ) ) {
			throw new \InvalidArgumentException( 'В индивидуальной группе КТП не публикуется: занятия видны ученику сразу.' );
		}

		$this->groups->setProgramLocked( $groupId, current_time( 'mysql' ) );
		$this->events->groupChanged( $groupId, $actorUserId );
	}

	/**
	 * Снимает публикацию КТП: возвращает возможность правок (T1.8).
	 *
	 * @param int $groupId     ID группы
	 * @param int $actorUserId Автор изменения
	 *
	 * @return void
	 */
	public function unpublishProgram( int $groupId, int $actorUserId ): void {
		$this->assertOrdinaryGroup( $groupId );
		$this->groups->setProgramLocked( $groupId, null );
		$this->events->groupChanged( $groupId, $actorUserId );
	}

	/**
	 * Предмет урока банка (для события) — null, если урок не привязан/удалён.
	 *
	 * @param int|null $lessonId ID урока
	 */
	private function subjectOf( ?int $lessonId ): ?string {
		return $lessonId ? $this->lessonManager->get( $lessonId )?->subjectKey : null;
	}
	private function assertOrdinaryGroup( int $groupId ): void {
		if ( (int) ( $this->groups->findById( $groupId )->self_paced_course_id ?? 0 ) > 0 ) {
			throw new \InvalidArgumentException( 'Программа самостоятельного курса изменяется через конструктор курса.' );
		}
	}

}
