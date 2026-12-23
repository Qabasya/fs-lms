<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Settings;

use Inc\Modules\DaData\Callbacks\DaDataSettingsCallbacks;
use Inc\Modules\DaData\Config\DaDataConfig;
use Inc\Modules\DaData\Controllers\DaDataSettingsController;
use Inc\Modules\SmartCaptcha\Callbacks\SmartCaptchaSettingsCallbacks;
use Inc\Modules\SmartCaptcha\Config\SmartCaptchaConfig;
use Inc\Modules\SmartCaptcha\Controllers\SmartCaptchaSettingsController;
use Inc\Enums\Access\Capability;
use PHPUnit\Framework\TestCase;

final class IntegrationSecretSettingsTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_can_callback'] );
		fs_test_reset_ajax();
		parent::tearDown();
	}

	public function test_modules_register_settings_only_when_enabled_and_return_masks(): void {
		$enabled = false;
		$address = $this->createStub( DaDataConfig::class );
		$address->method( 'isEnabled' )->willReturnCallback( static function () use ( &$enabled ): bool { return $enabled; } );
		$address->method( 'token' )->willReturn( 'not-returned-token' );
		$address->method( 'tokenFromConstant' )->willReturn( true );
		$captcha = $this->createStub( SmartCaptchaConfig::class );
		$captcha->method( 'isEnabled' )->willReturnCallback( static function () use ( &$enabled ): bool { return $enabled; } );
		$captcha->method( 'siteKey' )->willReturn( 'public-site-key' );
		$captcha->method( 'serverKey' )->willReturn( 'not-returned-key' );
		$captcha->method( 'serverKeyFromConstant' )->willReturn( true );
		$dadata = new DaDataSettingsController( new DaDataSettingsCallbacks( $address ), $address );
		$smart = new SmartCaptchaSettingsController( new SmartCaptchaSettingsCallbacks( $captcha ), $captcha );
		self::assertSame( array(), $dadata->registerManageIntegration( array() ) );
		self::assertSame( array(), $smart->registerManageIntegration( array() ) );
		$enabled = true;
		$providers = $smart->registerManageIntegration( $dadata->registerManageIntegration( array() ) );
		self::assertSame( array( 'dadata', 'smart_captcha' ), array_keys( $providers ) );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::Admin->value === $cap;
		$addressView = $providers['dadata']();
		$captchaView = $providers['smart_captcha']();
		self::assertTrue( $addressView['fields'][0]['configured'] );
		self::assertTrue( $addressView['fields'][0]['locked'] );
		self::assertArrayNotHasKey( 'value', $addressView['fields'][0] );
		self::assertSame( 'public-site-key', $captchaView['fields'][0]['value'] );
		self::assertTrue( $captchaView['fields'][1]['configured'] );
		self::assertTrue( $captchaView['fields'][1]['locked'] );
		self::assertArrayNotHasKey( 'value', $captchaView['fields'][1] );
		self::assertSame( 'fs_lms_dadata_save', $addressView['edit']['actions']['save'] );
		self::assertSame( 'fs_lms_smart_captcha_save', $captchaView['edit']['actions']['save'] );
		$enabled = false;
		self::assertSame( array(), $smart->registerManageIntegration( $dadata->registerManageIntegration( array() ) ) );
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
