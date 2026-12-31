<?php

declare( strict_types=1 );

namespace Integration\Enrollment;

use FakeWpdb;
use Inc\Contracts\ClockInterface;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\LessonDTO;
use Inc\DTO\Course\StepDTO;
use Inc\Enums\Course\StepType;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\TransferProgressRepository;
use Inc\Services\Course\EffectiveWorksResolver;
use Inc\Services\Course\LessonVisibilityService;
use Inc\Services\Enrollment\StudentTransferService;
use Inc\Services\Log\EnrollmentAuditLogWriter;
use PHPUnit\Framework\TestCase;

final class StudentTransferTest extends TestCase {

	private FakeWpdb $db;
	private StudentTransferService $service;
	private bool $sourceShared = true;

	protected function setUp(): void {
		$this->db = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$groups = $this->createStub( GroupsRepository::class );
		$groups->method( 'findById' )->willReturnCallback( fn( int $id ) => (object) array(
			'name' => 'Группа', 'subject_key' => 'physics', 'is_shared' => 1 === $id ? (int) $this->sourceShared : 1,
			'deleted_at' => null, 'self_paced_course_id' => null,
		) );
		$row = GroupLessonDTO::fromArray( array( 'id' => 208, 'group_id' => 2, 'lesson_id' => 3, 'position' => 5 ) );
		$program = $this->createStub( GroupLessonRepository::class );
		$program->method( 'listByGroup' )->willReturn( array( $row ) );
		$lessons = $this->createStub( LessonManager::class );
		$lessons->method( 'get' )->willReturn( new LessonDTO( 3, 'prog', '', array(
			new StepDTO( 'exam', StepType::Assessment, array( 'ref' => 99 ) ),
		), 1, 'publish' ) );
		$works = $this->createStub( EffectiveWorksResolver::class );
		$works->method( 'ids' )->willReturn( array( 7 ) );
		$this->service = new StudentTransferService(
			new StudentRecordRepository( $this->db ), $groups, $program, $lessons, $works,
			$this->createStub( LessonVisibilityService::class ), new TransferProgressRepository( $this->db ),
			$this->createStub( ClockInterface::class ), $this->createStub( EnrollmentAuditLogWriter::class ),
		);
		$this->db->queueRow( array(
			'id' => 11, 'student_person_id' => 5, 'parent_person_id' => 6, 'group_id' => 1,
			'status' => 'active', 'contract_no' => '123',
		) );
	}

	public function testMovesOnlyMatchingWorkAndCourseExamInOneTransaction(): void {
		// Target inventory first, then source submissions, checks and task attempts.
		$this->db->queueResults( array() )->queueResults( array() )->queueResults( array() );
		$this->db->queueResults( array( (object) array( 'group_lesson_id' => 100, 'ref' => 15 ) ) )
			->queueResults( array( (object) array( 'group_lesson_id' => 101, 'ref' => 7 ) ) )
			->queueResults( array( (object) array( 'group_lesson_id' => 101, 'ref' => 'work:7' ) ) );
		$this->service->transfer( 5, 11, 2, 9 );
		self::assertSame( 'START TRANSACTION', $this->db->queries[0] );
		self::assertSame( 'COMMIT', $this->db->lastQuery() );
		$new = $this->db->inserts[0]['data'];
		self::assertSame( array( 5, 6, 2, '123', 'active' ), array(
			$new['student_person_id'], $new['parent_person_id'], $new['group_id'], $new['contract_no'], $new['status'],
		) );
		self::assertSame( 'transferred', $this->db->updates[0]['data']['status'] );
		self::assertCount( 4, $this->db->updates );
		foreach ( array_slice( $this->db->updates, 1 ) as $update ) {
			self::assertSame( array( 'group_lesson_id' => 208 ), $update['data'] );
			self::assertSame( 5, $update['where']['student_person_id'] );
			self::assertSame( 101, $update['where']['group_lesson_id'] );
		}
		self::assertSame( 'work:7', $this->db->updates[3]['where']['step_key'] );
		$sql = implode( "\n", $this->db->queries );
		self::assertStringContainsString( 'a.group_id = 2, a.group_lesson_id = 208', $sql );
		self::assertStringContainsString( 'a.student_person_id = 5 AND a.assessment_id = 99', $sql );
		self::assertStringContainsString( 'a.exam_participation_id IS NULL', $sql );
	}

	public function testIndependentResultsAreNeverOverwritten(): void {
		foreach ( array( 208, 101 ) as $id ) {
			$this->db->queueResults( array( (object) array( 'group_lesson_id' => $id, 'ref' => 7 ) ) )
				->queueResults( array() )->queueResults( array() );
		}
		$this->expectException( \DomainException::class );
		try {
			$this->service->transfer( 5, 11, 2, 9 );
		} finally {
			self::assertSame( 'ROLLBACK', $this->db->lastQuery() );
		}
	}

	public function testRejectsStaleRecordOfAnotherStudent(): void {
		$this->expectException( \DomainException::class );
		try {
			$this->service->transfer( 8, 11, 2, 9 );
		} finally {
			self::assertSame( array(), $this->db->inserts );
			self::assertSame( 'ROLLBACK', $this->db->lastQuery() );
		}
	}

	public function testRejectsTransferBetweenPrimaryAndSharedWithoutChangingEnrollment(): void {
		$this->sourceShared = false;
		$this->expectException( \DomainException::class );
		try {
			$this->service->transfer( 5, 11, 2, 9 );
		} finally {
			self::assertSame( array(), $this->db->inserts );
			self::assertSame( array(), $this->db->updates );
			self::assertSame( 'ROLLBACK', $this->db->lastQuery() );
		}
	}
}
