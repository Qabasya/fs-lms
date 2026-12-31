<?php

declare( strict_types=1 );

namespace Inc\Services\Group;

use Inc\Enums\Course\AccessMode;
use Inc\Enums\Course\LessonStatus;
use Inc\Enums\Wp\PageRoutes;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Course\CourseManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Services\Course\EffectiveTeacherResolver;
use Inc\Services\Course\RoomAvailabilityService;

/**
 * Class GroupCalendarService
 *
 * Представление КТП группы для фронта: темы с датами, кабинетами, преподавателями
 * и состоянием публикации + подбор свободных кабинетов под слот.
 *
 * @package Inc\Services\Group
 *
 * Только чтение: изменяют программу {@see ProgramCompositionService} и
 * {@see LessonScheduleService}.
 */
readonly class GroupCalendarService {

	/**
	 * @param GroupsRepository          $groups           Группы
	 * @param RoomRepository            $rooms            Кабинеты
	 * @param RoomAvailabilityService   $roomAvailability Занятость кабинетов
	 * @param SessionCalendarService    $calendar         Метаданные периода и слотов
	 * @param EffectiveTeacherResolver  $effectiveTeacher Эффективный преподаватель занятия
	 * @param ProgramCompositionService $program          Состав и нумерация тем
	 * @param LessonManager             $lessonManager    Статус публикации уроков курса
	 * @param IndividualLessonService   $individual       Дополнительные занятия для части группы (карточки календаря)
	 * @param CourseManager             $courses          Порядок уроков курса
	 * @param GroupLessonRepository     $groupLessons     Выборка встреч за один день
	 */
	public function __construct(
		private GroupsRepository          $groups,
		private RoomRepository            $rooms,
		private RoomAvailabilityService   $roomAvailability,
		private SessionCalendarService    $calendar,
		private EffectiveTeacherResolver  $effectiveTeacher,
		private ProgramCompositionService $program,
		private LessonManager             $lessonManager,
		private IndividualLessonService   $individual,
		private CourseManager             $courses,
		private GroupLessonRepository     $groupLessons,
	) {}

	/**
	 * Свободные кабинеты для группы в окне занятия (T11.3): фильтр по предмету группы
	 * + отсутствие конфликта времени. Конец окна — `$end` или +60 мин от начала.
	 *
	 * @param string      $start Начало окна 'Y-m-d H:i:s'
	 * @param string|null $end   Конец окна (опц.)
	 * @param bool        $shared Дополнительное занятие: кабинет можно делить с другими занятиями, исключены лишь занятые экзаменом
	 *
	 * @return array<int, array{id:int, name:string}>
	 */
	public function freeRoomsForGroup( int $groupId, string $start, ?string $end = null, bool $shared = false ): array {
		if ( (int) ( $this->groups->findById( $groupId )->self_paced_course_id ?? 0 ) > 0 ) {
			throw new \InvalidArgumentException( 'Самостоятельный курс не имеет расписания группы.' );
		}

		$group = $this->groups->findById( $groupId );
		if ( ! $group ) {
			return array();
		}

		$endWindow = ( $end && '' !== $end )
			? $end
			: ( new \DateTimeImmutable( $start ) )->modify( '+60 minutes' )->format( 'Y-m-d H:i:s' );

		return array_map(
			static fn( $room ): array => array( 'id' => $room->id, 'name' => $room->name ),
			$this->roomAvailability->listFreeRooms( $start, $endWindow, (string) $group->subject_key, 0, $shared )
		);
	}

	/** Вне экрана КТП шапке нужны только встречи сегодняшнего дня без содержания курса. */
	public function liveForToday( int $groupId ): array {
		$group = $this->groups->findById( $groupId );
		if ( ! $group || ! empty( $group->self_paced_course_id ) || AccessMode::Open->value === ( $group->access_mode ?? '' ) ) {
			return array();
		}
		$now = current_time( 'mysql' );
		$day = substr( $now, 0, 10 );
		return $this->liveWindows(
			$groupId,
			$this->groupLessons->listByGroupAndDay( $groupId, $day ),
			$this->calendar->generate( $groupId, $day ),
			$now
		);
	}

	/**
	 * Фактическое занятие замещает окно расписания. Отмена и запись также закрывают окно.
	 *
	 * @param \Inc\DTO\Course\GroupLessonDTO[] $rows
	 * @return array{now:int, lessons:array}
	 */
	private function liveWindows( int $groupId, array $rows, array $slots, string $now ): array {
		$day     = substr( $now, 0, 10 );
		$windows = array();
		$used    = array();
		foreach ( $rows as $row ) {
			$start = $row->scheduledAt;
			if ( ! $start || $row->kind->isIndividual() || ! str_starts_with( $start, $day ) ) {
				continue;
			}
			$used[ $start ] = true;
			if ( LessonStatus::fromValueOrDefault( $row->status )->freesSlot() || $row->isOver( $now ) ) {
				continue;
			}
			// Для старой пары тем предпочитаем основную карточку с материалами.
			if ( ! empty( $windows[ $start ]['player_url'] ) && ( $row->sessionHeadId || ! $row->lessonId ) ) {
				continue;
			}
			$windows[ $start ] = array(
				'scheduled_at'    => $start,
				'start'           => strtotime( $start ),
				'end'             => $row->endsAt ? strtotime( $row->endsAt ) : strtotime( $start ) + HOUR_IN_SECONDS,
				'player_url'      => $row->lessonId ? PageRoutes::LessonPlayer->lessonUrl( $groupId, $row->id ) : '',
				'group_lesson_id' => $row->id,
			);
		}
		foreach ( $slots as $slot ) {
			$start = $slot['scheduled_at'];
			if ( isset( $used[ $start ] ) || ! str_starts_with( $start, $day ) || $slot['ends_at'] <= $now ) {
				continue;
			}
			$windows[ $start ] = array(
				'scheduled_at'    => $start,
				'start'           => strtotime( $start ),
				'end'             => strtotime( $slot['ends_at'] ),
				'player_url'      => '',
				'group_lesson_id' => 0,
			);
		}
		ksort( $windows );
		return array( 'now' => strtotime( $now ), 'lessons' => array_values( $windows ) );
	}

	/**
	 * Календарь КТП группы: метаданные периода (даты занятий, выходные) + темы
	 * программы с их размещением. Если курс группе не назначен — assigned=false.
	 *
	 * @param int $groupId ID группы
	 *
	 * @return array{assigned:bool, course_id:int, period:?array, holidays:string[], lessonDays:string[], lessonTimes:array<string,string>, lessonSlots:array<string,string[]>, live:array, themes:array<int,array<string,mixed>>}
	 */
	public function getCalendar( int $groupId, bool $canTeach = true ): array {
		if ( (int) ( $this->groups->findById( $groupId )->self_paced_course_id ?? 0 ) > 0 ) {
			throw new \InvalidArgumentException( 'Самостоятельный курс не имеет расписания группы.' );
		}

		$group        = $this->groups->findById( $groupId );
		$open         = $group && AccessMode::Open === AccessMode::fromValueOrDefault( (string) ( $group->access_mode ?? '' ) );
		$meta         = $this->calendar->periodMeta( $groupId );
		// Эффективный кабинет темы (T11.2): кабинет занятия ?? основной кабинет группы.
		$groupRoomId = ( $group && ! empty( $group->room_id ) ) ? (int) $group->room_id : 0;
		$roomNames   = array();
		foreach ( $this->rooms->findAll() as $r ) {
			$roomNames[ $r->id ] = $r->name;
		}

		$entries    = $this->program->numberThemes( $this->program->getProgram( $groupId ) );
		$course = ! empty( $group->course_id ) ? $this->courses->get( (int) $group->course_id ) : null;
		$courseNumbers = $course?->lessonNumbers() ?? array();
		$courseOrder   = array_flip( array_keys( $courseNumbers ) );
		$supplementary = array();
		foreach ( $course?->modules ?? array() as $module ) {
			foreach ( $module->lessonIds as $lessonId ) {
				$supplementary[ $lessonId ] ??= $module->supplementary;
			}
		}
		$lessonDays = array_flip( $meta['lessonDays'] );
		// Индивидуальная группа: штатного расписания нет, любой день — обычный, «вне расписания» не бывает.
		$individual = $this->program->isIndividualGroup( $groupId );

		$now          = current_time( 'mysql' );
		$themes       = array();
		$teacherNames = array(); // кэш id→display_name.
		$slotCounts = array();
		$protectedSlots = array();
		$protectedOrigins = array();
		foreach ( $entries as $entry ) {
			$row = $entry['row'];
			if ( null === $row->scheduledAt || LessonStatus::fromValueOrDefault( $row->status )->freesSlot() ) {
				continue;
			}
			$slotCounts[ $row->scheduledAt ] = ( $slotCounts[ $row->scheduledAt ] ?? 0 ) + 1;
			if ( $row->isFact() || $row->hasRecording() || null !== $row->openedAt ) {
				$protectedSlots[ $row->scheduledAt ] = true;
				if ( null !== $row->continuedFromId ) {
					$protectedOrigins[ $row->continuedFromId ] = true;
				}
			}
		}
		foreach ( $entries as $entry ) {
			$row       = $entry['row'];
			$effRoomId = ! empty( $row->roomId ) ? (int) $row->roomId : $groupRoomId;
			// #16: эффективный преподаватель занятия (Эпик 5): override › замена › препод группы.
			$teacherId = $this->effectiveTeacher->forLesson( $row );
			if ( $teacherId && ! isset( $teacherNames[ $teacherId ] ) ) {
				$teacherNames[ $teacherId ] = get_userdata( $teacherId )->display_name ?? '';
			}
			// Вход в плеер курса (Этап 2, ★): урок с контентом (lesson_id) получает
			// ссылку в плеер teacher-режима — как player_url у ученика (LearnerService).
			$hasContent = null !== $row->lessonId && 0 !== $row->lessonId;
			// Этап 4: тема с датой на дне, которого нет в расписании группы — урок
			// вне расписания. Отдаём флагом, иначе на календаре неотличим от планового.
			$offSchedule = ! $individual && null !== $row->scheduledAt && ! isset( $lessonDays[ substr( (string) $row->scheduledAt, 0, 10 ) ] );
			$canMove = $individual || ( ! $row->isFact() && ! $row->hasRecording() && null === $row->openedAt
				&& ! isset( $protectedSlots[ $row->scheduledAt ?? '' ] ) && ! isset( $protectedOrigins[ $row->id ] ) );
			$themes[]   = array(
				'group_lesson_id' => $row->id,
				'lesson_id'       => $row->lessonId,
				'course_order'    => $courseOrder[ $row->lessonId ?? 0 ] ?? null,
				'supplementary'   => $supplementary[ $row->lessonId ?? 0 ] ?? false,
				'n'               => $courseNumbers[ $row->lessonId ?? 0 ] ?? $entry['n'],
				// T12.6 (D14): часть темы (1/2, 2/2) — origin+continuation считаются одной темой.
				'part'            => $entry['part'],
				'total_parts'     => $entry['totalParts'],
				'topic'           => $entry['topic'],
				'scheduled_at'    => $row->scheduledAt,
				'ends_at'         => $row->endsAt,
				'is_pinned'       => $row->isPinned,
				'off_schedule'    => $offSchedule,
				'room'            => ( $effRoomId && isset( $roomNames[ $effRoomId ] ) ) ? $roomNames[ $effRoomId ] : '',
				'teacher'         => $teacherId ? ( $teacherNames[ $teacherId ] ?? '' ) : '',
				// Индикатор записи занятия в КТП (модуль VideoLibrary или ручная ссылка).
				'recording_url'   => $canTeach ? $row->recordingUrl : null,
				'recording_link'  => $canTeach ? $row->recordingLink : null,
				'recording_skipped' => $row->recordingSkipped || null !== $row->sessionHeadId,
				'broadcast_disabled' => $row->broadcastDisabled,
				'status'          => $row->status,
				'can_move'        => $canMove,
				'can_replace'     => null !== $row->scheduledAt && $row->scheduledAt > $now
					&& LessonStatus::Scheduled === LessonStatus::fromValueOrDefault( $row->status )
					&& $canMove && 1 === ( $slotCounts[ $row->scheduledAt ] ?? 0 ),
				'is_over'         => $row->isOver( $now ),
				'player_url'      => $canTeach && $hasContent ? PageRoutes::LessonPlayer->lessonUrl( $groupId, $row->id ) : '',
				// Урок курса ещё черновик — по дате ученикам не откроется, пока его не опубликуют.
				'lesson_draft'    => $hasContent && ! $this->lessonManager->isPublished( (int) $row->lessonId ),
			);
		}

		$extras = $individual ? array() : $this->individual->getExtraLessons( $groupId );
		if ( ! $canTeach ) {
			// Только суммарные сведения о дополнительных занятиях, без имён учеников и ссылок.
			foreach ( $extras as &$extra ) {
				$extra['student_count'] = count( $extra['students'] ?? array() );
				unset( $extra['students'], $extra['broadcast_url'], $extra['player_url'] );
			}
			unset( $extra );
		}

		return array(
			'assigned'      => $group ? ! empty( $group->course_id ) : false,
			'course_id'     => $group ? (int) ( $group->course_id ?? 0 ) : 0,
			// Эпик 15: открытая группа — расписание не ведётся, фронт показывает
			// программу списком вместо КТП-доски (публикация КТП неприменима).
			// Индивидуальная группа: дни, время и перенос занятий — вручную, без публикации КТП.
			'individual'    => $individual,
			'open'          => $open,
			// Graceful absence (V4): фильтр вешает VideoLibraryController только при
			// включённом модуле и заполненных S3-ключах — ядро модуль не импортирует,
			// а просто спрашивает, подписался ли кто-то. Гейтит иконку/попап записи в КТП:
			// выключен модуль → фронт ведёт себя так, будто про записи занятий вообще не знает.
			'can_teach'     => $canTeach,
			'live'          => $canTeach && ! $open
				? $this->liveWindows( $groupId, array_column( $entries, 'row' ), $meta['slots'] ?? array(), $now )
				: array(),
			'video_enabled' => $canTeach && has_filter( 'fs_lms_recording_url' ),
			'period'        => $meta['period'],
			'holidays'      => $meta['holidays'],
			'lessonDays'    => $meta['lessonDays'],
			// T12.4: время занятия по дате ('16:00–17:30') для ячейки календаря КТП.
			'lessonTimes'   => $meta['lessonTimes'],
			'lessonSlots'   => $meta['lessonSlots'] ?? array(),
			'themes'        => $themes,
			// Дополнительные занятия для части группы: одна карточка на занятие, строки учеников сведены по ключу.
			'extras'        => $extras,
			// T1.8: заблокирована ли КТП (опубликована) — фронт скрывает правки.
			'locked'        => $group ? ( ! empty( $group->program_locked_at ) && ! $individual ) : false,
			'locked_at'     => $group && ! empty( $group->program_locked_at ) && ! $individual ? (string) $group->program_locked_at : null,
		);
	}
}
