<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\Enums\Course\AccessMode;
use Inc\Services\Group\SessionCalendarService;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;

/**
 * Class JournalService
 *
 * Сборка read-модели журнала группы: ростер × (занятия + работы).
 *
 * По модели D4: в ячейках занятий — посещаемость (+/−), в столбцах работ —
 * СЫРЫЕ результаты (решённые задачи / баллы экзамена) из GradebookService.
 * НИКАКИХ 5-балльных оценок и среднего балла.
 *
 * @package Inc\Services\Course
 */
class JournalService {

	public function __construct(
		private readonly StudentRecordRepository $records,
		private readonly GroupLessonRepository   $groupLessons,
		private readonly LessonManager           $lessons,
		private readonly AttendanceService       $attendance,
		private readonly GradebookService        $gradebook,
		private readonly RoomRepository          $rooms,
		private readonly GroupsRepository        $groups,
		private readonly LessonProgressService   $progress,
		private readonly SessionCalendarService  $calendar,
	) {}

	/**
	 * Модель журнала (T10.5): в ячейке (ученик×занятие) — посещаемость + результаты
	 * работ ЭТОГО занятия по типам (`GradeBadge`). Отдельных столбцов-работ нет.
	 *
	 * @return array{
	 *   students: array<int,array{person_id:int,name:string}>,
	 *   lessons: array<int,array{group_lesson_id:int,date:string,topic:string,room:string,is_continuation:bool}>,
	 *   attendance: array<int,array<int,bool>>,
	 *   cell_works: array<int,array<int,array<int,array{badge:string,value:string,display:string,overdue:bool}>>>,
	 *   types: string[]
	 * }
	 */
	public function forGroup( int $groupId ): array {
		return $this->build( $groupId, null );
	}

	/** Empty month selects current, then latest past, then earliest future. */
	public function forMonth( int $groupId, string $month = '' ): array {
		return $this->build( $groupId, $month );
	}

	private function build( int $groupId, ?string $requestedMonth ): array {
		$group = $this->groups->findById( $groupId );
		if ( (int) ( $group->self_paced_course_id ?? 0 ) > 0 ) {
			throw new \InvalidArgumentException( 'Самостоятельный курс не имеет журнала посещаемости.' );
		}

		// Ростер (строки).
		$students = array();
		foreach ( $this->records->findActiveByGroupId( $groupId ) as $rec ) {
			$students[] = array(
				'person_id' => $rec->studentPersonId,
				'name'      => trim( $rec->snapshotLastName . ' ' . $rec->snapshotFirstName ),
			);
		}

		// Эффективный кабинет (T11.2): кабинет занятия ?? основной кабинет группы.
		$groupRoomId = ( $group && ! empty( $group->room_id ) ) ? (int) $group->room_id : 0;
		$roomNames   = array();
		foreach ( $this->rooms->findAll() as $r ) {
			$roomNames[ $r->id ] = $r->name;
		}

		// Эпик 15: открытая группа — занятия без дат, столбцы формируются по порядку
		// программы (посещаемость в таком журнале не ведётся).
		$isOpen = $group && AccessMode::Open === AccessMode::fromValueOrDefault( (string) ( $group->access_mode ?? '' ) );

		// Столбцы-занятия (в обычной группе — датированные). Занятие с отметками
		// посещаемости попадает в журнал всегда, даже если в КТП у него сняли дату:
		// журнал — отчёт о реальных занятиях, а не о плане.
		$rows    = $this->groupLessons->listByGroup( $groupId );
		$paged = null !== $requestedMonth && ! $isOpen;
		$topics = $paged ? $this->lessons->topicsByIds( array_values( array_unique( array_filter( array_map( static fn( GroupLessonDTO $row ): ?int => $row->lessonId, $rows ) ) ) ) ) : null;
		$topicFor = fn( GroupLessonDTO $row ): ?string => ! $row->lessonId ? null : ( null === $topics ? $this->lessons->get( $row->lessonId )?->topic : ( $topics[ $row->lessonId ] ?? null ) );
		$lessons = array();
		$sessionHeads = array();
		foreach ( $rows as $row ) {
			// Индивидуальные (на одного ученика) не образуют столбец группового журнала.
			if ( $row->kind->isIndividual() ) {
				continue;
			}
			if ( ! $row->scheduledAt && ! $isOpen && ! $row->isFact() ) {
				continue;
			}

			$effRoomId = ! empty( $row->roomId ) ? (int) $row->roomId : $groupRoomId;
			// Занятие без даты в КТП, но с отметками — в журнал идёт день первой отметки.
			$heldAt    = $row->scheduledAt ?? ( $isOpen ? null : $this->attendance->firstMarkedAt( $row->id ) );
			$topic = $topicFor( $row ) ?? ( $row->label ?? '' );
			if ( ! $isOpen && null !== $row->sessionHeadId ) {
				$sessionHeads[ $row->id ] = $row->sessionHeadId;
				if ( '' !== $topic ) {
					$lessons[ $row->sessionHeadId ]['no_topic'] = $lessons[ $row->sessionHeadId ]['no_topic'] && '' === trim( $topic );
					$lessons[ $row->sessionHeadId ]['topic'] = trim( $lessons[ $row->sessionHeadId ]['topic'] . ' / ' . $topic, ' /' );
				}
				continue;
			}
			$lessons[ $row->id ] = array(
				'group_lesson_id' => $row->id,
				'date'            => $heldAt ? substr( $heldAt, 0, 10 ) : '',
				'topic'           => $topic,
				'no_topic'        => '' === trim( $topic ),
				'scheduled_at'    => $heldAt ?? '',
				'room'            => ( $effRoomId && isset( $roomNames[ $effRoomId ] ) ) ? $roomNames[ $effRoomId ] : '',
				// T12.6 (D14): продолжение темы — второй столбец той же темы, помечается «(прод.)».
				'is_continuation' => null !== $row->continuedFromId,
			);
		}

		$lessons = array_values( $lessons );

		// Дополнительные занятия для части группы — по столбцу на занятие (ключ — строка с наибольшим ID);
		// «extra_students» — кто в нём участвует, остальные ячейки столбца не отмечаются.
		if ( ! $isOpen ) {
			$lessons = $this->withExtraColumns( $lessons, $rows, $groupRoomId, $roomNames, $topicFor );
			$lessons = $this->withCalendarColumns( $lessons, $rows, $groupId, $groupRoomId, $roomNames );
			// Журнал следует календарю, даже если строки КТП переставили или перенесли.
			// Для одной даты сохраняем исходный порядок занятий и продолжений.
			usort( $lessons, static fn( array $a, array $b ): int => strcmp( $a['date'], $b['date'] ) ?: strcmp( $a['scheduled_at'], $b['scheduled_at'] ) );
		}

		$months = array();
		$month = '';
		$columnIds = array();
		$gradeIds = array();
		if ( $paged ) {
			$months = array_values( array_unique( array_map( static fn( array $lesson ): string => '' === $lesson['date'] ? 'undated' : substr( $lesson['date'], 0, 7 ), $lessons ) ) );
			sort( $months, SORT_STRING );
			$month = $this->chooseMonth( $months, $requestedMonth );
			$lessons = array_values( array_filter( $lessons, static fn( array $lesson ): bool => $month === ( '' === $lesson['date'] ? 'undated' : substr( $lesson['date'], 0, 7 ) ) ) );
			$columnIds = array_values( array_filter( array_column( $lessons, 'group_lesson_id' ) ) );
			$gradeIds = $columnIds;
			foreach ( $sessionHeads as $id => $head ) {
				if ( in_array( $head, $columnIds, true ) ) { $gradeIds[] = $id; }
			}
		}

		// Посещаемость (+/−). В открытой группе учителя нет — вручную никто не отмечает,
		// «+» синтезируется из фактического прохождения ВСЕХ шагов урока (D-C продолжение).
		$attendance = $isOpen
			? $this->openCompletionMatrix( $lessons, $students, $rows )
			: ( $paged ? $this->attendance->matrixForColumns( $groupId, $rows, $columnIds ) : $this->attendance->matrixForGroup( $groupId ) );

		// Результаты работ, разложенные по занятию (T10.5): cell_works[glid][pid] = [{badge,value}].
		$cellWorks = array();
		$typesSet = $paged ? $this->gradebook->journalBadges( $groupId ) : array();
		$entries = $paged ? $this->gradebook->forGroupLessons( $groupId, $gradeIds ) : $this->gradebook->forGroup( $groupId );
		foreach ( $entries as $entry ) {
			if ( null === $entry->groupLessonId || null === $entry->badge ) {
				continue;
			}
			$badge = $entry->badge->badge();
			$cellWorks[ $sessionHeads[ $entry->groupLessonId ] ?? $entry->groupLessonId ][ $entry->studentPersonId ][] = array(
				'badge'   => $badge,
				'title'   => $entry->title,
				'value'   => $entry->displayValue(),
				'display' => $entry->displayType,
				// T12.2 (D13): постоянная метка «Просрочено» — сдано после дедлайна работы.
				'overdue' => $entry->isLate,
			);
			$typesSet[ $badge ] = true;
		}

		// Порядок типов для фильтров: только присутствующие в группе.
		$order = array( 'СР', 'ПР', 'ДЗ', 'КР', 'ЭКЗ' );
		$types = array_values( array_filter( $order, static fn( $b ) => isset( $typesSet[ $b ] ) ) );

		return array(
			'students'   => $students,
			'lessons'    => $lessons,
			'attendance' => $attendance,
			'cell_works' => (object) $cellWorks,
			'types'      => $types,
			'open'       => $isOpen,
			'now'        => (string) current_time( 'mysql' ),
		) + ( null !== $requestedMonth ? array( 'paged' => $paged, 'months' => $months, 'month' => $month ) : array() );
	}

	private function chooseMonth( array $months, string $requested ): string {
		if ( in_array( $requested, $months, true ) ) { return $requested; }
		$dated = array_values( array_diff( $months, array( 'undated' ) ) );
		if ( array() === $dated ) { return $months[0] ?? ''; }
		$current = substr( (string) current_time( 'mysql' ), 0, 7 );
		$chosen = $dated[0];
		foreach ( $dated as $candidate ) {
			if ( $candidate > $current ) { break; }
			$chosen = $candidate;
		}
		return $chosen;
	}

	/** Свободные будущие слоты календаря — только для отображения, без записи в КТП. */
	private function withCalendarColumns( array $lessons, array $rows, int $groupId, int $groupRoomId, array $roomNames ): array {
		$used = array();
		foreach ( $rows as $row ) {
			if ( $row->scheduledAt && ! $row->kind->isIndividual() ) {
				$used[ substr( $row->scheduledAt, 0, 16 ) ] = true;
			}
		}
		$today = substr( (string) current_time( 'mysql' ), 0, 10 );
		foreach ( $this->calendar->generate( $groupId ) as $slot ) {
			$key  = substr( $slot['scheduled_at'], 0, 16 );
			$date = substr( $key, 0, 10 );
			if ( $date < $today || isset( $used[ $key ] ) ) {
				continue;
			}
			$used[ $key ] = true;
			$room = (int) ( $slot['room'] ?: $groupRoomId );
			$lessons[] = array(
				'group_lesson_id' => null,
				'date'            => $date,
				'scheduled_at'    => $slot['scheduled_at'],
				'topic'           => '',
				'no_topic'        => true,
				'room'            => $roomNames[ $room ] ?? '',
				'is_continuation' => false,
			);
		}
		return $lessons;
	}

	/**
	 * Вставляет столбцы дополнительных занятий среди датированных столбцов по дате.
	 *
	 * @param array<int, array<string, mixed>> $lessons     Столбцы журнала
	 * @param GroupLessonDTO[]                 $rows        Строки группы
	 * @param array<int, string>               $roomNames   id кабинета → название
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function withExtraColumns( array $lessons, array $rows, int $groupRoomId, array $roomNames, callable $topicFor ): array {
		foreach ( ExtraLessonUnits::group( $rows ) as $unit ) {
			$head      = $unit[0];
			$topic     = $topicFor( $head );
			$effRoomId = ! empty( $head->roomId ) ? (int) $head->roomId : $groupRoomId;
			$column    = array(
				'group_lesson_id' => ExtraLessonUnits::key( $unit ),
				'date'            => substr( (string) $head->scheduledAt, 0, 10 ),
				'topic'           => $topic ?? ( $head->label ?? '' ),
				'no_topic'        => '' === trim( $topic ?? '' ),
				'scheduled_at'    => (string) $head->scheduledAt,
				'room'            => ( $effRoomId && isset( $roomNames[ $effRoomId ] ) ) ? $roomNames[ $effRoomId ] : '',
				'is_continuation' => false,
				'extra_students'  => array_map( static fn( GroupLessonDTO $member ): int => (int) $member->studentPersonId, $unit ),
			);

			$at = count( $lessons );
			foreach ( $lessons as $i => $existing ) {
				if ( '' !== $existing['date'] && $existing['date'] > $column['date'] ) {
					$at = $i;
					break;
				}
			}
			array_splice( $lessons, $at, 0, array( $column ) );
		}

		return $lessons;
	}

	/**
	 * Матрица «+» для открытой группы: студент × занятие, true — только если
	 * ВСЕ шаги урока пройдены. Незавершённые ячейки намеренно отсутствуют
	 * в матрице (а не false) — это «ещё не пройдено», а не «отсутствовал».
	 *
	 * Завершённость считается пакетно (`LessonProgressService::completedLessons`)
	 * на все строки группы разом — по ячейкам `isLessonCompleted()` давал
	 * запросы на каждого студента × каждое занятие.
	 *
	 * @param array<int,array{group_lesson_id:int}> $lessons Столбцы журнала
	 * @param array<int,array{person_id:int}>       $students
	 * @param GroupLessonDTO[]                      $rows     Строки программы группы
	 *
	 * @return array<int,array<int,bool>>
	 */
	private function openCompletionMatrix( array $lessons, array $students, array $rows ): array {
		$matrix = array();
		foreach ( $students as $student ) {
			$pid       = (int) $student['person_id'];
			$completed = $this->progress->completedLessons( $pid, $rows );
			foreach ( $lessons as $lesson ) {
				$glid = (int) $lesson['group_lesson_id'];
				if ( $completed[ $glid ] ?? false ) {
					$matrix[ $glid ][ $pid ] = true;
				}
			}
		}

		return $matrix;
	}
}
