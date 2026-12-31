<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\GroupLessonInputDTO;
use Inc\DTO\Course\CourseDTO;
use Inc\DTO\Log\Events\LearningEvent;
use Inc\Enums\Course\AccessMode;
use Inc\Enums\Course\AssignmentPolicy;
use Inc\Enums\Course\LessonVisibility;
use Inc\Enums\Log\LogEvent;
use Inc\Enums\Profile\NotificationType;
use Inc\Enums\Wp\PageRoutes;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Group\ProgramCompositionService;
use Inc\Services\Group\ScheduleEventPublisher;
use Inc\Services\Profile\NotificationService;

class CourseAssignmentService {

	public function __construct(
		private readonly CourseManager               $courseManager,
		private readonly GroupsRepository            $groups,
		private readonly GroupLessonRepository       $groupLessons,
		private readonly LogEventDispatcherInterface $dispatcher,
		private readonly LessonManager               $lessonManager,
		private readonly ClockInterface              $clock,
		private readonly OpenCourseValidator         $openCourseValidator,
		private readonly GroupLessonUsageGuard       $usageGuard,
		private readonly ScheduleEventPublisher      $events,
		private readonly NotificationService         $notifications,
		private readonly ProgramCompositionService   $program,
	) {}

	/**
	 * Курсы предмета группы для пикера назначения в КТП (Эпик 11 T11.1).
	 *
	 * @return array<int, array{id:int, title:string}>
	 */
	public function coursesForGroup( int $groupId ): array {
		$group = $this->groups->findById( $groupId );
		if ( ! $group || ! TeacherSubjectsService::allowsSubject( get_current_user_id(), (string) $group->subject_key ) ) {
			return array();
		}
		return array_map(
			static fn( $course ): array => array( 'id' => $course->id, 'title' => $course->title ),
			array_values( array_filter( $this->courseManager->getBankBySubject( (string) $group->subject_key ), fn( $course ): bool => 0 === $this->courseManager->onlineSource( $course->id ) ) )
		);
	}

	/**
	 * Снапшотит уроки курса в программу группы.
	 *
	 * Урок, который в программе уже есть, второй строкой не добавляется (как и в {@see syncCourseLessons()}):
	 * при замене курса проведённые занятия остаются в КТП, и общие для двух курсов уроки иначе повторились бы
	 * пустой копией в «Темах курса». Заодно убираются пустые дубли, оставшиеся от прежних назначений.
	 *
	 * @param AssignmentPolicy $policy Append — дописать; Replace — заменить (удаляет текущие строки без данных учеников).
	 * @return int  Число добавленных строк.
	 */
	public function assign( int $groupId, int $courseId, int $actorUserId, AssignmentPolicy $policy = AssignmentPolicy::Append, bool $recordAssignment = true, ?int $expectedCourseId = null, bool $withinCourseTransaction = false ): int {
		if ( ! $this->courseManager->get( $courseId ) ) {
			throw new \InvalidArgumentException( 'Группа или курс не найдены.' );
		}
		$operation = fn(): array => $this->assignRows( $groupId, $courseId, $actorUserId, $policy, $expectedCourseId );
		$result = $withinCourseTransaction ? $operation() : $this->groups->withCourseTransaction( $courseId, $operation );
		if ( $recordAssignment ) {
			$this->dispatcher->dispatch(
				LogEvent::CourseAssigned,
				new LearningEvent(
					event       : LogEvent::CourseAssigned,
					actorUserId : $actorUserId,
					subjectKey  : $result['subject'],
					groupId     : $groupId,
					entityType  : 'course',
					entityId    : (string) $courseId,
				)
			);
		}
		return $result['added'];
	}

	/** Internal delivery preparation, called inside the online course transaction. */
	public function prepareOnlineDelivery( int $groupId, int $courseId, int $actorUserId ): int {
		return $this->assignRows( $groupId, $courseId, $actorUserId, AssignmentPolicy::Append, $courseId, true )['added'];
	}

	private function assignRows( int $groupId, int $courseId, int $actorUserId, AssignmentPolicy $policy, ?int $expectedCourseId, bool $onlineDelivery = false ): array {
		$group  = $this->groups->findById( $groupId, true );
		$course = $this->courseManager->get( $courseId, true );

		if ( ! $group || ! $course ) {
			throw new \InvalidArgumentException( 'Группа или курс не найдены.' );
		}
		$isOnline = $this->courseManager->onlineSource( $courseId ) > 0;
		if ( $onlineDelivery ) {
			if ( ! $isOnline || 'draft' !== $course->status || $course->selfPacedEnabled || 'open' !== ( $group->access_mode ?? '' )
				|| ! empty( $group->is_shared ) || ! empty( $group->deleted_at ) || (int) ( $group->self_paced_course_id ?? 0 ) !== $courseId
				|| (int) ( $group->course_id ?? 0 ) !== $courseId || ( $course->serviceGroupId > 0 && $course->serviceGroupId !== $groupId ) ) {
				throw new \InvalidArgumentException( 'Онлайн-программа не связана со своей служебной группой.' );
			}
		} elseif ( $isOnline ) {
			throw new \InvalidArgumentException( 'Онлайн-программа не назначается учебной группе.' );
		}
		if ( null !== $expectedCourseId && ( (int) ( $group->course_id ?? 0 ) !== $expectedCourseId || ! empty( $group->deleted_at ) || ! empty( $group->program_locked_at ) ) ) {
			throw new \InvalidArgumentException( 'Назначение группы изменилось. Обновите страницу и повторите.' );
		}
		if ( (int) ( $group->self_paced_course_id ?? 0 ) > 0 && (int) $group->self_paced_course_id !== $courseId ) {
			throw new \InvalidArgumentException( 'Служебная группа закреплена за своим самостоятельным курсом.' );
		}
		if ( $course->subjectKey !== $group->subject_key || ! TeacherSubjectsService::allowsSubject( $actorUserId, $course->subjectKey ) ) {
			throw new \InvalidArgumentException( 'Курс принадлежит другому предмету.' );
		}

		$openMode = $this->isOpenGroup( $group );

		if ( AssignmentPolicy::Replace === $policy ) {
			$this->removeSafeRows( $groupId );
		}

		// Уроки, уже стоящие в программе (после замены — только строки с данными учеников).
		$present = array();
		foreach ( $this->programRows( $groupId ) as $row ) {
			$present[ (int) $row->lessonId ] = true;
		}

		$position = $this->groupLessons->nextPosition( $groupId );
		$added    = 0;
		foreach ( $course->lessonIds() as $lessonId ) {
			if ( isset( $present[ (int) $lessonId ] ) ) {
				continue;
			}
			$this->groupLessons->add( $this->programRow( $groupId, $lessonId, $position, $actorUserId, $openMode ) );
			$present[ (int) $lessonId ] = true;
			$position++;
			$added++;
		}

		$this->program->removeDuplicateTopics( $groupId, true );

		if ( ! $this->groups->update( $groupId, array( 'course_id' => $courseId ) ) ) {
			throw new \RuntimeException( 'Не удалось связать курс с группой.' );
		}

		return array( 'added' => $added, 'subject' => $course->subjectKey );
	}

	/**
	 * Предупреждения самопроверки для открытой группы (D-C) — назначение курса без
	 * автопроверяемого контента больше НЕ блокируется (ручная проверка в открытой
	 * группе не критична — там просто некому её сделать), но админ/учитель должен
	 * увидеть, в каких уроках есть такие задачи. Пустой массив — группа не открытая
	 * или проблем нет.
	 *
	 * @return string[]
	 */
	public function warningsFor( int $groupId, int $courseId ): array {
		$group  = $this->groups->findById( $groupId );
		$course = $this->courseManager->get( $courseId );
		if ( ! $group || ! $course || ! $this->isOpenGroup( $group ) ) {
			return array();
		}

		return $this->openCourseValidator->problems( $course );
	}

	/**
	 * НБ-7: доставляет НОВЫЕ уроки курса в КТП уже назначенных групп — курс
	 * живой, КТП всегда повторяет его состав.
	 *
	 * Урок встаёт в программу туда же, где стоит в курсе: сразу за последней
	 * строкой предыдущего урока курса (с учётом продолжений темы), а не в конец.
	 * Новый урок остаётся без даты в банке тем для ручного размещения.
	 *
	 * Опубликованные (заблокированные) КТП синхронизируются тоже: публикация
	 * запрещает ручные правки плана, но не доставку изменений курса (T1.8).
	 * Открытая группа получает только опубликованные уроки — строка там сразу
	 * открыта ученикам; черновик доедет, когда его опубликуют.
	 *
	 * @return int Число добавленных строк group_lessons.
	 */
	public function syncCourseLessons( int $courseId, int $actorUserId ): int {
		return $this->synchronizeCourse( $courseId, $actorUserId, false )['added'];
	}

	/** The same course row serializes structure writes and delivery/reconciliation. */
	private function synchronizeCourse( int $courseId, int $actorUserId, bool $reconcile ): array {
		if ( ! $this->courseManager->get( $courseId ) ) {
			return array( 'added' => 0, 'removed' => 0 );
		}
		$changes = $this->groups->withCourseTransaction( $courseId, function () use ( $courseId, $actorUserId, $reconcile ): array {
			$course = $this->courseManager->get( $courseId, true );
			if ( ! $course ) {
				return array( 'new' => array(), 'removed' => array(), 'duplicates' => 0, 'subject' => '' );
			}
			$groups = $this->groups->findByCourse( $courseId, true );
			$new = $this->syncCourseRows( $course, $groups, $actorUserId );
			$removed = $reconcile ? $this->removeOrphanCourseLessons( $course, $groups ) : array();
			$duplicates = 0;
			if ( $reconcile ) {
				foreach ( $groups as $group ) {
					$duplicates += $this->program->removeDuplicateTopics( (int) $group->id, true );
				}
			}
			return array( 'new' => $new, 'removed' => $removed, 'duplicates' => $duplicates, 'subject' => $course->subjectKey );
		} );
		// External hooks and notifications must run only after successful commit.
		foreach ( $changes['new'] as [ $groupId, $lessonId ] ) {
			$this->events->lessonAdded( $groupId, $lessonId, $changes['subject'], $actorUserId );
			$this->notifyProgramUpdated( $groupId, added: 1 );
		}
		foreach ( $changes['removed'] as $groupId ) {
			$this->notifyProgramUpdated( $groupId, removed: 1 );
		}
		return array( 'added' => count( $changes['new'] ), 'removed' => count( $changes['removed'] ) + $changes['duplicates'] );
	}

	private function syncCourseRows( CourseDTO $course, array $groups, int $actorUserId ): array {
		$courseLessonIds = array_map( 'intval', $course->lessonIds() );
		if ( empty( $courseLessonIds ) ) {
			return array();
		}

		$added = array();
		foreach ( $groups as $group ) {
			$groupId  = (int) $group->id;
			$openMode = $this->isOpenGroup( $group );
			$rows     = $this->programRows( $groupId );

			foreach ( $courseLessonIds as $index => $lessonId ) {
				if ( $this->rowsOfLesson( $rows, $lessonId ) ) {
					continue;
				}
				if ( $openMode && ! $this->lessonManager->isPublished( $lessonId ) ) {
					continue;
				}

				$position = $this->insertPosition( $groupId, $rows, $courseLessonIds, $index );
				$this->groupLessons->shiftPositions( $groupId, $position );
				$this->groupLessons->add( $this->programRow( $groupId, $lessonId, $position, $actorUserId, $openMode ) );

				$rows = $this->programRows( $groupId );
				$added[] = array( $groupId, $lessonId );
			}
		}

		return $added;
	}

	/**
	 * Позиция вставки урока курса в программу: за последней строкой ближайшего
	 * предыдущего урока курса, уже стоящего в программе; нет такого — перед
	 * первой строкой ближайшего следующего; нет и его — в конец.
	 *
	 * @param GroupLessonDTO[] $rows            Групповые строки программы
	 * @param int[]            $courseLessonIds Уроки курса по порядку
	 */
	private function insertPosition( int $groupId, array $rows, array $courseLessonIds, int $index ): int {
		for ( $i = $index - 1; $i >= 0; $i-- ) {
			$prev = $this->rowsOfLesson( $rows, $courseLessonIds[ $i ] );
			if ( $prev ) {
				return max( array_map( static fn( GroupLessonDTO $r ): int => $r->position, $prev ) ) + 1;
			}
		}

		$count = count( $courseLessonIds );
		for ( $i = $index + 1; $i < $count; $i++ ) {
			$next = $this->rowsOfLesson( $rows, $courseLessonIds[ $i ] );
			if ( $next ) {
				return min( array_map( static fn( GroupLessonDTO $r ): int => $r->position, $next ) );
			}
		}

		return $this->groupLessons->nextPosition( $groupId );
	}

	/**
	 * Групповые строки программы (индивидуальные занятия к курсу не относятся,
	 * даже если к ним привязан урок курса).
	 *
	 * @return GroupLessonDTO[]
	 */
	private function programRows( int $groupId ): array {
		return array_values( array_filter(
			$this->groupLessons->listByGroup( $groupId, true, true ),
			static fn( GroupLessonDTO $r ): bool => ! $r->kind->isIndividual()
		) );
	}

	/**
	 * @param GroupLessonDTO[] $rows
	 *
	 * @return GroupLessonDTO[]
	 */
	private function rowsOfLesson( array $rows, int $lessonId ): array {
		return array_values( array_filter(
			$rows,
			static fn( GroupLessonDTO $r ): bool => (int) $r->lessonId === $lessonId
		) );
	}

	/**
	 * D17.3: полная синхронизация КТП групп с составом курса — дописать недостающие
	 * уроки ({@see syncCourseLessons()}) И удалить осиротевшие строки доставки для
	 * уроков, которых больше нет в курсе. Удаляем ТОЛЬКО строки без вовлечённости
	 * ученика (guard) — иначе за строкой стоят данные журнала (реально проведённый
	 * урок), и её нельзя трогать.
	 *
	 * Вызывается при сохранении структуры курса (урок убрали из курса) — чинит
	 * ложный блок удаления и фантомный урок в КТП/журнале.
	 *
	 * @return array{added: int, removed: int}
	 */
	public function reconcileCourseLessons( int $courseId, int $actorUserId ): array {
		return $this->synchronizeCourse( $courseId, $actorUserId, true );
	}

	/**
	 * Удаляет осиротевшие строки доставки: уроки, которых больше нет в курсе, из
	 * КТП групп этого курса (включая опубликованные) — только строки без
	 * вовлечённости: за строкой с данными журнала стоит проведённый урок.
	 *
	 * @return int[] Группы удалённых строк для уведомлений после коммита.
	 */
	private function removeOrphanCourseLessons( CourseDTO $course, array $groups ): array {
		$courseLessonIds = array_flip( array_map( 'intval', $course->lessonIds() ) );

		$removed = array();
		foreach ( $groups as $group ) {
			$rows = $this->groupLessons->listByGroup( (int) $group->id, true, true );
			$continued = array_column( $rows, 'continuedFromId' );
			foreach ( $rows as $row ) {
				$lessonId = (int) ( $row->lessonId ?? 0 );
				if ( $lessonId <= 0 || $row->kind->isIndividual() ) {
					continue; // индивидуальные/безурочные строки — не из курса.
				}
				if ( isset( $courseLessonIds[ $lessonId ] ) ) {
					continue; // урок всё ещё в курсе — это реальная доставка.
				}
				// Catalogue changes must not erase a scheduled meeting or legacy continuation.
				if ( null !== $row->scheduledAt || $row->isFact() || $row->hasRecording() || null !== $row->continuedFromId || in_array( $row->id, $continued, true ) || ( ! $this->isOpenGroup( $group ) && null !== $row->openedAt ) ) {
					continue;
				}
				if ( ! $this->usageGuard->isSafeToRemove( (int) $row->id ) ) {
					continue; // за строкой есть данные журнала — не трогаем.
				}
				if ( $this->groupLessons->remove( (int) $row->id ) ) {
					$removed[] = (int) $group->id;
				}
			}
		}

		return $removed;
	}

	/**
	 * Преподавателю группы — курс изменился, КТП подтянула изменения. Одна
	 * накопительная плитка на группу в день: курс правят урок за уроком.
	 */
	private function notifyProgramUpdated( int $groupId, int $added = 0, int $removed = 0 ): void {
		$teacherUserId = $this->notifications->groupTeacherUserId( $groupId );
		if ( null === $teacherUserId ) {
			return;
		}

		$this->notifications->pushAccumulated(
			$teacherUserId,
			NotificationType::ProgramUpdated,
			sprintf( 'program:%d:%s', $groupId, substr( $this->clock->now(), 0, 10 ) ),
			array( 'added' => $added, 'removed' => $removed ),
			array( 'group_name' => $this->notifications->groupName( $groupId ) ),
			(string) add_query_arg( array( 'screen' => 'ktp' ), PageRoutes::UserProfile->url() ),
			$groupId
		);
	}

	/**
	 * Замена курса убирает из программы только строки без данных учеников:
	 * занятия с посещаемостью, прогрессом, сдачами и попытками остаются в КТП
	 * и журнале — это отчётность, а не план. Индивидуальные занятия к курсу не
	 * относятся и не трогаются.
	 */
	private function removeSafeRows( int $groupId ): void {
		foreach ( $this->programRows( $groupId ) as $row ) {
			if ( $this->usageGuard->isSafeToRemove( $row->id ) ) {
				$this->groupLessons->remove( $row->id );
			}
		}
	}

	private function isOpenGroup( object $group ): bool {
		return AccessMode::Open === AccessMode::fromValueOrDefault( (string) ( $group->access_mode ?? '' ) );
	}

	/**
	 * Строка программы для снапшота урока.
	 *
	 * Открытая группа (Эпик 15): строка создаётся сразу опубликованной —
	 * visibility=open + copy-on-publish снапшот работ + opened_at, без даты
	 * занятия (scheduled_at=NULL гейт трактует как «доступно сразу»).
	 */
	private function programRow( int $groupId, int $lessonId, int $position, int $actorUserId, bool $openMode ): GroupLessonInputDTO {
		if ( ! $openMode ) {
			return new GroupLessonInputDTO(
				groupId         : $groupId,
				lessonId        : $lessonId,
				position        : $position,
				createdByUserId : $actorUserId,
			);
		}

		$lesson = $this->lessonManager->get( $lessonId );

		return new GroupLessonInputDTO(
			groupId         : $groupId,
			lessonId        : $lessonId,
			position        : $position,
			workIdsSnapshot : $lesson?->workIds() ?? array(),
			visibility      : LessonVisibility::Open->value,
			openedAt        : $this->clock->now(),
			createdByUserId : $actorUserId,
		);
	}
}
