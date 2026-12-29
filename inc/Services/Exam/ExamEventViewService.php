<?php
/**
 * Варианты фильтров проведения для доски, результатов и статистики.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Exam\ExamEventDTO;
use Inc\Enums\Exam\ExamSessionStatus;
use Inc\Repositories\WPDBRepositories\ExamRegistrationRepository;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Repositories\WPDBRepositories\ExamSourceRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;

/** Варианты фильтров проведения для доски, результатов и статистики. */
class ExamEventViewService {

	/** Получает сеансы и источники для общих сводок и фильтров проведения. */
	public function __construct(
		private readonly ExamSessionRepository $sessions,
		private readonly ExamSourceRepository $sources,
		private readonly ExamRegistrationRepository $registrations,
		private readonly ExamTime $time,
		private readonly RoomRepository $rooms,
	) {}

	/**
	 * Готовит варианты источника гостей для фильтра выбранного проведения.
	 *
	 * @return list<array{id: int, label: string}>
	 */
	public function sourceOptions( int $eventId ): array {
		return array_map(
			static fn ( $source ): array => array(
				'id'    => $source->id,
				'label' => $source->schoolName . ' · ' . $source->grade . ' класс',
			),
			$this->sources->listByEvent( $eventId )
		);
	}

	/**
	 * Сеансы проведения для переключателей. Число записей запрашивается только для доски.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function siblings( ExamEventDTO $event, bool $includeRegistered = true, ?array $allowedSessionIds = null ): array {
		$list   = array();
		$nowUtc = $this->time->nowUtc();
		$roomNames = array_column( $this->rooms->findAll(), 'name', 'id' );
		foreach ( $this->sessions->findByEvent( $event->id ) as $session ) {
			if ( ExamSessionStatus::Cancelled->value === $session->status || ( null !== $allowedSessionIds && ! in_array( $session->id, $allowedSessionIds, true ) ) ) {
				continue;
			}
			$start  = $this->time->toLocal( $session->scheduledAt );
			$item = array(
				'id'         => $session->id,
				'date'       => substr( $start, 0, 10 ),
				'time_start' => substr( $start, 11, 5 ),
				'room_name'  => $roomNames[ $session->roomId ] ?? '',
				'free'       => $session->freeSeats(),
				'status'     => $session->status,
				// Сеанс уже закончился: переключатель его показывает, но переносить на него записи нельзя.
				'is_past'    => $session->plannedEndAt <= $nowUtc,
			);
			// Число записей нужно только на доске, не в фильтрах сводок.
			if ( $includeRegistered ) {
				$item['registered'] = $this->registrations->countActiveBySession( $session->id );
			}
			$list[] = $item;
		}

		return $list;
	}
}
