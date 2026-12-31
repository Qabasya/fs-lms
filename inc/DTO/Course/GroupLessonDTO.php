<?php

declare( strict_types=1 );

namespace Inc\DTO\Course;

use Inc\Enums\Course\LessonKind;
use Inc\Enums\Course\LessonStatus;

readonly class GroupLessonDTO {

	/**
	 * @param int      $id
	 * @param int      $groupId
	 * @param int      $lessonId
	 * @param int      $position
	 * @param int[]|null $workIdsSnapshot  NULL = урок ещё не публиковался (copy-on-publish)
	 * @param int[]    $extraWorkIds       доп. работы только для этой группы
	 * @param string|null $scheduledAt
	 * @param string|null $endsAt
	 * @param bool     $isPinned           дата закреплена вручную
	 * @param int|null $teacherUserId
	 * @param string   $visibility         hidden|open|archived
	 * @param string|null $openedAt
	 * @param string|null $homeworkDueAt
	 * @param bool     $allowLate
	 * @param string|null $recordingUrl
	 * @param int|null $createdByUserId
	 * @param int|null $updatedByUserId
	 */
	public function __construct(
		public int     $id,
		public int     $groupId,
		public ?int    $lessonId,
		public int     $position,
		public ?array  $workIdsSnapshot,
		public array   $extraWorkIds,
		public ?string $scheduledAt,
		public ?string $endsAt,
		public bool    $isPinned,
		public ?int    $teacherUserId,
		public string  $visibility,
		public ?string $openedAt,
		public ?string $homeworkDueAt,
		public bool    $allowLate,
		public ?string $recordingUrl,
		public ?int    $createdByUserId,
		public ?int    $updatedByUserId,
		public ?string $label = null,
		/** Тип занятия (D3): групповое или индивидуальное. */
		public LessonKind $kind = LessonKind::Group,
		/** scheduled|held|cancelled|moved — план/факт (D3). */
		public string  $status = 'scheduled',
		/** Ученик индивидуального занятия (NULL для групповых). */
		public ?int    $studentPersonId = null,
		/** Кабинет занятия (override дефолта группы); NULL = кабинет группы. */
		public ?int    $roomId = null,
		/**
		 * Дедлайны работ занятия (T12.2, D13): work_id => 'Y-m-d H:i:s'. Per-work,
		 * приоритетнее legacy `$homeworkDueAt` (см. {@see self::deadlineForWork()}).
		 *
		 * @var array<int,string>
		 */
		public array   $workDeadlines = array(),
		/** Продолжение темы (T12.6, D14): id исходной строки, либо null для «родной». */
		public ?int    $continuedFromId = null,
		/**
		 * По занятию отмечена посещаемость (вычисляемое поле выборок
		 * {@see \Inc\Repositories\WPDBRepositories\GroupLessonRepository}, не колонка).
		 */
		public bool    $hasAttendance = false,
		/**
		 * Внешняя ссылка на запись (облако), которую вставил преподаватель. Отдельно от
		 * `$recordingUrl` (указатель хранилища `s3://…`): это ещё и запасной вариант,
		 * если запись из хранилища не открылась.
		 */
		public ?string $recordingLink = null,
		public bool $recordingSkipped = false,
		/** Общий ключ строк одного дополнительного занятия для части группы; null — обычное занятие. */
		public ?string $extraKey = null,
		/** Своя ссылка на трансляцию занятия; null — действует ссылка группы. */
		public ?string $broadcastUrl = null,
		/** Первая тема этого же занятия, если текущая тема дополнительная. */
		public ?int $sessionHeadId = null,
		public bool $broadcastDisabled = false,
	) {}

	/**
	 * Ссылка на трансляцию занятия: своя, если преподаватель её задал, иначе ссылка группы.
	 *
	 * @param string|null $groupUrl `groups.broadcast_url`
	 */
	public function effectiveBroadcastUrl( ?string $groupUrl ): string {
		return $this->broadcastDisabled ? '' : (string) ( $this->broadcastUrl ?? $groupUrl ?? '' );
	}

	public static function fromArray( array $row ): self {
		return new self(
			id              : (int) $row['id'],
			groupId         : (int) $row['group_id'],
			lessonId        : isset( $row['lesson_id'] ) ? (int) $row['lesson_id'] : null,
			position        : (int) $row['position'],
			workIdsSnapshot : isset( $row['work_ids_snapshot'] )
				? self::jsonIds( $row['work_ids_snapshot'] )
				: null,
			extraWorkIds    : self::jsonIds( $row['extra_work_ids'] ?? null ),
			scheduledAt     : $row['scheduled_at'] ?? null,
			endsAt          : $row['ends_at'] ?? null,
			isPinned        : (bool) ( $row['is_pinned'] ?? false ),
			teacherUserId   : isset( $row['teacher_user_id'] ) ? (int) $row['teacher_user_id'] : null,
			visibility      : (string) ( $row['visibility'] ?? 'hidden' ),
			openedAt        : $row['opened_at'] ?? null,
			homeworkDueAt   : $row['homework_due_at'] ?? null,
			allowLate       : (bool) ( $row['allow_late'] ?? true ),
			recordingUrl    : $row['recording_url'] ?? null,
			createdByUserId : isset( $row['created_by_user_id'] ) ? (int) $row['created_by_user_id'] : null,
			updatedByUserId : isset( $row['updated_by_user_id'] ) ? (int) $row['updated_by_user_id'] : null,
			label                : isset( $row['label'] ) && '' !== $row['label'] ? (string) $row['label'] : null,
			kind            : LessonKind::fromValueOrDefault( (string) ( $row['kind'] ?? '' ) ),
			status          : (string) ( $row['status'] ?? 'scheduled' ),
			studentPersonId : isset( $row['student_person_id'] ) ? (int) $row['student_person_id'] : null,
			roomId          : isset( $row['room_id'] ) && '' !== $row['room_id'] ? (int) $row['room_id'] : null,
			workDeadlines   : self::jsonDeadlines( $row['work_deadlines'] ?? null ),
			continuedFromId : isset( $row['continued_from_id'] ) && '' !== $row['continued_from_id'] ? (int) $row['continued_from_id'] : null,
			hasAttendance   : ! empty( $row['has_attendance'] ),
			recordingLink   : isset( $row['recording_link'] ) && '' !== $row['recording_link'] ? (string) $row['recording_link'] : null,
			recordingSkipped: ! empty( $row['recording_skipped'] ),
			extraKey        : isset( $row['extra_key'] ) && '' !== $row['extra_key'] ? (string) $row['extra_key'] : null,
			sessionHeadId   : isset( $row['session_head_id'] ) ? (int) $row['session_head_id'] : null,
			broadcastUrl    : isset( $row['broadcast_url'] ) && '' !== $row['broadcast_url'] ? (string) $row['broadcast_url'] : null,
			broadcastDisabled: ! empty( $row['broadcast_disabled'] ),
		);
	}

	/**
	 * Занятие состоялось — это факт журнала, а не пункт плана: проведено
	 * (`held`) или по нему отмечена посещаемость. Операции КТП (перенос,
	 * возврат в пул, вытеснение, сдвиг хвоста) дату такого занятия не меняют
	 * и не снимают — иначе отметки журнала уехали бы на другое число или
	 * пропали из него вместе со столбцом.
	 */
	public function isFact(): bool {
		return LessonStatus::Held === LessonStatus::fromValueOrDefault( $this->status ) || $this->hasAttendance;
	}

	/** Встреча в расписании конкретного ученика, включая его индивидуальные занятия. */
	public function isScheduledFor( int $personId ): bool {
		return ! empty( $this->scheduledAt )
			&& ! LessonStatus::fromValueOrDefault( $this->status )->freesSlot()
			&& ( ! $this->kind->isIndividual() || $this->studentPersonId === $personId );
	}

	/** Есть хоть какая-то запись: указатель хранилища или внешняя ссылка. */
	public function hasRecording(): bool {
		return ( null !== $this->recordingUrl && '' !== $this->recordingUrl ) || null !== $this->recordingLink;
	}

	/**
	 * Для трансляции факт посещения не завершает занятие с датой. Учитываем запись и конец слота
	 * (без `ends_at` — час от начала, как в {@see \Inc\Services\Course\RoomAssignmentService}).
	 *
	 * @param string $now Текущее время сайта 'Y-m-d H:i:s'
	 */
	public function isOver( string $now ): bool {
		if ( $this->hasRecording() ) {
			return true;
		}
		if ( null === $this->scheduledAt || '' === $this->scheduledAt ) {
			return $this->isFact();
		}

		$end = $this->endsAt ?? ( new \DateTimeImmutable( $this->scheduledAt ) )->modify( '+60 minutes' )->format( 'Y-m-d H:i:s' );

		return $end <= $now;
	}

	public function isPublished(): bool {
		return $this->workIdsSnapshot !== null;
	}

	/**
	 * Эффективный дедлайн работы (T12.2, D13): per-work дедлайн, иначе legacy
	 * `homeworkDueAt` занятия (фолбэк), иначе null (дедлайна нет).
	 */
	public function deadlineForWork( int $workId ): ?string {
		return $this->workDeadlines[ $workId ] ?? $this->homeworkDueAt;
	}

	/**
	 * Ключ, под которым хранится прогресс ученика (сдачи, попытки, проверки, шаги).
	 *
	 * Продолжение темы на другую дату (`continuedFromId`) не заводит свой прогресс: ученик
	 * дорешивает то же самое, поэтому результаты копятся в исходной строке. Цепочек длиннее
	 * двух строк не бывает (`ProgramCompositionService`), так что одного шага достаточно.
	 */
	public function progressId(): int {
		return $this->continuedFromId ?? $this->id;
	}

	/** @return array<int,string> */
	private static function jsonDeadlines( mixed $raw ): array {
		if ( null === $raw || '' === $raw ) {
			return array();
		}
		$decoded = json_decode( (string) $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$out = array();
		foreach ( $decoded as $workId => $deadline ) {
			if ( is_string( $deadline ) && '' !== $deadline ) {
				$out[ (int) $workId ] = $deadline;
			}
		}
		return $out;
	}

	private static function jsonIds( mixed $raw ): array {
		if ( null === $raw || '' === $raw ) {
			return array();
		}
		$decoded = json_decode( (string) $raw, true );
		return is_array( $decoded )
			? array_values( array_filter( array_map( 'intval', $decoded ) ) )
			: array();
	}
}
