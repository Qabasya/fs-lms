<?php

declare(strict_types=1);

namespace Unit\Core\Assets;

use Inc\Core\Assets\ProfileAssets;
use Inc\Enums\Access\Capability;
use PHPUnit\Framework\TestCase;

final class ProfileAssetsTest extends TestCase {
	private array $previous = [];
	private array $get;

	protected function setUp(): void {
		parent::setUp();
		$this->get = $_GET;
		foreach ( ['_fs_test_page_slug', '_test_logged_in', '_fs_test_can_callback', '_fs_test_dequeued_assets'] as $key ) {
			$this->previous[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
		}
		$GLOBALS['_fs_test_page_slug'] = 'profile';
		$GLOBALS['_test_logged_in'] = true;
		$GLOBALS['_fs_test_can_callback'] = static fn(string $cap): bool => in_array($cap, [Capability::ManageLmsPlatform->value, Capability::UploadFiles->value], true);
		$GLOBALS['_fs_test_dequeued_assets'] = ['script' => [], 'style' => []];
		$_GET = [];
	}

	protected function tearDown(): void {
		$_GET = $this->get;
		foreach ($this->previous as $key => [$exists, $value]) {
			if ($exists) $GLOBALS[$key] = $value;
			else unset($GLOBALS[$key]);
		}
		parent::tearDown();
	}

	public function testOnlyExplicitAuthorizedPickerRoutesKeepMediaLibrary(): void {
		$assets = new ProfileAssets();
		self::assertTrue($assets->skipMediaLibrary(false, 'wp_enqueue_scripts'));
		self::assertFalse($assets->needsManageMedia());
		foreach ( ['brand', '42', 'subject-inf'] as $avatar ) {
			$_GET = ['zone' => 'manage', 'screen' => 'manage-settings', 'tab' => 'appearance', 'avatar' => $avatar];
			self::assertTrue($assets->needsManageMedia());
			self::assertFalse($assets->skipMediaLibrary(false, 'wp_enqueue_scripts'));
			self::assertTrue($assets->skipMediaLibrary(true, 'wp_enqueue_scripts'));
		}
		$_GET['avatar'] = ['brand'];
		self::assertTrue($assets->skipMediaLibrary(false, 'wp_enqueue_scripts'));
		$_GET['avatar'] = 'brand';
		$GLOBALS['_fs_test_can_callback'] = static fn(string $cap): bool => $cap === Capability::ManageLmsPlatform->value;
		self::assertFalse($assets->needsManageMedia());
		self::assertTrue($assets->skipMediaLibrary(false, 'wp_enqueue_scripts'));
		self::assertFalse($assets->skipMediaLibrary(false, 'admin_enqueue_scripts'));
		self::assertFalse($assets->skipMediaLibrary(false, 'customize_controls_print_scripts'));
	}

	public function testNoEffectOnOtherRoutesOrGuest(): void {
		$assets = new ProfileAssets();
		foreach ( ['lesson', 'course-preview', 'exam-entry', 'shop', 'cart', 'sign-in'] as $page ) {
			$GLOBALS['_fs_test_page_slug'] = $page;
			self::assertFalse($assets->skipMediaLibrary(false, 'wp_enqueue_scripts'));
			$assets->prune();
		}
		$GLOBALS['_fs_test_page_slug'] = 'profile';
		$GLOBALS['_test_logged_in'] = false;
		self::assertFalse($assets->skipMediaLibrary(false, 'wp_enqueue_scripts'));
		$assets->prune();
		self::assertSame(['script' => [], 'style' => []], $GLOBALS['_fs_test_dequeued_assets']);
	}

	public function testPrunesOnlyAuditedStorefrontAndThemeHandles(): void {
		(new ProfileAssets())->prune();
		self::assertSame(['wc-add-to-cart', 'woocommerce', 'wc-cart-fragments', 'wc-order-attribution', 'sourcebuster-js', 'fs-lms-theme'], $GLOBALS['_fs_test_dequeued_assets']['script']);
		self::assertSame(['woocommerce-layout', 'woocommerce-general', 'woocommerce-smallscreen', 'woocommerce-blocktheme', 'woocommerce-inline', 'wc-blocks-style', 'brands-styles', 'fs-lms-theme-splide', 'fs-lms-theme-woocommerce', 'fs-lms-theme', 'fs-lms-theme-fonts'], $GLOBALS['_fs_test_dequeued_assets']['style']);
	}
}
