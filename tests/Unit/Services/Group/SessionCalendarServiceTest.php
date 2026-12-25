<?php

declare( strict_types=1 );

namespace Unit\Services\Group;

use Inc\DTO\Settings\AcademicPeriodDTO;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Group\SessionCalendarService;
use PHPUnit\Framework\TestCase;

class SessionCalendarServiceTest extends TestCase {

	private GroupsRepository&\PHPUnit\Framework\MockObject\MockObject $groups;
	private AcademicPeriodRepository&\PHPUnit\Framework\MockObject\MockObject $periods;
	private SessionCalendarService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->groups       = $this->createMock( GroupsRepository::class );
		$this->periods      = $this->createMock( AcademicPeriodRepository::class );
		$this->service = new SessionCalendarService( $this->groups, $this->periods );
	}

	public function test_generate_respects_period_boundaries_and_holidays(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 5, 'academic_period_id' => 'p' ) );
		$this->groups->method( 'getMeetings' )->willReturn( array(
			array( 'weekday' => 6, 'time' => '09:00', 'duration_min' => 60, 'room' => 2 ),
			array( 'weekday' => 6, 'time' => '11:00', 'duration_min' => 45, 'room' => 3 ),
		) );
		$this->periods->method( 'getById' )->willReturn( new AcademicPeriodDTO(
			id: 'p', name: 'Test', start_date: '2026-05-02', end_date: '2026-05-16',
			holidays: array( '2026-05-09' ),
		) );
		$slots = $this->service->generate( 5 );
		self::assertSame(
			array( '2026-05-02 09:00:00', '2026-05-02 11:00:00', '2026-05-16 09:00:00', '2026-05-16 11:00:00' ),
			array_column( $slots, 'scheduled_at' )
		);
		self::assertSame( array( 2, 3, 2, 3 ), array_column( $slots, 'room' ) );
	}

	public function test_generate_from_loaded_group_uses_no_group_queries(): void {
		$this->groups->expects( self::never() )->method( 'findById' );
		$this->groups->expects( self::never() )->method( 'getMeetings' );
		$this->periods->method( 'getById' )->with( 'p' )->willReturn( new AcademicPeriodDTO(
			id: 'p', name: 'Test', start_date: '2026-05-02', end_date: '2026-05-16', holidays: array( '2026-05-09' ),
		) );
		$group = (object) array( 'id' => 5, 'academic_period_id' => 'p', 'meetings' => '[{"day":"sat","start":"11:00","end":"11:45","room":3}]' );
		$slots = $this->service->generateForGroup( $group );
		self::assertSame( array( '2026-05-02 11:00:00', '2026-05-16 11:00:00' ), array_column( $slots, 'scheduled_at' ) );
		self::assertSame( array( '2026-05-02 11:45:00', '2026-05-16 11:45:00' ), array_column( $slots, 'ends_at' ) );
		self::assertSame( array( 3, 3 ), array_column( $slots, 'room' ) );
	}

	public function test_weekly_iteration_matches_daily_reference_for_all_weekdays_and_year_boundary(): void {
		$start = '2026-09-02';
		$end = '2027-05-31';
		$holidays = array( '2026-12-31', '2027-01-01', '2027-05-31' );
		$this->periods->method( 'getById' )->willReturn( new AcademicPeriodDTO( id: 'p', name: 'Test', start_date: $start, end_date: $end, holidays: $holidays ) );
		$meetings = array();
		foreach ( array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ) as $day ) {
			$meetings[] = array( 'day' => $day, 'start' => '09:00', 'end' => '10:00', 'room' => 1 );
		}
		$meetings[] = array( 'day' => 'wed', 'start' => '23:30', 'end' => '23:59', 'room' => 2 );
		$group = (object) array( 'academic_period_id' => 'p', 'meetings' => json_encode( $meetings ) );

		$expected = array();
		for ( $date = new \DateTimeImmutable( $start ); $date->format( 'Y-m-d' ) <= $end; $date = $date->modify( '+1 day' ) ) {
			$day = $date->format( 'Y-m-d' );
			if ( in_array( $day, $holidays, true ) ) {
				continue;
			}
			$expected[] = array( 'scheduled_at' => $day . ' 09:00:00', 'ends_at' => $day . ' 10:00:00', 'room' => 1 );
			if ( '3' === $date->format( 'N' ) ) {
				$expected[] = array( 'scheduled_at' => $day . ' 23:30:00', 'ends_at' => $day . ' 23:59:00', 'room' => 2 );
			}
		}
		self::assertSame( $expected, $this->service->generateForGroup( $group ) );
	}

	/** T12.4: periodMeta() отдаёт время занятия по дате ('16:00–17:30') из слотов. */
	public function test_period_meta_returns_lesson_times_per_date(): void {
		$group              = new \stdClass();
		$group->academic_period_id = 'period1';
		$this->groups->method( 'findById' )->with( 5 )->willReturn( $group );
		$this->groups->method( 'getMeetings' )->with( 5 )->willReturn( array(
			array( 'weekday' => 4, 'time' => '16:00', 'duration_min' => 90 ),
		) );
		$this->periods->method( 'getById' )->with( 'period1' )->willReturn( new AcademicPeriodDTO(
			id: 'period1', name: 'Test', start_date: '2026-07-02', end_date: '2026-07-09',
		) );

		$meta = $this->service->periodMeta( 5 );

		self::assertSame( array( '2026-07-02', '2026-07-09' ), $meta['lessonDays'] );
		self::assertSame(
			array( '2026-07-02' => '16:00–17:30', '2026-07-09' => '16:00–17:30' ),
			$meta['lessonTimes']
		);
	}

	/** Два занятия в один день (два meeting-слота на один weekday) — время берётся у первого. */
	public function test_period_meta_takes_first_slot_time_when_two_meetings_share_a_date(): void {
		$group              = new \stdClass();
		$group->academic_period_id = 'period1';
		$this->groups->method( 'findById' )->willReturn( $group );
		$this->groups->method( 'getMeetings' )->willReturn( array(
			array( 'weekday' => 4, 'time' => '09:00', 'duration_min' => 60 ),
			array( 'weekday' => 4, 'time' => '16:00', 'duration_min' => 90 ),
		) );
		$this->periods->method( 'getById' )->willReturn( new AcademicPeriodDTO(
			id: 'period1', name: 'Test', start_date: '2026-07-02', end_date: '2026-07-02',
		) );

		$meta = $this->service->periodMeta( 5 );

		self::assertSame( array( '2026-07-02' => '09:00–10:00' ), $meta['lessonTimes'] );
	}

	public function test_period_meta_returns_empty_for_missing_group(): void {
		$this->groups->method( 'findById' )->willReturn( null );

		$meta = $this->service->periodMeta( 99 );

		self::assertSame( array(), $meta['lessonDays'] );
		self::assertSame( array(), $meta['lessonTimes'] );
		self::assertNull( $meta['period'] );
	}

	/** Индивидуальная группа: слотов нет, даже если в `meetings` остались записи (после смены режима). */
	public function test_individual_group_generates_no_slots_even_with_legacy_meetings(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 5, 'academic_period_id' => 'p', 'access_mode' => 'individual' ) );
		$this->groups->expects( self::never() )->method( 'getMeetings' );

		self::assertSame( array(), $this->service->generate( 5 ) );
	}
}
