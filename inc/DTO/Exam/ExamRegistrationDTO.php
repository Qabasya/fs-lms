<?php
/**
 * Запись участия в конкретный сеанс и состояние занимаемого места.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\DTO\Exam;

/** Запись участия в конкретный сеанс и состояние занимаемого места. */
readonly class ExamRegistrationDTO {

	/** Принимает типизированные поля без обращения к хранилищу. */
	public function __construct(
		public int $id,
		public int $participationId,
		public int $sessionId,
		public string $status,
		public ?int $activeSlot,
		public ?string $requestKey,
		public ?string $reason,
		public ?int $actorUserId,
		public ?string $arrivedAt,
		public ?int $arrivedByUserId,
		public ?int $seatNo,
		public string $createdAt,
		public ?string $cancelledAt,
		public ?string $transferredAt,
		public ?string $missedAt,
		public ?int $assignedAssessmentId = null,
	) {}

	/** Восстанавливает типы полей из строки репозитория. */
	public static function fromArray( array $row ): self {
		return new self(
			id               : (int) $row['id'],
			participationId  : (int) $row['participation_id'],
			sessionId        : (int) $row['session_id'],
			status           : (string) $row['status'],
			activeSlot       : isset( $row['active_slot'] ) ? (int) $row['active_slot'] : null,
			requestKey       : $row['request_key'] ?? null,
			reason           : $row['reason'] ?? null,
			actorUserId      : isset( $row['actor_user_id'] ) ? (int) $row['actor_user_id'] : null,
			arrivedAt        : $row['arrived_at'] ?? null,
			arrivedByUserId  : isset( $row['arrived_by_user_id'] ) ? (int) $row['arrived_by_user_id'] : null,
			seatNo           : isset( $row['seat_no'] ) ? (int) $row['seat_no'] : null,
			createdAt        : (string) $row['created_at'],
			cancelledAt      : $row['cancelled_at'] ?? null,
			transferredAt    : $row['transferred_at'] ?? null,
			missedAt         : $row['missed_at'] ?? null,
			assignedAssessmentId: isset( $row['assigned_assessment_id'] ) ? (int) $row['assigned_assessment_id'] : null,
		);
	}
}
