<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Profile;

use Inc\Callbacks\Profile\DashboardCallbacks;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Services\Profile\DashboardService;
use Inc\Services\Profile\HomeLayoutService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DashboardCallbacksTest extends TestCase {

	private DashboardService&\PHPUnit\Framework\MockObject\MockObject $service;
	private DashboardCallbacks $cb;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$this->service = $this->createMock( DashboardService::class );
		$layouts = $this->createStub( HomeLayoutService::class );
		$layouts->method( 'get' )->willReturn( array( 'sections' => array( 'tiles', 'schedule', 'attention' ), 'tiles' => null ) );
		$this->cb      = new DashboardCallbacks( $this->service, $layouts );
	}

	public function test_returns_dashboard_payload(): void {
		$payload = array( 'stats' => array( 'lessons_today' => 3 ), 'today' => array(), 'groups' => array() );
		$this->service->expects( $this->once() )->method( 'build' )->willReturn( $payload );
		$_POST = array();

		$r = fs_test_capture_json( fn() => $this->cb->ajaxGetProfileDashboard() );

		self::assertTrue( $r->success );
		self::assertSame( 3, $r->payload['stats']['lessons_today'] );
		self::assertSame( array( 'tiles', 'schedule', 'attention' ), $r->payload['home_layout']['sections'] );
	}

	public function test_office_can_request_own_teaching_dashboard(): void {
		$GLOBALS['_fs_test_user_id'] = 7;
		$GLOBALS['_test_user_can'][7][Capability::ManageLmsPlatform->value] = true;
		$this->service->expects( self::once() )->method( 'build' )->with( 7, false )->willReturn( array() );
		$_POST = array( 'teacher_view' => '1' );
		try {
			self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxGetProfileDashboard() )->success );
		} finally {
			unset( $GLOBALS['_test_user_can'][7], $GLOBALS['_fs_test_user_id'] );
		}
	}

	#[DataProvider( 'rolesForMissingTopic' )]
	public function test_missing_topic_alert_requires_plugin_admin_role( array $roles, bool $isOffice, array $expectedKinds ): void {
		$user = new \WP_User();
		$user->roles = $roles;
		$GLOBALS['_fs_test_user_id'] = 7;
		$GLOBALS['_fs_test_userdata'][7] = $user;
		$GLOBALS['_test_user_can'][7][Capability::ManageLmsPlatform->value] = $isOffice;
		$alerts = $isOffice ? array( array( 'kind' => 'missing_topic' ), array( 'kind' => 'journal' ) ) : array();
		$this->service->method( 'build' )->with( 7, $isOffice )->willReturn( array( 'worklist' => array( 'alerts' => $alerts ) ) );
		$this->service->expects( self::never() )->method( 'missingTopics' );

		try {
			$result = fs_test_capture_json( fn() => $this->cb->ajaxGetProfileDashboard() );
			self::assertSame( $expectedKinds, array_column( $result->payload['worklist']['alerts'], 'kind' ) );
		} finally {
			unset( $GLOBALS['_fs_test_userdata'][7], $GLOBALS['_test_user_can'][7] );
		}
	}

	public static function rolesForMissingTopic(): array {
		return array(
			'methodist' => array( array( UserRole::FSMethodist->value ), false, array() ),
			'WordPress admin' => array( array( 'administrator' ), true, array( 'journal' ) ),
			'plugin admin with methodist role' => array( array( UserRole::FSMethodist->value, UserRole::FSOffice->value ), true, array( 'missing_topic', 'journal' ) ),
		);
	}
}
