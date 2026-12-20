<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Settings;

use Inc\Modules\DaData\Callbacks\DaDataSettingsCallbacks;
use Inc\Modules\DaData\Config\DaDataConfig;
use Inc\Modules\SmartCaptcha\Callbacks\SmartCaptchaSettingsCallbacks;
use Inc\Modules\SmartCaptcha\Config\SmartCaptchaConfig;
use PHPUnit\Framework\TestCase;

final class IntegrationSecretSettingsTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
	}

	protected function tearDown(): void {
		fs_test_reset_ajax();
		parent::tearDown();
	}

	public function test_site_key_save_does_not_replace_server_key(): void {
		$config = $this->createMock( SmartCaptchaConfig::class );
		$config->expects( self::once() )->method( 'save' )->with( array( 'site_key' => 'public-test-value' ) );
		$_POST = array( 'captcha_site_key' => 'public-test-value' );
		$callbacks = new SmartCaptchaSettingsCallbacks( $config );
		self::assertTrue( fs_test_capture_json( $callbacks->ajaxSaveSettings( ... ) )->success );
	}

	public function test_explicit_remove_clears_editable_token(): void {
		$config = $this->createMock( DaDataConfig::class );
		$config->expects( self::once() )->method( 'save' )->with( array( 'token' => '' ) );
		$_POST = array( 'dadata_token' => '' );
		$callbacks = new DaDataSettingsCallbacks( $config );
		self::assertTrue( fs_test_capture_json( $callbacks->ajaxSaveSettings( ... ) )->success );
	}

	public function test_locked_integration_values_are_not_replaced(): void {
		$captcha = $this->createMock( SmartCaptchaConfig::class );
		$captcha->method( 'siteKeyFromConstant' )->willReturn( true );
		$captcha->method( 'serverKeyFromConstant' )->willReturn( true );
		$captcha->expects( self::never() )->method( 'save' );
		$address = $this->createMock( DaDataConfig::class );
		$address->method( 'tokenFromConstant' )->willReturn( true );
		$address->expects( self::never() )->method( 'save' );

		$_POST = array( 'captcha_site_key' => '', 'captcha_server_key' => '', 'dadata_token' => '' );
		self::assertTrue( fs_test_capture_json( ( new SmartCaptchaSettingsCallbacks( $captcha ) )->ajaxSaveSettings( ... ) )->success );
		self::assertTrue( fs_test_capture_json( ( new DaDataSettingsCallbacks( $address ) )->ajaxSaveSettings( ... ) )->success );
	}
}
