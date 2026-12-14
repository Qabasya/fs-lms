<?php
/**
 * Сеанс проведения: расписание, площадка, вместимость и счётчики занятых мест.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\DTO\Exam;

/** Сеанс проведения: расписание, площадка, вместимость и счётчики занятых мест. */
readonly class ExamSessionDTO {

	/** Принимает типизированные поля без обращения к хранилищу. */
	public function __construct(
		public int $id,
		public int $eventId,
		public int $assessmentId,
		public string $scheduledAt,
		public string $plannedEndAt,
		public int $roomId,
		public int $capacity,
		public int $occupiedCount,
		public int $responsibleUserId,
		public string $status,
		public ?string $firstStartedAt,
		public ?string $cancelReason,
		public int $version,
		public string $createdAt,
		public string $updatedAt,
		/** Сеанс виден ученикам и родителям (они могут записываться); false — только гости. */
		public bool $visibleToStudents = true,
		/** @var list<int> Additional variants in the order shown to staff. */
		public array $additionalAssessmentIds = array(),
	) {}

	/** Восстанавливает типы полей из строки репозитория. */
	public static function fromArray( array $row ): self {
		return new self(
			id                  : (int) $row['id'],
			eventId             : (int) $row['event_id'],
			assessmentId        : (int) $row['assessment_id'],
			scheduledAt         : (string) $row['scheduled_at'],
			plannedEndAt        : (string) $row['planned_end_at'],
			roomId              : (int) $row['room_id'],
			capacity            : (int) $row['capacity'],
			occupiedCount       : (int) $row['occupied_count'],
			responsibleUserId   : (int) $row['responsible_user_id'],
			status              : (string) $row['status'],
			firstStartedAt      : $row['first_started_at'] ?? null,
			cancelReason        : $row['cancel_reason'] ?? null,
			version             : (int) $row['version'],
			createdAt           : (string) $row['created_at'],
			updatedAt           : (string) $row['updated_at'],
			visibleToStudents   : ! isset( $row['visible_to_students'] ) || (bool) $row['visible_to_students'],
			additionalAssessmentIds: self::decodeAdditionalIds( $row['additional_assessment_ids'] ?? null, (int) $row['assessment_id'] ),
		);
	}

	/** @return list<int> Main variant first, then the ordered optional variants. */
	public function assessmentIds(): array {
		return array_merge( array( $this->assessmentId ), $this->additionalAssessmentIds );
	}

	/** @return list<int> Decode stored legacy NULL/JSON without adding duplicates or the main variant. */
	public static function decodeAdditionalIds( mixed $raw, int $main ): array {
		$ids = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $ids ) ) {
			return array();
		}
		return array_values( array_unique( array_filter(
			array_map( 'intval', array_filter( $ids, static fn( $value ): bool => is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) ),
			static fn( int $id ): bool => $id > 0 && $id !== $main
		) ) );
	}

	public function allowsAssessment( int $assessmentId ): bool {
		return in_array( $assessmentId, $this->assessmentIds(), true );
	}

	/** Свободные места: вместимость минус занятые (брони гостей входят в занятые). */
	public function freeSeats(): int {
		return max( 0, $this->capacity - $this->occupiedCount );
	}

	/** Сеанс «заперт»: уже была начата хотя бы одна попытка — общие параметры менять нельзя. */
	public function isLocked(): bool {
		return null !== $this->firstStartedAt;
	}
}
