<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Enums\Course\LessonStatus;
use Inc\Enums\Profile\LearnerScreen;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\Enums\Profile\NotificationType;
use Inc\Enums\Wp\PageRoutes;
use Inc\Repositories\WPDBRepositories\AttendanceRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Profile\NotificationService;

/**
 * Class AttendanceService
 *
 * Посещаемость (D4): бинарно присутствовал/отсутствовал. Без баллов и весов.
 *
 * @package Inc\Services\Course
 */
class AttendanceService {

	public function __construct(
		private readonly AttendanceRepository    $attendance,
		private readonly GroupLessonRepository   $groupLessons,
		private readonly StudentRecordRepository $records,
		private readonly NotificationService     $notifications,
		private readonly GroupsRepository $groups,
	) {}

	/**
	 * Отметка одного ученика на занятии. Дополнительное занятие для части группы адресуется ключом единицы
	 * ({@see ExtraLessonUnits}), а отметка пишется под строку самого ученика.
	 *
	 * @throws \InvalidArgumentException Ученик не участвует в дополнительном занятии
	 */
	public function mark( int $groupLessonId, int $studentPersonId, bool $present, int $actorUserId ): void {
		$lesson = $this->groupLessons->find( $groupLessonId );
		if ( null !== $lesson ) {
			$this->assertOrdinaryGroup( $lesson->groupId );
			$lesson = $this->ownRow( $lesson, $studentPersonId );
			$groupLessonId = $lesson->id;
		}

		$this->attendance->upsert( $groupLessonId, $studentPersonId, $present, $actorUserId );

		if ( null === $lesson ) {
			return;
		}

		$this->clearOtherMarks( $this->markedOtherTopics( $lesson ), $studentPersonId );
		$this->notifyAttendance(
			$lesson,
			$studentPersonId,
			$this->notifications->studentSnapshotName( $studentPersonId, $lesson->groupId ),
			$present
		);
	}

	/**
	 * Снять отметку ученика (ошибочная отметка). Уже отправленное «пропущено
	 * занятие» по ней отзывается — отметки больше нет.
	 */
	public function clear( int $groupLessonId, int $studentPersonId ): void {
		$lesson = $this->groupLessons->find( $groupLessonId );
		if ( null !== $lesson ) {
			$this->assertOrdinaryGroup( $lesson->groupId );
			$lesson = $this->ownRow( $lesson, $studentPersonId );
			$groupLessonId = $lesson->id;
			$this->clearOtherMarks( $this->markedOtherTopics( $lesson ), $studentPersonId );
		}

		$this->attendance->delete( $groupLessonId, $studentPersonId );
		$this->retractMissed( $groupLessonId, $studentPersonId );
	}

	/**
	 * Отметить всех активных учеников группы на занятии (паттерн «всем present → флипнуть»).
	 */
	public function markAll( int $groupLessonId, bool $present, int $actorUserId ): void {
		$row = $this->groupLessons->find( $groupLessonId );
		if ( ! $row ) {
			return;
		}
		$this->assertOrdinaryGroup( $row->groupId );
		if ( $this->isExtra( $row ) ) {
			// Дополнительное занятие: отмечаются только его ученики, каждый — на своей строке.
			foreach ( $this->extraUnit( $row ) as $member ) {
				$this->attendance->upsert( $member->id, (int) $member->studentPersonId, $present, $actorUserId );
				$this->notifyAttendance(
					$member,
					(int) $member->studentPersonId,
					$this->notifications->studentSnapshotName( (int) $member->studentPersonId, $member->groupId ),
					$present
				);
			}
			return;
		}
		$row = $this->sessionHead( $row );
		$otherTopics = $this->markedOtherTopics( $row );
		foreach ( $this->records->findActiveByGroupId( $row->groupId ) as $rec ) {
			$this->attendance->upsert( $row->id, $rec->studentPersonId, $present, $actorUserId );
			$this->clearOtherMarks( $otherTopics, $rec->studentPersonId );
			$this->notifyAttendance(
				$row,
				$rec->studentPersonId,
				trim( "{$rec->snapshotLastName} {$rec->snapshotFirstName}" ),
				$present
			);
		}
	}

	/**
	 * Индивидуальная группа: прошедшее занятие — значит ученик был, поэтому «+» ставится сам.
	 * Занятие без отметок получает «присутствовал» для его ученика; уже выставленную отметку (в том числе «Н») не трогает,
	 * уведомлений и серий пропусков тут нет — отметка всегда положительная. Вызывает cron-тик.
	 *
	 * @param string $now Текущее время сайта (`Y-m-d H:i:s`), с которым сравнивается конец занятия.
	 *
	 * @return int Сколько отметок поставлено.
	 */
	public function autoMarkIndividualGroups( string $now ): int {
		$marked = 0;
		foreach ( $this->groupLessons->listEndedInIndividualGroupsWithoutAttendance( $now ) as $lesson ) {
			if ( (int) ( $this->groups->findById( $lesson->groupId )->self_paced_course_id ?? 0 ) > 0 ) {
				continue;
			}
			foreach ( $this->notifications->lessonStudentPersonIds( $lesson ) as $studentPersonId ) {
				if ( $this->attendance->insertPresentIfMissing( $lesson->id, $studentPersonId, self::SYSTEM_USER ) ) {
					++$marked;
				}
			}
		}

		return $marked;
	}

	/** Отметку поставила система, а не пользователь (`attendance.marked_by`). */
	public const SYSTEM_USER = 0;

	/** Сколько пропусков подряд — уже повод тревожить родителя («более 2 занятий»). */
	private const ABSENCE_STREAK = 3;

	/**
	 * Сколько пропусков подряд — сигнал администратору. Меньше родительского:
	 * администратор узнаёт раньше родителя и успевает вмешаться.
	 */
	public const ADMIN_ABSENCE_STREAK = 2;

	/**
	 * Уведомления по отметке. Сама Н сразу не уведомляет: «пропущено занятие»
	 * уходит через 30 минут после отметки ({@see \Inc\Services\Profile\NotificationCronService}),
	 * чтобы ошибочную Н успели исправить. Здесь — только серия пропусков подряд
	 * (родителю) и отзыв уже отправленного «пропущено» при исправлении Н.
	 */
	private function notifyAttendance( GroupLessonDTO $lesson, int $studentPersonId, string $studentName, bool $present ): void {
		if ( $present ) {
			$this->retractMissed( $lesson->id, $studentPersonId );
			return;
		}

		$this->notifyAbsenceStreak( $lesson->groupId, $studentPersonId, $studentName );
	}

	/** Отзывает «пропущено занятие» у ученика и родителей. */
	private function retractMissed( int $groupLessonId, int $studentPersonId ): void {
		$studentUserId = $this->notifications->studentUserId( $studentPersonId );
		$this->notifications->retract(
			array_merge(
				$this->notifications->guardianUserIds( $studentPersonId ),
				null !== $studentUserId ? array( $studentUserId ) : array()
			),
			"att:{$groupLessonId}:{$studentPersonId}"
		);
	}

	/**
	 * Серия пропусков ученика: {@see self::ADMIN_ABSENCE_STREAK} подряд —
	 * администратору, {@see self::ABSENCE_STREAK} — родителю. Одна плитка на
	 * серию: ключ — первое занятие серии, следующие пропуски той же серии не дублируют.
	 * В общей (дополнительной) группе серия не тревожит никого: основное обучение ученика идёт в другой группе.
	 */
	private function notifyAbsenceStreak( int $groupId, int $studentPersonId, string $studentName ): void {
		if ( $this->notifications->isSharedGroup( $groupId ) ) {
			return;
		}

		$streak = $this->absenceStreaks( $groupId )[ $studentPersonId ] ?? array();
		if ( count( $streak ) < self::ADMIN_ABSENCE_STREAK ) {
			return;
		}

		$payload = array(
			'student_name' => $studentName,
			'count'        => count( $streak ),
			'group_name'   => $this->notifications->groupName( $groupId ),
		);
		$first = end( $streak );

		$this->notifications->push(
			$this->notifications->adminUserIds(),
			NotificationType::AbsenceStreak,
			sprintf( 'absent_streak_admin:%d:%d', $studentPersonId, $first ),
			$payload,
			(string) add_query_arg( array( 'screen' => 'summary' ), PageRoutes::UserProfile->url() ),
			$groupId
		);

		if ( count( $streak ) < self::ABSENCE_STREAK ) {
			return;
		}

		$this->notifications->push(
			$this->notifications->guardianUserIds( $studentPersonId ),
			NotificationType::AbsenceStreak,
			sprintf( 'absent_streak:%d:%d', $studentPersonId, $first ),
			$payload,
			(string) add_query_arg( array( 'screen' => LearnerScreen::Attendance->key( true ) ), PageRoutes::UserProfile->url() ),
			$groupId
		);
	}

	/**
	 * Текущие серии пропусков группы: по последним отметкам ученика в журнале,
	 * от самого свежего занятия назад до первого «был». Учитываются групповые
	 * занятия с датой; ученик без серии в ответ не попадает.
	 *
	 * @return array<int, int[]> person id → id занятий серии, свежие первыми
	 */
	public function absenceStreaks( int $groupId ): array {
		$rows = $this->groupLessons->listByGroup( $groupId );
		$dates = array();
		foreach ( $rows as $row ) {
			if ( ! $row->kind->isIndividual() && null !== $row->scheduledAt && null === $row->sessionHeadId ) {
				$dates[ $row->id ] = $row->scheduledAt;
			}
		}
		arsort( $dates, SORT_STRING );
		$matrix = $this->attendanceMatrix( $groupId, $rows );
		$streaks = array();
		$finished = array();
		foreach ( array_keys( $dates ) as $id ) {
			foreach ( $matrix[ $id ] ?? array() as $personId => $present ) {
				if ( $present ) {
					$finished[ $personId ] = true;
				} elseif ( ! isset( $finished[ $personId ] ) ) {
					$streaks[ $personId ][] = $id;
				}
			}
		}

		return $streaks;
	}

	/**
	 * Дата первой отметки посещаемости занятия ('Y-m-d H:i:s') или null — когда
	 * занятие реально прошло, если в КТП у него даты нет.
	 */
	public function firstMarkedAt( int $groupLessonId ): ?string {
		$marks = array_map(
			static fn( $a ): string => $a->markedAt,
			$this->attendance->listByGroupLesson( $groupLessonId )
		);

		return array() === $marks ? null : min( $marks );
	}

	/**
	 * Одна строка для напоминания на группу и интервал занятия. Отметка по любой теме закрывает весь интервал.
	 *
	 * @param GroupLessonDTO[] $rows Строки с вычисленным hasAttendance.
	 * @return GroupLessonDTO[] По одной теме (первая по КТП) на незаполненное занятие.
	 */
	public static function unfilledGroupSessions( array $rows ): array {
		$sessions = array();
		$marked   = array();
		foreach ( $rows as $row ) {
			if ( null === $row->scheduledAt || $row->kind->isIndividual() || LessonStatus::fromValueOrDefault( $row->status )->freesSlot() ) {
				continue;
			}
			$end = $row->endsAt ?? ( new \DateTimeImmutable( $row->scheduledAt ) )->modify( '+60 minutes' )->format( 'Y-m-d H:i:s' );
			$key = "{$row->groupId}:{$row->scheduledAt}:{$end}";
			if ( $row->hasAttendance ) {
				$marked[ $key ] = true;
			}
			$first = $sessions[ $key ] ?? null;
			if ( null === $first || array( $row->position, $row->id ) < array( $first->position, $first->id ) ) {
				$sessions[ $key ] = $row;
			}
		}

		return array_values( array_diff_key( $sessions, $marked ) );
	}

	/**
	 * Матрица посещаемости группы для журнала.
	 *
	 * @return array<int, array<int, bool>> groupLessonId => [studentPersonId => isPresent]
	 */
	public function matrixForGroup( int $groupId ): array {
		return $this->attendanceMatrix( $groupId, $this->groupLessons->listByGroup( $groupId ) );
	}

	/** @param GroupLessonDTO[] $rows */
	private function attendanceMatrix( int $groupId, array $rows ): array {
		// Отметки дополнительных занятий лежат под строкой ученика; журнал адресует их ключом единицы.
		$unitKeys = ExtraLessonUnits::keyMap( $rows );
		foreach ( $rows as $row ) {
			if ( null !== $row->sessionHeadId ) {
				$unitKeys[ $row->id ] = $row->sessionHeadId;
			}
		}

		$matrix = array();
		foreach ( $this->attendance->listByGroup( $groupId ) as $a ) {
			$id = $unitKeys[ $a->groupLessonId ] ?? $a->groupLessonId;
			if ( $id === $a->groupLessonId || ! isset( $matrix[ $id ][ $a->studentPersonId ] ) ) {
				$matrix[ $id ][ $a->studentPersonId ] = $a->isPresent;
			}
		}
		return $matrix;
	}

	/** Дополнительное занятие для части группы (строка на ученика с общим ключом и временем). */
	private function isExtra( GroupLessonDTO $row ): bool {
		return $row->kind->isIndividual() && null !== $row->extraKey && null !== $row->scheduledAt && null !== $row->studentPersonId;
	}

	/**
	 * Строки одного дополнительного занятия: общий ключ и то же время.
	 *
	 * @return non-empty-list<GroupLessonDTO>
	 */
	private function extraUnit( GroupLessonDTO $row ): array {
		$unit = ExtraLessonUnits::group( array_filter(
			$this->groupLessons->listExtraSiblings( $row ),
			static fn( GroupLessonDTO $sibling ): bool => $sibling->scheduledAt === $row->scheduledAt
		) );

		return $unit[0] ?? array( $row );
	}

	/**
	 * Строка, под которой хранится отметка ученика: у обычного занятия — оно само, у дополнительного — строка ученика.
	 *
	 * @throws \InvalidArgumentException Ученик не участвует в дополнительном занятии
	 */
	private function ownRow( GroupLessonDTO $lesson, int $studentPersonId ): GroupLessonDTO {
		if ( ! $this->isExtra( $lesson ) ) {
			return $this->sessionHead( $lesson );
		}

		return ExtraLessonUnits::rowOf( $this->extraUnit( $lesson ), $studentPersonId )
			?? throw new \InvalidArgumentException( 'Ученик не участвует в этом дополнительном занятии.' );
	}

	private function sessionHead( GroupLessonDTO $row ): GroupLessonDTO {
		return null === $row->sessionHeadId ? $row : ( $this->groupLessons->find( $row->sessionHeadId ) ?? $row );
	}

	/** Старые отметки могли храниться на каждой теме до объединения колонок. */
	private function markedOtherTopics( GroupLessonDTO $row ): array {
		if ( $row->kind->isIndividual() || null === $row->scheduledAt ) {
			return array();
		}
		return array_filter(
			$this->groupLessons->listByGroupAndDay( $row->groupId, substr( $row->scheduledAt, 0, 10 ) ),
			static fn( GroupLessonDTO $topic ): bool => $topic->sessionHeadId === $row->id && $topic->hasAttendance
		);
	}

	/** @param GroupLessonDTO[] $topics */
	private function clearOtherMarks( array $topics, int $personId ): void {
		foreach ( $topics as $topic ) {
			$this->attendance->delete( $topic->id, $personId );
			$this->retractMissed( $topic->id, $personId );
		}
	}

	/** Attendance belongs only to ordinary groups, including shared scheduled groups. */
	private function assertOrdinaryGroup( int $groupId ): void {
		if ( (int) ( $this->groups->findById( $groupId )->self_paced_course_id ?? 0 ) > 0 ) {
			throw new \InvalidArgumentException( 'В самостоятельном курсе посещаемость не ведётся.' );
		}
	}

}
