<?php

declare( strict_types=1 );

namespace Inc\Services\Group;

use Inc\Enums\Course\AccessMode;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;

/**
 * Генерирует упорядоченные слоты-занятия из повторяющегося расписания группы.
 *
 * Алгоритм: разворот group.meetings[] × [period.start..period.end] − holidays[]
 * → datetime-слоты по порядку. Не назначает темы и не изменяет БД.
 */
class SessionCalendarService {

	public function __construct(
		private readonly GroupsRepository        $groups,
		private readonly AcademicPeriodRepository $periods,
	) {}

	/**
	 * Генерирует слоты занятий для группы.
	 *
	 * @param int $groupId
	 * @return array{scheduled_at:string,ends_at:string,room:int}[]  — UTC datetime строки + кабинет дня
	 */
	public function generate( int $groupId ): array {
		$group = $this->groups->findById( $groupId );
		if ( ! $group ) {
			return array();
		}

		// Индивидуальная группа: штатных слотов нет, даже если в `meetings` остались записи.
		if ( AccessMode::Individual === AccessMode::fromValueOrDefault( (string) ( $group->access_mode ?? '' ) ) ) {
			return array();
		}

		return $this->generateSlots( $group, $this->groups->getMeetings( $groupId ) );
	}

	/** Generate directly from a full group row already selected by the caller. */
	public function generateForGroup( object $group ): array {
		if ( AccessMode::Individual === AccessMode::fromValueOrDefault( (string) ( $group->access_mode ?? '' ) ) ) {
			return array();
		}
		$decoded = json_decode( (string) ( $group->meetings ?? '' ), true );
		return $this->generateSlots( $group, is_array( $decoded ) ? MeetingsNormalizer::normalizeList( $decoded ) : array() );
	}

	private function generateSlots( object $group, array $meetings ): array {
		if ( empty( $meetings ) ) {
			return array();
		}

		$period = $this->periods->getById( (string) $group->academic_period_id );
		if ( ! $period || ! $period->start_date || ! $period->end_date ) {
			return array();
		}

		$holidays = array_flip( $period->holidays );
		$slots    = array();

		$start = new \DateTimeImmutable( $period->start_date . ' 00:00:00' );
		$end   = new \DateTimeImmutable( $period->end_date . ' 23:59:59' );

		// ISO weekday: 1=Mon … 7=Sun  (PHP N format)
		foreach ( $meetings as $meeting ) {
			$weekday     = (int) ( $meeting['weekday'] ?? 0 );
			$time        = (string) ( $meeting['time'] ?? '' );
			$durationMin = (int) ( $meeting['duration_min'] ?? 60 );
			$roomId      = (int) ( $meeting['room'] ?? 0 );

			// Встреча без корректного дня недели или времени — не слот. Никаких
			// 09:00-заглушек: время занятия берётся только из расписания группы.
			if ( $weekday < 1 || $weekday > 7 || ! preg_match( '/^\d{1,2}:\d{2}$/', $time ) ) {
				continue;
			}

			// Jump directly to the first matching weekday, then advance by calendar weeks.
			$offset = ( $weekday - (int) $start->format( 'N' ) + 7 ) % 7;
			$cursor = $start->modify( "+{$offset} days" );
			while ( $cursor <= $end ) {
				$dateStr = $cursor->format( 'Y-m-d' );
				if ( ! isset( $holidays[ $dateStr ] ) ) {
					$scheduledAt = $dateStr . ' ' . $time . ':00';
					$endsAt      = ( new \DateTimeImmutable( $scheduledAt ) )
						->modify( "+{$durationMin} minutes" )
						->format( 'Y-m-d H:i:s' );
					$slots[] = array(
						'scheduled_at' => $scheduledAt,
						'ends_at'      => $endsAt,
						'room'         => $roomId,
					);
				}
				$cursor = $cursor->modify( '+7 days' );
			}
		}

		usort( $slots, static fn( $a, $b ) => strcmp( $a['scheduled_at'], $b['scheduled_at'] ) );

		return $slots;
	}

	/**
	 * Метаданные периода для рендера календаря КТП: границы периода, выходные
	 * и уникальные даты занятий (из сгенерированных слотов).
	 *
	 * @return array{period:?array{start_date:string,end_date:string}, holidays:string[], lessonDays:string[], lessonTimes:array<string,string>}
	 */
	public function periodMeta( int $groupId ): array {
		$group = $this->groups->findById( $groupId );
		if ( ! $group ) {
			return array( 'period' => null, 'holidays' => array(), 'lessonDays' => array(), 'lessonTimes' => array() );
		}

		$period = $this->periods->getById( (string) $group->academic_period_id );
		$slots  = $this->generate( $groupId );

		$lessonDays = array();
		// T12.4: время занятия по дате ('16:00–17:30') для ячейки календаря КТП.
		// Если у группы 2 слота в один день — берём время первого (редкий случай).
		$lessonTimes = array();
		foreach ( $slots as $slot ) {
			$date               = substr( $slot['scheduled_at'], 0, 10 );
			$lessonDays[ $date ] = true;
			if ( ! isset( $lessonTimes[ $date ] ) ) {
				$lessonTimes[ $date ] = substr( $slot['scheduled_at'], 11, 5 ) . '–' . substr( $slot['ends_at'], 11, 5 );
			}
		}

		return array(
			'period'     => $period && $period->start_date && $period->end_date
				? array( 'start_date' => $period->start_date, 'end_date' => $period->end_date )
				: null,
			'holidays'    => $period ? array_values( $period->holidays ) : array(),
			'lessonDays'  => array_keys( $lessonDays ),
			'lessonTimes' => $lessonTimes,
		);
	}
}
