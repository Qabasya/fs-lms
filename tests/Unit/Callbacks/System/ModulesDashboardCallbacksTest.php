<?php

declare( strict_types=1 );

namespace Unit\Callbacks\System;

use Inc\Callbacks\System\ModulesDashboardCallbacks;
use Inc\Enums\Access\Capability;
use PHPUnit\Framework\TestCase;

final class ModulesDashboardCallbacksTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$GLOBALS['_fs_test_actions'] = array();
		$GLOBALS['_fs_test_filter_returns']['fs_lms_dashboard_modules'] = array(
			array( 'id' => 'example', 'title' => 'Модуль', 'enabled' => true, 'private' => 'secret' ),
			array( 'id' => 'locked', 'const_locked' => true, 'const_key' => 'TEST_CONST' ),
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_filter_returns']['fs_lms_dashboard_modules'], $GLOBALS['_fs_test_can_callback'], $GLOBALS['_fs_test_actions'] );
		fs_test_reset_ajax();
		parent::tearDown();
	}

	public function test_read_checks_platform_right_and_only_admin_receives_edit_config(): void {
		$callbacks = new ModulesDashboardCallbacks();
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::Admin->value === $cap;
		self::assertFalse( fs_test_capture_json( $callbacks->ajaxGetManageModules( ... ) )->success );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$GLOBALS['_fs_test_nonce_ok'] = false;
		self::assertFalse( fs_test_capture_json( $callbacks->ajaxGetManageModules( ... ) )->success );
		$GLOBALS['_fs_test_nonce_ok'] = true;
		$payload = fs_test_capture_json( $callbacks->ajaxGetManageModules( ... ) )->payload;
		self::assertNull( $payload['edit'] );
		self::assertCount( 2, $payload['modules'] );
		self::assertArrayNotHasKey( 'private', $payload['modules'][0] );
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		self::assertSame( 'fs_lms_toggle_module', fs_test_capture_json( $callbacks->ajaxGetManageModules( ... ) )->payload['edit']['actions']['toggle'] );
	}

	public function test_toggle_rejects_unknown_locked_or_unauthorized_module(): void {
		$callbacks = new ModulesDashboardCallbacks();
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$_POST = array( 'module' => 'example', 'enabled' => '1' );
		self::assertFalse( fs_test_capture_json( $callbacks->ajaxToggleModule( ... ) )->success );
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		foreach ( array( 'locked', 'unknown' ) as $module ) {
			$_POST['module'] = $module;
			self::assertFalse( fs_test_capture_json( $callbacks->ajaxToggleModule( ... ) )->success );
		}
		self::assertSame( array(), array_filter( $GLOBALS['_fs_test_actions'], static fn( array $action ): bool => str_starts_with( $action['hook'], 'fs_lms_module_toggle_' ) ) );
		$_POST['module'] = 'example';
		self::assertTrue( fs_test_capture_json( $callbacks->ajaxToggleModule( ... ) )->success );
		self::assertContains( array( 'hook' => 'fs_lms_module_toggle_example', 'args' => array( true ) ), $GLOBALS['_fs_test_actions'] );
		// The static test filter still reports enabled=true after dispatching the disable action.
		$_POST['enabled'] = '0';
		self::assertFalse( fs_test_capture_json( $callbacks->ajaxToggleModule( ... ) )->success );
	}
}
