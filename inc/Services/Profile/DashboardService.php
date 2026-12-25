<?php

declare( strict_types=1 );

namespace Inc\Services\Profile;

use Inc\Contracts\ClockInterface;
use Inc\Enums\Access\Capability;
use Inc\Enums\Course\LessonStatus;
use Inc\Enums\Wp\PageRoutes;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Repositories\WPDBRepositories\SubstitutionRepository;
use Inc\Services\Exam\ExamAccessGuard;
use Inc\Services\Exam\ExamTime;
use Inc\Services\Group\SessionCalendarService;

/**
 * Read-модель «Главной» кабинета преподавателя (Эпик 6): кросс-групповая
 * агрегация по всем группам, которые ведёт пользователь (свои + активные замены;
 * офис — все). Расписание сегодня/неделя, ворклист «заполнить»/«проверить»,
 * стат-плитки, маркеры замен (Эпик 5, T5.6/T5.7).
 *
 * @package Inc\Services\Profile
 */
class DashboardService {

	public function __construct(
		private readonly GroupsRepository        $groups,
		private readonly GroupLessonRepository   $groupLessons,
		private readonly LessonManager           $lessons,
		private readonly StudentRecordRepository $records,
		private readonly SubmissionRepository    $submissions,
		private readonly SubstitutionRepository  $substitutions,
		private readonly RoomRepository          $rooms,
		private readonly ClockInterface          $clock,
		private readonly SubjectRepository       $subjects,
		private readonly PersonRepository        $persons,
		private readonly AdminAlertService       $adminAlerts,
		private readonly ExamSessionRepository   $examSessions,
		private readonly ExamAccessGuard         $examGuard,
		private readonly ExamTime                $examTime,
		private readonly SessionCalendarService  $calendar,
		private readonly ?AttentionLogService $attentionLog = null,
	) {}

	/** @var array<int, string> Кэш коротких имён преподавателей: WP user id → «Фамилия И.О.». */
	private array $teacherNames = array();
	private array $teacherFullNames = array();
	private array $subjectNames = array();

	/** Человекочитаемое имя предмета (fallback — слаг), как в LearnerService (#12). */
	private function subjectName( string $key ): string {
		return $this->subjectNames[ $key ] ??= $this->subjects->getByKey( $key )?->name ?? $key;
	}

	/**
	 * @param bool $allGroups офис видит все группы (findAll), препод — свои + замены.
	 * @return array<string, mixed>
	 */
	public function build( int $userId, bool $allGroups, bool $recordAttention = true ): array {
		$this->teacherNames = $this->teacherFullNames = $this->subjectNames = array();
		$now     = $this->clock->now( 'mysql' );      // 'Y-m-d H:i:s'
		$today   = substr( $now, 0, 10 );

		[ $groups, $covering ] = $this->collectGroups( $userId, $allGroups, $today );

		$roomNames = $this->roomNames();

		$todayItems  = array();
		$weekItems   = array();
		$toFill      = array();
		$toReview    = array();
		$groupCards  = array();
		$lessonsTd   = 0;
		$reviewTotal = 0;
		// НБ-10: счётчики «на сегодня» — уникальные группы с занятием и число инд.
		$todayGroupIds   = array();
		$todayIndividual = 0;
		$currentGroupId = null;
		$currentStart = null;

		$groupIds = array_keys( $groups );
		$queueCounts = $this->submissions->queueCountsByGroups( $groupIds );
		$rowsByGroup = $this->groupLessons->listByGroups( $groupIds, true );
		$rostersByGroup = $this->records->activeRostersByGroups( $groupIds );
		$subsByGroup = $this->substitutions->listByGroups( $groupIds );
		$topics = $this->topicsForRows( $rowsByGroup );
		foreach ( $groups as $gid => $g ) {
			$isCovering = isset( $covering[ $gid ] );
			$groupSubs = $subsByGroup[ $gid ] ?? array();
			$coveredUntil = $this->coveredUntil( $groupSubs, $today, $userId, $isCovering );
			$activeCount = $rostersByGroup[ $gid ]['count'] ?? 0;
			$studentNames = $rostersByGroup[ $gid ]['names'] ?? array();
			$rows = $rowsByGroup[ $gid ] ?? array();
			$markedSessions = array();
			$themedSlots = array();
			$usedSlots = array();
			foreach ( $rows as $row ) {
				if ( $row->scheduledAt && ! $row->kind->isIndividual() ) {
					$usedSlots[ substr( $row->scheduledAt, 0, 16 ) ] = true;
					if ( '' !== trim( $this->topicOf( $row, $topics ) ) ) {
						$themedSlots[ substr( $row->scheduledAt, 0, 16 ) ] = true;
					}
				}
				if ( $row->hasAttendance ) {
					$markedSessions[ $row->sessionHeadId ?? $row->id ] = true;
				}
			}
			foreach ( $rows as $row ) {
				if ( ! $row->scheduledAt ) {
					continue;
				}
				$date = substr( $row->scheduledAt, 0, 10 );
				$item = $this->lessonItem( $row, $gid, $g, $isCovering, $roomNames, $topics, $studentNames );
				$teacherId = $this->lessonTeacher( $row, $g, $groupSubs, $date );
				$item['teacher'] = $this->teacherShortName( $teacherId );
				$item['teacher_id'] = $teacherId;
				$item['no_topic'] = $item['no_topic'] && ! isset( $themedSlots[ substr( $row->scheduledAt, 0, 16 ) ] );
				$item['cancelled'] = LessonStatus::fromValueOrDefault( $row->status )->freesSlot();
				if ( $teacherId === $userId && $this->isCurrentJournalLesson( $row, $now )
					&& ( null === $currentStart || $row->scheduledAt > $currentStart ) ) {
					$currentGroupId = $gid;
					$currentStart = $row->scheduledAt;
				}

				if ( $date === $today ) {
					$item['state'] = $this->stateOf( (string) $row->scheduledAt, $row->endsAt, $now );
					$todayItems[]  = $item;
					++$lessonsTd;
					// НБ-10: группы — по уникальным group_id групповых занятий, инд. —
					// отдельно; иначе «занятий» и «групп» расходятся с расписанием.
					if ( $row->kind->isIndividual() ) {
						++$todayIndividual;
					} else {
						$todayGroupIds[ $gid ] = true;
					}
				}
				// НБ-11: всё расписание (у каждого item есть date) — клиент сам
				// вырезает окно недели и листает его пагинацией.
				$weekItems[] = $item;

				if ( ! $row->kind->isIndividual() && null === $row->sessionHeadId
					&& ! LessonStatus::fromValueOrDefault( $row->status )->freesSlot()
					&& $row->scheduledAt < $now && ! isset( $markedSessions[ $row->id ] ) ) {
					$toFill[] = array(
						'group_lesson_id' => $row->id,
						'group_id'        => $gid,
						'group_name'      => $g->name,
						'date'            => $date,
						'topic'           => $this->topicOf( $row, $topics ),
						'missing'         => $activeCount,
						'teacher_id' => $teacherId,
						'teacher_name' => $this->teacherFullName( $teacherId ),
					);
				}
			}

			// Пустые окна календаря — только read-модель, без фиктивных строк КТП.
			$subjectKey = (string) $g->subject_key;
			$subject = $this->subjectName( $subjectKey );
			foreach ( $this->calendar->generateForGroup( $g ) as $slot ) {
				$start = $slot['scheduled_at'];
				$date = substr( $start, 0, 10 );
				$key = substr( $start, 0, 16 );
				if ( isset( $usedSlots[ $key ] ) ) {
					continue;
				}
				$teacherId = $this->lessonTeacher( null, $g, $groupSubs, $date );
				// Для чужой группы показываем пустые окна только в даты замещения.
				if ( ! $allGroups && (int) ( $g->teacher_id ?? 0 ) !== $userId && $teacherId !== $userId ) {
					continue;
				}
				$usedSlots[ $key ] = true;
				$roomId = (int) ( $slot['room'] ?: ( $g->room_id ?? 0 ) );
				$item = array(
					'group_lesson_id' => null,
					'group_id'        => $gid,
					'group_name'      => $g->name,
					'subject_key'     => $subjectKey,
					'subject'         => $subject,
					'topic'           => '',
					'no_topic'        => true,
					'date'            => $date,
					'start'           => substr( $start, 11, 5 ),
					'end'             => substr( $slot['ends_at'], 11, 5 ),
					'kind'            => \Inc\Enums\Course\LessonKind::Group->value,
					'teacher_id'      => $teacherId,
					'teacher'         => $this->teacherShortName( $teacherId ),
					'is_substitute'   => $isCovering && $teacherId === $userId,
					'room_id'         => $roomId,
					'room'            => $roomNames[ $roomId ] ?? '',
					'player_url'      => '',
				);
				$weekItems[] = $item;
				if ( $date === $today ) {
					$todayItems[] = $item;
					++$lessonsTd;
					$todayGroupIds[ $gid ] = true;
				}
			}

			// «Проверить»: очередь сдач группы.
			$queue = ( $queueCounts[ $gid ] ?? 0 );
			if ( $queue > 0 ) {
				$toReview[]   = array( 'group_id' => $gid, 'group_name' => $g->name, 'count' => $queue, 'teacher_id' => (int) ( $g->teacher_id ?? 0 ), 'teacher_name' => $this->teacherFullName( (int) ( $g->teacher_id ?? 0 ) ) );
				$reviewTotal += $queue;
			}

			$groupCards[] = array(
				'id'            => $gid,
				'name'          => $g->name,
				'subject'       => $this->subjectName( (string) $g->subject_key ),
				'students'      => $activeCount,
				'covered_until' => $coveredUntil,
				'covering_until' => $covering[ $gid ]['valid_to'] ?? null,
				'covering_from'  => $covering[ $gid ]['valid_from'] ?? null,
			);
		}

		usort( $todayItems, static fn( $a, $b ) => strcmp( $a['start'], $b['start'] ) );
		usort( $weekItems, static fn( $a, $b ) => strcmp( $a['date'] . $a['start'], $b['date'] . $b['start'] ) );
		usort( $toFill, static fn( $a, $b ) => strcmp( $b['date'], $a['date'] ) );
		$toFill = array_slice( $toFill, 0, 12 );

		$missingTopics = array();
		$deadline = ( new \DateTimeImmutable( $now ) )->modify( '+60 minutes' )->format( 'Y-m-d H:i:s' );
		foreach ( $weekItems as $item ) {
			$start = $item['date'] . ' ' . $item['start'] . ':00';
			if ( empty( $item['no_topic'] ) || ! empty( $item['cancelled'] ) || $start <= $now || $start > $deadline
				|| 'open' === ( $groups[ $item['group_id'] ]->access_mode ?? '' ) || ( ! $allGroups && $item['teacher_id'] !== $userId ) ) {
				continue;
			}
			$key = $item['group_id'] . ':' . substr( $start, 0, 16 );
			$missingTopics[ $key ] = array(
				'kind' => 'missing_topic', 'key' => $key, 'group_id' => $item['group_id'], 'group_name' => $item['group_name'],
				'teacher_id' => $item['teacher_id'], 'teacher_name' => $this->teacherFullName( $item['teacher_id'] ),
				'date' => $item['date'], 'start' => $item['start'],
			);
		}
		$missingTopics = array_values( $missingTopics );
		$worklist = array(
			'to_fill' => $toFill,
			'to_review' => $toReview,
			'alerts' => $allGroups ? array_merge( $this->adminAlerts->forDashboard( $rowsByGroup + array_fill_keys( $groupIds, array() ) ), $missingTopics ) : array(),
		);
		if ( $allGroups && $recordAttention ) {
			$this->attentionLog?->record( $worklist );
		}
		return array(
			'missing_topics' => $missingTopics,
			'current_group_id' => $currentGroupId,
			'stats'    => array(
				'lessons_today' => $lessonsTd,
				'to_review'     => $reviewTotal,
				'to_fill'       => count( $toFill ),
				'groups'        => count( $todayGroupIds ),
				'individual'    => $todayIndividual,
			),
			'today'    => $todayItems,
			'week'     => $weekItems,
			// Сеансы экзаменов — отдельным списком: в `today`/`week` их нет, счётчики занятий не меняются.
			'exams'    => $this->examItems( $userId, $now, $today, $roomNames ),
			'worklist' => $worklist,
			'groups'   => $groupCards,
			'covering' => array_map(
				static fn( $gid ) => array(
					'group_id'   => $gid,
					'group_name' => $groups[ $gid ]->name,
					'valid_from' => $covering[ $gid ]['valid_from'],
					'valid_to'   => $covering[ $gid ]['valid_to'],
				),
				array_keys( $covering )
			),
		);
	}

	/** Same current-lesson rule as build(), without building the home dashboard. */
	public function currentJournalGroup( int $userId, bool $allGroups, array $visibleIds ): ?int {
		$now = $this->clock->now( 'mysql' );
		[ $groups ] = $this->collectGroups( $userId, $allGroups, substr( $now, 0, 10 ) );
		$rows = $this->currentCandidates( array_keys( $groups ), $now );
		$subs = $this->substitutions->listByGroups( array_keys( $rows ) );
		$selected = $latest = null;
		foreach ( $groups as $gid => $group ) {
			foreach ( $rows[ $gid ] ?? array() as $row ) {
				if ( $this->isCurrentJournalLesson( $row, $now ) && ( null === $latest || $row->scheduledAt > $latest )
					&& $userId === $this->lessonTeacher( $row, $group, $subs[ $gid ] ?? array(), substr( $row->scheduledAt, 0, 10 ) ) ) {
					$selected = $gid;
					$latest = $row->scheduledAt;
				}
			}
		}
		return in_array( $selected, $visibleIds, true ) ? $selected : null;
	}

	/** Works historically chooses the first live card today (not necessarily taught by the viewer). */
	public function currentWorksGroup( int $userId, bool $allGroups, array $visibleIds ): ?int {
		$now = $this->clock->now( 'mysql' );
		$today = substr( $now, 0, 10 );
		[ $groups ] = $this->collectGroups( $userId, $allGroups, $today );
		$groups = array_intersect_key( $groups, array_flip( $visibleIds ) );
		$rows = $this->currentCandidates( array_keys( $groups ), $now );
		$selected = $earliest = null;
		foreach ( array_keys( $groups ) as $gid ) {
			foreach ( $rows[ $gid ] ?? array() as $row ) {
				if ( ! $row->scheduledAt || substr( $row->scheduledAt, 0, 10 ) !== $today || ! $row->endsAt
					|| LessonStatus::fromValueOrDefault( $row->status )->freesSlot()
					|| 'now' !== $this->stateOf( $row->scheduledAt, $row->endsAt, $now ) ) {
					continue;
				}
				$start = substr( $row->scheduledAt, 11, 5 ); // dashboard today is sorted by displayed HH:mm.
				if ( null === $earliest || $start < $earliest ) {
					$selected = $gid;
					$earliest = $start;
				}
			}
		}
		return $selected;
	}

	private function currentCandidates( array $groupIds, string $now ): array {
		$from = ( new \DateTimeImmutable( $now ) )->modify( '-60 minutes' )->format( 'Y-m-d H:i:s' );
		return $this->groupLessons->currentCandidatesByGroups( $groupIds, $now, $from );
	}

	private function isCurrentJournalLesson( \Inc\DTO\Course\GroupLessonDTO $row, string $now ): bool {
		if ( ! $row->scheduledAt || LessonStatus::fromValueOrDefault( $row->status )->freesSlot() ) {
			return false;
		}
		$end = $row->endsAt ?? ( new \DateTimeImmutable( $row->scheduledAt ) )->modify( '+60 minutes' )->format( 'Y-m-d H:i:s' );
		return $row->scheduledAt <= $now && $now < $end;
	}

	/**
	 * Сеансы экзаменов «Главной»: опубликованные проведения, где пользователь ответственный (глобальный доступ — все).
	 * Без права `ManageExams` экзаменов нет — офис без права их не видит. Окно — две недели назад и два месяца вперёд:
	 * клиент, как и для занятий, сам вырезает неделю. Времена — местные.
	 *
	 * @param array<int,string> $roomNames
	 *
	 * @return list<array<string, mixed>>
	 */
	private function examItems( int $userId, string $now, string $today, array $roomNames ): array {
		if ( ! user_can( $userId, Capability::ManageExams->value ) ) {
			return array();
		}

		$base = new \DateTimeImmutable( $today );
		$rows = $this->examSessions->listForTeacherBetween(
			$userId,
			$this->examGuard->isGlobal( $userId ),
			$this->examTime->toUtc( $base->modify( '-14 days' )->format( 'Y-m-d' ) . ' 00:00:00' ),
			$this->examTime->toUtc( $base->modify( '+60 days' )->format( 'Y-m-d' ) . ' 00:00:00' )
		);

		$items = array();
		foreach ( $rows as $row ) {
			$start = $this->examTime->toLocal( (string) $row['scheduled_at'] );
			$end   = $this->examTime->toLocal( (string) $row['planned_end_at'] );

			$items[] = array(
				'kind'       => 'exam',
				'session_id' => (int) $row['id'],
				'event_id'   => (int) $row['event_id'],
				'title'      => (string) $row['event_title'],
				'date'       => substr( $start, 0, 10 ),
				'time_start' => substr( $start, 11, 5 ),
				'time_end'   => substr( $end, 11, 5 ),
				'room'       => $roomNames[ (int) $row['room_id'] ] ?? '',
				'room_id'    => (int) $row['room_id'],
				'subject_key' => (string) ( $row['subject_key'] ?? '' ),
				'subject'     => $this->subjectName( (string) ( $row['subject_key'] ?? '' ) ),
				'teacher_id'  => (int) ( $row['responsible_user_id'] ?? 0 ),
				'teacher'     => $this->teacherShortName( (int) ( $row['responsible_user_id'] ?? 0 ) ),
				'occupied'   => (int) $row['occupied_count'],
				'capacity'   => (int) $row['capacity'],
				'state'      => $this->stateOf( $start, $end, $now ),
			);
		}

		return $items;
	}

	/**
	 * Набор групп пользователя: свои (или все для офиса) + группы, которые он
	 * замещает (Эпик 5, T5.6), и карта замещений group_id → valid_to.
	 *
	 * @return array{0: array<int, object>, 1: array<int, string>} [groups, covering]
	 */
	private function collectGroups( int $userId, bool $allGroups, string $today ): array {
		$groups = array();
		foreach ( $allGroups ? $this->groups->findAll() : $this->groups->findByTeacherId( $userId ) as $g ) {
			if ( (int) ( $g->self_paced_course_id ?? 0 ) <= 0 ) {
				$groups[ (int) $g->id ] = $g;
			}
		}

		$covering = array();
		foreach ( $this->substitutions->findUpcomingOrActiveBySubstitute( $userId, $today ) as $sub ) {
			$covering[ $sub->groupId ] = array(
				'valid_from' => $sub->validFrom,
				'valid_to'   => $sub->validTo,
			);
			if ( ! isset( $groups[ $sub->groupId ] ) ) {
				$g = $this->groups->findById( $sub->groupId );
				if ( $g && (int) ( $g->self_paced_course_id ?? 0 ) <= 0 ) {
					$groups[ $sub->groupId ] = $g;
				}
			}
		}

		return array( $groups, array_intersect_key( $covering, $groups ) );
	}

	/** @return array<int, string> id кабинета → название */
	private function roomNames(): array {
		$names = array();
		foreach ( $this->rooms->findAll() as $r ) {
			$names[ $r->id ] = $r->name;
		}
		return $names;
	}

	/**
	 * T5.7: своя группа под замену другим — маркер «замена до [дата]».
	 */
	private function coveredUntil( array $groupSubs, string $today, int $userId, bool $isCovering ): ?string {
		if ( $isCovering ) {
			return null;
		}
		foreach ( $groupSubs as $sub ) {
			if ( $sub->isActiveOn( $today ) ) {
				return $sub->substituteTeacherId !== $userId ? $sub->validTo : null;
			}
		}
		return null;
	}

	/**
	 * Элемент расписания (сегодня/неделя) по строке занятия.
	 *
	 * @param array<int,string> $roomNames
	 * @return array<string, mixed>
	 */
	private function lessonItem( \Inc\DTO\Course\GroupLessonDTO $row, int $gid, object $g, bool $isCovering, array $roomNames, array $topics, array $studentNames = array() ): array {
		// Вход в плеер курса (Этап 2, ★): урок с контентом получает ссылку в
		// teacher-режим плеера — тот же формат, что у ученика (LearnerService::playerUrl).
		$hasContent = null !== $row->lessonId && 0 !== $row->lessonId;
		$topic = $this->topicOf( $row, $topics );
		$roomId = $row->roomId ?? (int) ( $g->room_id ?? 0 );

		return array(
			'group_lesson_id' => $row->id,
			'group_id'        => $gid,
			'group_name'      => $g->name,
			'subject'         => $this->subjectName( (string) $g->subject_key ),
			'subject_key'     => (string) $g->subject_key,
			'topic'           => $topic,
			'no_topic'        => ! $row->kind->isIndividual() && '' === trim( $topic ),
			'date'            => substr( (string) $row->scheduledAt, 0, 10 ),
			'start'           => substr( (string) $row->scheduledAt, 11, 5 ),
			'end'             => $row->endsAt ? substr( $row->endsAt, 11, 5 ) : '',
			'kind'            => $row->kind->value,
			'is_substitute'   => $isCovering,
			'room_id'         => $roomId,
			'room'            => $roomNames[ $roomId ] ?? '',
			// НБ-9: ФИО ученика для индивидуального занятия (для группового — пусто).
			'student_name'    => ( $row->kind->isIndividual() && null !== $row->studentPersonId )
				? ( $studentNames[ $row->studentPersonId ] ?? '' ) : '',
			'player_url'      => $hasContent ? PageRoutes::LessonPlayer->lessonUrl( $gid, $row->id ) : '',
		);
	}

	/**
	 * Фактический преподаватель занятия — то же правило, что у
	 * {@see \Inc\Services\Course\EffectiveTeacherResolver::forLesson()}
	 * (разовый › замена › препод группы), но по заранее загруженным заменам.
	 *
	 * @param \Inc\DTO\Course\SubstitutionDTO[] $groupSubs
	 */
	private function lessonTeacher( ?\Inc\DTO\Course\GroupLessonDTO $row, object $group, array $groupSubs, string $date ): ?int {
		if ( null !== $row?->teacherUserId ) {
			return $row->teacherUserId;
		}
		foreach ( $groupSubs as $sub ) {
			if ( $sub->isActiveOn( $date ) ) {
				return $sub->substituteTeacherId;
			}
		}
		return isset( $group->teacher_id ) && $group->teacher_id ? (int) $group->teacher_id : null;
	}

	/** «Фамилия И.О.» из карточки персоны; без неё — имя WP-пользователя как есть. */
	private function teacherShortName( ?int $userId ): string {
		if ( ! $userId ) {
			return '';
		}
		if ( ! isset( $this->teacherNames[ $userId ] ) ) {
			$person = $this->persons->findByWpUserId( $userId );
			$this->teacherNames[ $userId ] = $person
				? $person->shortName()
				: (string) ( get_userdata( $userId )->display_name ?? '' );
			$this->teacherFullNames[ $userId ] = $person?->fullName() ?? $this->teacherNames[ $userId ];
		}
		return $this->teacherNames[ $userId ];
	}

	/** Проверка ближайшего часа без построения очередей работ, экзаменов и журнальных сигналов. */
	public function missingTopics( int $userId, bool $allGroups ): array {
		$this->teacherNames = $this->teacherFullNames = array();
		$now = $this->clock->now( 'mysql' );
		$deadline = ( new \DateTimeImmutable( $now ) )->modify( '+60 minutes' )->format( 'Y-m-d H:i:s' );
		[ $groups ] = $this->collectGroups( $userId, $allGroups, substr( $now, 0, 10 ) );
		$groups = array_filter( $groups, static fn( $group ) => 'open' !== ( $group->access_mode ?? '' ) );
		$rowsByGroup = $this->groupLessons->listByGroups( array_keys( $groups ), true );
		$subsByGroup = $this->substitutions->listByGroups( array_keys( $groups ) );
		$topics = $this->topicsForRows( $rowsByGroup, $now, $deadline );
		$out = array();
		foreach ( $groups as $gid => $group ) {
			$slots = array();
			foreach ( $this->calendar->generateForGroup( $group ) as $slot ) {
				$start = $slot['scheduled_at'];
				if ( $start > $now && $start <= $deadline ) {
					$slots[ substr( $start, 0, 16 ) ] = array( 'row' => null, 'themed' => false, 'cancelled' => false );
				}
			}
			foreach ( $rowsByGroup[ $gid ] ?? array() as $row ) {
				if ( ! $row->scheduledAt || $row->scheduledAt <= $now || $row->scheduledAt > $deadline || $row->kind->isIndividual() ) {
					continue;
				}
				$key = substr( $row->scheduledAt, 0, 16 );
				$slot = $slots[ $key ] ?? array( 'row' => null, 'themed' => false, 'cancelled' => false );
				$slot['themed'] = $slot['themed'] || '' !== trim( $this->topicOf( $row, $topics ) );
				if ( ! LessonStatus::fromValueOrDefault( $row->status )->freesSlot() ) {
					$slot['row'] = $row;
					$slot['cancelled'] = false;
				} elseif ( null === $slot['row'] ) {
					$slot['cancelled'] = true;
				}
				$slots[ $key ] = $slot;
			}
			$subs = $subsByGroup[ $gid ] ?? array();
			foreach ( $slots as $start => $slot ) {
				if ( $slot['themed'] || $slot['cancelled'] ) {
					continue;
				}
				$date = substr( $start, 0, 10 );
				$teacherId = $this->lessonTeacher( $slot['row'], $group, $subs, $date );
				if ( ! $allGroups && $teacherId !== $userId ) {
					continue;
				}
				$out[] = array(
					'kind' => 'missing_topic',
					'key' => $gid . ':' . $start,
					'group_id' => $gid,
					'group_name' => $group->name,
					'teacher_id' => $teacherId,
					'teacher_name' => $this->teacherFullName( $teacherId ),
					'date' => $date,
					'start' => substr( $start, 11, 5 ),
				);
			}
		}
		usort( $out, static fn( $a, $b ) => strcmp( $a['date'] . $a['start'], $b['date'] . $b['start'] ) );
		return $out;
	}

	private function teacherFullName( ?int $userId ): string {
		if ( ! $userId ) {
			return '';
		}
		$this->teacherShortName( $userId );
		return $this->teacherFullNames[ $userId ];
	}

	private function topicsForRows( array $rowsByGroup, ?string $after = null, ?string $through = null ): array {
		$ids = array();
		foreach ( $rowsByGroup as $rows ) {
			foreach ( $rows as $row ) {
				if ( $after !== null && ( ! $row->scheduledAt || $row->scheduledAt <= $after || $row->scheduledAt > $through || $row->kind->isIndividual() ) ) {
					continue;
				}
				if ( $row->scheduledAt && $row->lessonId ) {
					$ids[ $row->lessonId ] = $row->lessonId;
				}
			}
		}
		return $this->lessons->topicsByIds( array_values( $ids ) );
	}

	private function topicOf( \Inc\DTO\Course\GroupLessonDTO $row, array $topics ): string {
		return ( $row->lessonId ? ( $topics[ $row->lessonId ] ?? null ) : null ) ?? ( $row->label ?? '' );
	}

	private function stateOf( string $start, ?string $end, string $now ): string {
		if ( $now < $start ) {
			return 'soon';
		}
		if ( $end && $now > $end ) {
			return 'done';
		}
		return 'now';
	}
}
