<?php

declare( strict_types=1 );

namespace Unit\Modules\AdSync;

use Inc\DTO\Subject\SubjectDTO;
use Inc\Enums\Access\Capability;
use Inc\Modules\AdSync\Callbacks\AdSyncSettingsCallbacks;
use Inc\Modules\AdSync\Config\AdSyncConfig;
use Inc\Modules\AdSync\Controllers\AdSyncCronController;
use Inc\Modules\AdSync\Controllers\AdSyncSettingsController;
use Inc\Modules\AdSync\Repositories\AdOutboxRepository;
use Inc\Modules\AdSync\Repositories\AdSyncStateRepository;
use Inc\Modules\AdSync\Services\AdDeliveryService;
use Inc\Modules\AdSync\Services\AdExclusionService;
use Inc\Modules\AdSync\Services\AdFullSyncService;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use PHPUnit\Framework\TestCase;

final class AdManageSettingsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_can_callback'] );
		fs_test_reset_ajax();
		parent::tearDown();
	}

	public function test_enabled_module_registers_its_own_manage_route(): void {
		$config = $this->createStub( AdSyncConfig::class );
		$config->method( 'isEnabled' )->willReturnOnConsecutiveCalls( true, false );
		$controller = new AdSyncSettingsController(
			$this->createStub( AdSyncSettingsCallbacks::class ), $config,
			$this->createStub( AdOutboxRepository::class ), $this->createStub( AdSyncStateRepository::class ),
			$this->createStub( AdSyncCronController::class ),
		);
		$tab = $controller->registerSettingsTab( array() )['tab-adsync'];
		self::assertSame( $tab['path'], $tab['manage']['path'] );
		self::assertSame( 'adsync', $tab['manage']['card'] );
		self::assertSame( AdSyncSettingsController::MANAGE_READ_ACTION, $tab['manage']['readAction'] );
		self::assertSame( array(), $controller->registerSettingsTab( array() ) );
	}

	public function test_read_checks_rights_masks_secret_and_omits_internal_run_state(): void {
		$config = $this->createStub( AdSyncConfig::class );
		$config->method( 'isEnabled' )->willReturn( true );
		$config->method( 'hmacSecret' )->willReturn( 'hidden-hmac-secret' );
		$config->method( 'serverCertPath' )->willReturn( '/hidden-path/crt' );
		$config->method( 'provisionSubjects' )->willReturn( array( 'math' ) );
		$config->method( 'excludedUsernames' )->willReturn( array( 'test' ) );
		$subjects = $this->createMock( SubjectRepository::class );
		$subjects->expects( self::exactly( 2 ) )->method( 'readAll' )->willReturn( array( new SubjectDTO( 'math', 'Математика', archived: true ) ) );
		$outbox = $this->createStub( AdOutboxRepository::class );
		$outbox->method( 'countByStatus' )->willReturn( array( 'pending' => 3 ) );
		$state = $this->createStub( AdSyncStateRepository::class );
		$state->method( 'get' )->willReturn( array( 'last_error' => 'Недоступен', 'run' => 'internal-only' ) );
		$delivery = $this->createMock( AdDeliveryService::class );
		$delivery->expects( self::never() )->method( 'checkConnection' );
		$callback = new AdSyncSettingsCallbacks( $config, $subjects, $delivery, $outbox, $this->createStub( AdExclusionService::class ), $this->createStub( AdFullSyncService::class ), $state );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->success );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$GLOBALS['_fs_test_nonce_ok'] = false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->success );
		$GLOBALS['_fs_test_nonce_ok'] = true;
		$result = fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->payload;
		self::assertTrue( $result['hmac_configured'] );
		self::assertSame( 'missing', $result['cert_status'] );
		self::assertTrue( $result['subjects'][0]['archived'] );
		self::assertNull( $result['edit'] );
		self::assertStringNotContainsString( 'hidden-', json_encode( $result ) );
		self::assertStringNotContainsString( 'internal-only', json_encode( $result ) );
		$_POST = array( 'status_only' => '1' );
		$result = fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->payload;
		self::assertSame( array( 'status' ), array_keys( $result ) );
		self::assertSame( array( 'pending' => 3 ), $result['status']['counts'] );
		$_POST = array();
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => in_array( $cap, array( Capability::ManageLmsPlatform->value, Capability::Admin->value ), true );
		$result = fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->payload;
		self::assertSame( 'fs_lms_ad_sync_full_sync', $result['edit']['actions']['sync'] );
		self::assertSame( 'fs_lms_ad_sync_save', $result['edit']['actions']['save'] );
	}

	public function test_disabled_module_refuses_direct_read(): void {
		$config = $this->createStub( AdSyncConfig::class );
		$config->method( 'isEnabled' )->willReturn( false );
		$state = $this->createMock( AdSyncStateRepository::class );
		$state->expects( self::never() )->method( 'get' );
		$callback = new AdSyncSettingsCallbacks( $config, $this->createStub( SubjectRepository::class ), $this->createStub( AdDeliveryService::class ), $this->createStub( AdOutboxRepository::class ), $this->createStub( AdExclusionService::class ), $this->createStub( AdFullSyncService::class ), $state );
		self::assertFalse( fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->success );
	}
}
