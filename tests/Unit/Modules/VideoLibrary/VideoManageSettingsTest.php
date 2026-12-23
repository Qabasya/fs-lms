<?php

declare( strict_types=1 );

namespace Unit\Modules\VideoLibrary;

use Inc\Enums\Access\Capability;
use Inc\Modules\VideoLibrary\Callbacks\VideoLibrarySettingsCallbacks;
use Inc\Modules\VideoLibrary\Config\VideoLibraryConfig;
use Inc\Modules\VideoLibrary\Controllers\VideoLibrarySettingsController;
use Inc\Modules\VideoLibrary\Services\RecordingAlertService;
use Inc\Modules\VideoLibrary\Services\VideoAccessLogPageService;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use PHPUnit\Framework\TestCase;

final class VideoManageSettingsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_can_callback'] );
		fs_test_reset_ajax();
		parent::tearDown();
	}

	public function test_enabled_module_publishes_lazy_spa_route_and_disabled_module_removes_it(): void {
		$config = $this->createMock( VideoLibraryConfig::class );
		$config->method( 'isEnabled' )->willReturnOnConsecutiveCalls( true, false );
		$config->expects( self::never() )->method( 's3' );
		$controller = new VideoLibrarySettingsController(
			$this->createStub( VideoLibrarySettingsCallbacks::class ), $config,
			$this->createStub( RecordingAlertService::class ), $this->createStub( VideoAccessLogPageService::class ),
		);
		$tab = $controller->registerSettingsTab( array() )['tab-s3'];
		self::assertSame( $tab['path'], $tab['manage']['path'] );
		self::assertSame( 's3', $tab['manage']['card'] );
		self::assertSame( VideoLibrarySettingsController::MANAGE_READ_ACTION, $tab['manage']['readAction'] );
		self::assertSame( array(), $controller->registerSettingsTab( array() ) );
	}

	public function test_read_checks_access_and_never_serializes_secret_values(): void {
		$config = $this->createMock( VideoLibraryConfig::class );
		$config->expects( self::exactly( 2 ) )->method( 's3' )->willReturn( array(
			'endpoint' => 'https://storage.example.test', 'region' => 'ru-1', 'bucket' => 'test',
			'key' => 'secret-access-key', 'secret' => 'secret-s3-key',
		) );
		$config->method( 'hmacSecret' )->willReturn( 'secret-hmac' );
		$config->method( 'isEnabled' )->willReturn( true );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->expects( self::never() )->method( 'findAll' );
		$callback = new VideoLibrarySettingsCallbacks( $groups, $config );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->success );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$GLOBALS['_fs_test_nonce_ok'] = false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->success );
		$GLOBALS['_fs_test_nonce_ok'] = true;
		$result = fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->payload;
		self::assertTrue( $result['hmac_configured'] );
		self::assertNull( $result['edit'] );
		self::assertTrue( $result['constants'][3]['configured'] );
		self::assertArrayNotHasKey( 'value', $result['constants'][3] );
		self::assertArrayNotHasKey( 'value', $result['constants'][4] );
		self::assertStringNotContainsString( 'secret-', json_encode( $result ) );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => in_array( $cap, array( Capability::ManageLmsPlatform->value, Capability::Admin->value ), true );
		$result = fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->payload;
		self::assertSame( 'fs_lms_video_pending', $result['edit']['actions']['getPending'] );
		self::assertSame( 'fs_lms_video_library_export_groups', $result['edit']['actions']['exportGroups'] );
	}

	public function test_disabled_module_refuses_direct_read(): void {
		$config = $this->createMock( VideoLibraryConfig::class );
		$config->method( 'isEnabled' )->willReturn( false );
		$config->expects( self::never() )->method( 's3' );
		$callback = new VideoLibrarySettingsCallbacks( $this->createStub( GroupsRepository::class ), $config );
		self::assertFalse( fs_test_capture_json( $callback->ajaxManageSettings( ... ) )->success );
	}
}
