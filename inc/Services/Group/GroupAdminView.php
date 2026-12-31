<?php

declare( strict_types=1 );

namespace Inc\Services\Group;

use Inc\DTO\Settings\AcademicPeriodDTO;
use Inc\Enums\Course\WeekDay;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Services\Enrollment\AcademicPeriodService;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;

/** Shared data for the administrative group directory in both shells. */
final class GroupAdminView {
	public function __construct(
		private readonly SubjectRepository $subjects,
		private readonly AcademicPeriodRepository $periods,
		private readonly UserRepository $users,
		private readonly AcademicPeriodService $period_service,
		private readonly GroupsRepository $groupsRepository,
		private readonly StudentRecordRepository $studentRecordRepository,
		private readonly RoomRepository $rooms,
	) {}

	/**
	 * Форматирует расписание группы построчно с кабинетом каждого дня (Эпик 10):
	 * «Вторник 09:25 - 10:10 · Каб. 315». Порядок строк — как в `meetings`.
	 *
	 * @param array<int,mixed>  $meetings
	 * @param array<int,string> $roomNames id кабинета → название
	 */
	private function formatScheduleWithRooms( array $meetings, array $roomNames ): string {
		$lines = array();
		foreach ( $meetings as $mt ) {
			if ( ! is_array( $mt ) ) {
				continue;
			}
			$day = WeekDay::tryFrom( (string) ( $mt['day'] ?? '' ) );
			if ( null === $day ) {
				continue;
			}
			$start  = (string) ( $mt['start'] ?? '' );
			$end    = (string) ( $mt['end'] ?? '' );
			$time   = ( '' !== $start && '' !== $end ) ? " {$start} - {$end}" : '';
			$roomId = (int) ( $mt['room'] ?? 0 );
			$room   = $roomId && isset( $roomNames[ $roomId ] ) ? ' · ' . $roomNames[ $roomId ] : '';
			$lines[] = $day->fullLabel() . $time . $room;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Страница групп
	 *
	 * @return array
	 */
	public function data( array $filters ): array {
		$raw_periods    = $this->periods->readAll();
		$period_dtos    = array_map( fn( array $p ) => AcademicPeriodDTO::fromArray( $p ), $raw_periods );
		$sorted         = $this->period_service->getSortedPeriods( $period_dtos );
		$current_period = $sorted['current'];
		$other_periods  = $sorted['other'];

		$selected_period_id = (string) ( $filters['period_filter'] ?? '' );
		if ( '' === $selected_period_id ) {
			$selected_period_id = $current_period['id'] ?? '';
		}

		$filter_subject_key = (string) ( $filters['subject_key'] ?? '' );
		$filter_teacher_id  = (int) ( $filters['teacher_id'] ?? 0 );
		$filter_room_id     = (int) ( $filters['room_id'] ?? 0 );
		$filter_group_type = \Inc\Enums\Course\GroupType::tryFrom( (string) ( $filters['group_type'] ?? '' ) );

		$groups_filters = array_filter( array(
			'subject_key' => $filter_subject_key,
			'teacher_id'  => $filter_teacher_id > 0 ? $filter_teacher_id : '',
			'room_id'     => $filter_room_id > 0 ? $filter_room_id : '',
			'group_type'  => $filter_group_type?->value ?? '',
		) );

		$groups   = '' !== $selected_period_id
			? $this->groupsRepository->findByFilters( $selected_period_id, $filter_subject_key, $filter_teacher_id, $filter_room_id, $filter_group_type )
			: array();
		$subjects        = $this->subjects->readAll();    // карта имён для подписи существующих групп
		$active_subjects = $this->subjects->readActive(); // без архивных — для фильтра и скрытия групп
		$teachers        = $this->users->getByRole( \Inc\Enums\Access\UserRole::FSTeacher );

		// Группы архивных предметов не показываем в активном списке (предмет «в корзине» целиком).
		// Данные не удаляются — вернутся при разархивации предмета.
		$groups = array_filter(
			$groups,
			static fn( object $g ): bool => (int) ( $g->self_paced_course_id ?? 0 ) <= 0 && isset( $active_subjects[ $g->subject_key ] )
		);

		$teacher_map = array();
		foreach ( $teachers as $t ) {
			$teacher_map[ $t->id ] = $t->displayName;
		}

		// Карта «id кабинета → название» для колонки «Кабинет» (Эпик 9).
		$room_names = array();
		foreach ( $this->rooms->findAll() as $room ) {
			$room_names[ $room->id ] = $room->name;
		}

		$groups_view = array_map(
			fn( object $g ) => array(
				'id'           => (int) $g->id,
				'title'        => $g->name,
				'period_name'  => $raw_periods[ $g->academic_period_id ]['name'] ?? $g->academic_period_id,
				'subject_name' => $subjects[ $g->subject_key ]->name ?? $g->subject_key,
				'teacher_id'   => $g->teacher_id ? (int) $g->teacher_id : null,
				'teacher_name' => $g->teacher_id ? ( $teacher_map[ (int) $g->teacher_id ] ?? "#{$g->teacher_id}" ) : '—',
				'room_id'      => isset( $g->room_id ) && $g->room_id ? (int) $g->room_id : null,
				'room_name'    => isset( $g->room_id ) && $g->room_id ? ( $room_names[ (int) $g->room_id ] ?? '' ) : '',
				'schedule'     => $this->formatScheduleWithRooms( json_decode( $g->meetings ?? '[]', true ) ?: array(), $room_names ),
				'schedule_raw' => $g->meetings ?? '[]',
				'period_id'    => $g->academic_period_id,
				'subject_key'  => $g->subject_key,
				'access_mode'  => (string) ( $g->access_mode ?? 'scheduled' ),
				'is_shared'    => 1 === (int) ( $g->is_shared ?? 0 ),
				'individual_schedule_fixed' => ! empty( $g->individual_schedule_fixed ),
				'broadcast_url' => (string) ( $g->broadcast_url ?? '' ),
				'active_count' => $this->studentRecordRepository->countActiveByGroup( (int) $g->id ),
			),
			$groups
		);

		return array(
			'subjects'           => $active_subjects, // фильтр-дропдаун — без архивных
			'active_subjects'    => $active_subjects, // дропдаун создания группы — без архивных
			'academic_periods'   => $raw_periods,
			'current_period'     => $current_period,
			'other_periods'      => $other_periods,
			'selected_period_id' => $selected_period_id,
			'groups_filters'     => $groups_filters,
			'groups_view'        => $groups_view,
			'teachers'           => $teachers,
			'rooms'              => $this->rooms->findAll( true ),
		);
	}

}
