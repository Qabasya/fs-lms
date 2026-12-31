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
		self::assertSame( array_slice( $slots, 2 ), $this->service->generate( 5, '2026-05-16' ) );
		self::assertSame( array(), $this->service->generate( 5, '2026-05-09' ) );
		self::assertSame( array(), $this->service->generate( 5, '2026-05-23' ) );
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

	/** При двух занятиях в один день в КТП можно выбрать любой из интервалов. */
	public function test_period_meta_exposes_both_slots_when_two_meetings_share_a_date(): void {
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
		self::assertSame( array( '09:00–10:00', '16:00–17:30' ), $meta['lessonSlots']['2026-07-02'] );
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

	public function test_fixed_individual_group_generates_regular_slots(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'id' => 5, 'academic_period_id' => 'p', 'access_mode' => 'individual', 'individual_schedule_fixed' => 1 ) );
		$this->groups->method( 'getMeetings' )->willReturn( array( array( 'weekday' => 6, 'time' => '09:00', 'duration_min' => 60, 'room' => 2 ) ) );
		$this->periods->method( 'getById' )->willReturn( new AcademicPeriodDTO( id: 'p', name: 'Test', start_date: '2026-05-02', end_date: '2026-05-16', holidays: array( '2026-05-09' ) ) );
		self::assertSame( array( '2026-05-02 09:00:00', '2026-05-16 09:00:00' ), array_column( $this->service->generate( 5 ), 'scheduled_at' ) );
	}
}
