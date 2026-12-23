<?php

declare( strict_types=1 );

namespace Unit\Callbacks\System;

use Inc\Callbacks\System\ManageOperationalCallbacks;
use Inc\Enums\Access\Capability;
use Inc\Enums\Course\GroupType;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Enrollment\AcademicPeriodService;
use Inc\Services\Group\GroupAdminView;
use Inc\Services\Print\PrintCenterService;
use Inc\Services\Print\PrintCenterView;
use PHPUnit\Framework\TestCase;

final class ManageOperationalCallbacksTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		if ( ! defined( 'FS_LMS_PATH' ) ) { define( 'FS_LMS_PATH', dirname( __DIR__, 4 ) . '/' ); }
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_can_callback'] );
		fs_test_reset_ajax();
		parent::tearDown();
	}

	private function view( GroupsRepository $groups, ?StudentRecordRepository $records = null ): GroupAdminView {
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array( 'math' => (object) array( 'name' => 'Математика' ), 'old' => (object) array( 'name' => 'Архив' ) ) );
		$subjects->method( 'readActive' )->willReturn( array( 'math' => (object) array( 'name' => 'Математика' ) ) );
		$periods = $this->createStub( AcademicPeriodRepository::class );
		$periods->method( 'readAll' )->willReturn( array( 'p' => array( 'id' => 'p', 'name' => 'Период', 'is_current' => true ) ) );
		$periodsService = $this->createStub( AcademicPeriodService::class );
		$periodsService->method( 'getSortedPeriods' )->willReturn( array( 'current' => array( 'id' => 'p', 'name' => 'Период' ), 'other' => array() ) );
		$rooms = $this->createStub( RoomRepository::class );
		$rooms->method( 'findAll' )->willReturn( array( (object) array( 'id' => 3, 'name' => 'Кабинет' ) ) );
		return new GroupAdminView( $subjects, $periods, $this->createStub( UserRepository::class ), $periodsService, $groups, $records ?? $this->createStub( StudentRecordRepository::class ), $rooms );
	}

	public function test_no_reads_without_nonce_and_platform_capability(): void {
		$groups = $this->createMock( GroupsRepository::class );
		$groups->expects( self::never() )->method( 'findByFilters' );
		$print = $this->createMock( PrintCenterService::class );
		$print->expects( self::never() )->method( 'programs' );
		$callback = new ManageOperationalCallbacks( $this->view( $groups ), new PrintCenterView( $print ) );
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageGroups( ... ) )->success );
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManagePrint( ... ) )->success );
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$GLOBALS['_fs_test_nonce_ok'] = false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageGroups( ... ) )->success );
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManagePrint( ... ) )->success );
	}

	public function test_group_filters_and_read_only_fragment_preserve_existing_scope(): void {
		$groups = $this->createMock( GroupsRepository::class );
		$row = (object) array( 'id' => 1, 'name' => 'Группа 1', 'subject_key' => 'math', 'academic_period_id' => 'p', 'teacher_id' => 4, 'room_id' => 3, 'meetings' => '[]', 'access_mode' => 'scheduled' );
		$groups->expects( self::once() )->method( 'findByFilters' )->with( 'p', 'math', 4, 3, GroupType::Scheduled )->willReturn( array( $row, (object) array_merge( (array) $row, array( 'id' => 2, 'name' => 'Архивная группа', 'subject_key' => 'old' ) ), (object) array_merge( (array) $row, array( 'id' => 3, 'name' => 'Служебная группа', 'self_paced_course_id' => 9 ) ) ) );
		$records = $this->createMock( StudentRecordRepository::class );
		$records->expects( self::once() )->method( 'countActiveByGroup' )->with( 1 )->willReturn( 7 );
		$callback = new ManageOperationalCallbacks( $this->view( $groups, $records ), new PrintCenterView( $this->createStub( PrintCenterService::class ) ) );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap === Capability::ManageLmsPlatform->value;
		$_POST = array( 'subject_key' => 'math', 'teacher_id' => '4', 'room_id' => '3', 'group_type' => 'scheduled' );
		$result = fs_test_capture_json( $callback->ajaxGetManageGroups( ... ) );
		self::assertTrue( $result->success );
		self::assertStringContainsString( 'Группа 1', $result->payload['html'] );
		self::assertStringContainsString( 'data-room-id="3"', $result->payload['html'] );
		self::assertStringNotContainsString( 'Архивная группа', $result->payload['html'] );
		self::assertStringNotContainsString( 'Служебная группа', $result->payload['html'] );
		self::assertStringNotContainsString( 'js-delete-group', $result->payload['html'] );
		self::assertSame( array( 'exportGroups' ), array_keys( $result->payload['runtime']['global']['ajax_actions'] ) );
	}

	public function test_print_fragment_keeps_export_right_separate(): void {
		$print = $this->createStub( PrintCenterService::class );
		$print->method( 'hasTemplate' )->willReturn( true );
		$print->method( 'programs' )->willReturn( array( array( 'key' => 'math', 'name' => 'Математика', 'program' => 'Курс', 'price' => '1000' ) ) );
		$callback = new ManageOperationalCallbacks( $this->view( $this->createStub( GroupsRepository::class ) ), new PrintCenterView( $print ) );
		foreach ( array( false, true ) as $export ) {
			$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap || ( $export && Capability::ExportPII->value === $cap );
			$result = fs_test_capture_json( $callback->ajaxGetManagePrint( ... ) );
			self::assertTrue( $result->success );
			self::assertStringContainsString( 'fs-print-center-form', $result->payload['html'] );
			self::assertStringContainsString( 'Курс', $result->payload['html'] );
			self::assertSame( ! $export, str_contains( $result->payload['html'], 'data-print-locked' ) );
			self::assertSame( $export, isset( $result->payload['runtime']['global']['ajax_actions']['generatePrintDocument'] ) );
		}
	}
}
