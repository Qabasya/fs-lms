<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Contracts\ClockInterface;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Enrollment\StudentRecordDTO;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Course\LiveLessonService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LiveLessonServiceTest extends TestCase {

	private GroupLessonRepository&MockObject   $groupLessons;
	private GroupsRepository&MockObject        $groups;
	private StudentRecordRepository            $records;
	private ClockInterface&MockObject          $clock;
	private LiveLessonService                  $service;

	protected function setUp(): void {
		parent::setUp();
		$this->groupLessons = $this->createMock( GroupLessonRepository::class );
		$this->groups       = $this->createMock( GroupsRepository::class );
		$this->records      = $this->createStub( StudentRecordRepository::class );
		$this->clock        = $this->createMock( ClockInterface::class );

		$this->service = new LiveLessonService(
			$this->groupLessons,
			$this->records,
			$this->groups,
			$this->createMock( LessonManager::class ),
			$this->clock,
		);
	}

	private function lesson( ?string $scheduledAt, ?string $endsAt = null, string $status = 'scheduled', ?string $recordingLink = null ): GroupLessonDTO {
		return new GroupLessonDTO(
			id               : 7,
			groupId          : 5,
			lessonId         : 10,
			position         : 1,
			workIdsSnapshot  : null,
			extraWorkIds     : array(),
			scheduledAt      : $scheduledAt,
			endsAt           : $endsAt,
			isPinned         : false,
			teacherUserId    : null,
			visibility       : 'open',
			openedAt         : null,
			homeworkDueAt    : null,
			allowLate        : true,
			recordingUrl     : null,
			createdByUserId  : null,
			updatedByUserId  : null,
			status           : $status,
			recordingLink    : $recordingLink,
		);
	}

	public function test_live_between_start_and_end(): void {
		$this->clock->method( 'now' )->willReturn( '2026-10-12 17:30:00' );

		self::assertTrue( $this->service->isLive( $this->lesson( '2026-10-12 17:00:00', '2026-10-12 18:30:00' ) ) );
	}

	public function test_not_live_before_start_or_after_end(): void {
		$this->clock->method( 'now' )->willReturn( '2026-10-12 16:59:59' );
		self::assertFalse( $this->service->isLive( $this->lesson( '2026-10-12 17:00:00', '2026-10-12 18:30:00' ) ) );

		$clock = $this->createMock( ClockInterface::class );
		$clock->method( 'now' )->willReturn( '2026-10-12 18:30:00' );
		$late = new LiveLessonService(
			$this->groupLessons,
			$this->createMock( StudentRecordRepository::class ),
			$this->groups,
			$this->createMock( LessonManager::class ),
			$clock,
		);
		self::assertFalse( $late->isLive( $this->lesson( '2026-10-12 17:00:00', '2026-10-12 18:30:00' ) ) );
	}

	public function test_without_end_lasts_an_hour(): void {
		$this->clock->method( 'now' )->willReturn( '2026-10-12 17:59:00' );

		self::assertTrue( $this->service->isLive( $this->lesson( '2026-10-12 17:00:00' ) ) );
	}

	public function test_cancelled_unscheduled_and_recorded_lessons_are_not_live(): void {
		$this->clock->method( 'now' )->willReturn( '2026-10-12 17:30:00' );

		self::assertFalse( $this->service->isLive( $this->lesson( '2026-10-12 17:00:00', null, 'cancelled' ) ) );
		self::assertFalse( $this->service->isLive( $this->lesson( null ) ) );
		// Запись уже есть — занятие окончено, подключаться к трансляции поздно.
		self::assertFalse( $this->service->isLive( $this->lesson( '2026-10-12 17:00:00', null, 'scheduled', 'https://disk.example.com/rec' ) ) );
	}

	public function test_live_stream_url_only_while_lesson_is_live(): void {
		$this->clock->method( 'now' )->willReturn( '2026-10-12 17:30:00' );
		$this->groups->method( 'findById' )->willReturn( (object) array( 'broadcast_url' => 'https://stream.example.com/live' ) );

		self::assertSame( 'https://stream.example.com/live', $this->service->liveStreamUrl( $this->lesson( '2026-10-12 17:00:00' ) ) );
		self::assertSame( '', $this->service->liveStreamUrl( $this->lesson( '2026-10-12 19:00:00' ) ) );
	}

	public function test_stream_url_empty_when_group_has_none(): void {
		$this->groups->method( 'findById' )->willReturn( (object) array( 'broadcast_url' => null ) );

		self::assertSame( '', $this->service->streamUrl( 5 ) );
	}

	public function test_future_banner_keeps_the_player_link_without_the_lesson_title(): void {
		$this->clock->method( 'now' )->willReturn( '2026-09-05 17:30:00' );
		$this->records->method( 'findActiveByStudent' )
			->willReturn( array( StudentRecordDTO::fromArray( array( 'student_person_id' => 11, 'group_id' => 5 ) ) ) );
		$this->groupLessons->method( 'listByGroup' )->with( 5 )->willReturn( array(
			GroupLessonDTO::fromArray( array(
				'id' => 8, 'group_id' => 5, 'lesson_id' => 10, 'position' => 1,
				'scheduled_at' => '2026-09-05 18:00:00', 'label' => 'Будущая тема',
			) ),
		) );

		$windows = $this->service->windowsForStudent( 11 );
		self::assertSame( '', $windows['lessons'][0]['topic'] );
		self::assertNotEmpty( $windows['lessons'][0]['player_url'] );
	}

	public function test_pinned_group_lesson_appears_in_student_live_banner_with_group_stream(): void {
		$day = '2026-09-05';
		$this->clock->method( 'now' )->willReturn( "$day 18:30:00" );
		$this->records->method( 'findActiveByStudent' )
			->willReturn( array( StudentRecordDTO::fromArray( array( 'student_person_id' => 11, 'group_id' => 5 ) ) ) );
		$this->groups->method( 'findById' )->with( 5 )
			->willReturn( (object) array( 'name' => 'Группа', 'broadcast_url' => 'https://stream.example.com/live' ) );
		$this->groupLessons->expects( self::once() )->method( 'listByGroup' )->with( 5 )->willReturn( array(
			GroupLessonDTO::fromArray( array(
				'id' => 7, 'group_id' => 5, 'lesson_id' => 10, 'position' => 1, 'is_pinned' => 1,
				'scheduled_at' => "$day 18:00:00", 'ends_at' => "$day 19:00:00",
			) ),
		) );

		$windows = $this->service->windowsForStudent( 11 );

		self::assertCount( 1, $windows['lessons'] );
		$lesson = $windows['lessons'][0];
		self::assertSame( 7, $lesson['id'] );
		self::assertSame( 'https://stream.example.com/live', $lesson['stream_url'] );
		self::assertNotEmpty( $lesson['player_url'] );
		self::assertSame( ( new \DateTimeImmutable( "$day 18:00:00", wp_timezone() ) )->getTimestamp(), $lesson['start'] );
		self::assertSame( HOUR_IN_SECONDS, $lesson['end'] - $lesson['start'] );
	}
}
