<?php
declare( strict_types=1 );
namespace Unit\Callbacks\Enrollment;
use Inc\Callbacks\Enrollment\EnrollmentLifecycleCallbacks;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Repositories\WPDBRepositories\ApplicationRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Enrollment\EnrollmentService;
use PHPUnit\Framework\TestCase;
class EnrollmentLifecycleCallbacksTest extends TestCase {
	public function test_primary_picker_excludes_shared_and_service_groups_but_preserves_legacy_open(): void {
		fs_test_reset_ajax();
		$_POST = array( 'period_id' => '2026', 'subject_id' => 'inf' );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->method( 'findByPeriodAndSubject' )->willReturn( array(
			(object) array( 'id' => 1, 'name' => 'Primary', 'access_mode' => 'scheduled' ),
			(object) array( 'id' => 2, 'name' => 'Shared', 'access_mode' => 'scheduled', 'is_shared' => 1 ),
			(object) array( 'id' => 3, 'name' => 'Open legacy', 'access_mode' => 'open' ),
			(object) array( 'id' => 4, 'name' => 'Service', 'access_mode' => 'open', 'self_paced_course_id' => 15 ),
		) );
		$records = $this->createMock( StudentRecordRepository::class );
		$records->expects( self::never() )->method( 'countActiveByGroup' );
		$callback = new EnrollmentLifecycleCallbacks( $this->createMock( ApplicationRepository::class ), $this->createMock( EnrollmentService::class ), $this->createMock( LogEventDispatcherInterface::class ), $groups, $records );
		$response = fs_test_capture_json( fn() => $callback->ajaxGetStudentGroups() );
		self::assertTrue( $response->success );
		self::assertSame( array( 1, 3 ), array_column( $response->payload, 'id' ) );
	}
	public function test_primary_picker_check_capacity_for_both_individual_schedule_types(): void {
		fs_test_reset_ajax();
		$_POST = array( 'period_id' => '2026', 'subject_id' => 'inf' );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->method( 'findByPeriodAndSubject' )->willReturn( array(
			(object) array( 'id' => 1, 'name' => 'Floating', 'access_mode' => 'individual' ),
			(object) array( 'id' => 2, 'name' => 'Fixed occupied', 'access_mode' => 'individual', 'individual_schedule_fixed' => 1 ),
			(object) array( 'id' => 3, 'name' => 'Fixed vacant', 'access_mode' => 'individual', 'individual_schedule_fixed' => 1 ),
		) );
		$records = $this->createMock( StudentRecordRepository::class );
		$records->method( 'countActiveByGroup' )->willReturnMap( array( array( 1, 0, 0 ), array( 2, 0, 1 ), array( 3, 0, 0 ) ) );
		$callback = new EnrollmentLifecycleCallbacks( $this->createMock( ApplicationRepository::class ), $this->createMock( EnrollmentService::class ), $this->createMock( LogEventDispatcherInterface::class ), $groups, $records );
		$response = fs_test_capture_json( fn() => $callback->ajaxGetStudentGroups() );
		self::assertTrue( $response->success );
		self::assertSame( array( 1, 3 ), array_column( $response->payload, 'id' ) );
	}
}
